<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * How one column of a Word or PDF report is laid out (dt#29, "per-column
 * widths and alignment"): its horizontal alignment, its relative width, and
 * whether its values are summed into group subtotals.
 *
 * Every field is a CLOSED value, like `DocxLayout`'s:
 *
 *  - `align`: `auto` (numbers right, everything else at the start of the
 *    line -- the default), `left`, `center` or `right`. "Left" is the START
 *    of the line: a right-to-left paragraph in a left-aligned column still
 *    reads from the right edge, because that is where its text begins.
 *  - `weight`: 0 (`auto`: the width is derived from the content, as it always
 *    was) or 1..MAX_WEIGHT, a RELATIVE width. When any column of a table has
 *    a weight, every column is laid out by weight (an `auto` column counts
 *    as 1) -- a share of the usable width, not points a caller types.
 *  - `numeric`: the column holds numbers (its type is number or currency):
 *    `auto` aligns it right, and -- unless `sum` is off -- group subtotals
 *    and the grand total add its values up exactly (`DecimalSum`).
 *  - `sum`: whether a numeric column is summed (default on; an ID column is
 *    numeric but its total means nothing, so the admin can turn it off).
 *
 * Pure and WordPress-free; a value object the writers take beside the labels.
 *
 * @since 3.28.0
 */
final class ColumnFormat {

	public const ALIGN_AUTO   = 'auto';
	public const ALIGN_LEFT   = 'left';
	public const ALIGN_CENTER = 'center';
	public const ALIGN_RIGHT  = 'right';

	public const ALIGNS = array( self::ALIGN_AUTO, self::ALIGN_LEFT, self::ALIGN_CENTER, self::ALIGN_RIGHT );

	/** The widest relative width: four times an `auto` column. */
	public const MAX_WEIGHT = 4;

	private string $align;

	private int $weight;

	private bool $numeric;

	private bool $sum;

	public function __construct( string $align = self::ALIGN_AUTO, int $weight = 0, bool $is_numeric = false, bool $sum = true ) {
		$this->align   = in_array( $align, self::ALIGNS, true ) ? $align : self::ALIGN_AUTO;
		$this->weight  = $weight >= 0 && $weight <= self::MAX_WEIGHT ? $weight : 0;
		$this->numeric = $is_numeric;
		$this->sum     = $sum;
	}

	/** The alignment as chosen (`auto` included). */
	public function align(): string {
		return $this->align;
	}

	/**
	 * The alignment in force for a cell of this column: `auto` resolves to
	 * `right` for a numeric column (or, with no column type known, a cell
	 * whose typed value is a number) and `left` otherwise.
	 */
	public function resolved( bool $numeric_cell = false ): string {
		if ( self::ALIGN_AUTO !== $this->align ) {
			return $this->align;
		}

		return $this->numeric || $numeric_cell ? self::ALIGN_RIGHT : self::ALIGN_LEFT;
	}

	public function weight(): int {
		return $this->weight;
	}

	public function is_numeric_column(): bool {
		return $this->numeric;
	}

	/** Whether group subtotals and the grand total add this column up. */
	public function summed(): bool {
		return $this->numeric && $this->sum;
	}

	/**
	 * The relative widths of a table, or null when every column is `auto`
	 * (the content-derived widths stay in force). An `auto` column counts
	 * as 1 beside weighted ones.
	 *
	 * @param list<ColumnFormat> $formats
	 * @return list<int>|null
	 */
	public static function weights( array $formats ): ?array {
		$any     = false;
		$weights = array();
		foreach ( $formats as $format ) {
			$any       = $any || $format->weight() > 0;
			$weights[] = max( 1, $format->weight() );
		}

		return $any ? $weights : null;
	}
}
