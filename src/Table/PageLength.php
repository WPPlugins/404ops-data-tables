<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

use Ops404DataTables\Data\QueryService;

defined( 'ABSPATH' ) || exit;

/**
 * The visitor's ROWS-PER-PAGE chooser (dt#3, the last P04 exploration
 * control): DataTables' "Show N entries", TablePress's and wpDataTables'
 * length menus. The admin's `page_size` stays what the table opens with; this
 * lets the visitor change it from a CLOSED menu.
 *
 * ONE STORED BOOLEAN (`page_length_choices`), default off. Off means the
 * wrapper carries nothing new -- the render is byte-identical to the
 * pre-feature markup -- and the front end draws no control.
 *
 * THE MENU IS DERIVED, NEVER AUTHORED. There is no free-text list for the
 * admin to type and nothing for a visitor to submit except one of the
 * values the server put in the wrapper: the Display tab's own page-size menu
 * ({@see self::SIZES}), plus the table's configured size when an importer
 * set one that menu does not offer (TablePress, Ninja Tables and
 * wpDataTables imports carry their source's length), so the initial value is
 * always one of the choices.
 *
 * SERVER MODE IS CAPPED. A server-mode table pages through
 * `Frontend\PageController`, which refuses a `per_page` above
 * {@see QueryService::MAX_PAGE}, so the server-mode menu offers nothing
 * above that cap and never "every row" (the route has no such answer). Its
 * initial value is what `assets/js/table.js`'s `perPageFor()` already sends
 * for the configured size: the size itself, or the cap when the size is 0
 * or above it.
 *
 * THE ADMIN MAY NARROW OR EXTEND THE MENU (dt#29). A second key,
 * `page_length_sizes` ({@see self::SIZES_SETTING}), holds the sizes the admin
 * chose: any subset of {@see self::SIZES} plus up to a few custom whole
 * numbers (1 to {@see self::MAX_SIZE}). It is a CLOSED list of integers --
 * the form's free-text field is parsed for digits only and every value is
 * re-validated on read, so nothing the admin types reaches markup except a
 * normalized integer. An empty list (the default, and what a list equal to
 * the standard one is stored as) means the standard menu, so every table
 * stored before the key existed renders exactly as before. The opening size
 * stays `page_size` and is always added to the menu.
 *
 * The visitor's choice is remembered per table in the visitor's own browser
 * (assets/js/table.js, `localStorage`, re-checked against this closed list on
 * every read) -- never in the shared URL view state, which carries no paging.
 * The Pro managed public-tables view offers the same server-mode menu
 * through its own route. Importers map their source's length menu onto both
 * keys (TablePress, wpDataTables). docs/page-length.md has the decisions.
 *
 * Pure PHP, no WordPress dependency -- unit tested as a bare TestCase.
 *
 * @since 3.27.0
 */
final class PageLength {

	/** The table-settings key the switch is stored under. */
	public const SETTING = 'page_length_choices';

	/**
	 * The Display tab's "Rows per page" menu, in display order; 0 is "every
	 * row on one page". The admin select and the visitor menu share this
	 * list, so the two can never offer different sizes.
	 */
	public const SIZES = array( 10, 25, 50, 100, 0 );

	/** The table-settings key of the admin-chosen menu (empty = {@see self::SIZES}). */
	public const SIZES_SETTING = 'page_length_sizes';

	/** The largest size an admin may offer (custom or imported). */
	public const MAX_SIZE = 1000;

	/** At most this many positive sizes in the chosen menu ("All" rides on top). */
	public const MAX_CHOICES = 8;

	/** Longest custom-sizes text the form parser reads. */
	public const MAX_CUSTOM_CHARS = 100;

	/**
	 * The editor form's sanitizer: an unchecked box is absent, and only the
	 * checkbox's own value (or a real boolean) turns the chooser on.
	 * Anything else -- an array, a script, "yes" -- is off.
	 *
	 * @param mixed $raw The unslashed `settings[page_length_choices]` value.
	 */
	public static function sanitize_post( $raw ): bool {
		return self::enabled( $raw );
	}

	/**
	 * Type-defensive read of a stored (or submitted) value.
	 *
	 * @param mixed $stored The stored value.
	 */
	public static function enabled( $stored ): bool {
		return true === $stored || 1 === $stored || '1' === $stored;
	}

	/**
	 * Re-normalizes a stored (or importer-built) size list into the closed
	 * shape: whole numbers 0..MAX_SIZE only (an int or a plain digit string;
	 * anything else is dropped), each once, positive sizes ascending and at
	 * most MAX_CHOICES of them, then 0 ("every row") last when present. A
	 * list equal to the standard menu normalizes to the empty list -- the
	 * default -- so a table that merely re-ticked the standard sizes stores
	 * exactly what a table that never touched them stores.
	 *
	 * @param mixed $stored The stored value.
	 * @return list<int>
	 */
	public static function sizes( $stored ): array {
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$positive = array();
		$all      = false;
		foreach ( $stored as $value ) {
			if ( is_int( $value ) ) {
				$n = $value;
			} elseif ( is_string( $value ) && 1 === preg_match( '/^\d{1,4}$/D', $value ) ) {
				$n = (int) $value;
			} else {
				continue;
			}

			if ( 0 === $n ) {
				$all = true;
			} elseif ( $n > 0 && $n <= self::MAX_SIZE ) {
				$positive[ $n ] = $n;
			}
		}

		sort( $positive );
		$sizes = array_slice( $positive, 0, self::MAX_CHOICES );
		if ( $all ) {
			$sizes[] = 0;
		}

		return self::SIZES === $sizes ? array() : $sizes;
	}

