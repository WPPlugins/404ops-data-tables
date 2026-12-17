<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The detail TITLE template (dt#8 remainder / P08): one short, admin-written
 * line per parent table -- "Order {order_id} — {customer}" -- substituted
 * with the row's own values and rendered as the inline section heading, the
 * modal dialog's accessible name, and the dedicated page's `<h1>`.
 *
 * ESCAPE-ONLY, BY POSTURE. The template's LITERAL text is the admin's own
 * words and passes through verbatim; every SUBSTITUTED VALUE is escaped at
 * render time (esc_html() in heading(), esc_html() on the page). There is no
 * HTML-in-template and no way to opt into one: a template is text with
 * `{key}` placeholders, never markup, matching this estate's security
 * posture for everything an admin writes that lands inside a visitor's
 * table. The braces syntax has no directives beyond column keys -- nothing
 * to escape IN the template grammar itself, and the save handler refuses a
 * template naming a column that does not exist or is not visible, so a
 * heading can never become the side door a hidden column's value would be.
 *
 * PLACEHOLDERS ARE VISIBLE COLUMNS ONLY. `{order_id}` names the parent
 * table's column KEY, and the value substituted is the cell's DISPLAY value
 * (the same string the table body shows -- a currency column's "$9.99", a
 * date's formatted text -- through the one TypeCaster path, never the raw
 * stored bytes). A column hidden AFTER a template saved simply substitutes
 * to nothing: the render-time re-check is the second half of the save-time
 * validation, and it is the one that actually runs.
 *
 * @since 2.9.0
 */
final class DetailTitle {

	/**
	 * The hard bound on a stored template. A heading is one line; the bound
	 * exists so a crafted submission cannot grow the stored settings array
	 * without limit (the same stance DetailDestinations::MAX_TRIGGER_LABEL
	 * takes for the toggle label), and because the heading renders once per
	 * expanded row -- a bound keeps the per-row cost a constant.
	 */
	public const MAX_LENGTH = 200;

	/** The one placeholder grammar, shared by the validator and the renderer. */
	private const PLACEHOLDER = '/\{([a-zA-Z0-9_\-]+)\}/';

	/**
	 * The stored template, defensively typed and bounded. Validation
	 * happened at save; this re-bound exists so a hand-edited store cannot
	 * smuggle an unbounded string past the const.
	 */
	public static function template( TableDef $table ): string {
		$stored   = $table->setting( 'child_detail' );
		$template = is_array( $stored ) && isset( $stored['title'] ) && is_string( $stored['title'] ) ? $stored['title'] : '';

		return mb_substr( $template, 0, self::MAX_LENGTH );
	}

	/**
	 * The save-time gate: every {placeholder} must name a column that exists
	 * on THIS table and is visible. An empty template is valid (it means "no
	 * heading"); an over-long one is not; a template with literal braces that
	 * match nothing -- "Order {}" -- is left to the renderer, which leaves
	 * unmatched braces alone.
	 *
	 * @param string   $template The submitted template (already text-sanitized).
	 * @param TableDef $table    The table whose columns placeholders must name.
	 */
	public static function is_valid( string $template, TableDef $table ): bool {
		if ( '' === $template ) {
			return true;
		}
		if ( mb_strlen( $template ) > self::MAX_LENGTH ) {
			return false;
		}

		if ( preg_match_all( self::PLACEHOLDER, $template, $matches ) ) {
			foreach ( $matches[1] as $key ) {
				$column = $table->columns()->get( sanitize_key( $key ) );
				if ( null === $column || ! $column->is_visible() ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * The fully substituted, RAW title text for one row -- raw meaning
	 * un-escaped: every caller escapes (heading() and the page's <h1> both
	 * esc_html()). Placeholders name the row's columns through the caster's
	 * display path; an unknown, hidden or missing value substitutes to ''
	 * (never to the literal placeholder, which would echo the column KEY
	 * into a visitor-facing heading). Braces that match no placeholder --
	 * the admin's own literal "{or this}" -- pass through untouched.
	 *
	 * @param TableDef            $table The parent table.
	 * @param array<string,mixed> $row   A RowRepository row shape (the parent's).
	 */
	public static function text( TableDef $table, array $row ): string {
		$template = self::template( $table );
		if ( '' === $template ) {
			return '';
		}

		$caster = $table->caster();

		return (string) preg_replace_callback(
			self::PLACEHOLDER,
			static function ( array $placeholder ) use ( $table, $row, $caster ): string {
				$column = $table->columns()->get( sanitize_key( $placeholder[1] ) );
				if ( null === $column || ! $column->is_visible() ) {
					return '';
				}
				$raw = isset( $row['data'][ $column->key() ] ) ? (string) $row['data'][ $column->key() ] : '';

				return $caster->display( $column, $raw );
			},
			$template
		);
	}

	/**
	 * The inline heading markup prepended to a row's detail drawer (and to
	 * the server-mode expansion fetch, so both transports carry it). An
	 * <h3>: the drawer sits inside a page's heading flow it does not own,
	 * so it takes a subsection level, never an <h1>/<h2>. The id gives the
	 * client modal a stable aria-labelledby target. '' when no template is
	 * configured -- the heading exists only when the admin wrote one.
	 *
	 * @param TableDef            $table The parent table.
	 * @param array<string,mixed> $row   A RowRepository row shape (the parent's).
	 */
	public static function heading( TableDef $table, array $row ): string {
		$text = self::text( $table, $row );
		if ( '' === $text ) {
			return '';
		}

		return '<h3 class="o4dt-child-title" id="' . esc_attr( wp_unique_id( 'o4dt-child-title-' ) ) . '">' . esc_html( $text ) . '</h3>';
	}
}
