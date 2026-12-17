<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): JoinException builds its own message from a fixed reason code and integer/enum context (never a cell value, a key or any request text) and is escaped at output by Join\JoinMessages consumers; the second constructor argument is a bounded context array, never output.

/**
 * Turns an untrusted request (or a stored spec) into a join the LIVE tables
 * can honestly perform -- or a named refusal.
 *
 * NOTHING IN A REQUEST IS AN IDENTIFIER. Every value is a table id (an
 * integer) or a column KEY, and each one is proven against the live
 * `TableDef::columns()` of the table it names: an unknown key -- including
 * anything that merely LOOKS like SQL, a quoted name, another table's key, a
 * key for a HIDDEN column -- is refused as an unknown key, and nothing is
 * ever interpolated anywhere (the join runs in PHP over rows, not in SQL).
 * The request's shape is checked FIRST, before anything is iterated: a
 * `columns` array over the cap is refused on its count, and every element
 * must be an exact `{side,key,label}` triple of strings.
 *
 * WHAT IS CHECKED, in order, and by which reason:
 *  - ids are positive integers and different (`self_join`);
 *  - both tables exist (`unknown_table`) and may be an input
 *    (`ineligible` -- see JoinEligibility);
 *  - each key column exists (`unknown_key`), is VISIBLE (`key_hidden`) and
 *    is text or number (`key_type`), and both are the SAME family
 *    (`key_family_mismatch`);
 *  - the join type is `inner` or `left` (`bad_join_type`);
 *  - the columns to copy: 1..40 (`no_columns` / `too_many_columns`), each an
 *    existing VISIBLE column of the side it names, none twice
 *    (`column_invalid`);
 *  - copied DATE columns from two tables that read dates differently are
 *    refused (`date_order_mismatch`): the result table has one date order.
 *
 * SINCE 3.28.0: the type may also be `right` or `full`; `more_keys` adds up
 * to two more key pairs (each checked exactly like the first, families per
 * pair); `cardinality` `many` allows a repeated right key (1:N / M:N);
 * `mode` `virtual` asks for a join computed at view time. A join may be an
 * INPUT (join-of-join) when it is materialized, not dark and its chain stays
 * within JoinGuard::MAX_CHAIN_DEPTH (`ineligible`: `virtual`, `unavailable`,
 * `chain_depth`).
 *
 * `revalidate()` runs the same live checks over a STORED spec, so a rebuild
 * (and the admin UI) re-proves the definition against the tables as they
 * stand now: a spec whose table was deleted, whose column was hidden or
 * removed, or whose key was retyped is refused by name -- flagged, never
 * fatal.
 *
 * Pure PHP over TableDefs; tables are resolved through a callable so this is
 * unit-tested with no database.
 *
 * @since 3.14.0
 */