	/**
	 * The editor form's sizes sanitizer. The form posts
	 * `settings[page_length_sizes][standard][]` (checkboxes, one per member
	 * of SIZES) and `settings[page_length_sizes][custom]` (a short text field
	 * for extra sizes, "15, 30"). Only members of SIZES survive from the
	 * checkboxes; only runs of digits are read from the text -- anything
	 * else in it is ignored, never stored -- and every number then passes
	 * {@see self::sizes()}' bounds. Nothing ticked and nothing typed is the
	 * standard menu: an empty menu is no menu, and the switch above it is
	 * the way to remove one.
	 *
	 * @param mixed $raw The unslashed `settings[page_length_sizes]` value.
	 * @return list<int>
	 */
	public static function sanitize_post_sizes( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$picked   = array();
		$standard = $raw['standard'] ?? array();
		if ( is_array( $standard ) ) {
			foreach ( $standard as $value ) {
				if ( is_string( $value ) && 1 === preg_match( '/^\d{1,4}$/D', $value ) && in_array( (int) $value, self::SIZES, true ) ) {
					$picked[] = (int) $value;
				}
			}
		}

		$custom = $raw['custom'] ?? '';
		if ( is_string( $custom ) && preg_match_all( '/\d+/', substr( $custom, 0, self::MAX_CUSTOM_CHARS ), $matches ) ) {
			foreach ( $matches[0] as $digits ) {
				// A run longer than MAX_SIZE's digits is out of bounds by
				// construction; reading it as an int could only overflow.
				if ( strlen( $digits ) <= 4 && (int) $digits > 0 ) {
					$picked[] = (int) $digits;
				}
			}
		}

		return self::sizes( $picked );
	}

	/**
	 * The admin's menu before the opening size and the mode are applied:
	 * the chosen sizes, or the standard SIZES when none were chosen.
	 *
	 * @param mixed $stored The stored `page_length_sizes` value.
	 * @return list<int>
	 */
	public static function menu( $stored ): array {
		$sizes = self::sizes( $stored );

		return array() === $sizes ? self::SIZES : $sizes;
	}

	/**
	 * The custom sizes of a stored menu (the positive ones SIZES lacks), for
	 * the editor's text field.
	 *
	 * @param mixed $stored The stored `page_length_sizes` value.
	 * @return list<int>
	 */
	public static function custom( $stored ): array {
		return array_values( array_diff( self::sizes( $stored ), self::SIZES ) );
	}

	/**
	 * The page size a table actually opens with in the given mode -- the
	 * value the visitor menu shows selected. Client mode: the configured
	 * size (0 = every row). Server mode: what the page route accepts.
	 */
	public static function initial( int $page_size, bool $server ): int {
		$page_size = max( 0, $page_size );
		if ( ! $server ) {
			return $page_size;
		}

		return 0 === $page_size ? QueryService::MAX_PAGE : min( $page_size, QueryService::MAX_PAGE );
	}

	/**
	 * The closed menu a visitor may choose from: the admin's menu
	 * ({@see self::menu()}), positive sizes ascending, then 0 ("every row")
	 * last -- in client mode only, and only when the menu offers it or the
	 * table opens on every row. Always contains {@see self::initial()}.
	 * Server mode drops every size above the page route's cap.
	 *
	 * @param mixed $stored_sizes The stored `page_length_sizes` value (empty = the standard menu).
	 * @return list<int>
	 */
	public static function choices( int $page_size, bool $server, $stored_sizes = array() ): array {
		$initial = self::initial( $page_size, $server );
		$menu    = self::menu( $stored_sizes );

		$sizes = array();
		foreach ( $menu as $size ) {
			if ( $size > 0 && ( ! $server || $size <= QueryService::MAX_PAGE ) ) {
				$sizes[] = $size;
			}
		}
		if ( $initial > 0 ) {
			$sizes[] = $initial;
		}

		$sizes = array_values( array_unique( $sizes ) );
		sort( $sizes );

		if ( ! $server && ( in_array( 0, $menu, true ) || 0 === $initial ) ) {
			$sizes[] = 0;
		}

		return $sizes;
	}

	/**
	 * The sizes the Display tab's "opens with" select offers: the standard
	 * sizes, the table's chosen custom sizes and its current size, positive
	 * ascending with 0 ("Show all") last -- so an imported or custom opening
	 * size survives a re-save of the form instead of silently snapping to
	 * the first option.
	 *
	 * @param mixed $stored_sizes The stored `page_length_sizes` value.
	 * @return list<int>
	 */
	public static function opening_options( int $page_size, $stored_sizes = array() ): array {
		$sizes = array_merge( array_filter( self::SIZES ), self::custom( $stored_sizes ) );
		if ( $page_size > 0 ) {
			$sizes[] = $page_size;
		}

		$sizes = array_values( array_unique( $sizes ) );
		sort( $sizes );
		$sizes[] = 0;

		return $sizes;
	}
}
