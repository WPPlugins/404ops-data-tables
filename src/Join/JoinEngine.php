<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): JoinException builds its own message from a fixed reason code and integer/enum context (never a cell value, a key or any request text) and is escaped at output by Join\JoinMessages consumers; the second constructor argument is a bounded context array, never output.

/**
 * The hash join itself: pure PHP over row iterables, no WordPress, no
 * database -- so every rule of it is a unit test.
 *
 * THE RIGHT SIDE IS A LOOKUP AND MUST BE UNIQUE -- BY DEFAULT. `index()` reads the right
 * rows into memory keyed by the normalized join key and REFUSES if any two
 * rows share one (blank and unusable keys are excluded from the check: they
 * never match, so they cannot collide). The result therefore has AT MOST as
 * many rows as the left side -- a join cannot explode by construction --
 * 1:N is expressed by putting the many-side on the left, M:N is refused, and
 * there is no "first match wins": an ambiguous lookup is an error naming how
 * many rows and which (the first few) row indexes, never a guess.
 *
 * SINCE 3.28.0 (dt#29) the same engine also does what the lookup contract
 * excluded, each by an explicit choice stored in the spec: a MANY index
 * (`build_index( unique: false )`, 1:N and M:N -- the result is then bounded
 * only by the output-row cap, which ABORTS), right and full outer joins
 * (`stream()` emits every unmatched right row after the left side) and
 * multi-column keys (`JoinKey::classify_many()`). The single-key unique
 * inner/left join is `index()` + `rows()`, unchanged in behaviour.
 *
 * THE LEFT SIDE IS STREAMED. `rows()` walks the left rows once, probing the
 * index, and yields positional output rows; nothing about the left side is
 * held in memory.
 *
 * EVERY CAP ABORTS, NONE TRUNCATES. Right rows, right payload bytes, output
 * rows and output-row bytes each throw a named `JoinException` the moment
 * they are passed. The engine cannot hand a caller "the first 100,000 rows"
 * -- a partial result would be presented as the whole join.
 *
 * WHAT IT READS. `index()` copies only the join key and the requested copy
 * columns of each right row; `rows()` reads only the join key and the copied
 * left columns. A column not named in the layout is never looked at (the
 * caller is also responsible for having handed over only rows a visitor may
 * see -- see JoinExecution, which excludes each input's hidden rows at the
 * stream, BEFORE any of this runs).
 *
 * @since 3.14.0
 */
final class JoinEngine {

	/** Output rows: the hard ceiling on a join table's size. */
	public const MAX_OUTPUT_ROWS = 100000;

	/** Right (lookup) rows read into memory. */
	public const MAX_RIGHT_ROWS = 100000;

	/** Payload bytes the in-memory right index may hold (cells + keys + a fixed per-entry allowance). */
	public const MAX_RIGHT_BYTES = 16777216;

	/**
	 * One result row's stored JSON: the same ceiling `Data\QueryService`
	 * enforces when it builds the typed index (QueryService::MAX_ROW_BYTES),
	 * so a join never produces a row the index cannot hold.
	 */
	public const MAX_ROW_BYTES = 65536;

	/** How many offending row indexes an error names. */
	public const ERROR_INDEXES = 5;

	private const KEEP_INDEXES   = 64;
	private const ENTRY_OVERHEAD = 96;

	/** The join types stream() understands. */
	public const TYPES = array( 'inner', 'left', 'right', 'full' );

