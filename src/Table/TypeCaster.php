<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

use Ops404DataTables\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * The single place where a column type turns into a sort key, a display string,
 * and escaped cell markup.
 *
 * Keeping all three here is deliberate. If sorting lived in the renderer and
 * formatting lived in the exporter, a currency column could sort by cents and
 * export by string, and nothing would notice. `Frontend\Renderer` emits
 * `sort_key()` as the cell's `data-v` attribute ONLY when it differs from
 * `display()`, so the browser sorts on exactly the value this class computed.
 *
 * `sort_key()` for a currency column is the INTEGER CENT VALUE as a decimal
 * string: lexicographically '$9.99' sorts above '$10.00', which is the single
 * most visible bug a table plugin can ship.
 *
 * @since 0.1.0
 */
final class TypeCaster {

	private string $date_order;

	public function __construct( string $date_order = 'mdy' ) {
		$this->date_order = in_array( $date_order, array( 'mdy', 'dmy', 'ymd' ), true ) ? $date_order : 'mdy';
	}

	public function is_numeric_sort( ColumnDef $col ): bool {
		return ColumnType::is_numeric( $col->type() );
	}

	public function sort_key( ColumnDef $col, string $raw ): string {
		$raw = trim( $raw );

		switch ( $col->type() ) {
			case ColumnType::CURRENCY:
				return (string) Money::to_cents( $raw, $col->currency() );

			case ColumnType::NUMBER:
				$clean = preg_replace( '/[^0-9.\-]/', '', str_replace( ',', '', $raw ) );

				return is_string( $clean ) && '' !== $clean ? $clean : '0';

			case ColumnType::DATE:
				$ymd = $this->parse_date( $raw );

				return null === $ymd ? '0' : str_replace( '-', '', $ymd );

			case ColumnType::TIME:
				return (string) $this->parse_time( $raw );

			case ColumnType::URL:
				$parts = wp_parse_url( $raw );
				$host  = is_array( $parts ) && isset( $parts['host'] ) ? (string) $parts['host'] : '';
				$path  = is_array( $parts ) && isset( $parts['path'] ) ? (string) $parts['path'] : '';

				return '' === $host ? $this->lower( $raw ) : $this->lower( $host . $path );

			case ColumnType::IMAGE:
				return $this->lower( basename( $raw ) );

			case ColumnType::EMAIL:
			case ColumnType::TEXT:
			default:
				return $this->lower( $raw );
		}
	}

	/**
	 * The TYPED EXPORT value for a cell (dt#20): the fourth conversion this
	 * class owns, next to the sort key, the display string and the cell
	 * markup. A typed export (JSON, XLSX) must never serialize `display()`
	 * bytes -- `$1,234.50` and `March 4, 2026` are presentation, and
	 * re-parsing them in another format is how a silent mis-charge ships.
	 *
	 * The answer is a small tagged shape, not a PHP native type, so both
	 * serialisers (Export\JsonWriter, Export\TypedXlsxWriter) consume ONE
	 * conversion instead of each re-deriving it:
	 *
	 *  - null    -- the cell is empty (or a formula's null/error state; the
	 *               caller resolves states BEFORE calling this, the same way
	 *               the CSV path does). Null is JSON `null` and an absent
	 *               XLSX cell, matching the CSV path's empty field.
	 *  - num     -- v is a decimal string with the STORED precision kept
	 *               verbatim (`2480.0000` stays four decimals; commas and
	 *               currency symbols are stripped, never rounded). The JSON
	 *               writer emits it as a verbatim number literal, which keeps
	 *               the materialized bytes that a float cast would destroy.
	 *               Leading zeros are collapsed so the bytes stay a legal
	 *               JSON number for every consumer.
	 *  - date    -- v is the canonical ISO `Y-m-d` this class's own sort key
	 *               is derived from (the same private parser, never a second
	 *               one).
	 *  - time    -- v is integer seconds since midnight.
	 *  - str     -- v is the raw stored string. The read path is forgiving by
	 *               design (a value that fails to parse keeps its text), so an
	 *               unparseable number or date degrades to its verbatim text
	 *               rather than being mangled into `0`.
	 *
	 * @since 2.1.0
	 * @return array{t:string,v:string|int}|null
	 */
	public function export_cell( ColumnDef $col, string $raw ): ?array {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return null;
		}

