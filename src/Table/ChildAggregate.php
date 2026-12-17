<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

use Ops404DataTables\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Exact aggregates over a detail's linked child rows -- the
 * `{children.sum:c4}` / avg / min / max placeholders of a detail body
 * template (Frontend\DetailTemplate, docs/detail-templates.md).
 *
 * The footer's CellSums discipline, extended to the three functions a footer
 * does not need:
 *
 * - ONE value reading. A currency cell is integer minor units through
 *   Support\Money::to_cents() -- the conversion the column's own sort key and
 *   display use -- and a number cell is the same cleaned decimal string
 *   CellSums adds (fractions truncated at 12 digits, the typed index's cap).
 *   A cell that does not read as its type (text in a number column, a
 *   currency cell with no digit at all) contributes NOTHING: it is neither a
 *   zero in a sum nor a candidate for min/max, and it is not counted by avg.
 * - NO FLOAT, ANYWHERE. Sums are CellSums::add_decimal() digit strings;
 *   min/max compare by the sign of an exact difference; avg is a long
 *   division of the exact sum by the integer count, rounded half away from
 *   zero at a stated scale: the currency's minor unit, or (number) two
 *   digits beyond the most precise input, capped at 12.
 * - ONE display. Every result is formatted through CellSums::format_sum(),
 *   so `{children.sum:c4}` reads exactly as that column's footer total
 *   would.
 *
 * Only the quantity family aggregates (Structure::is_sumable(): number and
 * currency) -- a sum of dates is meaningless, and the template's save gate
 * refuses any other column. Pure PHP, unit tested as a bare TestCase.
 *
 * @since 3.28.0
 */
final class ChildAggregate {

	/** The aggregate functions that name a child column. `count` names none. */
	public const FUNCTIONS = array( 'sum', 'avg', 'min', 'max' );

	/** The truncation cap on a number cell's fraction (CellSums' own). */
	private const MAX_FRACTION = 12;

	/** Whether $col can be aggregated (sum/avg/min/max). */
	public static function accepts( ColumnDef $col ): bool {
		return Structure::is_sumable( $col );
	}

	/**
	 * One aggregate over the given rows' cells in $col, display-formatted.
	 *
	 * A sum over no readable value is the column's zero (a true statement:
	 * these rows add up to nothing), exactly as an empty footer total reads.
	 * avg, min and max of no readable value are UNDEFINED and render ''.
	 *
	 * @param string                         $func One of FUNCTIONS.
	 * @param ColumnDef                      $col  The child column (number or currency).
	 * @param list<array<string,mixed>>      $rows Row shapes carrying a `data` map.
	 */
	public static function compute( string $func, ColumnDef $col, array $rows ): string {
		if ( ! self::accepts( $col ) || ! in_array( $func, self::FUNCTIONS, true ) ) {
			return '';
		}

		$values   = array();
		$fraction = 0;
		foreach ( $rows as $row ) {
			$data  = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
			$value = self::read( $col, $data[ $col->key() ] ?? null );
			if ( null === $value ) {
				continue;
			}
			$values[] = $value;
			$dot      = strpos( $value, '.' );
			$fraction = max( $fraction, false === $dot ? 0 : strlen( $value ) - $dot - 1 );
		}

		if ( 'sum' === $func ) {
			return CellSums::format_sum( $col, self::sum( $values ) );
		}
		if ( array() === $values ) {
			return '';
		}
		if ( 'avg' === $func ) {
			// Currency values are whole minor units: the average rounds to
			// one. A number keeps two digits beyond its most precise input.
			$scale = ColumnType::CURRENCY === $col->type() ? 0 : min( self::MAX_FRACTION, $fraction + 2 );

			return CellSums::format_sum( $col, self::divide( self::sum( $values ), count( $values ), $scale ) );
		}

		$best = $values[0];
		foreach ( $values as $value ) {
			$order = self::compare( $value, $best );
			if ( ( 'min' === $func && $order < 0 ) || ( 'max' === $func && $order > 0 ) ) {
				$best = $value;
			}
		}

		return CellSums::format_sum( $col, $best );
	}

	/**
	 * One cell as an exact decimal string -- minor units for currency -- or
	 * null when it does not read as its column's type.
	 *
	 * @param mixed $raw The stored cell.
	 */
	public static function read( ColumnDef $col, $raw ): ?string {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( '' === $raw ) {
			return null;
		}

		if ( ColumnType::CURRENCY === $col->type() ) {
			// Money::to_cents() reads `n/a` as 0; a cell with no digit at all
			// is not a zero the visitor saw, so it is not a value here.
			return 1 === preg_match( '/\d/', $raw ) ? (string) Money::to_cents( $raw, $col->currency() ) : null;
		}

		$clean = preg_replace( '/[^0-9.\-]/', '', str_replace( ',', '', $raw ) );
		if ( ! is_string( $clean ) || 1 !== preg_match( '/^-?\d+(\.\d+)?$/', $clean ) ) {
			return null;
		}
		$parts = explode( '.', $clean, 2 );

		return isset( $parts[1] ) && strlen( $parts[1] ) > self::MAX_FRACTION ? $parts[0] . '.' . substr( $parts[1], 0, self::MAX_FRACTION ) : $clean;
	}

	/** @param list<string> $values */
	private static function sum( array $values ): string {
		$total = '0';
		foreach ( $values as $value ) {
			$total = CellSums::add_decimal( $total, $value );
		}

		return $total;
	}

	/** The sign of $a - $b, exactly: -1, 0 or 1. */
	public static function compare( string $a, string $b ): int {
		$difference = CellSums::add_decimal( $a, self::negate( $b ) );
		if ( '0' === $difference ) {
			return 0;
		}

		return '-' === $difference[0] ? -1 : 1;
	}

	private static function negate( string $value ): string {
		if ( '-' === ( $value[0] ?? '' ) ) {
			return substr( $value, 1 );
		}

		return '' === trim( str_replace( '.', '', $value ), '0' ) ? '0' : '-' . $value;
	}

	/**
	 * $decimal / $divisor, by long division on digit strings, rounded half
	 * away from zero to $scale fraction digits. $divisor is a small positive
	 * count (the child rows are bounded), so the running remainder is a
	 * native int that can never overflow.
	 */
	public static function divide( string $decimal, int $divisor, int $scale ): string {
		if ( $divisor < 1 ) {
			return '0';
		}
		$negative = '-' === ( $decimal[0] ?? '' );
		$body     = $negative ? substr( $decimal, 1 ) : $decimal;
		$parts    = explode( '.', $body, 2 );
		$fraction = $parts[1] ?? '';
		if ( strlen( $fraction ) > $scale + 1 ) {
			// Never reached by compute() (its scale always covers the inputs);
			// a defensive truncation keeps the digit layout below sound.
			$fraction = substr( $fraction, 0, $scale + 1 );
		}

		// The magnitude scaled by 10^(scale+1): one guard digit for rounding.
		$digits = $parts[0] . $fraction . str_repeat( '0', $scale + 1 - strlen( $fraction ) );

		$quotient  = '';
		$remainder = 0;
		$length    = strlen( $digits );
		for ( $i = 0; $i < $length; $i++ ) {
			$current   = $remainder * 10 + (int) $digits[ $i ];
			$quotient .= (string) intdiv( $current, $divisor );
			$remainder = $current % $divisor;
		}
		$quotient = ltrim( $quotient, '0' );
		$quotient = '' === $quotient ? '0' : $quotient;

		// Drop the guard digit, rounding half away from zero on it.
		$guard    = (int) substr( $quotient, -1 );
		$quotient = strlen( $quotient ) > 1 ? substr( $quotient, 0, -1 ) : '0';
		if ( $guard >= 5 ) {
			$quotient = CellSums::add_decimal( $quotient, '1' );
		}

		if ( $scale > 0 ) {
			$quotient = str_pad( $quotient, $scale + 1, '0', STR_PAD_LEFT );
			$quotient = substr( $quotient, 0, -$scale ) . '.' . substr( $quotient, -$scale );
		}

		$zero = '' === trim( str_replace( '.', '', $quotient ), '0' );

		return ( $negative && ! $zero ? '-' : '' ) . $quotient;
	}
}
