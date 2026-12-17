<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Integer minor units, by string manipulation only.
 *
 * `to_cents()` NEVER uses floatval, (float), round(), or number_format on the
 * way in. `8.20 * 100` is 819.9999999999999 in IEEE 754, so a float
 * implementation silently produces 819 cents -- an off-by-one-cent that looks
 * correct in every screenshot and is discovered by an accountant.
 *
 * The algorithm: strip everything but digits, separators and a leading sign;
 * decide which separator is decimal; split; pad or TRUNCATE the fraction to the
 * currency's minor-unit count; concatenate; cast the whole string to int.
 * Truncation rather than rounding is deliberate -- rounding a displayed value
 * is a presentation decision the caller has not asked us to make, and round()
 * is forbidden in this codebase.
 *
 * @since 0.1.0
 */
final class Money {

	/**
	 * Currencies with no minor unit. ISO 4217 exponent 0.
	 */
	private const ZERO_DECIMAL = array(
		'BIF' => true,
		'CLP' => true,
		'DJF' => true,
		'GNF' => true,
		'JPY' => true,
		'KMF' => true,
		'KRW' => true,
		'MGA' => true,
		'PYG' => true,
		'RWF' => true,
		'UGX' => true,
		'VND' => true,
		'VUV' => true,
		'XAF' => true,
		'XOF' => true,
		'XPF' => true,
	);

	private const SYMBOLS = array(
		'USD' => '$',
		'EUR' => '€',
		'GBP' => '£',
		'JPY' => '¥',
		'CAD' => 'CA$',
		'AUD' => 'A$',
		'CHF' => 'CHF ',
		'INR' => '₹',
		'BRL' => 'R$',
		'KRW' => '₩',
	);

	public static function zero_decimal( string $currency ): bool {
		return isset( self::ZERO_DECIMAL[ strtoupper( $currency ) ] );
	}

	public static function minor_units( string $currency ): int {
		return self::zero_decimal( $currency ) ? 0 : 2;
	}

	/**
	 * Parses a human-typed amount into integer minor units.
	 */
	public static function to_cents( string $human, string $currency ): int {
		$clean = trim( $human );
		if ( '' === $clean ) {
			return 0;
		}

		$negative = ( false !== strpos( $clean, '-' ) ) || ( false !== strpos( $clean, '(' ) );

		// Keep digits and the two separator characters only.
		$clean = preg_replace( '/[^0-9.,]/', '', $clean );
		$clean = is_string( $clean ) ? $clean : '';
		if ( '' === $clean ) {
			return 0;
		}

		$units    = self::minor_units( $currency );
		$parts    = self::split_decimal( $clean, $units );
		$whole    = '' === $parts[0] ? '0' : $parts[0];
		$fraction = $parts[1];

		if ( 0 === $units ) {
			$cents = (int) $whole;

			return $negative ? -$cents : $cents;
		}

		$fraction = substr( str_pad( $fraction, $units, '0' ), 0, $units );
		$cents    = (int) ( $whole . $fraction );

		return $negative ? -$cents : $cents;
	}

	/**
	 * Decides which of `.` and `,` is the decimal separator and returns
	 * [ whole, fraction ], both digit-only strings.
	 *
	 * The rule: the LAST separator is decimal if it is followed by 1-2 digits,
	 * or by 3+ digits when that separator is `.` and the currency has minor
	 * units. Otherwise both separators are thousands separators.
	 *
	 * This resolves `1,234.50` (US) and `1.234,50` (European) correctly, and
	 * treats `1,234` as one thousand two hundred thirty-four -- a
	 * thousands-grouped whole-unit amount, matching what a spreadsheet export
	 * means -- rather than $1.23. `,` is never read as introducing a
	 * fraction longer than 2 digits, because comma-grouped whole amounts
	 * (`1,234`, `12,500`) are the common case a CSV price column contains.
	 *
	 * `.` is different: it is this codebase's decimal marker whenever the
	 * currency has a fraction at all, so `9.999` truncates to `9.99` (the
	 * currency's minor-unit count) rather than being reinterpreted as the
	 * thousands group `9,999`. A zero-decimal currency (`$units === 0`) has
	 * no valid fraction to truncate to, so for it every separator -- `.` or
	 * `,` -- is always a thousands group.
	 *
	 * @param string $clean The pre-cleaned digits-and-separators string.
	 * @param int    $units The currency's minor-unit count (0, or 2 for most).
	 * @return array{0:string,1:string}
	 */
	private static function split_decimal( string $clean, int $units ): array {
		$last_dot   = strrpos( $clean, '.' );
		$last_comma = strrpos( $clean, ',' );
		$last_sep   = max( false === $last_dot ? -1 : $last_dot, false === $last_comma ? -1 : $last_comma );

		if ( -1 === $last_sep ) {
			return array( $clean, '' );
		}

		$tail        = substr( $clean, $last_sep + 1 );
		$tail_length = strlen( $tail );
		$is_dot      = $last_sep === $last_dot;
		$is_fraction = $units > 0 && $tail_length > 0 && ( $tail_length <= 2 || $is_dot );

		if ( $is_fraction ) {
			return array( self::strip_separators( substr( $clean, 0, $last_sep ) ), $tail );
		}

		return array( self::strip_separators( $clean ), '' );
	}

