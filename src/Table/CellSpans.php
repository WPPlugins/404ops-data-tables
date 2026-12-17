<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * The table's MERGED-COLUMN map (dt#23 / P12, slice 2): which cells span
 * several columns -- TablePress's `#colspan#`, preserved instead of blanked.
 *
 * SHAPE: `row id -> ( column key -> entry )`, where an entry is one of
 *
 *  - an INT 2..MAX_WIDTH: a merged-COLUMN lead (`#colspan#`) -- the number of
 *    columns it covers, itself included;
 *  - `array( 'r' => 2..MAX_ROWSPAN )`: a merged-ROW lead (`#rowspan#`) -- the
 *    number of rows it may cover, itself included;
 *  - `array( 'of' => row id )`: a cell COVERED by that row's rowspan lead in
 *    the same column;
 *  - `array( 'r' => rows, 'c' => columns )`: a merged BLOCK's lead (TablePress
 *    `#span#`, dt#23 / P12 slice 4) -- a rowspan lead that is also `c` columns wide;
 *  - `array( 'of' => row id, 'c' => columns )`: a covered cell in a block's
 *    LEAD column -- covered by that lead, and `c` columns wide in its own row.
 *
 * Stored in table settings (`cell_spans`), no schema change, keyed on row
 * IDENTITY like `HiddenRows` and `CellStyles` -- and, like them, re-derived by
 * the TablePress importer on every import, because a resync mints new row ids.
 *
 * A BLOCK IS A ROWSPAN WHOSE EVERY ROW IS ALSO A COLSPAN (dt#23 / P12 slice
 * 4). That decomposition is the whole design: each row the block covers owns
 * a `c`-wide stretched cell in the lead's column (FILLED with the lead's
 * value, like any rowspan-covered cell) with the block's other columns empty
 * beside it (like any colspan-covered cell), and the rowspan rule draws the
 * rows merged only where they really sit together, in order. When a sort,
 * filter, page boundary or hidden lead breaks the run, the block does not
 * lose its meaning -- it SPLITS into per-row stretched cells, each showing
 * that row's own value. `docs/tablepress-merged-cells.md` has the table.
 *
 * ROWSPAN IS PRESENTATION OVER FILLED DATA. A merged row cell's value belongs
 * to every row it covers (spreadsheet semantics, like the merge-column
 * feature), so the importer FILLS each covered cell with the lead's value.
 * Sort, filter, search, exports and every server page then see exact per-row
 * data, and the merge is drawn only where the rendered rows really are the
 * lead followed by its covered rows, in order (`Frontend\RowspanTracker`) --
 * a sort, a filter, a page boundary or a hidden row simply un-merges that run
 * and each row shows its own copy. Nothing is ever merged against the
 * natural order.
 *
 * WHY COLSPAN IS THE SAFE HALF. A colspan never leaves its row, so it is
 * indifferent to everything that reorders or slices rows: a visitor's sort,
 * a filter, a page boundary, a hidden neighbour. That is why it can be
 * honored everywhere with no client-side flattening -- the renderer keeps
 * every covered cell in the row (empty, hidden, `data-c` intact) so the
 * client index, search and sort see the same cells they always did, and the
 * lead cell simply stretches over them. (A rowspan crosses rows and has its
 * own rule, above.)
 *
 * COLSPAN-COVERED CELLS ARE EMPTY DATA, not copies: the lead's value belongs
 * to the lead's column alone (a repeated value would double a numeric
 * column's sum), so exports and the REST API return the flat table -- lead
 * value once, covered cells empty. (Rowspan-covered cells are the opposite,
 * by the rule above: filled, because their value IS the row's own.)
 *
 * THE MAP IS BOUNDED (`MAX`, counted in entries -- leads AND covered cells).
 * Reads drop entries past it; the importer reports spans past the bound as
 * flattened rather than pretending they merged. Orphaned entries (a since-deleted row or column)
 * are inert -- nothing renders against an id or key that is gone.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @since 3.10.0
 */
final class CellSpans {

	/** The per-table bound on entries (merged leads and the cells they cover). */
	public const MAX = 8000;

	/** The most rows one rowspan lead may cover. */
	public const MAX_ROWSPAN = 200;

	/** The widest span one cell may carry. */
	public const MAX_WIDTH = 64;

	/** The table-settings key the map is stored under. */
	public const SETTING = 'cell_spans';

	/** @var array<int,array<string,int|array{r?:int,of?:int,c?:int}>> Row id => column key => entry. */
	private array $spans;

	private bool $rowspans = false;

	/**
	 * @param array<int,array<string,int|array{r?:int,of?:int,c?:int}>> $spans Already normalized.
	 */
	private function __construct( array $spans ) {
		$this->spans = $spans;

		foreach ( $spans as $columns ) {
			foreach ( $columns as $entry ) {
				if ( is_array( $entry ) ) {
					$this->rowspans = true;
					return;
				}
			}
		}
	}

	/**
	 * Reads stored JSON (or any untrusted value) back into a map. Row keys
	 * must be positive decimal ids, column keys short `[a-z0-9_]` words and
	 * spans integers from 2 to MAX_WIDTH; anything else is dropped, and
	 * entries past MAX are dropped so no writer can exceed the bound.
	 *
	 * @param mixed $raw The stored/submitted value.
	 */
	public static function from_array( $raw ): self {
		if ( ! is_array( $raw ) ) {
			return new self( array() );
		}

		$spans = array();
		$total = 0;

		foreach ( $raw as $row_key => $columns ) {
			$row_id = is_int( $row_key ) ? $row_key : ( ctype_digit( $row_key ) ? (int) $row_key : 0 );

			if ( $row_id < 1 || ! is_array( $columns ) ) {
				continue;
			}

			foreach ( $columns as $col_key => $span ) {
				if ( $total >= self::MAX ) {
					break 2;
				}

				if ( 1 !== preg_match( '/^[a-z0-9_]{1,40}$/D', (string) $col_key ) ) {
					continue;
				}

				$entry = self::entry( $span );

				if ( null === $entry ) {
					continue;
				}

				$spans[ $row_id ][ (string) $col_key ] = $entry;
				++$total;
			}
		}

		ksort( $spans );

		return new self( $spans );
	}

	/**
	 * One stored entry, validated: a colspan int, `array( 'r' => n )`,
	 * `array( 'of' => row id )`, or either array with a block width `c`
	 * (2 .. MAX_WIDTH) beside it; anything else is null (dropped). The
	 * answer is rebuilt in canonical key order, never the stored array
	 * echoed back, so no extra key can ride through.
	 *
	 * @param mixed $value
	 * @return int|array{r?:int,of?:int,c?:int}|null
	 */
	private static function entry( $value ) {
		if ( is_int( $value ) ) {
			return self::width( $value ) ? $value : null;
		}

		if ( ! is_array( $value ) ) {
			return null;
		}

		$wide = array_key_exists( 'c', $value );

		// One role, plus at most the block width: `r` and `of` never together.
		if ( count( $value ) !== ( $wide ? 2 : 1 ) || ( $wide && ! self::width( $value['c'] ) ) ) {
			return null;
		}

		$tail = $wide ? array( 'c' => (int) $value['c'] ) : array();

		if ( isset( $value['r'] ) && is_int( $value['r'] ) && $value['r'] >= 2 && $value['r'] <= self::MAX_ROWSPAN ) {
			return array( 'r' => $value['r'] ) + $tail;
		}

		if ( isset( $value['of'] ) && is_int( $value['of'] ) && $value['of'] >= 1 ) {
			return array( 'of' => $value['of'] ) + $tail;
		}

		return null;
	}

	/**
	 * Whether a stored value is a legal span width: an INT from 2 to
	 * MAX_WIDTH (a width of one merges nothing; a string is not a width).
	 *
	 * @param mixed $value
	 */
	private static function width( $value ): bool {
		return is_int( $value ) && $value >= 2 && $value <= self::MAX_WIDTH;
	}

	/**
	 * The width an entry stretches its cell to, in the table's full column
	 * order: a colspan lead's int, a block entry's `c`, else 1 (a plain
	 * rowspan lead or covered cell is one column wide).
	 *
	 * @param int|array{r?:int,of?:int,c?:int} $entry
	 */
	public static function columns_of( $entry ): int {
		if ( is_int( $entry ) ) {
			return $entry;
		}

		return $entry['c'] ?? 1;
	}

	/**
	 * Whether any entry is a rowspan lead or a covered cell -- the renderer's
	 * one cheap question before it pays for the row-tracking pass.
	 */
	public function has_rowspans(): bool {
		return $this->rowspans;
	}

	/**
	 * One row's entries, column key => entry; empty for the (overwhelming)
	 * common row. THE render seam's only lookup.
	 *
	 * @return array<string,int|array{r?:int,of?:int,c?:int}>
	 */
	public function for_row( int $row_id ): array {
		return $this->spans[ $row_id ] ?? array();
	}

	public function is_empty(): bool {
		return array() === $this->spans;
	}

	/** The number of entries: merged leads and the cells they cover. */
	public function count(): int {
		$total = 0;
		foreach ( $this->spans as $columns ) {
			$total += count( $columns );
		}

		return $total;
	}

	/**
	 * The stored shape: `row id => column key => entry`.
	 *
	 * @return array<int,array<string,int|array{r?:int,of?:int,c?:int}>>
	 */
	public function to_array(): array {
		return $this->spans;
	}

	/**
	 * The next map without $row_ids' entries -- the row-deletion prune -- and
	 * without the covered cells whose LEAD row is among them (a covered cell
	 * of a deleted lead has nothing to be covered by). A covered cell of a
	 * deleted BLOCK lead keeps its width: it degrades to that row's own
	 * colspan, so the rows left of a block still stretch their value across
	 * it rather than dropping back to one column. A prune that finds nothing
	 * answers the SAME instance.
	 *
	 * @param list<int> $row_ids
	 */
	public function without_rows( array $row_ids ): self {
		$gone = array_flip( array_map( 'intval', $row_ids ) );
		$next = array();

		foreach ( $this->spans as $row_id => $columns ) {
			if ( isset( $gone[ $row_id ] ) ) {
				continue;
			}

			foreach ( $columns as $col_key => $entry ) {
				if ( is_array( $entry ) && isset( $entry['of'] ) && isset( $gone[ $entry['of'] ] ) ) {
					if ( isset( $entry['c'] ) ) {
						$next[ $row_id ][ $col_key ] = $entry['c'];
					}
					continue;
				}

				$next[ $row_id ][ $col_key ] = $entry;
			}
		}

		return $next === $this->spans ? $this : new self( $next );
	}

	/* ------------------------------------------------------------------ *
	 * Admin authoring (dt#29, origin #17 P01 / #23 P12): merge and unmerge *
	 * a rectangular range in the grid, validated by the same rules the     *
	 * importers obey.                                                      *
	 * ------------------------------------------------------------------ */

	public const MERGE_OVERLAP = 'overlap';
	public const MERGE_BOUNDS  = 'bounds';
	public const MERGE_SINGLE  = 'single';
	public const MERGE_FULL    = 'full';

	/**
	 * The map with one rectangular merge added: `$rows` are the range's row
	 * ids TOP TO BOTTOM (consecutive in the table's order -- the caller
	 * proves that), `$from`..`$to` its column positions in `$order` (the
	 * table's full column order). The shape is the importers' own: one row
	 * is a colspan lead; one column a rowspan lead with covered cells; a
	 * rectangle a block (`r`+`c` lead, `of`+`c` below it).
	 *
	 * @param list<int>        $rows
	 * @param array<int,string> $order
	 * @return self|string The next map, or a MERGE_* refusal code: a single
	 *   cell, a range past MAX_WIDTH / MAX_ROWSPAN, one that would pass MAX
	 *   entries, or one that overlaps an existing merge.
	 */
	public function with_merge( array $rows, int $from, int $to, array $order ) {
		$height = count( $rows );
		$width  = $to - $from + 1;

		if ( $height < 1 || $width < 1 || $from < 0 || $to >= count( $order ) ) {
			return self::MERGE_BOUNDS;
		}
		if ( 1 === $height && 1 === $width ) {
			return self::MERGE_SINGLE;
		}
		if ( $width > self::MAX_WIDTH || $height > self::MAX_ROWSPAN ) {
			return self::MERGE_BOUNDS;
		}

		$occupied = $this->occupied( $rows, $order );
		foreach ( $rows as $row_id ) {
			for ( $at = $from; $at <= $to; $at++ ) {
				if ( isset( $occupied[ $row_id ][ $at ] ) ) {
					return self::MERGE_OVERLAP;
				}
			}
		}

		$adds = 1 === $height ? 1 : $height;
		if ( $this->count() + $adds > self::MAX ) {
			return self::MERGE_FULL;
		}

		$lead = $rows[0];
		$key  = $order[ $from ];
		$next = $this->spans;

		if ( 1 === $height ) {
			$next[ $lead ][ $key ] = $width;
		} else {
			$tail                  = $width > 1 ? array( 'c' => $width ) : array();
			$next[ $lead ][ $key ] = array( 'r' => $height ) + $tail;
			foreach ( array_slice( $rows, 1 ) as $row_id ) {
				$next[ $row_id ][ $key ] = array( 'of' => $lead ) + $tail;
			}
		}

		ksort( $next );

		return new self( $next );
	}

	/**
	 * The map without every merge that touches one of `$row_ids` -- as its
	 * lead or as a covered row: a merge is removed whole, never cut in half.
	 *
	 * @param list<int> $row_ids
	 */
	public function without_merges_touching( array $row_ids ): self {
		$touch = array_flip( array_map( 'intval', $row_ids ) );
		$leads = array();

		foreach ( $this->spans as $row_id => $columns ) {
			foreach ( $columns as $col => $entry ) {
				$lead = is_array( $entry ) && isset( $entry['of'] ) ? (int) $entry['of'] : (int) $row_id;
				if ( isset( $touch[ $row_id ] ) || isset( $touch[ $lead ] ) ) {
					$leads[ $lead . '|' . $col ] = true;
				}
			}
		}

		if ( array() === $leads ) {
			return $this;
		}

		$next = array();
		foreach ( $this->spans as $row_id => $columns ) {
			foreach ( $columns as $col => $entry ) {
				$lead = is_array( $entry ) && isset( $entry['of'] ) ? (int) $entry['of'] : (int) $row_id;
				if ( ! isset( $leads[ $lead . '|' . $col ] ) ) {
					$next[ $row_id ][ $col ] = $entry;
				}
			}
		}

		return new self( $next );
	}

	/**
	 * Which column positions of `$rows` an existing merge already claims:
	 * a lead and the columns its width stretches over, and a covered cell
	 * and its block width.
	 *
	 * @param list<int>        $rows
	 * @param array<int,string> $order
	 * @return array<int,array<int,true>>
	 */
	private function occupied( array $rows, array $order ): array {
		$at  = array_flip( $order );
		$out = array();
		foreach ( $rows as $row_id ) {
			foreach ( $this->spans[ $row_id ] ?? array() as $col => $entry ) {
				if ( ! isset( $at[ $col ] ) ) {
					continue;
				}
				$width = self::columns_of( $entry );
				for ( $i = 0; $i < $width; $i++ ) {
					$out[ $row_id ][ $at[ $col ] + $i ] = true;
				}
			}
		}

		return $out;
	}
}
