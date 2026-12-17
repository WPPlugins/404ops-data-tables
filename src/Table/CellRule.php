<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

use Ops404DataTables\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * One CONDITIONAL FORMATTING rule (P01): "when THIS column's cell value
 * satisfies this condition, paint the cell with this named preset."
 *
 * The safe, server-validated subset of conditional formatting. Like its
 * sibling `CellFormat`, the whole shape is a closed set: the operator comes
 * from a per-type-family menu (`TEXT_OPERATORS` / `NUMERIC_OPERATORS`), the
 * style from a fixed palette of four named presets, and bold is a flag.
 * There is no free colour picker (that, icon sets, data bars, per-cell
 * overrides and rules on formula columns are named non-goals of this
 * slice) and no free-text anything: a stored rule can only ever map onto
 * CSS classes this file's own map names, so the render seam can never
 * paint a cell with markup a submission carried.
 *
 * COMPARISON SEMANTICS are the column's OWN, through `TypeCaster::sort_key()`
 * -- the same single conversion the sort key, the filter builder's typed
 * index (`Data\QueryValue::normalize()` derives from the same parsers) and
 * the Pro highlighter already share. A currency cell stores "$1,240.00" and
 * compares as integer cents; a date as YYYYMMDD; a time as seconds past
 * midnight; text as its case-folded value -- so a rule that says "greater
 * than 1000" on a currency column answers exactly what the filter builder's
 * `gt 1000` would answer, in every render mode. The numeric comparison
 * itself is an EXACT decimal comparison (`CellRules::compare_decimal()`),
 * never a float cast: the typed index compares DECIMAL(42,12) columns, and
 * a float would drift from that past 2^53.
 *
 * VALUE VALIDATION ("type-appropriate", at save): a numeric-family operand
 * must parse as its type's faithful value -- the same shapes
 * `Data\QueryValue` accepts for a preset condition (grouped or plain
 * decimals with the index's own 30+12 digit caps, the currency's display
 * prefix, calendar dates under the table's date order, clock times). A
 * refused value is never stored, so it can never reach the evaluator.
 *
 * Pure PHP, no WordPress dependency -- this whole `Table` namespace is unit
 * tested as bare `PHPUnit\Framework\TestCase`s with no WordPress loaded.
 *
 * @since 2.10.0
 */
final class CellRule {

	public const EQUALS       = 'equals';
	public const NOT_EQUALS   = 'not_equals';
	public const CONTAINS     = 'contains';
	public const GREATER_THAN = 'greater_than';
	public const LESS_THAN    = 'less_than';
	public const IS_EMPTY     = 'is_empty';
	public const IS_NOT_EMPTY = 'is_not_empty';

	/**
	 * The operator menu a TEXT-family column (text, url, image, email)
	 * offers. No greater/less-than: an alphabetical threshold on an email
	 * address is a comparison no admin means to make.
	 */
	public const TEXT_OPERATORS = array(
		self::EQUALS,
		self::NOT_EQUALS,
		self::CONTAINS,
		self::IS_EMPTY,
		self::IS_NOT_EMPTY,
	);

	/**
	 * The operator menu a NUMERIC-family column (number, currency, date,
	 * time) offers. No contains: a substring of "20260304" is an accident
	 * of the encoding, not a fact about the date.
	 */
	public const NUMERIC_OPERATORS = array(
		self::EQUALS,
		self::NOT_EQUALS,
		self::GREATER_THAN,
		self::LESS_THAN,
		self::IS_EMPTY,
		self::IS_NOT_EMPTY,
	);

	/** The fixed style palette. Four named presets, no free colours. */
	public const STYLES = array( 'good', 'warn', 'bad', 'highlight' );

	/**
	 * The compared value's byte cap -- the same bound `Frontend\FilterGrammar`
	 * puts on a preset condition's value. Duplicated as a literal rather than
	 * referenced because `Table` is the pure namespace and must not depend on
	 * `Frontend`; the two are pinned together by test.
	 */
	public const MAX_VALUE_CHARS = 191;

	/**
	 * The CSS classes the render seam may emit. Whitelist-to-whitelist: a
	 * style preset maps onto a class named here and nowhere else. `o4dt-cf-`
	 * is a namespace the Pro tier's colour rules (`o4dt-fmt-*`) never touch,
	 * so the two rule systems stay additive on one cell.
	 */
	private const STYLE_CLASS = array(
		'good'      => 'o4dt-cf-good',
		'warn'      => 'o4dt-cf-warn',
		'bad'       => 'o4dt-cf-bad',
		'highlight' => 'o4dt-cf-highlight',
	);

	/** The bold flag's class, additive to the preset class. */
	public const BOLD_CLASS = 'o4dt-cf-bold';

	/** A validated numeric sort key / operand, the only shape the exact comparator accepts. */
	private const DECIMAL_KEY = '/^-?\d+(\.\d+)?$/';

	/** `Data\QueryValue::ungroup()`'s shape, the filter builder's own acceptance for a decimal operand. */
	private const DECIMAL_INPUT = '/^-?(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.[0-9]+)?$/';

	private string $operator;
	private string $value;
	private string $style;
	private bool $bold;

	private function __construct( string $operator, string $value, string $style, bool $bold ) {
		$this->operator = $operator;
		$this->value    = $value;
		$this->style    = $style;
		$this->bold     = $bold;
	}

	/**
	 * The operator menu a column of $type may carry -- the rule editor's
	 * select builds from this and the save-side validation refuses anything
	 * outside it, so the two cannot drift.
	 *
	 * @return list<string>
	 */
	public static function operators_for( string $type ): array {
		return ColumnType::is_numeric( $type ) ? self::NUMERIC_OPERATORS : self::TEXT_OPERATORS;
	}

	/**
	 * Builds one rule from a stored/submitted array, or returns null when
	 * the array cannot describe a legal rule for a column of $type.
	 *
	 * NULL RATHER THAN A REPAIRED RULE, matching `CellFormat`'s stance: an
	 * operator the column's type does not offer, a style outside the
	 * palette, an over-long or type-inappropriate value -- any of them means
	 * the submission was stale or crafted, and the only safe answer is that
	 * the rule never existed. Nothing is normalized into validity.
	 *
	 * @param array<string,mixed> $raw        One rule's submitted/stored fields.
	 * @param string              $type       The owning column's (normalized) type.
	 * @param string              $currency   The owning column's currency (currency operands may carry its display prefix).
	 * @param string              $date_order The table's date order ('mdy'|'dmy'), or '' when no table is in hand (a read-path revalidation accepts a date valid under either order -- everything stored passed the strict check at save).
	 */
	public static function from_array( array $raw, string $type, string $currency = 'USD', string $date_order = '' ): ?self {
		$operator = isset( $raw['operator'] ) && is_string( $raw['operator'] ) ? $raw['operator'] : '';

		if ( ! in_array( $operator, self::operators_for( $type ), true ) ) {
			return null;
		}

		$style = isset( $raw['style'] ) && is_string( $raw['style'] ) ? $raw['style'] : '';

		// The style IS the payload: a rule with no legal style paints nothing,
		// and a rule that paints nothing must not silently survive a save.
		if ( ! in_array( $style, self::STYLES, true ) ) {
			return null;
		}

		$value = isset( $raw['value'] ) && is_string( $raw['value'] ) ? trim( $raw['value'] ) : '';

		if ( self::IS_EMPTY === $operator || self::IS_NOT_EMPTY === $operator ) {
			// Presence is a fact about the cell alone; a threshold submitted
			// alongside it is noise and is dropped, so a stored rule can never
			// carry a value its operator would never read.
			$value = '';
		} else {
			if ( '' === $value || strlen( $value ) > self::MAX_VALUE_CHARS || ! mb_check_encoding( $value, 'UTF-8' ) ) {
				return null;
			}
			if ( ! self::value_is_typed( $value, $type, $currency, $date_order ) ) {
				return null;
			}
		}

		return new self( $operator, $value, $style, ! empty( $raw['bold'] ) );
	}

	/**
	 * @return array{operator:string,value:string,style:string,bold:bool}
	 */
	public function to_array(): array {
		return array(
			'operator' => $this->operator,
			'value'    => $this->value,
			'style'    => $this->style,
			'bold'     => $this->bold,
		);
	}

	public function operator(): string {
		return $this->operator;
	}

	/** The compared value, verbatim as stored ('' on the presence operators). */
	public function value(): string {
		return $this->value;
	}

	public function style(): string {
		return $this->style;
	}

	public function is_bold(): bool {
		return $this->bold;
	}

	/**
	 * One palette preset's class, from this file's own map -- THE single
	 * naming point the per-cell style override (`CellStyle`) shares, so a
	 * preset name can never resolve to a class on one system and a
	 * different one on the other. An unknown name answers '' (impossible
	 * through the whitelist, defensive here).
	 */
	public static function preset_class( string $style ): string {
		return self::STYLE_CLASS[ $style ] ?? '';
	}

	/**
	 * The class attribute fragment this rule paints with: the preset's class
	 * from this file's own map plus, when the rule asks for it, the bold
	 * class. Names from the closed maps only -- never the stored style
	 * string itself.
	 */
	public function css_class(): string {
		$class = self::preset_class( $this->style );
		if ( '' === $class ) {
			return '';
		}

		return $this->bold ? $class . ' ' . self::BOLD_CLASS : $class;
	}

	/**
	 * Whether a non-empty compared value is type-appropriate for a column of
	 * $type -- the save-side shape check. Text family accepts any bounded
	 * UTF-8 string (it is compared, never rendered); the numeric family
	 * accepts exactly the shapes `Data\QueryValue` accepts for a preset
	 * condition, so a rule's threshold and a preset's condition are the same
	 * language.
	 *
	 * @param string $value      The trimmed, length-capped, UTF-8-valid operand.
	 * @param string $type       The owning column's type.
	 * @param string $currency   The owning column's currency.
	 * @param string $date_order 'mdy'|'dmy', or '' for "either" (read path).
	 */
	private static function value_is_typed( string $value, string $type, string $currency, string $date_order ): bool {
		if ( ! ColumnType::is_numeric( $type ) ) {
			return true;
		}

		return match ( $type ) {
			ColumnType::CURRENCY => self::currency_value_is_typed( $value, $currency ),
			ColumnType::DATE     => self::date_value_is_typed( $value, $date_order ),
			ColumnType::TIME     => self::time_value_is_typed( $value ),
			default              => self::number_value_is_typed( $value ),
		};
	}

	/** A plain or grouped decimal within the index's own digit caps. */
	private static function number_value_is_typed( string $value ): bool {
		if ( 1 !== preg_match( self::DECIMAL_INPUT, $value ) ) {
			return false;
		}

		return self::decimal_fits( str_replace( ',', '', $value ) );
	}

	/**
	 * A currency amount: the plain decimal shape, optionally under the
	 * currency's own display prefix ("$" for USD) -- the same acceptance
	 * `Data\QueryValue::currency()` gives a preset condition, derived from
	 * the same `Money::format(0, ...)` call. A fraction longer than the
	 * currency's minor units is refused rather than silently truncated: the
	 * sort key would read "10.999" as 10.99 and the admin's threshold would
	 * mean something no cell can match.
	 */
	private static function currency_value_is_typed( string $value, string $currency ): bool {
		$negative = '-' === substr( $value, 0, 1 );
		$amount   = $negative ? substr( $value, 1 ) : $value;

		$display = Money::format( 0, $currency );
		$prefix  = preg_replace( '/[0-9.,]+$/', '', $display );
		if ( is_string( $prefix ) && '' !== $prefix && 0 === strpos( $amount, $prefix ) ) {
			$amount = substr( $amount, strlen( $prefix ) );
		}

		if ( '' === $amount || '-' === substr( $amount, 0, 1 ) ) {
			return false;
		}
		if ( 1 !== preg_match( self::DECIMAL_INPUT, $amount ) ) {
			return false;
		}

		$parts = explode( '.', str_replace( ',', '', $amount ), 2 );

		return strlen( $parts[1] ?? '' ) <= Money::minor_units( $currency );
	}

	/**
	 * A calendar date: ISO `Y-m-d`, or a two/three-separator d-m-y / m-d-y
	 * shape resolved under the table's date order ('' accepts a date valid
	 * under either -- everything in storage passed the strict check at
	 * save). The same shapes `Data\QueryValue::date()` accepts; `checkdate`
	 * rejects the impossible ones, so a rule can never encode "February 30".
	 */
	private static function date_value_is_typed( string $value, string $date_order ): bool {
		if ( 1 === preg_match( '/^([0-9]{4})-([0-9]{1,2})-([0-9]{1,2})$/D', $value, $parts ) ) {
			return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
		}

		if ( 1 !== preg_match( '#^([0-9]{1,2})[/.-]([0-9]{1,2})[/.-]([0-9]{2}|[0-9]{4})$#D', $value, $parts ) ) {
			return false;
		}

		$year  = (int) $parts[3];
		$year  = $year < 100 ? $year + ( $year < 70 ? 2000 : 1900 ) : $year;
		$first = (int) $parts[1];
		$both  = array(
			checkdate( $first, (int) $parts[2], $year ),          // read as m-d-y
			checkdate( (int) $parts[2], $first, $year ),          // read as d-m-y
		);

		return 'dmy' === $date_order ? $both[1] : ( 'mdy' === $date_order ? $both[0] : ( $both[0] || $both[1] ) );
	}

	/** A clock time: `H:M(:S)?` with an optional am/pm suffix, ranges checked. */
	private static function time_value_is_typed( string $value ): bool {
		if ( 1 !== preg_match( '/^([0-9]{1,2}):([0-9]{2})(?::([0-9]{2}))?\s*(am|pm)?$/iD', $value, $parts ) ) {
			return false;
		}

		$hour   = (int) $parts[1];
		$minute = (int) $parts[2];
		$second = (int) ( $parts[3] ?? 0 );
		$suffix = strtolower( $parts[4] ?? '' );

		return ! ( $minute > 59 || $second > 59 || ( '' === $suffix ? $hour > 23 : $hour < 1 || $hour > 12 ) );
	}

	/**
	 * The index's own digit caps (`Data\QueryValue::decimal()`): at most 30
	 * integral and 12 fractional digits, compared after the same
	 * leading-zero / trailing-zero normalization, so a value the typed index
	 * would refuse as unsupported never enters a rule either.
	 */
	private static function decimal_fits( string $decimal ): bool {
		$parts    = explode( '.', $decimal, 2 );
		$whole    = ltrim( $parts[0], '-0' );
		$whole    = '' === $whole ? '0' : $whole;
		$fraction = rtrim( $parts[1] ?? '', '0' );

		return strlen( $whole ) <= 30 && strlen( $fraction ) <= 12;
	}

	/**
	 * Whether $key is a decimal string the exact comparator accepts. The
	 * cell's own sort key for a numeric-family column always is (integer
	 * cents, YYYYMMDD, seconds, or the cleaned stored decimal); the guard
	 * exists so a future construction path cannot hand the comparator bytes
	 * it would mis-order.
	 *
	 * @param string $key The candidate key.
	 */
	public static function is_decimal_key( string $key ): bool {
		return 1 === preg_match( self::DECIMAL_KEY, $key );
	}
}
