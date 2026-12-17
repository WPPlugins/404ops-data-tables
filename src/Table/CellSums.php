<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

use Ops404DataTables\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Exact per-column sums for a footer row (the merged-cells slice).
 *
 * One accumulator covers the quantity family only -- NUMBER and CURRENCY
 * (`Structure::is_sumable()`). Summing dates or times is meaningless, and
 * the class refuses them by construction: its constructor keeps only the
 * columns the caller passed, and callers pass `Structure::sum_keys()`.
 *
 * Arithmetic is EXACT, never float:
 *
 * - currency rows accumulate as integer minor units through
 *   `Support\Money::to_cents()` -- the same conversion the sort key and the
 *   display both use, so a footer sum can never disagree with the column
 *   about what a cell is worth.
 * - number rows accumulate as decimal STRINGS, added digit-wise
 *   (`add_decimal()`), the same discipline Money applies to currency: a
 *   float-based footer sum is an off-by-one-cent bug wearing a different
 *   column type. Fractions beyond 12 digits (the typed-index's own
 *   fraction cap) are truncated before adding, so a stored value with
 *   absurd precision cannot grow the accumulator without bound.
 *
 * The display of a finished sum goes through the column's OWN display path
 * (currency) or as a plain decimal string (number), and the server-mode
 * page route formats its SQL SUM() through the identical `format_sum()`,
 * so a footer reads the same in both render modes.
 *
 * Pure PHP, no WordPress dependency -- this whole `Table` namespace is unit
 * tested as bare `PHPUnit\Framework\TestCase`s.
 *
 * @since 3.2.0
 */
final class CellSums {

	/** @var array<string,ColumnDef> key => the summed column. */
	private array $columns = array();
	/** @var array<string,string> key => accumulated decimal string. */
	private array $totals = array();

	/**
	 * @param list<ColumnDef> $columns The columns to sum (number/currency only).
	 */
	public function __construct( array $columns ) {
		foreach ( $columns as $col ) {
			if ( Structure::is_sumable( $col ) ) {
				$this->columns[ $col->key() ] = $col;
				$this->totals[ $col->key() ]  = '0';
			}
		}
	}

