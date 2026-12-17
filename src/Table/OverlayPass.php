<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * ONE refresh's walk over the incoming source rows for a table in overlay
 * mode (`SourceOverlay`): applies each row's local edits by the documented
 * rule, proves the key column unique and non-blank as it goes, and answers
 * the overlay's next state once the walk ends.
 *
 * Stateful and single-use: build one per refresh, feed every row through
 * `row()` in source order, then call `finish()`. The importer calls it
 * between the source transformations and the batch write, so what lands is
 * exactly what `row()` answered -- and because the importer only publishes
 * after the whole batch is written, a key problem found on the last row
 * still leaves the table untouched (`error()` is checked per row and the
 * importer throws before promotion).
 *
 * Memory: one entry per distinct key value seen (to prove uniqueness) -- a
 * truncated hash, not the value -- so a 200k-row source costs a few MB.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @since 3.28.0
 */
final class OverlayPass {

	public const ERROR_BLANK_KEY     = 'blank_key';
	public const ERROR_DUPLICATE_KEY = 'duplicate_key';

	private SourceOverlay $overlay;

	/** @var array<string,true> Hashes of key values seen so far. */
	private array $seen = array();

	/** @var array<string,true> Key values (of edited rows) seen so far. */
	private array $seen_edited = array();

	/** @var array<string,array<string,array{b:string,v:string,st?:string,s?:string}>> */
	private array $next;

	private int $applied = 0;
	private int $retired = 0;

	/** @var array{code:string,line:int,value:string}|null */
	private ?array $error = null;

	private int $line = 0;

	public function __construct( SourceOverlay $overlay ) {
		$this->overlay = $overlay;
		$this->next    = $overlay->edits();
	}

	/**
	 * One incoming row (column key => cell), already transformed. Answers
	 * the row to write: unchanged unless an entry applies. After the first
	 * key error every later row passes through untouched (the batch will
	 * not be published anyway).
	 *
	 * @param array<string,string> $data
	 * @return array<string,string>
	 */
	public function row( array $data ): array {
		++$this->line;
		if ( null !== $this->error ) {
			return $data;
		}

		$key_col = $this->overlay->key_column();
		$value   = (string) ( $data[ $key_col ] ?? '' );

		if ( '' === trim( $value ) ) {
			$this->error = array(
				'code'  => self::ERROR_BLANK_KEY,
				'line'  => $this->line,
				'value' => '',
			);

			return $data;
		}

		$hash = substr( hash( 'sha256', $value ), 0, 16 );
		if ( isset( $this->seen[ $hash ] ) ) {
			$this->error = array(
				'code'  => self::ERROR_DUPLICATE_KEY,
				'line'  => $this->line,
				'value' => mb_substr( $value, 0, 80 ),
			);

			return $data;
		}
		$this->seen[ $hash ] = true;

		$entries = $this->next[ $value ] ?? null;
		if ( null === $entries ) {
			return $data;
		}
		$this->seen_edited[ $value ] = true;

		foreach ( $entries as $col => $entry ) {
			if ( ! array_key_exists( $col, $data ) ) {
				// The column left the table: nothing to apply against. Kept
				// for review, never dropped.
				$this->next[ $value ][ $col ] = array(
					'b'  => $entry['b'],
					'v'  => $entry['v'],
					'st' => SourceOverlay::STATE_ORPHAN,
				);
				continue;
			}

			$source = (string) $data[ $col ];

			if ( $source === $entry['b'] ) {
				$data[ $col ]                 = $entry['v'];
				$this->next[ $value ][ $col ] = array(
					'b' => $entry['b'],
					'v' => $entry['v'],
				);
				++$this->applied;
				continue;
			}

			if ( $source === $entry['v'] ) {
				unset( $this->next[ $value ][ $col ] );
				++$this->retired;
				continue;
			}

			$this->next[ $value ][ $col ] = array(
				'b'  => $entry['b'],
				'v'  => $entry['v'],
				'st' => SourceOverlay::STATE_CONFLICT,
				's'  => mb_substr( $source, 0, SourceOverlay::MAX_VALUE ),
			);
		}

		if ( array() === $this->next[ $value ] ) {
			unset( $this->next[ $value ] );
		}

		return $data;
	}

	/**
	 * The first key problem met, or null. `line` is the 1-based data-row
	 * ordinal in the incoming source.
	 *
	 * @return array{code:string,line:int,value:string}|null
	 */
	public function error(): ?array {
		return $this->error;
	}

	/**
	 * The overlay's next state and the counts the report names. Entries
	 * whose key never came are ORPHANED -- kept, with their base and value.
	 *
	 * @return array{overlay:SourceOverlay,applied:int,retired:int,conflicts:int,orphans:int}
	 */
	public function finish(): array {
		$conflicts = 0;
		$orphans   = 0;
		foreach ( $this->next as $row_key => $columns ) {
			foreach ( $columns as $col => $entry ) {
				if ( ! isset( $this->seen_edited[ (string) $row_key ] ) ) {
					$this->next[ $row_key ][ $col ] = array(
						'b'  => $entry['b'],
						'v'  => $entry['v'],
						'st' => SourceOverlay::STATE_ORPHAN,
					);
					++$orphans;
					continue;
				}
				$state = $entry['st'] ?? '';
				if ( SourceOverlay::STATE_CONFLICT === $state ) {
					++$conflicts;
				} elseif ( SourceOverlay::STATE_ORPHAN === $state ) {
					++$orphans;
				}
			}
		}

		return array(
			'overlay'   => $this->overlay->with_edits( $this->next ),
			'applied'   => $this->applied,
			'retired'   => $this->retired,
			'conflicts' => $conflicts,
			'orphans'   => $orphans,
		);
	}
}
