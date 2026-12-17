<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * An EXACT running sum of decimal strings (dt#29, group subtotals).
 *
 * The typed export carries numbers as their stored decimal text
 * (`TypeCaster::export_cell()`: `-?\d+(\.\d+)?`, `2480.0000` verbatim), and
 * a report's subtotal must agree with that text to the last digit: `0.1 +
 * 0.2` is `0.3`, never `0.30000000000000004`, and a currency column at four
 * decimals sums at four decimals. Floats cannot promise that and bcmath is
 * not on every host, so this is schoolbook addition on digit strings --
 * a few dozen lines whose every step is checkable.
 *
 * The SCALE of the result is the largest scale added (`1.5 + 2.25` is
 * `3.75`; `2480.0000 + 1` is `2481.0000`), the same rule a ledger follows.
 * Anything that is not a decimal in that grammar is REFUSED by `add()`
 * (returns false) rather than parsed loosely; the caller counts it as "not
 * summed" so a subtotal never silently ignores a value.
 *
 * Pure and WordPress-free.
 *
 * @since 3.28.0
 */
final class DecimalSum {

	/** Longest decimal accepted, in characters: a bound on the work, not a precision promise. */
	private const MAX_DIGITS = 200;

	/** Integer digits of the running total, most significant first, no sign. */
	private string $int = '0';

	/** Fraction digits of the running total (length = scale). */
	private string $frac = '';

	private bool $negative = false;

	private int $count = 0;

	/** Adds one decimal; false (and nothing changes) when it is not a decimal. */
	public function add( string $decimal ): bool {
		if ( strlen( $decimal ) > self::MAX_DIGITS || 1 !== preg_match( '/\A(-?)(\d+)(?:\.(\d+))?\z/', $decimal, $m ) ) {
			return false;
		}
		$negative = '-' === $m[1];
		$int      = ltrim( $m[2], '0' );
		$frac     = $m[3] ?? '';

		$scale = max( strlen( $frac ), strlen( $this->frac ) );
		$a     = self::digits( $this->int, $this->frac, $scale );
		$b     = self::digits( '' === $int ? '0' : $int, $frac, $scale );

		if ( $this->negative === $negative ) {
			$sum  = self::plus( $a, $b );
			$sign = $negative;
		} elseif ( self::compare( $a, $b ) >= 0 ) {
			$sum  = self::minus( $a, $b );
			$sign = $this->negative;
		} else {
			$sum  = self::minus( $b, $a );
			$sign = $negative;
		}

		$sum            = str_pad( $sum, $scale + 1, '0', STR_PAD_LEFT );
		$this->int      = ltrim( substr( $sum, 0, strlen( $sum ) - $scale ), '0' );
		$this->int      = '' === $this->int ? '0' : $this->int;
		$this->frac     = 0 === $scale ? '' : substr( $sum, -$scale );
		$this->negative = $sign && ( '0' !== $this->int || '' !== trim( $this->frac, '0' ) );
		++$this->count;

		return true;
	}

	/** How many values were added. */
	public function count(): int {
		return $this->count;
	}

	/** The exact total as decimal text (`0` when nothing was added). */
	public function total(): string {
		return ( $this->negative ? '-' : '' ) . $this->int . ( '' === $this->frac ? '' : '.' . $this->frac );
	}

	/** Integer and fraction digits as one digit string at a fixed scale. */
	private static function digits( string $whole, string $frac, int $scale ): string {
		return $whole . str_pad( $frac, $scale, '0' );
	}

	private static function plus( string $a, string $b ): string {
		$length = max( strlen( $a ), strlen( $b ) );
		$a      = str_pad( $a, $length, '0', STR_PAD_LEFT );
		$b      = str_pad( $b, $length, '0', STR_PAD_LEFT );
		$out    = '';
		$carry  = 0;
		for ( $i = $length - 1; $i >= 0; --$i ) {
			$digit = (int) $a[ $i ] + (int) $b[ $i ] + $carry;
			$out   = (string) ( $digit % 10 ) . $out;
			$carry = intdiv( $digit, 10 );
		}

		return ( $carry > 0 ? (string) $carry : '' ) . $out;
	}

	/** $a - $b for $a >= $b. */
	private static function minus( string $a, string $b ): string {
		$length = max( strlen( $a ), strlen( $b ) );
		$a      = str_pad( $a, $length, '0', STR_PAD_LEFT );
		$b      = str_pad( $b, $length, '0', STR_PAD_LEFT );
		$out    = '';
		$borrow = 0;
		for ( $i = $length - 1; $i >= 0; --$i ) {
			$digit = (int) $a[ $i ] - (int) $b[ $i ] - $borrow;
			if ( $digit < 0 ) {
				$digit += 10;
				$borrow = 1;
			} else {
				$borrow = 0;
			}
			$out = (string) $digit . $out;
		}

		return $out;
	}

	private static function compare( string $a, string $b ): int {
		$a = ltrim( $a, '0' );
		$b = ltrim( $b, '0' );
		if ( strlen( $a ) !== strlen( $b ) ) {
			return strlen( $a ) <=> strlen( $b );
		}

		return strcmp( $a, $b ) <=> 0;
	}
}