	/**
	 * Folds one row's raw values into the accumulator. Values that do not
	 * parse as their type are SKIPPED, matching the read path's forgiving
	 * display: an unparseable cell shows its text, and it does not
	 * contribute a number the visitor never saw.
	 *
	 * @param array<string,mixed> $data The row's raw data map.
	 */
	public function add_row( array $data ): void {
		foreach ( $this->columns as $key => $col ) {
			$raw = isset( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';
			if ( '' === $raw ) {
				continue;
			}
			if ( ColumnType::CURRENCY === $col->type() ) {
				// Money::to_cents() accepts the display shapes ($1,234.50,
				// accounting negatives); anything else contributes nothing.
				$this->totals[ $key ] = self::add_decimal( $this->totals[ $key ], (string) Money::to_cents( $raw, $col->currency() ) );
				continue;
			}
			// The SAME cleaning sort_key() applies, so a footer sum and a
			// numeric sort can never disagree about what the stored value is.
			$clean = preg_replace( '/[^0-9.\-]/', '', str_replace( ',', '', $raw ) );
			if ( is_string( $clean ) && '' !== $clean && 1 === preg_match( '/^-?\d+(\.\d+)?$/', $clean ) ) {
				$this->totals[ $key ] = self::add_decimal( $this->totals[ $key ], self::truncate_fraction( $clean, 12 ) );
			}
		}
	}

	/**
	 * The finished sums, DISPLAY-formatted per column: currency through
	 * Money::format() (its prefix and grouping), number as a plain decimal
	 * string -- the same shape a number column with no decimals option
	 * displays.
	 *
	 * @return array<string,string> Column key => display string.
	 */
	public function display(): array {
		$out = array();
		foreach ( $this->columns as $key => $col ) {
			$out[ $key ] = self::format_sum( $col, $this->totals[ $key ] );
		}
		return $out;
	}

	/**
	 * The raw accumulated decimal for one key (tests, and callers that
	 * format themselves).
	 */
	public function total( string $key ): string {
		return $this->totals[ $key ] ?? '0';
	}

	/**
	 * Formats an ALREADY-SUMMED numeric value for display. The server-mode
	 * page route feeds this its SQL `SUM(num_val)` -- minor units for
	 * currency (the typed index stores currency as minor units, so the sum
	 * is minor units too, arriving as a DECIMAL string), plain decimals
	 * for number -- and both render modes format through this one
	 * function.
	 */
	public static function format_sum( ColumnDef $col, string $sum ): string {
		$sum = '' === $sum ? '0' : $sum;
		if ( ColumnType::CURRENCY === $col->type() ) {
			// PHP's string-to-int cast truncates toward zero WITHOUT ever
			// constructing a float -- the codebase's one hard rule about
			// money. A SUM of minor units is whole by construction; the
			// truncation only ever eats the DECIMAL type's trailing zeros.
			return Money::format( (int) $sum, $col->currency() );
		}
		return self::normalize_decimal( $sum );
	}

	/** The accumulator's running total, plain decimal string (tests). */
	public static function add_decimal( string $a, string $b ): string {
		$left  = self::parts( $a );
		$right = self::parts( $b );

		if ( $left['sign'] === $right['sign'] ) {
			$sum = self::add_magnitudes( $left, $right );
			return self::compose( $sum, $left['sign'] );
		}

		// Opposite signs: subtract the smaller magnitude from the larger,
		// keeping the larger's sign.
		$order = self::compare( $left, $right );
		if ( 0 === $order ) {
			return '0';
		}
		$big   = $order > 0 ? $left : $right;
		$small = $order > 0 ? $right : $left;
		return self::compose( self::subtract_magnitudes( $big, $small ), $big['sign'] );
	}

	/**
	 * @return array{sign:string,digits:string,frac:int}
	 */
	private static function parts( string $value ): array {
		$sign  = '-' === ( $value[0] ?? '' ) ? '-' : '';
		$body  = $sign ? substr( $value, 1 ) : $value;
		$parts = explode( '.', $body, 2 );
		$whole = ltrim( $parts[0], '0' );
		$frac  = $parts[1] ?? '';
		if ( '' === $whole ) {
			$whole = '0';
			if ( '' === rtrim( $frac, '0' ) ) {
				$sign = '';
			}
		}
		return array(
			'sign'   => $sign,
			'digits' => $whole . $frac,
			'frac'   => strlen( $frac ),
		);
	}

	/**
	 * Same-sign addition on padded equal-length digit strings.
	 *
	 * @param array{sign:string,digits:string,frac:int} $a
	 * @param array{sign:string,digits:string,frac:int} $b
	 * @return array{sign:string,digits:string,frac:int}
	 */
	private static function add_magnitudes( array $a, array $b ): array {
		[ $x, $y, $frac ] = self::aligned( $a, $b );

		$out    = '';
		$carry  = 0;
		$length = strlen( $x );
		for ( $i = $length - 1; $i >= 0; --$i ) {
			$sum   = (int) $x[ $i ] + (int) $y[ $i ] + $carry;
			$out   = (string) ( $sum % 10 ) . $out;
			$carry = intdiv( $sum, 10 );
		}
		if ( $carry > 0 ) {
			$out = (string) $carry . $out;
		}
		return array(
			'sign'   => '',
			'digits' => $out,
			'frac'   => $frac,
		);
	}

	/**
	 * Digit strings are equal length; $a >= $b by construction.
	 *
	 * @param array{sign:string,digits:string,frac:int} $a
	 * @param array{sign:string,digits:string,frac:int} $b
	 * @return array{sign:string,digits:string,frac:int}
	 */
	private static function subtract_magnitudes( array $a, array $b ): array {
		[ $x, $y, $frac ] = self::aligned( $a, $b );

		$out    = '';
		$borrow = 0;
		for ( $i = strlen( $x ) - 1; $i >= 0; --$i ) {
			$digit = (int) $x[ $i ] - (int) $y[ $i ] - $borrow;
			if ( $digit < 0 ) {
				$digit += 10;
				$borrow = 1;
			} else {
				$borrow = 0;
			}
			$out = (string) $digit . $out;
		}
		return array(
			'sign'   => '',
			'digits' => $out,
			'frac'   => $frac,
		);
	}

	/**
	 * Pads two magnitudes to digit strings of EQUAL length carrying the
	 * same (larger) fraction length, so add/subtract/compare all walk one
	 * aligned column layout.
	 *
	 * @param array{sign:string,digits:string,frac:int} $a
	 * @param array{sign:string,digits:string,frac:int} $b
	 * @return array{0:string,1:string,2:int}
	 */
	private static function aligned( array $a, array $b ): array {
		$frac  = max( $a['frac'], $b['frac'] );
		$x     = str_pad( $a['digits'], strlen( $a['digits'] ) + max( 0, $frac - $a['frac'] ), '0', STR_PAD_RIGHT );
		$y     = str_pad( $b['digits'], strlen( $b['digits'] ) + max( 0, $frac - $b['frac'] ), '0', STR_PAD_RIGHT );
		$width = max( strlen( $x ), strlen( $y ) );
		return array(
			str_pad( $x, $width, '0', STR_PAD_LEFT ),
			str_pad( $y, $width, '0', STR_PAD_LEFT ),
			$frac,
		);
	}

	/**
	 * Compares two magnitudes. `aligned()` left-pads both digit strings to
	 * one equal width, so a byte compare IS the numeric compare (both
	 * magnitudes carry at least one digit, and leading padding never
	 * changes a value).
	 *
	 * @param array{sign:string,digits:string,frac:int} $a
	 * @param array{sign:string,digits:string,frac:int} $b
	 */
	private static function compare( array $a, array $b ): int {
		[ $x, $y ] = self::aligned( $a, $b );
		return strcmp( $x, $y );
	}

	/**
	 * @param array{sign:string,digits:string,frac:int} $parts
	 */
	private static function compose( array $parts, string $sign ): string {
		$digits = ltrim( $parts['digits'], '0' );
		if ( '' === $digits ) {
			return '0';
		}
		$frac = $parts['frac'];
		if ( $frac > 0 ) {
			if ( strlen( $digits ) <= $frac ) {
				$digits = str_pad( $digits, $frac + 1, '0', STR_PAD_LEFT );
			}
			$digits = rtrim( substr( $digits, 0, -$frac ) . '.' . substr( $digits, -$frac ), '0' );
			$digits = rtrim( $digits, '.' );
		}
		return ( '-' === $sign ? '-' : '' ) . $digits;
	}

	private static function truncate_fraction( string $decimal, int $max_fraction ): string {
		$parts = explode( '.', $decimal, 2 );
		if ( ! isset( $parts[1] ) || strlen( $parts[1] ) <= $max_fraction ) {
			return $decimal;
		}
		return $parts[0] . '.' . substr( $parts[1], 0, $max_fraction );
	}

	/** Strips a trailing bare fraction and redundant sign zeros: `4.50` -> `4.5`, `-0` -> `0`. */
	private static function normalize_decimal( string $decimal ): string {
		if ( 1 !== preg_match( '/^-?\d+(\.\d+)?$/', $decimal ) ) {
			return '0';
		}
		$negative = '-' === $decimal[0];
		$body     = $negative ? substr( $decimal, 1 ) : $decimal;
		$parts    = explode( '.', $body, 2 );
		$whole    = ltrim( $parts[0], '0' );
		$whole    = '' === $whole ? '0' : $whole;
		$fraction = isset( $parts[1] ) ? rtrim( $parts[1], '0' ) : '';
		if ( '0' === $whole && '' === $fraction ) {
			return '0';
		}
		return ( $negative ? '-' : '' ) . $whole . ( '' === $fraction ? '' : '.' . $fraction );
	}
}
