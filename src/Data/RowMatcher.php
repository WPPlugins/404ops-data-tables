<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\TypeCaster;

defined( 'ABSPATH' ) || exit;

/**
 * The in-PHP row predicate and sort order, shared by every reader that
 * evaluates a validated plan over a table's stored rows rather than over the
 * typed query index: "Ask about this table" (`Ai\TableAsker`) and the agent
 * tools (`Agent\RowReader`). One evaluator, so the two can never disagree
 * about what "Sales is at least 30" means.
 *
 * Moved here verbatim from TableAsker (3.12.0) when the agent tools became
 * its second caller. The semantics are TableAsker's, unchanged:
 *
 *  - Blank and unreadable cells are MISSING: they never satisfy a
 *    comparison (except `neq`) and a numeric-family column compares through
 *    `TypeCaster::sort_key()` -- the same key the renderer sorts by -- so a
 *    value that does not parse as its column's type never reads as zero.
 *  - Text compares case-insensitively on the trimmed stored value.
 *  - Sorting puts blank cells LAST in either direction and keeps the table's
 *    own order for ties (PHP's sort is stable).
 *
 * Pure over (ColumnDef, TypeCaster): no database, no WordPress state.
 *
 * @since 3.23.0
 */
final class RowMatcher {

	/** Every operator `passes()` answers. Callers offer subsets of it. */
	public const OPERATORS = array( 'eq', 'neq', 'contains', 'prefix', 'gt', 'gte', 'lt', 'lte', 'empty', 'not_empty' );

	/**
	 * One filter, evaluated against one stored cell.
	 *
	 * @param string $raw      The stored (raw) cell value.
	 * @param string $operator One of OPERATORS.
	 * @param string $value    The comparison operand (ignored by empty/not_empty).
	 */
	public static function passes( ColumnDef $col, TypeCaster $caster, string $raw, string $operator, string $value ): bool {
		$blank = '' === trim( $raw );

		if ( 'empty' === $operator ) {
			return $blank;
		}

		if ( 'not_empty' === $operator ) {
			return ! $blank;
		}

		if ( $blank ) {
			return 'neq' === $operator;
		}

		if ( $caster->is_numeric_sort( $col ) ) {
			if ( ! $caster->is_valid_value( $col, $raw ) ) {
				return false;
			}

			$a = (float) $caster->sort_key( $col, $raw );
			$b = (float) $caster->sort_key( $col, $value );

			switch ( $operator ) {
				case 'eq':
					return abs( $a - $b ) < 1e-9;
				case 'neq':
					return abs( $a - $b ) >= 1e-9;
				case 'gt':
					return $a > $b;
				case 'gte':
					return $a >= $b;
				case 'lt':
					return $a < $b;
				case 'lte':
					return $a <= $b;
			}

			// contains / prefix on a numeric column read the DISPLAYED text.
			$text = mb_strtolower( $caster->display( $col, $raw ) );
			$want = mb_strtolower( $value );

			return 'prefix' === $operator ? str_starts_with( $text, $want ) : str_contains( $text, $want );
		}

		$text = mb_strtolower( trim( $raw ) );
		$want = mb_strtolower( $value );

		switch ( $operator ) {
			case 'eq':
				return $text === $want;
			case 'neq':
				return $text !== $want;
			case 'contains':
				return str_contains( $text, $want );
			case 'prefix':
				return str_starts_with( $text, $want );
			case 'gt':
				return strcmp( $text, $want ) > 0;
			case 'gte':
				return strcmp( $text, $want ) >= 0;
			case 'lt':
				return strcmp( $text, $want ) < 0;
			case 'lte':
				return strcmp( $text, $want ) <= 0;
		}

		return false;
	}

	/**
	 * A comparator over two stored cell values of $col: blank cells last in
	 * either direction, numeric-family columns by sort key, text by sort key
	 * string. Feed it to `usort()` (stable) so ties keep the table's order.
	 *
	 * @param string $direction 'asc' or 'desc'.
	 * @return callable(string,string):int
	 */
	public static function comparator( ColumnDef $col, TypeCaster $caster, string $direction ): callable {
		$sign = 'desc' === $direction ? -1 : 1;

		return static function ( string $rx, string $ry ) use ( $col, $caster, $sign ): int {
			if ( '' === trim( $rx ) || '' === trim( $ry ) ) {
				return ( '' === trim( $rx ) ) <=> ( '' === trim( $ry ) );
			}

			return $sign * ( $caster->is_numeric_sort( $col )
				? (float) $caster->sort_key( $col, $rx ) <=> (float) $caster->sort_key( $col, $ry )
				: strcmp( $caster->sort_key( $col, $rx ), $caster->sort_key( $col, $ry ) ) );
		};
	}
}
