<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * The star-rating display of a NUMBER cell (CellFormat's `rating` option,
 * dt#17 / P01 "rating cells"): DISPLAY ONLY, never a column type.
 *
 * A rating is a way of SHOWING a number, so it lives where every other
 * presentation option lives -- one call from `TypeCaster::html()`, the one
 * display seam both render modes share -- and nowhere else. Concretely:
 *
 *  - `TypeCaster::display()` never sees it, so the search text, the CSV/PDF
 *    exports and every other consumer of the plain display string keep the
 *    number (the visually hidden value span below carries the SAME display
 *    string, so the cell's text content -- what table.js searches, copies
 *    and falls back to for sorting -- is byte-identical to the unrated cell).
 *  - `TypeCaster::sort_key()` / `export_cell()` never see it, so sorting,
 *    filtering, typed exports and conditional-format rules read the raw
 *    number, unclamped and unrounded.
 *  - The clamp to [0, max] and the round to the nearest half star happen
 *    here, for the drawing and its label only.
 *
 * MARKUP. One `role="img"` span whose `aria-label` ("4.5 out of 5") is what
 * assistive tech reads; the star spans are `aria-hidden` and EMPTY -- the
 * glyphs are CSS generated content (assets/css/table.css), so there is no
 * image, no icon font and no script, and in forced-colours mode the filled
 * and outline glyphs still differ by SHAPE, not only by colour. Every class
 * name comes from this class's own closed map.
 *
 * NOT A NUMBER, NOT A RATING. A value the strict number shape refuses
 * (`n/a`, `4 stars`, an empty cell) answers null from halves(), and the
 * caller renders it exactly as it rendered before the option existed --
 * never a fake 0-star rating that would state a score nobody gave.
 *
 * Named deferrals: rating by clicking stars (editing stays the number
 * input), custom icons or colours as a setting (the colour is a CSS custom
 * property, `--o4dt-rating-color`, for themes), scales other than 5 and 10,
 * showing the number beside the stars, and rating display on calculated
 * (formula) columns, whose materialized bytes bypass the type caster.
 *
 * @since 3.27.0
 */
final class RatingStars {

	/**
	 * The three star classes, a closed map: a half count maps onto these
	 * names and no others.
	 */
	private const STAR_CLASS = array(
		'full'  => 'o4dt-star o4dt-star-full',
		'half'  => 'o4dt-star o4dt-star-half',
		'empty' => 'o4dt-star o4dt-star-empty',
	);

	/**
	 * The number of HALF stars to draw for $raw on a $max-star scale, or
	 * null when $raw is not a number (the caller then renders the cell as
	 * it always did). Clamped to [0, 2*max], rounded half-up to the nearest
	 * half star: 4.25 draws 4.5, 4.24 draws 4.
	 *
	 * The number shape is is_valid_value()'s strict one -- optional sign,
	 * digits, optional fraction, commas as grouping only -- so a value the
	 * write path would refuse never becomes a score.
	 */
	public static function halves( string $raw, int $max ): ?int {
		$clean = str_replace( ',', '', trim( $raw ) );
		if ( $max <= 0 || 1 !== preg_match( '/^-?\d+(\.\d+)?$/D', $clean ) ) {
			return null;
		}

		// Clamped BEFORE any float arithmetic matters: whatever the digit
		// count, the value drawn is within [0, max], where a float is exact
		// enough for a half-star decision.
		$value = max( 0.0, min( (float) $max, (float) $clean ) );

		return (int) round( $value * 2 );
	}

	/**
	 * The drawn value as text: "4.5", or "4" for a whole star count, with
	 * the site locale's decimal separator.
	 */
	public static function value_text( int $halves ): string {
		$whole = 0 === $halves % 2;

		return number_format_i18n( $halves / 2, $whole ? 0 : 1 );
	}

	/**
	 * The accessible text alternative: "4.5 out of 5".
	 */
	public static function label( int $halves, int $max ): string {
		return sprintf(
			/* translators: 1: the star rating shown, e.g. 4.5; 2: the most stars possible, e.g. 5. */
			__( '%1$s out of %2$s', '404ops-data-tables' ),
			self::value_text( $halves ),
			number_format_i18n( $max )
		);
	}

	/**
	 * The cell's inner HTML. $display is the cell's own plain display
	 * string (TypeCaster::display(), so a decimals/grouping option still
	 * applies to it); it rides along in a visually hidden span so the cell's
	 * text content stays exactly that string.
	 */
	public static function html( int $halves, int $max, string $display ): string {
		$stars = '';
		for ( $i = 1; $i <= $max; $i++ ) {
			$kind = 'empty';
			if ( $halves >= 2 * $i ) {
				$kind = 'full';
			} elseif ( 2 * $i - 1 === $halves ) {
				$kind = 'half';
			}
			$stars .= '<span class="' . self::STAR_CLASS[ $kind ] . '"></span>';
		}

		return '<span class="o4dt-rating" role="img" aria-label="' . esc_attr( self::label( $halves, $max ) ) . '">'
			. '<span class="o4dt-rating-stars" aria-hidden="true">' . $stars . '</span>'
			. '<span class="o4dt-rating-value">' . esc_html( $display ) . '</span>'
			. '</span>';
	}
}