	private static function strip_separators( string $value ): string {
		$stripped = str_replace( array( '.', ',' ), '', $value );

		return '' === $stripped ? '0' : $stripped;
	}

	/**
	 * Formats integer minor units for display. Uses number_format on an
	 * ALREADY-INTEGER value split into whole and fraction, so no float is
	 * constructed at any point.
	 */
	public static function format( int $cents, string $currency ): string {
		$currency = strtoupper( $currency );
		$units    = self::minor_units( $currency );
		$negative = $cents < 0;
		$abs      = abs( $cents );

		if ( 0 === $units ) {
			// number_format() on a monetary value is forbidden by the global
			// constraints to stop float drift, but this call is safe: $abs is
			// already an int (abs() of an int stays int) and this call uses the
			// default 0 decimal places, so it only inserts thousands separators
			// -- no fraction is ever rounded and no float is ever constructed.
			// This method is the constraints' own named exception ("formats
			// from integer cents (Support\Money::format())"). Keep it that way
			// if this branch ever changes: only call number_format() on a value
			// that is already an int, at 0 decimal places.
			$body = number_format( $abs );
		} else {
			$divisor  = 10 ** $units;
			$whole    = intdiv( $abs, $divisor );
			$fraction = str_pad( (string) ( $abs % $divisor ), $units, '0', STR_PAD_LEFT );
			// Same reasoning as the zero-decimal branch above: $whole comes from
			// intdiv(), so it is always an int, and 0 decimal places means
			// number_format() only adds thousands separators -- it never rounds
			// a fraction, so no float-precision drift is possible here either.
			$body = number_format( $whole ) . '.' . $fraction;
		}

		$symbol = self::symbol( $currency );

		return ( $negative ? '-' : '' ) . $symbol . $body;
	}

	/**
	 * The per-column FORMATTED currency display (dt#17 / P01): the same
	 * integer-cents source as format(), re-split at an admin-chosen
	 * fraction length and grouped with an admin-chosen separator.
	 *
	 * Everything is string work on the integer -- the no-float discipline
	 * format() states applies doubly here, because a configurable scale is
	 * exactly where a `(float)` cast would start losing cents. When the
	 * requested length differs from the currency's minor units the digits
	 * move by appending zeros (more precision than the currency carries)
	 * or TRUNCATING the excess (never rounding -- the same presentation
	 * rule format()'s own docblock pins). The separator comes from
	 * Table\CellFormat's whitelist, mapped here onto the two characters it
	 * may name; nothing user-shaped reaches this method.
	 *
	 * @param int    $cents     The value in integer minor units.
	 * @param string $currency  The ISO code (drives the symbol and the default scale).
	 * @param int    $decimals  Displayed fraction length, 0-4 (validated by CellFormat).
	 * @param string $thousands One of CellFormat's 'comma' | 'dot' | 'none'.
	 */
	public static function format_grouped( int $cents, string $currency, int $decimals, string $thousands ): string {
		$currency = strtoupper( $currency );
		$units    = self::minor_units( $currency );
		$decimals = max( 0, min( 4, $decimals ) );
		$negative = $cents < 0;
		$digits   = (string) abs( $cents );

		if ( $units > 0 ) {
			if ( strlen( $digits ) <= $units ) {
				$digits = str_pad( $digits, $units + 1, '0', STR_PAD_LEFT );
			}
			$whole    = substr( $digits, 0, -$units );
			$fraction = substr( $digits, -$units );
		} else {
			$whole    = $digits;
			$fraction = '';
		}

		// Scale to the requested length: pad or truncate, never round.
		if ( $decimals > strlen( $fraction ) ) {
			$fraction = str_pad( $fraction, $decimals, '0' );
		} else {
			$fraction = substr( $fraction, 0, $decimals );
		}

		$body = self::group_digits( $whole, $thousands );
		if ( '' !== $fraction ) {
			// European grouping ('dot') groups with dots, so the decimal
			// marker becomes the comma; every other choice keeps the dot.
			$body .= ( 'dot' === $thousands ? ',' : '.' ) . $fraction;
		}

		return ( $negative ? '-' : '' ) . self::symbol( $currency ) . $body;
	}

	/**
	 * Inserts thousands grouping into a digit-only string: a comma, a dot,
	 * or nothing. Unknown names group with nothing -- the same refuse-to-
	 * guess stance CellFormat's whitelist takes.
	 */
	public static function group_digits( string $digits, string $thousands ): string {
		$separator = 'comma' === $thousands ? ',' : ( 'dot' === $thousands ? '.' : '' );
		if ( '' === $separator ) {
			return $digits;
		}

		$grouped = preg_replace( '/\B(?=(\d{3})+(?!\d))/', $separator, $digits );

		return is_string( $grouped ) ? $grouped : $digits;
	}

	private static function symbol( string $currency ): string {
		return self::SYMBOLS[ $currency ] ?? ( $currency . ' ' );
	}
}
