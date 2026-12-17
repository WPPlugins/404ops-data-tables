<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * One column's PRESENTATION options (dt#17 boundary / P01): how its values
 * DISPLAY, never what they ARE.
 *
 * The whole class is a closed set of curated enums. There is no free-text
 * format string anywhere in this shape -- not a date() pattern (a `date()`
 * injection surface), not a CSS fragment (an XSS/injection surface), not a
 * printf mask. Every option is either the empty string ("follow the type's
 * existing behaviour") or one member of a named whitelist declared here, so
 * the render seam can only ever map an option onto code the plugin wrote.
 *
 * Semantics, per option:
 *
 *  - decimals   -- number/currency only. The DISPLAYED fraction length,
 *                  0-4, truncating and never rounding (the same no-round
 *                  discipline Support\Money states). '' keeps each type's
 *                  existing behaviour: currency shows its minor units, a
 *                  plain number keeps the stored bytes verbatim.
 *  - thousands  -- number/currency only. The digit grouping: comma (US,
 *                  the default for a FORMATTED cell), dot (European: dot
 *                  groups, comma decimal), none. '' on a currency keeps
 *                  today's comma grouping; '' on a plain number means "no
 *                  formatting at all" (its decimals option is what opts it
 *                  in), so the two defaults compose without surprising a
 *                  table that never opened the Format control.
 *  - date       -- date only. One of three fixed layouts (iso Y-m-d, dot
 *                  d.m.Y, us m/d/Y). '' keeps the site's own date_format
 *                  option, which is what every existing table shows.
 *  - transform  -- text only. A display-only case change (upper, title).
 *                  Sort keys and stored values are untouched -- and they
 *                  need not be: the case-folded sort comparison in
 *                  Frontend\Renderer makes a case-only display change sort
 *                  identically whether or not the key is emitted.
 *  - align      -- every type. left/center/right, emitted ONLY when the
 *                  admin picked one explicitly; '' means the type's own
 *                  reading order stands (left-aligned cells, exactly the
 *                  pre-feature markup). "Defaulting by type" is what the
 *                  Columns tab LABELS the auto choice (right for the
 *                  numeric family, left otherwise) -- the markup itself
 *                  only ever changes when an admin acts, which is what
 *                  keeps a settings-off table byte-identical.
 *  - rating     -- number only. A display-only star rating: off (''),
 *                  stars out of 5 ('stars5') or out of 10 ('stars10'). The
 *                  number is clamped to [0, max] and rounded to the nearest
 *                  half star FOR DISPLAY ONLY (Table\RatingStars draws it,
 *                  from TypeCaster::html() -- never display(), so search
 *                  text, exports and sort keys keep the raw number). A
 *                  value that is not a number renders exactly as it did
 *                  before the option existed: never a fake 0-star rating.
 *
 * Stored inside `ColumnDef` (so inside the table config's columns_json),
 * relevant options only: `for_type()` drops whatever the column's type
 * cannot express, at every write, so a stored definition never carries a
 * dead option for a type it no longer has.
 *
 * Pure PHP, no WordPress dependency -- this whole `Table` namespace is unit
 * tested as bare `PHPUnit\Framework\TestCase`s with no WordPress loaded.
 *
 * @since 2.8.0
 */
final class CellFormat {

	public const DECIMALS     = array( '', '0', '1', '2', '3', '4' );
	public const THOUSANDS    = array( '', 'comma', 'dot', 'none' );
	public const DATE_FORMATS = array( '', 'iso', 'dot', 'us' );
	public const TRANSFORMS   = array( '', 'upper', 'title' );
	public const ALIGNS       = array( '', 'left', 'center', 'right' );
	public const RATINGS      = array( '', 'stars5', 'stars10' );

	/**
	 * The PHP date layouts the date enum maps onto. THE ONLY STRINGS
	 * `gmdate()` ever sees from this feature: a lookup here, never the
	 * stored value, so no input can become a format string.
	 */
	private const DATE_PHP = array(
		'iso' => 'Y-m-d',
		'dot' => 'd.m.Y',
		'us'  => 'm/d/Y',
	);

	/**
	 * The alignment classes the renderer may emit. Whitelist-to-whitelist:
	 * an enum option maps onto a class named here and nowhere else.
	 */
	private const ALIGN_CLASS = array(
		'left'   => 'o4dt-align-left',
		'center' => 'o4dt-align-center',
		'right'  => 'o4dt-align-right',
	);

	/**
	 * The star count each rating enum draws. Closed: a scale not named
	 * here does not exist (other scales are a named deferral).
	 */
	private const RATING_MAX = array(
		'stars5'  => 5,
		'stars10' => 10,
	);

	private string $decimals  = '';
	private string $thousands = '';
	private string $date      = '';
	private string $transform = '';
	private string $align     = '';
	private string $rating    = '';

	public function __construct( string $decimals = '', string $thousands = '', string $date = '', string $transform = '', string $align = '', string $rating = '' ) {
		$this->decimals  = self::kept( $decimals, self::DECIMALS );
		$this->thousands = self::kept( $thousands, self::THOUSANDS );
		$this->date      = self::kept( $date, self::DATE_FORMATS );
		$this->transform = self::kept( $transform, self::TRANSFORMS );
		$this->align     = self::kept( $align, self::ALIGNS );
		$this->rating    = self::kept( $rating, self::RATINGS );
	}

	/**
	 * The displayed fraction length for a numeric cell: null when the
	 * column keeps its type's own behaviour.
	 */
	public function decimals(): ?int {
		return '' === $this->decimals ? null : (int) $this->decimals;
	}

	public function thousands(): string {
		return $this->thousands;
	}

	/**
	 * The fixed PHP date layout, or '' for the site's own format.
	 */
	public function date_layout(): string {
		return self::DATE_PHP[ $this->date ] ?? '';
	}

	/** The stored enum key, for to_array()/tests. */
	public function date(): string {
		return $this->date;
	}

	public function transform(): string {
		return $this->transform;
	}

	public function align(): string {
		return $this->align;
	}

	/** The stored rating enum key ('' when the column shows its number). */
	public function rating(): string {
		return $this->rating;
	}

	/**
	 * How many stars a rating cell draws: 0 when the rating display is off,
	 * otherwise 5 or 10 -- from CellFormat's own map, never the stored value.
	 */
	public function rating_max(): int {
		return self::RATING_MAX[ $this->rating ] ?? 0;
	}

	/**
	 * The alignment CSS class to emit, or '' when the column carries no
	 * explicit alignment. Named ONLY in CellFormat's own map.
	 */
	public function align_class(): string {
		return self::ALIGN_CLASS[ $this->align ] ?? '';
	}

	/**
	 * Whether every option is at its default. A default CellFormat must
	 * change NOTHING: ColumnDef::to_array() omits it from the stored JSON
	 * and the render seam never consults it, which is what makes a
	 * settings-off table byte-identical to the pre-feature markup.
	 */
	public function is_default(): bool {
		return '' === $this->decimals
			&& '' === $this->thousands
			&& '' === $this->date
			&& '' === $this->transform
			&& '' === $this->align
			&& '' === $this->rating;
	}

	/**
	 * The type's default alignment -- what the Columns tab labels the auto
	 * choice: the numeric family reads right-to-left (right), everything
	 * else left.
	 */
	public static function default_align( string $type ): string {
		return ColumnType::is_numeric( $type ) ? 'right' : 'left';
	}

	/**
	 * The stored shape: only NON-DEFAULT options, so an untouched column's
	 * columns_json carries no format object at all.
	 *
	 * @return array<string,string>
	 */
	public function to_array(): array {
		$out = array();
		foreach ( array(
			'decimals'  => $this->decimals,
			'thousands' => $this->thousands,
			'date'      => $this->date,
			'transform' => $this->transform,
			'align'     => $this->align,
			'rating'    => $this->rating,
		) as $key => $value ) {
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * Reads stored JSON (or any untrusted array) back into a CellFormat.
	 * Every key must be a known option with an enum value; anything else --
	 * unknown keys, wrong types, out-of-enum values -- is dropped, never
	 * stored. When $type names a column type, options that type cannot
	 * express are dropped as well (`for_type()`'s rule, applied on read so
	 * a stale option from a since-retyped column stops applying without
	 * anyone having to re-save the form).
	 *
	 * @param array<string,mixed> $raw
	 */
	public static function from_array( array $raw, string $type = '' ): self {
		return ( new self(
			isset( $raw['decimals'] ) && is_string( $raw['decimals'] ) ? $raw['decimals'] : '',
			isset( $raw['thousands'] ) && is_string( $raw['thousands'] ) ? $raw['thousands'] : '',
			isset( $raw['date'] ) && is_string( $raw['date'] ) ? $raw['date'] : '',
			isset( $raw['transform'] ) && is_string( $raw['transform'] ) ? $raw['transform'] : '',
			isset( $raw['align'] ) && is_string( $raw['align'] ) ? $raw['align'] : '',
			isset( $raw['rating'] ) && is_string( $raw['rating'] ) ? $raw['rating'] : ''
		) )->scoped( $type );
	}

	/**
	 * The save-side filter for one editor submission: keeps the options
	 * THIS column's type can express, each validated against its enum,
	 * dropping unknown keys and out-of-enum values entirely. An invalid
	 * option is refused at save in the only sense that matters here -- it
	 * is never stored, so it can never reach the render seam.
	 *
	 * @param array<string,mixed> $raw The submitted format array.
	 * @return array<string,string> The options worth storing (possibly empty).
	 */
	public static function sanitize_for( array $raw, string $type ): array {
		return self::from_array( $raw, $type )->to_array();
	}

	/**
	 * Relevance: which options a column type can express. decimals and
	 * thousands belong to the numeric family, the fixed date layout to
	 * dates, the text transform to plain text, the star rating to plain
	 * numbers (not currency: a money amount drawn as stars would hide the
	 * one thing a price column exists to show); alignment is universal.
	 */
	private function scoped( string $type ): self {
		if ( '' === $type ) {
			// No type named: this is a bare round-trip read (tests, tooling),
			// not a column context -- enum validation only, nothing scoped.
			return $this;
		}

		$numeric = in_array( $type, array( ColumnType::NUMBER, ColumnType::CURRENCY ), true );

		return new self(
			$numeric ? $this->decimals : '',
			$numeric ? $this->thousands : '',
			ColumnType::DATE === $type ? $this->date : '',
			ColumnType::TEXT === $type ? $this->transform : '',
			$this->align,
			ColumnType::NUMBER === $type ? $this->rating : ''
		);
	}

	/**
	 * An option value that survives only when it is exactly one of its
	 * enum members. No normalization, no case folding, no "close enough":
	 * a submission of 'COMMA' or '2.5' stores ''.
	 *
	 * @param string[] $allowed The option's enum.
	 */
	private static function kept( string $value, array $allowed ): string {
		return in_array( $value, $allowed, true ) ? $value : '';
	}
}
