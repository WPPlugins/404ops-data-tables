<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * The table's HIDDEN-ROW set (dt#23 / P12): the row ids a table keeps in
 * its data and its admin grid but never shows a visitor -- TablePress's
 * per-row visibility, preserved instead of flattened at import.
 *
 * STORED AS A ROW-ID SET IN TABLE SETTINGS (`hidden_row_ids`), so there is
 * no schema change and the key is the row's IDENTITY, never its position:
 * a visitor's sort, an admin's re-ordered grid and a merge-column
 * rearrangement all keep a hidden row hidden, exactly as `CellStyles`
 * keeps a per-cell override attached. What the key does not survive is
 * data replacement -- a re-import mints new row ids -- so the TablePress
 * importer RE-DERIVES the set from the source on every resync (its
 * docblock says so), and the row-deletion path prunes the ids it removes.
 *
 * HIDDEN MEANS HIDDEN EVERYWHERE A VISITOR CAN READ: the rendered markup
 * (view-source included -- rows are omitted, never CSS-hidden), the
 * server-mode query plan (page, count, facets, footer sums, keyset export),
 * and a row's own detail page. The admin grid, the admin export and the
 * authenticated REST API keep every row: hiding is a publication decision,
 * not deletion. Formula cells are computed over the stored rows and are
 * unaffected -- the same rule TablePress applies -- while a footer's sums
 * add up only what the visitor can see, so a printed total never includes
 * a row the page does not show.
 *
 * THE SET IS BOUNDED (MAX). It rides every server-mode query as a
 * `NOT IN` list, so a crafted or runaway set could not be allowed to grow
 * the SQL; a write that would pass the bound is REFUSED by the caller
 * (`with_hidden()` answers null), never truncated, so an admin is never
 * told a row is hidden when it is not.
 *
 * Pure PHP, no WordPress dependency -- unit tested as a bare TestCase like
 * the rest of this namespace.
 *
 * @since 3.9.0
 */
final class HiddenRows {

	/** The per-table bound on hidden rows. */
	public const MAX = 2000;

	/** The table-settings key the set is stored under. */
	public const SETTING = 'hidden_row_ids';

	/** @var list<int> Sorted, unique, positive. */
	private array $ids;

	/**
	 * @param list<int> $ids Already normalized.
	 */
	private function __construct( array $ids ) {
		$this->ids = $ids;
	}

	/**
	 * Reads stored JSON (or any untrusted value) back into a set: anything
	 * that is not a list of positive integers (or their decimal strings) is
	 * dropped, duplicates collapse, and entries past MAX are dropped so no
	 * writer can exceed the bound.
	 *
	 * @param mixed $raw The stored/submitted value.
	 */
	public static function from_array( $raw ): self {
		if ( ! is_array( $raw ) ) {
			return new self( array() );
		}

		$ids = array();

		foreach ( $raw as $value ) {
			$id = is_int( $value ) ? $value : ( is_string( $value ) && ctype_digit( $value ) ? (int) $value : 0 );

			if ( $id >= 1 ) {
				$ids[ $id ] = $id;
			}
		}

		ksort( $ids );

		return new self( array_slice( array_values( $ids ), 0, self::MAX ) );
	}

	public function contains( int $row_id ): bool {
		return in_array( $row_id, $this->ids, true );
	}

	public function is_empty(): bool {
		return array() === $this->ids;
	}

	public function count(): int {
		return count( $this->ids );
	}

	/** @return list<int> */
	public function ids(): array {
		return $this->ids;
	}

	/**
	 * The next set with $row_ids hidden, or NULL when the result would pass
	 * MAX (a refusal, never a truncation).
	 *
	 * @param list<int> $row_ids
	 */
	public function with_hidden( array $row_ids ): ?self {
		$merged = array();

		foreach ( array_merge( $this->ids, $row_ids ) as $id ) {
			if ( (int) $id >= 1 ) {
				$merged[ (int) $id ] = (int) $id;
			}
		}

		if ( count( $merged ) > self::MAX ) {
			return null;
		}

		ksort( $merged );

		return new self( array_values( $merged ) );
	}

	/**
	 * The next set with $row_ids visible again. Ids that were never hidden
	 * change nothing.
	 *
	 * @param list<int> $row_ids
	 */
	public function with_visible( array $row_ids ): self {
		return new self( array_values( array_diff( $this->ids, array_map( 'intval', $row_ids ) ) ) );
	}

	/**
	 * The row-deletion prune: the same operation as `with_visible()`, named
	 * for what the caller means. A prune that finds nothing answers the SAME
	 * instance.
	 *
	 * @param list<int> $row_ids
	 */
	public function without_rows( array $row_ids ): self {
		if ( array() === array_intersect( $this->ids, array_map( 'intval', $row_ids ) ) ) {
			return $this;
		}

		return $this->with_visible( $row_ids );
	}
}