final class JoinValidator {

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param array<mixed>            $request The untrusted request: left_id, right_id, left_key, right_key, type, columns.
	 * @param callable(int):?TableDef $find    Table lookup.
	 * @return array{spec:JoinSpec,left:TableDef,right:TableDef}
	 * @throws JoinException
	 */
	public static function from_request( array $request, callable $find ): array {
		$left_id  = self::table_id( $request['left_id'] ?? null );
		$right_id = self::table_id( $request['right_id'] ?? null );
		$type     = $request['type'] ?? null;
		$lkey     = $request['left_key'] ?? null;
		$rkey     = $request['right_key'] ?? null;
		$columns  = $request['columns'] ?? null;

		if ( null === $left_id || null === $right_id ) {
			throw new JoinException( JoinException::SPEC_INVALID, array( 'detail' => 'table id' ) );
		}
		if ( ! is_string( $type ) || ! in_array( $type, JoinSpec::TYPES, true ) ) {
			throw new JoinException( JoinException::BAD_JOIN_TYPE );
		}
		$cardinality = $request['cardinality'] ?? JoinSpec::ONE;
		$mode        = $request['mode'] ?? JoinSpec::MATERIAL;
		if ( ! in_array( $cardinality, array( JoinSpec::ONE, JoinSpec::MANY ), true ) || ! in_array( $mode, array( JoinSpec::MATERIAL, JoinSpec::VIRTUAL ), true ) ) {
			throw new JoinException( JoinException::SPEC_INVALID, array( 'detail' => 'cardinality or mode' ) );
		}
		$more = $request['more_keys'] ?? array();
		if ( ! is_array( $more ) || count( $more ) > JoinSpec::MAX_KEYS - 1 ) {
			throw new JoinException( JoinException::TOO_MANY_KEYS, array( 'max' => JoinSpec::MAX_KEYS ) );
		}
		if ( ! JoinSpec::is_column_key( $lkey ) || ! JoinSpec::is_column_key( $rkey ) ) {
			throw new JoinException( JoinException::UNKNOWN_KEY, array( 'side' => JoinSpec::is_column_key( $lkey ) ? JoinSpec::SIDE_RIGHT : JoinSpec::SIDE_LEFT ) );
		}
		if ( ! is_array( $columns ) ) {
			throw new JoinException( JoinException::NO_COLUMNS );
		}
		// The count is checked before a single element is looked at.
		if ( count( $columns ) > JoinSpec::MAX_COLUMNS ) {
			throw new JoinException( JoinException::TOO_MANY_COLUMNS, array( 'max' => JoinSpec::MAX_COLUMNS ) );
		}
		if ( array() === $columns ) {
			throw new JoinException( JoinException::NO_COLUMNS );
		}

		if ( $left_id === $right_id ) {
			throw new JoinException( JoinException::SELF_JOIN );
		}

		$left  = self::resolve( JoinSpec::SIDE_LEFT, $left_id, $find );
		$right = self::resolve( JoinSpec::SIDE_RIGHT, $right_id, $find );

		$family = self::key_family( $left, $lkey, $right, $rkey );
		$extra  = array();
		$seen   = array( $lkey . "\0" . $rkey => true );
		foreach ( $more as $pair ) {
			$pl = is_array( $pair ) ? ( $pair['left'] ?? null ) : null;
			$pr = is_array( $pair ) ? ( $pair['right'] ?? null ) : null;
			if ( '' === $pl && '' === $pr ) {
				continue; // An unused key row of the form.
			}
			if ( ! JoinSpec::is_column_key( $pl ) || ! JoinSpec::is_column_key( $pr ) ) {
				throw new JoinException( JoinException::UNKNOWN_KEY, array( 'side' => JoinSpec::is_column_key( $pl ) ? JoinSpec::SIDE_RIGHT : JoinSpec::SIDE_LEFT ) );
			}
			if ( isset( $seen[ $pl . "\0" . $pr ] ) ) {
				continue; // The same pair twice is the same constraint once.
			}
			$seen[ $pl . "\0" . $pr ] = true;
			$extra[]                  = array(
				'left'   => $pl,
				'right'  => $pr,
				'family' => self::key_family( $left, $pl, $right, $pr ),
			);
		}

		$picked  = array();
		$labels  = array();
		$entries = array();
		foreach ( $columns as $entry ) {
			if ( ! is_array( $entry ) || array_keys( $entry ) === array() ) {
				throw new JoinException( JoinException::COLUMN_INVALID, array( 'detail' => 'shape' ) );
			}
			$keys = array_keys( $entry );
			sort( $keys );
			if ( array( 'key', 'label', 'side' ) !== $keys || ! is_string( $entry['side'] ) || ! is_string( $entry['key'] ) || ! is_string( $entry['label'] ) ) {
				throw new JoinException( JoinException::COLUMN_INVALID, array( 'detail' => 'shape' ) );
			}
			$side = $entry['side'];
			if ( JoinSpec::SIDE_LEFT !== $side && JoinSpec::SIDE_RIGHT !== $side ) {
				throw new JoinException( JoinException::COLUMN_INVALID, array( 'detail' => 'side' ) );
			}
			$source = self::copyable( $side, JoinSpec::SIDE_LEFT === $side ? $left : $right, $entry['key'] );
			if ( isset( $picked[ $side . ':' . $entry['key'] ] ) ) {
				throw new JoinException( JoinException::COLUMN_INVALID, array( 'detail' => 'duplicate' ) );
			}
			$picked[ $side . ':' . $entry['key'] ] = true;

			$label = trim( $entry['label'] );
			if ( mb_strlen( $label, 'UTF-8' ) > JoinSpec::MAX_LABEL ) {
				throw new JoinException( JoinException::COLUMN_INVALID, array( 'detail' => 'label' ) );
			}
			$label     = '' === $label ? trim( $source->label() ) : $label;
			$label     = '' === $label ? $entry['key'] : $label;
			$entries[] = array(
				'side'  => $side,
				'key'   => $entry['key'],
				'label' => self::unique_label( $label, $labels ),
			);
		}

		self::require_date_order( $entries, $left, $right );

		$spec = new JoinSpec( $left_id, $lkey, $right_id, $rkey, $type, $family, $entries, null, null, $extra, (string) $cardinality, (string) $mode );

		return array(
			'spec'  => $spec,
			'left'  => $left,
			'right' => $right,
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * Re-proves a STORED spec against the live tables.
	 *
	 * @param callable(int):?TableDef $find
	 * @return array{left:TableDef,right:TableDef}
	 * @throws JoinException
	 */
	public static function revalidate( JoinSpec $spec, callable $find ): array {
		if ( $spec->left_id() === $spec->right_id() ) {
			throw new JoinException( JoinException::SELF_JOIN );
		}

		$left   = self::resolve( JoinSpec::SIDE_LEFT, $spec->left_id(), $find );
		$right  = self::resolve( JoinSpec::SIDE_RIGHT, $spec->right_id(), $find );
		$family = self::key_family( $left, $spec->left_key(), $right, $spec->right_key() );
		if ( $family !== $spec->family() ) {
			throw new JoinException( JoinException::KEY_FAMILY_MISMATCH );
		}
		foreach ( $spec->extra_keys() as $pair ) {
			if ( self::key_family( $left, $pair['left'], $right, $pair['right'] ) !== $pair['family'] ) {
				throw new JoinException( JoinException::KEY_FAMILY_MISMATCH );
			}
		}

		foreach ( $spec->columns() as $column ) {
			self::copyable( $column['side'], JoinSpec::SIDE_LEFT === $column['side'] ? $left : $right, $column['key'] );
		}
		self::require_date_order( $spec->columns(), $left, $right );

		return array(
			'left'  => $left,
			'right' => $right,
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * The result table's columns: stable keys by position, type and currency
	 * copied from the source column, label as aliased in the spec. Nothing
	 * else of the source column (width, format, rules, visibility flags) is
	 * inherited -- the result is its own table.
	 */
	public static function result_columns( JoinSpec $spec, TableDef $left, TableDef $right ): ColumnSet {
		$out = array();
		foreach ( $spec->columns() as $index => $column ) {
			$source = ( JoinSpec::SIDE_LEFT === $column['side'] ? $left : $right )->columns()->get( $column['key'] );
			if ( null === $source ) {
				throw new JoinException( JoinException::COLUMN_INVALID, array( 'detail' => 'missing' ) );
			}
			$out[] = new ColumnDef( JoinSpec::output_key( $index ), $column['label'], $source->type(), $source->currency() );
		}

		return new ColumnSet( $out );
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * @param mixed $value
	 */
	private static function table_id( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 1 ? $value : null;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,9}$/D', $value ) && (int) $value >= 1 ) {
			return (int) $value;
		}

		return null;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param callable(int):?TableDef $find
	 */
	private static function resolve( string $side, int $id, callable $find ): TableDef {
		$table = $find( $id );
		if ( null === $table ) {
			throw new JoinException( JoinException::UNKNOWN_TABLE, array( 'side' => $side ) );
		}

		$why = JoinEligibility::refusal( $table );
		if ( null === $why && Sources::JOIN === $table->source_type() ) {
			// JOIN-OF-JOIN (since 3.28.0): a materialized join may be an
			// input only while it is servable itself and the chain stays
			// bounded -- its own inputs' privacy is then carried by ITS
			// guard, which the outer join's guard re-asks on every read.
			if ( JoinGuard::chain_depth( $table, $find ) >= JoinGuard::MAX_CHAIN_DEPTH ) {
				$why = 'chain_depth';
			} elseif ( JoinGuard::evaluate( $table, $find ) ) {
				$why = 'unavailable';
			}
		}
		if ( null !== $why ) {
			throw new JoinException(
				JoinException::INELIGIBLE,
				array(
					'side' => $side,
					'why'  => $why,
				)
			);
		}

		return $table;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * Both keys exist, are visible, are text/number, and agree on a family.
	 */
	private static function key_family( TableDef $left, string $left_key, TableDef $right, string $right_key ): string {
		$families = array();
		foreach ( array(
			JoinSpec::SIDE_LEFT  => array( $left, $left_key ),
			JoinSpec::SIDE_RIGHT => array( $right, $right_key ),
		) as $side => $pair ) {
			$column = $pair[0]->columns()->get( $pair[1] );
			if ( null === $column ) {
				throw new JoinException( JoinException::UNKNOWN_KEY, array( 'side' => $side ) );
			}
			if ( ! $column->is_visible() ) {
				throw new JoinException( JoinException::KEY_HIDDEN, array( 'side' => $side ) );
			}
			$family = JoinKey::kind_of( $column->type() );
			if ( null === $family ) {
				throw new JoinException(
					JoinException::KEY_TYPE,
					array(
						'side' => $side,
						'type' => $column->type(),
					)
				);
			}
			$families[ $side ] = $family;
		}

		if ( $families[ JoinSpec::SIDE_LEFT ] !== $families[ JoinSpec::SIDE_RIGHT ] ) {
			throw new JoinException( JoinException::KEY_FAMILY_MISMATCH );
		}

		return $families[ JoinSpec::SIDE_LEFT ];
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A column the join may copy: it exists and is visible. A hidden column
	 * is never listed by the builder and is refused here if a forged request
	 * names it.
	 */
	private static function copyable( string $side, TableDef $table, string $key ): ColumnDef {
		$column = $table->columns()->get( $key );
		if ( null === $column || ! $column->is_visible() ) {
			// One reason for "no such column" and "hidden column": the
			// refusal must not confirm that a hidden key exists.
			throw new JoinException( JoinException::COLUMN_INVALID, array( 'side' => $side ) );
		}

		return $column;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param list<array{side:string,key:string,label:string}> $columns
	 */
	private static function require_date_order( array $columns, TableDef $left, TableDef $right ): void {
		if ( self::date_order( $left ) === self::date_order( $right ) ) {
			return;
		}

		foreach ( $columns as $column ) {
			$source = ( JoinSpec::SIDE_LEFT === $column['side'] ? $left : $right )->columns()->get( $column['key'] );
			if ( null !== $source && ColumnType::DATE === $source->type() ) {
				throw new JoinException( JoinException::DATE_ORDER_MISMATCH );
			}
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	private static function date_order( TableDef $table ): string {
		$order = $table->setting( 'date_order' );

		return is_string( $order ) ? $order : 'mdy';
	}

	/**
	 * A label unique among the labels chosen so far (case-insensitive):
	 * a collision takes a numeric suffix, "Name (2)", "Name (3)", ...
	 *
	 * @param array<string,bool> $taken Lower-cased labels already used; updated.
	 */
	private static function unique_label( string $label, array &$taken ): string {
		$candidate = $label;
		$n         = 1;
		while ( isset( $taken[ mb_strtolower( $candidate, 'UTF-8' ) ] ) ) {
			++$n;
			$suffix    = ' (' . $n . ')';
			$candidate = mb_substr( $label, 0, JoinSpec::MAX_LABEL - mb_strlen( $suffix, 'UTF-8' ), 'UTF-8' ) . $suffix;
		}
		$taken[ mb_strtolower( $candidate, 'UTF-8' ) ] = true;

		return $candidate;
	}
}