		switch ( $col->type() ) {
			case ColumnType::NUMBER:
			case ColumnType::CURRENCY:
				// The SAME cleaning sort_key()'s number branch applies, so a
				// typed export and a numeric sort can never disagree about
				// what the stored value numerically is.
				$clean = preg_replace( '/[^0-9.\-]/', '', str_replace( ',', '', $raw ) );
				if ( is_string( $clean ) && 1 === preg_match( '/^-?\d+(\.\d+)?$/', $clean ) ) {
					return array(
						't' => 'num',
						'v' => self::json_safe_decimal( $clean ),
					);
				}
				return array(
					't' => 'str',
					'v' => $raw,
				);

			case ColumnType::DATE:
				$ymd = $this->parse_date( $raw );
				return null === $ymd
					? array(
						't' => 'str',
						'v' => $raw,
					)
					: array(
						't' => 'date',
						'v' => $ymd,
					);

			case ColumnType::TIME:
				// Anchored, like is_valid_value(): only a whole-value time
				// shape is typed; anything else keeps its text.
				if ( 1 === preg_match( '/^(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(am|pm)?$/i', $raw ) ) {
					return array(
						't' => 'time',
						'v' => $this->parse_time( $raw ),
					);
				}
				return array(
					't' => 'str',
					'v' => $raw,
				);

			case ColumnType::TEXT:
			case ColumnType::URL:
			case ColumnType::IMAGE:
			case ColumnType::EMAIL:
			default:
				return array(
					't' => 'str',
					'v' => $raw,
				);
		}
	}

	/**
	 * Collapses leading zeros in the integer part so a stored `0123.50`
	 * exports as the byte-identical VALUE `123.50` rather than an illegal
	 * JSON number (`0123.50`) or a mangled one. Precision digits are never
	 * touched.
	 */
	private static function json_safe_decimal( string $decimal ): string {
		$negative = '-' === $decimal[0];
		$body     = $negative ? substr( $decimal, 1 ) : $decimal;
		$parts    = explode( '.', $body, 2 );
		$int      = preg_replace( '/^0+(?=\d)/', '', $parts[0] );
		if ( ! is_string( $int ) || '' === $int ) {
			$int = '0';
		}
		return ( $negative ? '-' : '' ) . $int . ( isset( $parts[1] ) ? '.' . $parts[1] : '' );
	}

	/**
	 * PLAIN TEXT, never markup. `html()` is what escapes and wraps.
	 *
	 * The per-column display options (dt#17 / P01) apply HERE and nowhere
	 * else: `ColumnDef::format()` carries only curated-enum options, each
	 * resolved onto a conversion this class or Support\Money owns. The
	 * SORT KEY below never consults them -- presentation cannot move a
	 * row, and the exported value (export_cell()) cannot drift from the
	 * stored one, which is the whole point of keeping formatting on the
	 * read/display side of this class only.
	 */
	public function display( ColumnDef $col, string $raw ): string {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return '';
		}

		switch ( $col->type() ) {
			case ColumnType::CURRENCY:
				$cents   = Money::to_cents( $raw, $col->currency() );
				$format  = $col->format();
				$decimal = $format->decimals();
				$groups  = $format->thousands();

				// Both options at their default: the pre-feature bytes,
				// exactly what Money::format() has always answered.
				if ( null === $decimal && '' === $groups ) {
					return Money::format( $cents, $col->currency() );
				}

				return Money::format_grouped(
					$cents,
					$col->currency(),
					$decimal ?? Money::minor_units( $col->currency() ),
					'' !== $groups ? $groups : 'comma'
				);

			case ColumnType::NUMBER:
				$decimal = $col->format()->decimals();
				if ( null === $decimal ) {
					// No decimal count configured: the raw stored bytes stay
					// the display, as they always have for plain numbers.
					// (A lone grouping choice does not opt a plain number
					// into formatting -- the decimal count is the opt-in.)
					return $raw;
				}

				// The SAME cleaning sort_key()'s number branch applies, so a
				// formatted display and a numeric sort can never disagree
				// about what the stored value numerically is. A value that
				// does not parse keeps its text -- the forgiving read path,
				// unchanged (an import never loses data to a display option).
				$clean = preg_replace( '/[^0-9.\-]/', '', str_replace( ',', '', $raw ) );
				if ( ! is_string( $clean ) || '' === $clean || 1 !== preg_match( '/^-?\d+(\.\d+)?$/', $clean ) ) {
					return $raw;
				}

				// A formatted cell groups like currency when no explicit
				// choice was stored ('' resolves to comma, matching the
				// currency branch above).
				return self::format_number( $clean, $decimal, '' !== $col->format()->thousands() ? $col->format()->thousands() : 'comma' );

			case ColumnType::DATE:
				$ymd = $this->parse_date( $raw );
				if ( null === $ymd ) {
					return $raw;
				}
				// A curated date layout (CellFormat's fixed map -- never the
				// stored value itself) or the site's own format, as before.
				$layout = $col->format()->date_layout();
				$format = '' !== $layout ? $layout : (string) get_option( 'date_format', 'F j, Y' );

				return gmdate( $format, (int) strtotime( $ymd . ' 00:00:00 UTC' ) );

			case ColumnType::TIME:
				$seconds = $this->parse_time( $raw );
				if ( 0 === $seconds && '0' !== $raw && '00:00' !== $raw ) {
					return $raw;
				}
				$format = (string) get_option( 'time_format', 'g:i a' );

				return gmdate( $format, $seconds );

			default:
				// The display-only case transform (dt#17 / P01) belongs to
				// plain text only -- a URL's link text or an email address
				// stays verbatim, because both are conventionally lowercase
				// and a URL's path can be case-significant. Case-only
				// display changes sort identically (Renderer's fold), so no
				// sort key compensates for this.
				return ColumnType::TEXT === $col->type()
					? self::apply_transform( $raw, $col->format()->transform() )
					: $raw;
		}
	}

	/**
	 * One of CellFormat's two transform enums onto its string conversion.
	 * Empty stays empty; an unknown name (impossible through the whitelist,
	 * defensive here) is a no-op rather than a guess.
	 */
	private static function apply_transform( string $value, string $transform ): string {
		if ( '' === $value ) {
			return $value;
		}

		if ( 'upper' === $transform ) {
			return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $value, 'UTF-8' ) : strtoupper( $value );
		}

		if ( 'title' === $transform ) {
			return function_exists( 'mb_convert_case' )
				? mb_convert_case( $value, MB_CASE_TITLE, 'UTF-8' )
				: ucwords( strtolower( $value ) );
		}

		return $value;
	}

	/**
	 * The formatted PLAIN NUMBER display: exactly `$decimals` fraction
	 * digits, truncating or zero-padding -- never rounding -- with the
	 * chosen thousands grouping. String work only, on a value
	 * `^-?\d+(\.\d+)?$` has already validated: no float is constructed at
	 * any point, the same discipline Money::format_grouped() applies to
	 * currency.
	 *
	 * @param string $clean     A validated decimal string.
	 * @param int    $decimals  Displayed fraction length, 0-4 (validated by CellFormat).
	 * @param string $thousands One of CellFormat's 'comma' | 'dot' | 'none'.
	 */
	private static function format_number( string $clean, int $decimals, string $thousands ): string {
		$decimals = max( 0, min( 4, $decimals ) );
		$negative = '-' === ( $clean[0] ?? '' );
		$body     = $negative ? substr( $clean, 1 ) : $clean;
		$parts    = explode( '.', $body, 2 );
		$whole    = '' === $parts[0] ? '0' : $parts[0];
		$fraction = $parts[1] ?? '';

		if ( $decimals > strlen( $fraction ) ) {
			$fraction = str_pad( $fraction, $decimals, '0' );
		} else {
			$fraction = substr( $fraction, 0, $decimals );
		}

		$out = Money::group_digits( $whole, $thousands );
		if ( '' !== $fraction ) {
			$out .= ( 'dot' === $thousands ? ',' : '.' ) . $fraction;
		}

		return ( $negative ? '-' : '' ) . $out;
	}

	/**
	 * Escaped cell inner HTML. Every branch escapes at the point of output.
	 */
	public function html( ColumnDef $col, string $raw ): string {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return '';
		}

		switch ( $col->type() ) {
			case ColumnType::URL:
				return '<a href="' . esc_url( $raw ) . '" rel="nofollow noopener">' . esc_html( $raw ) . '</a>';

			case ColumnType::IMAGE:
				return '<img src="' . esc_url( $raw ) . '" alt="' . esc_attr( $col->label() ) . '" loading="lazy" decoding="async" />';

			case ColumnType::EMAIL:
				$safe = antispambot( $raw );

				return '<a href="mailto:' . esc_attr( $safe ) . '">' . esc_html( $safe ) . '</a>';

			case ColumnType::NUMBER:
				// The display-only star rating (CellFormat's `rating`): drawn
				// HERE, never in display(), so the search text and every
				// export keep the number. A value that is not a number keeps
				// its pre-feature rendering below -- never a fake 0 stars.
				$max    = $col->format()->rating_max();
				$halves = $max > 0 ? RatingStars::halves( $raw, $max ) : null;
				if ( null !== $halves ) {
					return RatingStars::html( $halves, $max, $this->display( $col, $raw ) );
				}

				return esc_html( $this->display( $col, $raw ) );

			default:
				return esc_html( $this->display( $col, $raw ) );
		}
	}

	/**
	 * The conditional-formatting class for one cell (P01), or '' when no
	 * rule matches -- THE display seam where the rules evaluate, server-side,
	 * on the typed value, in BOTH render modes (the client-mode render and
	 * the server-mode page route share the one cell loop that calls this
	 * next to html(); the client never evaluates a rule). The answer is a
	 * fragment of classes named in CellRule's own closed maps (`o4dt-cf-<preset>`
	 * and `o4dt-cf-bold`) or the empty string -- never a stored string, so
	 * nothing a submission carried can become a class name.
	 *
	 * Evaluation reads the column's typed sort key -- the SAME conversion
	 * `data-v` carries -- so a rule and a sort key can never disagree about
	 * what a cell's value numerically is, and the sort key itself is
	 * untouched: presentation cannot move a row.
	 */
	public function conditional_format_class( ColumnDef $col, string $raw ): string {
		$rule = CellRules::first_match( $col->rules(), $col, $raw, $this );

		return null === $rule ? '' : $rule->css_class();
	}

	/**
	 * The FULL cell-style class for one cell (P01 per-cell slice): the
	 * per-cell override if the cell has one, otherwise the first matching
	 * conditional rule -- the pinned precedence
	 *
	 *      per-cell override > conditional rule > column default
	 *
	 * resolved through `CellStyles::resolve_class()`, the pure function the
	 * unit tier pins, never re-derived here. Everything the
	 * `conditional_format_class()` docblock says about server-side
	 * evaluation, one seam for BOTH render modes, and closed-map-only class
	 * names applies verbatim: this method composes the override map on top
	 * of that path and changes nothing underneath it. A row id with no
	 * override (every row of every settings-off table, and a 0 id from a
	 * synthetic caller) answers exactly what the rule path always answered,
	 * which is what keeps an override-less table byte-identical.
	 *
	 * @param ColumnDef $col    The column.
	 * @param int       $row_id The cell's row id -- the override map's key, NEVER the row's position.
	 * @param string    $raw    The cell's stored value.
	 */
	public function cell_style_class( ColumnDef $col, int $row_id, string $raw ): string {
		return CellStyles::resolve_class(
			$col->styles()->get( $row_id ),
			CellRules::first_match( $col->rules(), $col, $raw, $this )
		);
	}

	public function search_text( ColumnDef $col, string $raw ): string {
		return $this->lower( $this->display( $col, $raw ) );
	}

	/**
	 * Whether $raw is an acceptable STORED value for this column's type --
	 * the write-side half of this class's single conversion path.
	 *
	 * The read path is forgiving BY DESIGN (a cell that fails to parse
	 * renders as its raw text, so an import never loses data); the PUBLIC
	 * write path cannot afford the same forgiveness, because it would let a
	 * visitor store a value that sorts, filters and formats as garbage
	 * while looking fine in the cell they typed it into. This method is how
	 * it refuses: it runs the SAME private parsers `sort_key()` and
	 * `display()` run -- there is no second conversion path -- and answers
	 * false when they would fall back.
	 *
	 * Text answers true for anything (within the caller's length bound).
	 * URL/image must parse through `wp_parse_url()` with a host; email must
	 * pass `is_email()`. The numeric family must parse at all: a number
	 * with digits, a currency through `Money::to_cents()`'s accepted shape,
	 * a date through this caster's own date parser, a time through its own
	 * time parser. The empty string is valid everywhere: clearing a cell is
	 * an edit, not a type error.
	 *
	 * @since 1.10.0
	 */
	public function is_valid_value( ColumnDef $col, string $raw ): bool {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return true;
		}

		switch ( $col->type() ) {
			case ColumnType::NUMBER:
				// Commas are thousands grouping (`sort_key()` strips them);
				// anything else non-numeric is a value the sort key would
				// silently mangle, so it is refused here.
				$clean = str_replace( ',', '', $raw );

				return 1 === preg_match( '/^-?\d+(\.\d+)?$/', $clean );

			case ColumnType::CURRENCY:
				// `Money::to_cents()` keeps digits and separators only, so a
				// currency symbol or accounting parentheses is fine. Letters
				// are not -- they are what "twelve dollars" looks like, a
				// value the cents parser would read as ZERO while the cell
				// displays the words -- and a value with no digit at all is
				// the same defect with nothing displayed.
				return 0 === preg_match( '/[A-Za-z]/', $raw ) && 1 === preg_match( '/\d/', $raw );

			case ColumnType::DATE:
				return null !== $this->parse_date( $raw );

			case ColumnType::TIME:
				return 1 === preg_match( '/^(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(am|pm)?$/i', $raw );

			case ColumnType::URL:
			case ColumnType::IMAGE:
				$parts = wp_parse_url( $raw );

				return is_array( $parts ) && isset( $parts['host'] ) && '' !== $parts['host'];

			case ColumnType::EMAIL:
				return false !== is_email( $raw );

			case ColumnType::TEXT:
			default:
				return true;
		}
	}

	private function lower( string $value ): string {
		return function_exists( 'mb_strtolower' )
			? mb_strtolower( trim( $value ), 'UTF-8' )
			: strtolower( trim( $value ) );
	}

	/**
	 * Returns 'Y-m-d', or null when the value is not a date. The per-table
	 * date_order resolves the genuinely ambiguous d/m/y-vs-m/d/y case; an
	 * ISO-shaped value is always read as ISO regardless of the setting.
	 */
	private function parse_date( string $raw ): ?string {
		if ( 1 === preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})/', $raw, $m ) ) {
			return $this->ymd( (int) $m[1], (int) $m[2], (int) $m[3] );
		}

		if ( 1 === preg_match( '#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4})#', $raw, $m ) ) {
			$a    = (int) $m[1];
			$b    = (int) $m[2];
			$year = (int) $m[3];
			$year = $year < 100 ? ( $year + ( $year < 70 ? 2000 : 1900 ) ) : $year;

			if ( 'dmy' === $this->date_order ) {
				return $this->ymd( $year, $b, $a );
			}

			return $this->ymd( $year, $a, $b );
		}

		$stamp = strtotime( $raw );

		return false === $stamp ? null : gmdate( 'Y-m-d', $stamp );
	}

	private function ymd( int $year, int $month, int $day ): ?string {
		if ( $month < 1 || $month > 12 || $day < 1 || $day > 31 ) {
			return null;
		}

		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}

	/**
	 * Seconds since midnight.
	 */
	private function parse_time( string $raw ): int {
		if ( 1 !== preg_match( '/(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(am|pm)?/i', $raw, $m ) ) {
			return 0;
		}

		$hours   = (int) $m[1];
		$minutes = (int) $m[2];
		$seconds = isset( $m[3] ) ? (int) $m[3] : 0;
		$suffix  = isset( $m[4] ) ? strtolower( $m[4] ) : '';

		if ( 'pm' === $suffix && $hours < 12 ) {
			$hours += 12;
		}
		if ( 'am' === $suffix && 12 === $hours ) {
			$hours = 0;
		}

		return ( $hours * 3600 ) + ( $minutes * 60 ) + $seconds;
	}
}