	/**
	 * Builds the right lookup: normalized key => the copy columns' values, in
	 * `$copy_keys` order. The 3.14.0 single-key UNIQUE lookup; see
	 * build_index() for the general form it is a case of.
	 *
	 * @param iterable<array{row_index:int,data:array<string,string>}> $rows      Right rows, ALREADY minus any hidden row.
	 * @param list<string>                                             $copy_keys Right column keys to carry.
	 * @throws JoinException DUPLICATE_KEYS or RIGHT_TOO_LARGE.
	 */
	public static function index( iterable $rows, string $key, string $family, array $copy_keys, JoinStats $stats, int $max_rows = self::MAX_RIGHT_ROWS, int $max_bytes = self::MAX_RIGHT_BYTES ): JoinIndex {
		return self::build_index( $rows, array( $key ), array( $family ), $copy_keys, $stats, true, false, $max_rows, $max_bytes );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * Builds the right side's in-memory index.
	 *
	 * @param iterable<array{row_index:int,data:array<string,string>}> $rows      Right rows, ALREADY minus any hidden row.
	 * @param list<string>                                             $keys      Right key columns, in pair order (one for a single key).
	 * @param list<string>                                             $families  One key family per key column.
	 * @param list<string>                                             $copy_keys Right column keys to carry.
	 * @param bool                                                     $unique    True = the lookup contract: a repeated key is DUPLICATE_KEYS. False = 1:N / M:N.
	 * @param bool                                                     $keep_unkeyed True for right/full joins: rows with a blank or unusable key are kept (they match nothing but are still returned).
	 * @throws JoinException DUPLICATE_KEYS or RIGHT_TOO_LARGE.
	 */
	public static function build_index( iterable $rows, array $keys, array $families, array $copy_keys, JoinStats $stats, bool $unique = true, bool $keep_unkeyed = false, int $max_rows = self::MAX_RIGHT_ROWS, int $max_bytes = self::MAX_RIGHT_BYTES ): JoinIndex {
		$index = new JoinIndex();
		/** @var array<int|string,int> $first */
		$first = array();
		/** @var array<int|string,true> $flagged */
		$flagged = array();
		$bytes   = 0;
		$count   = 0;
		/** @var list<int> $kept */
		$kept     = array();
		$offender = 0;

		foreach ( $rows as $row ) {
			++$stats->right_rows;
			if ( $stats->right_rows > $max_rows ) {
				throw new JoinException( JoinException::RIGHT_TOO_LARGE, array( 'limit' => $max_rows . ' rows' ) );
			}

			$classified = JoinKey::classify_many( self::cells( $row['data'], $keys ), $families );
			$normalized = $classified['key'];
			if ( JoinKey::STATE_BLANK === $classified['state'] ) {
				++$stats->blank_right;
			} elseif ( null === $normalized ) {
				++$stats->unusable_right;
			}
			if ( null === $normalized && ! $keep_unkeyed ) {
				continue;
			}

			if ( $unique && null !== $normalized && $index->has( $normalized ) ) {
				// A duplicate: flag BOTH rows (the earlier one is as
				// ambiguous as this one) and keep looking, so the count in
				// the error is the whole truth, not "at least one".
				if ( ! isset( $flagged[ $normalized ] ) ) {
					$flagged[ $normalized ] = true;
					++$offender;
					$kept[] = $first[ $normalized ];
				}
				++$offender;
				$kept[] = (int) $row['row_index'];
				if ( count( $kept ) > self::KEEP_INDEXES ) {
					sort( $kept );
					$kept = array_slice( $kept, 0, self::KEEP_INDEXES );
				}
				continue;
			}

			$payload = array();
			foreach ( $copy_keys as $copy ) {
				$value     = isset( $row['data'][ $copy ] ) ? (string) $row['data'][ $copy ] : '';
				$payload[] = $value;
				$bytes    += strlen( $value );
			}
			$bytes += strlen( (string) $normalized ) + self::ENTRY_OVERHEAD;
			if ( $bytes > $max_bytes ) {
				throw new JoinException( JoinException::RIGHT_TOO_LARGE, array( 'limit' => (int) ( $max_bytes / 1048576 ) . ' MiB' ) );
			}

			$index->add( $normalized, $payload );
			if ( null !== $normalized && ! isset( $first[ $normalized ] ) ) {
				$first[ $normalized ] = (int) $row['row_index'];
			}

			++$count;
			if ( 0 === $count % 2048 && self::memory_pressure() ) {
				throw new JoinException( JoinException::RIGHT_TOO_LARGE, array( 'limit' => 'available memory' ) );
			}
		}

		if ( $offender > 0 ) {
			sort( $kept );
			throw new JoinException(
				JoinException::DUPLICATE_KEYS,
				array(
					'count'   => $offender,
					'indexes' => array_slice( array_values( array_unique( $kept ) ), 0, self::ERROR_INDEXES ),
				)
			);
		}

		return $index;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Streams the joined rows: the 3.14.0 single-key inner/left form of
	 * stream().
	 *
	 * @param iterable<array{row_index:int,data:array<string,string>}> $left_rows Left rows, ALREADY minus any hidden row.
	 * @param list<array{side:string,src:string|int,out:string}>        $layout
	 * @return \Generator<int,list<string>>
	 * @throws JoinException TOO_MANY_ROWS or ROW_TOO_LARGE.
	 */
	public static function rows( iterable $left_rows, JoinIndex $index, string $left_key, string $family, bool $inner, array $layout, JoinStats $stats, int $max_rows = self::MAX_OUTPUT_ROWS, int $max_row_bytes = self::MAX_ROW_BYTES ): \Generator {
		yield from self::stream( $left_rows, $index, array( $left_key ), array( $family ), $inner ? 'inner' : 'left', $layout, $stats, $max_rows, $max_row_bytes );
	}

	/**
	 * Streams the joined rows.
	 *
	 * `$layout` is the output row, position by position: each entry is
	 * `side` `L` (copy left column `src`) or `R` (take right payload slot
	 * `src`), and `out` is the stored column key that position is written
	 * under (used for the row-size check).
	 *
	 * TYPES. `inner` keeps matched left rows; `left` keeps every left row
	 * (right cells empty when unmatched); `right` keeps matched rows and
	 * then every UNMATCHED right row (left cells empty); `full` is `left`
	 * plus those unmatched right rows. A left row whose key matches several
	 * right entries (a MANY index) yields one row per match, in right-row
	 * order. Unmatched right rows come after the whole left side, in
	 * right-row order -- including right rows whose key was blank or
	 * unusable, which match nothing.
	 *
	 * @param iterable<array{row_index:int,data:array<string,string>}> $left_rows Left rows, ALREADY minus any hidden row.
	 * @param list<string>                                             $left_keys Left key columns, in pair order.
	 * @param list<string>                                             $families  One key family per pair.
	 * @param list<array{side:string,src:string|int,out:string}>        $layout
	 * @return \Generator<int,list<string>>
	 * @throws JoinException TOO_MANY_ROWS or ROW_TOO_LARGE.
	 */
	public static function stream( iterable $left_rows, JoinIndex $index, array $left_keys, array $families, string $type, array $layout, JoinStats $stats, int $max_rows = self::MAX_OUTPUT_ROWS, int $max_row_bytes = self::MAX_ROW_BYTES ): \Generator {
		$keep_left  = 'left' === $type || 'full' === $type;
		$keep_right = 'right' === $type || 'full' === $type;
		$index->reset();

		foreach ( $left_rows as $row ) {
			++$stats->left_rows;

			$classified = JoinKey::classify_many( self::cells( $row['data'], $left_keys ), $families );
			$ids        = array();
			if ( JoinKey::STATE_BLANK === $classified['state'] ) {
				++$stats->blank_left;
			} elseif ( null === $classified['key'] ) {
				++$stats->unusable_left;
			} elseif ( $index->has( $classified['key'] ) ) {
				$ids = $index->ids( $classified['key'] );
			} else {
				++$stats->unmatched_left;
			}

			if ( array() === $ids ) {
				if ( ! $keep_left ) {
					++$stats->dropped_left;
					continue;
				}
				yield self::emit( $row['data'], null, $layout, $stats, $max_rows, $max_row_bytes );
				continue;
			}

			foreach ( $ids as $id ) {
				$index->mark( $id );
				yield self::emit( $row['data'], $index->payload( $id ), $layout, $stats, $max_rows, $max_row_bytes );
			}
		}

		if ( ! $keep_right ) {
			return;
		}
		foreach ( $index->unmatched() as $id ) {
			++$stats->unmatched_right;
			yield self::emit( null, $index->payload( $id ), $layout, $stats, $max_rows, $max_row_bytes );
		}
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * One output row, checked against the row-size and row-count caps.
	 *
	 * @param array<string,string>|null                          $left  The left row's data, or null for an unmatched right row.
	 * @param list<string>|null                                  $right The right entry's cells, or null for an unmatched left row.
	 * @param list<array{side:string,src:string|int,out:string}> $layout
	 * @return list<string>
	 * @throws JoinException TOO_MANY_ROWS or ROW_TOO_LARGE.
	 */
	private static function emit( ?array $left, ?array $right, array $layout, JoinStats $stats, int $max_rows, int $max_row_bytes ): array {
		$out    = array();
		$stored = array();
		foreach ( $layout as $slot ) {
			if ( 'L' === $slot['side'] ) {
				$value = null !== $left && isset( $left[ $slot['src'] ] ) ? (string) $left[ $slot['src'] ] : '';
			} else {
				$value = null !== $right && isset( $right[ (int) $slot['src'] ] ) ? $right[ (int) $slot['src'] ] : '';
			}
			$out[]                  = $value;
			$stored[ $slot['out'] ] = $value;
		}

		// json_encode() with default flags is what the row writer stores
		// (wp_json_encode() is the same encoding plus a UTF-8 repair the
		// stored strings do not need).
		$encoded = json_encode( $stored ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- this class is pure PHP by design (unit-tested with no WordPress loaded); the stored row is encoded the same way wp_json_encode() would encode a string map.
		if ( ! is_string( $encoded ) || strlen( $encoded ) > $max_row_bytes ) {
			throw new JoinException( JoinException::ROW_TOO_LARGE, array( 'max' => $max_row_bytes ) );
		}

		if ( $stats->out_rows >= $max_rows ) {
			throw new JoinException( JoinException::TOO_MANY_ROWS, array( 'max' => $max_rows ) );
		}
		++$stats->out_rows;

		return $out;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * The key cells of one row, in pair order.
	 *
	 * @param array<string,string> $data
	 * @param list<string>         $keys
	 * @return list<string>
	 */
	private static function cells( array $data, array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			$out[] = isset( $data[ $key ] ) ? (string) $data[ $key ] : '';
		}

		return $out;
	}

	private static function memory_pressure(): bool {
		$limit = (string) ini_get( 'memory_limit' );
		if ( '' === $limit || '-1' === $limit ) {
			return false;
		}

		$bytes = (int) $limit;
		$unit  = strtolower( substr( trim( $limit ), -1 ) );
		if ( 'g' === $unit ) {
			$bytes *= 1073741824;
		} elseif ( 'm' === $unit ) {
			$bytes *= 1048576;
		} elseif ( 'k' === $unit ) {
			$bytes *= 1024;
		}

		return $bytes > 0 && memory_get_usage( true ) > (int) ( $bytes * 0.75 );
	}
}
