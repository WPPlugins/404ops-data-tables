<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * One column's PER-CELL style override map (P01, per-cell slice): row id ->
 * `CellStyle`, stored inside `ColumnDef` (so inside the table config's
 * columns_json) exactly the way its siblings `CellFormat` and `CellRules`
 * are -- a cell's presentation facts ride the column's definition, and a
 * column deleted takes its overrides with it.
 *
 * KEYED BY ROW ID, NEVER POSITION, which is the whole storage contract: a
 * row re-sorted by a visitor's sort click, a re-ordered admin grid, or a
 * merge-column rearrangement keeps its override, because the key is the
 * row's identity (`ops404_dt_rows.id`) and not where it happens to sit.
 * (What the key does NOT survive is data replacement -- a re-import mints
 * new row ids -- which is the same horizon every per-row annotation lives
 * under; a refresh orphans entries, an orphan paints nothing, and the next
 * row deletion prunes its own ids.)
 *
 * THE MAP IS BOUNDED. Each column's map keeps at most MAX_PER_TABLE
 * entries on read (`from_array()` drops the rest, the way
 * `CellRules::from_array()` drops rules past its cap), and the TABLE-WIDE
 * total is enforced at the one write site that can grow it
 * (`Ajax\GridController`'s style op, which sees every column at once), so
 * a crafted submission can neither inflate the stored config nor the
 * per-render lookup cost. Orphaned entries (a since-deleted row) are
 * inert -- a live row never answers to their id -- and the admin row
 * deletion path prunes them.
 *
 * THE PRECEDENCE RESOLVER is the reason this class exists as more than a
 * bag: `resolve_class()` is the PURE function the render seam calls, and
 * its answer is pinned by unit test --
 *
 *      per-cell override  >  conditional-formatting rule  >  column default
 *
 * An override REPLACES the rules' paint for its cell (never composes on
 * top of it): the admin who styled a cell by hand has said what it looks
 * like, and a value-driven rule that could silently out-shout the manual
 * decision would make the editor's grid lie about what was saved.
 *
 * Pure PHP, no WordPress dependency -- this whole `Table` namespace is unit
 * tested as bare `PHPUnit\Framework\TestCase`s with no WordPress loaded.
 *
 * @since 3.4.0
 */
final class CellStyles {

	/**
	 * The per-table bound on stored overrides, across ALL of a table's
	 * columns. Enough for a curated handful of highlighted cells on any
	 * real report; small enough that the stored config and the render-time
	 * lookups stay flat no matter how many rows the table grows.
	 */
	public const MAX_PER_TABLE = 500;

	/**
	 * @var array<int,CellStyle> Keyed by row id.
	 */
	private array $styles;

	/**
	 * @param array<int,CellStyle> $styles Keyed by row id.
	 */
	private function __construct( array $styles ) {
		$this->styles = $styles;
	}

	/**
	 * Reads stored JSON (or any untrusted array) back into a CellStyles.
	 * Keys must be positive decimal row ids and values must describe a
	 * legal `CellStyle`; anything else -- non-numeric keys, ids below 1,
	 * out-of-palette styles, junk shapes -- is dropped, never stored.
	 * Entries past MAX_PER_TABLE are dropped as well, so no single
	 * column's map can exceed the per-table bound no matter what wrote it.
	 *
	 * @param array<int|string,mixed> $raw The stored/submitted map.
	 */
	public static function from_array( array $raw ): self {
		$styles = array();

		foreach ( $raw as $key => $entry ) {
			if ( count( $styles ) >= self::MAX_PER_TABLE ) {
				break;
			}

			$row_id = is_int( $key ) ? $key : ( ctype_digit( (string) $key ) ? (int) $key : 0 );

			if ( $row_id < 1 || ! is_array( $entry ) ) {
				continue;
			}

			$style = CellStyle::from_array( $entry );
			if ( null !== $style ) {
				$styles[ $row_id ] = $style;
			}
		}

		return new self( $styles );
	}

	/**
	 * The override for one row's cell in this column, or null. THE render
	 * seam's only lookup: a row id that has no entry (the default for
	 * every unstyled table) answers null in constant time.
	 */
	public function get( int $row_id ): ?CellStyle {
		return $this->styles[ $row_id ] ?? null;
	}

	/**
	 * The next map with $row_id's cell carrying $style -- or without any
	 * override when $style is null (the clearing path: the admin's
	 * "remove this cell's style"). THE AUTHORING WRITE'S ONLY MUTATION,
	 * called from `Ajax\GridController` behind its own admin boundary.
	 */
	public function with( int $row_id, ?CellStyle $style ): self {
		$next = $this->styles;

		if ( null === $style ) {
			unset( $next[ $row_id ] );
		} else {
			$next[ $row_id ] = $style;
		}

		return new self( $next );
	}

	/**
	 * The next map without ANY of $row_ids' entries -- the row-deletion
	 * prune. Removing ids that were never present is a no-op that answers
	 * the SAME instance, so the caller does not have to check first and a
	 * prune that finds nothing never copies the map.
	 *
	 * @param list<int> $row_ids
	 */
	public function without_rows( array $row_ids ): self {
		if ( array() === $this->styles || array() === $row_ids ) {
			return $this;
		}

		$next    = $this->styles;
		$removed = false;
		foreach ( $row_ids as $row_id ) {
			if ( isset( $next[ (int) $row_id ] ) ) {
				unset( $next[ (int) $row_id ] );
				$removed = true;
			}
		}

		return $removed ? new self( $next ) : $this;
	}

	public function count(): int {
		return count( $this->styles );
	}

	public function is_empty(): bool {
		return array() === $this->styles;
	}

	/**
	 * The stored shape: row id => {style, bold?}. PHP's integer keys ride
	 * through json_encode() as the decimal strings JSON objects require,
	 * and `from_array()` reads them straight back.
	 *
	 * @return array<int,array{style:string,bold?:bool}>
	 */
	public function to_array(): array {
		$out = array();
		foreach ( $this->styles as $row_id => $style ) {
			$out[ $row_id ] = $style->to_array();
		}

		return $out;
	}

	/**
	 * THE PRECEDENCE RESOLVER, pure and unit-pinned: one cell's class
	 * fragment from its (override, matched rule) pair.
	 *
	 *      override wins      -> the override's classes, rules unheard;
	 *      no override        -> the first matching rule's classes;
	 *      neither            -> '' (the column default: alignment and the
	 *                            column format options are applied by the
	 *                            render seam independently and are not
	 *                            overridden by this system).
	 *
	 * Both inputs being named here is what makes the matrix provable: the
	 * render seam (`TypeCaster::cell_style_class()`) computes the two
	 * candidates and calls exactly this function -- it never re-derives
	 * the answer.
	 */
	public static function resolve_class( ?CellStyle $override, ?CellRule $rule ): string {
		if ( null !== $override ) {
			return $override->css_class();
		}

		return null === $rule ? '' : $rule->css_class();
	}
}
