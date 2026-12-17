<?php
/** @package Ops404\Ui */
namespace Ops404\DataTables\Vendor\Ops404\Ui;

defined( 'ABSPATH' ) || exit;

/**
 * Escaped HTML render helpers for the 404ops admin design language.
 * All display strings must arrive pre-translated (the kit owns no text domain).
 */
final class Render {

	/**
	 * @param string|null $title    Page title. Null is tolerated -- see text().
	 * @param string|null $subtitle Optional strapline.
	 */
	public static function header( ?string $title, ?string $subtitle = '' ): void {
		$title    = self::text( $title, 'Render::header' );
		$subtitle = self::text( $subtitle, 'Render::header' );
		echo '<h1 class="o4o-header"><span class="o4o-header__mark" aria-hidden="true"><span class="o4o-header__404">404</span><span class="o4o-header__ops">ops</span></span>';
		echo '<span class="o4o-header__title">' . esc_html( $title ) . '</span>';
		if ( '' !== $subtitle ) {
			echo '<span class="o4o-header__subtitle">' . esc_html( $subtitle ) . '</span>';
		}
		echo '</h1>';
	}

	/**
	 * Cross-page navigation between a plugin's own admin screens.
	 *
	 * NOT the same thing as tabs(). `tabs()` switches the `tab` query arg on
	 * the SAME page; this links to sibling admin pages by slug. Both render
	 * with the same chrome on purpose -- to a user they are one control --
	 * but they answer different questions and are not interchangeable.
	 *
	 * This exists because the suite's plugins are moving to one shared
	 * top-level menu, and WordPress nests admin menus exactly twice: once a
	 * plugin's main page is a submenu, its own child pages register but never
	 * appear in the sidebar. Any plugin with child pages therefore needs
	 * in-page navigation to them BEFORE it can migrate, or those pages become
	 * reachable only by typing a URL.
	 *
	 * Several plugins needed this regardless of the menu work: their child
	 * pages were already reachable only from the sidebar, and in at least one
	 * case the sole link to a settings screen sat inside a "not configured
	 * yet" notice that disappears the moment you configure it.
	 *
	 * @param array<string,string> $pages  Page slug => pre-translated label,
	 *                                     in the order they should appear.
	 * @param string               $active The slug of the current screen.
	 * @param string               $testid Optional data-testid.
	 *
	 * Renders nothing when $pages is empty, for the same reason tabs() does:
	 * an empty <nav> landmark with no links is a screen-reader defect.
	 */
	public static function page_nav( array $pages, string $active, string $testid = '' ): void {
		if ( array() === $pages ) {
			return;
		}

		echo '<nav class="o4o-tabs o4o-page-nav"' . self::tid( $testid ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tid() emits an esc_attr()-escaped attribute.
		foreach ( $pages as $slug => $label ) {
			$cls = 'o4o-tab' . ( (string) $slug === $active ? ' is-active' : '' );
			$url = admin_url( 'admin.php?page=' . rawurlencode( (string) $slug ) );
			echo '<a class="' . esc_attr( $cls ) . '" href="' . esc_url( $url ) . '">' . esc_html( (string) $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * @param array<string,string> $tabs Tab slug => pre-translated label.
	 *
	 * Same shape as details() and the same fix: renders nothing when
	 * $tabs is empty rather than an empty <nav> landmark with no links.
	 * Unlike details(), nothing here is skipped per-item -- every entry in
	 * $tabs always becomes a link -- so this only matters when the caller
	 * passes an empty array outright, but an empty landmark is the same
	 * class of a11y defect an empty table is.
	 */
	public static function tabs( array $tabs, string $active, string $base_url ): void {
		if ( array() === $tabs ) {
			return;
		}
		echo '<nav class="o4o-tabs">';
		foreach ( $tabs as $slug => $label ) {
			$cls = 'o4o-tab' . ( (string) $slug === $active ? ' is-active' : '' );
			echo '<a class="' . esc_attr( $cls ) . '" href="' . esc_url( add_query_arg( 'tab', (string) $slug, $base_url ) ) . '">' . esc_html( (string) $label ) . '</a>';
		}
		echo '</nav>';
	}

	public static function chip( string $state, ?string $label, string $testid = '' ): void {
		$label = self::text( $label, 'Render::chip' );
		$state = self::assert_token( $state, array( 'green', 'amber', 'red', 'neutral' ), 'neutral', 'Render::chip' );
		echo '<span class="o4o-chip o4o-chip--' . esc_attr( $state ) . '"' . self::tid( $testid ) . '>' . esc_html( $label ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tid() emits an esc_attr()-escaped attribute.
	}

	/**
	 * @param array<string,string> $rows Pre-translated label => value; empty values skipped.
	 *
	 * Renders nothing at all -- not even an empty wrapper -- when no row
	 * survives the empty-value skip (including $rows === []). A table with
	 * zero <th> is unnavigable with a screen reader, so an empty table
	 * must never exist; callers that already treat "no output" as their
	 * empty state (e.g. a licence-info block on an unlicensed site) are
	 * unaffected either way.
	 */
	public static function details( array $rows, string $testid = '' ): void {
		$renderable = array();
		foreach ( $rows as $label => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}
			$renderable[ $label ] = (string) $value;
		}

		if ( array() === $renderable ) {
			return;
		}

		echo '<table class="o4o-details"' . self::tid( $testid ) . '><tbody>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tid() emits an esc_attr()-escaped attribute.
		foreach ( $renderable as $label => $value ) {
			echo '<tr><th>' . esc_html( (string) $label ) . '</th><td><code>' . esc_html( $value ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * @param string $html Pre-escaped HTML fragment built by the caller.
	 */
	public static function notice( string $type, ?string $html, string $testid = '' ): void {
		$html = self::text( $html, 'Render::notice' );
		$type = self::assert_token( $type, array( 'info', 'success', 'warning', 'error', 'nudge' ), 'info', 'Render::notice' );
		echo '<div class="o4o-notice o4o-notice--' . esc_attr( $type ) . '"' . self::tid( $testid ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tid() emits an esc_attr()-escaped attribute.
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- documented contract: caller passes an escaped fragment.
		echo '</div>';
	}

	public static function empty_state( ?string $title, ?string $hint = '', string $testid = '' ): void {
		$title = self::text( $title, 'Render::empty_state' );
		$hint  = self::text( $hint, 'Render::empty_state' );
		echo '<div class="o4o-empty"' . self::tid( $testid ) . '><p class="o4o-empty__title">' . esc_html( $title ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tid() emits an esc_attr()-escaped attribute.
		if ( '' !== $hint ) {
			echo '<p class="o4o-empty__hint">' . esc_html( $hint ) . '</p>';
		}
		echo '</div>';
	}

	public static function stat( ?string $label, ?string $value, string $state = 'neutral', string $testid = '' ): void {
		$label = self::text( $label, 'Render::stat' );
		$value = self::text( $value, 'Render::stat' );
		$state = self::assert_token( $state, array( 'green', 'amber', 'red', 'neutral' ), 'neutral', 'Render::stat' );
		echo '<div class="o4o-stat o4o-stat--' . esc_attr( $state ) . '"' . self::tid( $testid ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tid() emits an esc_attr()-escaped attribute.
		echo '<span class="o4o-stat__value">' . esc_html( $value ) . '</span>';
		echo '<span class="o4o-stat__label">' . esc_html( $label ) . '</span>';
		echo '</div>';
	}

	/**
	 * Emit one data table.
	 *
	 * Every cell is escaped as plain text. Screens that need links, buttons
	 * or other markup inside a cell should keep writing their own
	 * `<table class="o4o-table">` — the stylesheet dresses that, and the
	 * kit's `.widefat` restyle covers WordPress's own tables too. This
	 * helper deliberately does NOT take pre-escaped HTML: `notice()` is the
	 * one documented escaping exception in this kit and it should stay the
	 * only one.
	 *
	 * @param array<string,string>              $columns      Column key => pre-translated header label.
	 * @param list<array<string,string>>        $rows         Row maps of column key => plain-text value.
	 * @param string                            $testid       Optional data-testid.
	 * @param list<string>                      $mono_columns Column keys rendered as machine values.
	 *
	 * Renders nothing when there are no columns — same reasoning as
	 * details(): a table with zero <th> is unnavigable with a screen
	 * reader, so an empty one must never exist. Callers with no rows
	 * should reach for empty_state() instead.
	 */
	public static function table( array $columns, array $rows, string $testid = '', array $mono_columns = array() ): void {
		if ( array() === $columns ) {
			return;
		}

		echo '<table class="o4o-table"' . self::tid( $testid ) . '><thead><tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tid() emits an esc_attr()-escaped attribute.
		foreach ( $columns as $label ) {
			echo '<th>' . esc_html( (string) $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( $columns as $key => $label ) {
				$value = isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
				$class = in_array( (string) $key, $mono_columns, true ) ? ' class="o4o-num"' : '';
				echo '<td' . $class . '>' . esc_html( $value ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $class is one of two literals chosen above, never caller input.
			}
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * A bordered content block.
	 *
	 * New in 0.4.0, and overdue: `.o4o-card` was already hand-written 32
	 * times across link-sentinel and payment-forms while the kit defined
	 * neither the class nor a helper, so those elements rendered as bare
	 * unstyled divs.
	 *
	 * @param string $title Pre-translated title; omit for an untitled block.
	 * @param string $html  Pre-escaped HTML fragment built by the caller
	 *                      (same contract as notice()).
	 */
	public static function card( ?string $title, ?string $html, string $testid = '' ): void {
		$title = self::text( $title, 'Render::card' );
		$html  = self::text( $html, 'Render::card' );
		echo '<div class="o4o-card"' . self::tid( $testid ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tid() emits an esc_attr()-escaped attribute.
		if ( '' !== $title ) {
			echo '<p class="o4o-card__title">' . esc_html( $title ) . '</p>';
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- documented contract: caller passes an escaped fragment.
		echo '</div>';
	}

	/**
	 * Coerce a display string, tolerating null.
	 *
	 * These parameters used to be strictly `string`, and a null reaching one
	 * was a TypeError -- which in an admin page render means a white screen
	 * on a customer's site, raised by a plugin they may not even be looking
	 * at. That is the one failure mode this kit must never cause: it is
	 * vendored into every 404ops plugin, so a fatal here is not one broken
	 * screen but a broken admin.
	 *
	 * It is not hypothetical. Nine call sites across three plugins pass
	 * `get_admin_page_title()` straight in, and core's implementation falls
	 * through every one of its lookups and returns the unset `$title` global
	 * when nothing matches. A normal admin request sets that global first, so
	 * the path is uncommon rather than routine -- but a render helper has no
	 * business being the thing that kills the page either way.
	 *
	 * Null becomes an empty string, and under WP_DEBUG the caller is told,
	 * the same bargain assert_token() already makes: never break the page,
	 * never hide the mistake from the developer.
	 */
	private static function text( ?string $value, string $method ): string {
		if ( null !== $value ) {
			return $value;
		}

		if (
			defined( 'WP_DEBUG' ) && WP_DEBUG
			&& function_exists( '_doing_it_wrong' )
			&& ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
			&& ! ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() )
		) {
			_doing_it_wrong(
				esc_html( $method ),
				'A null display string was passed and rendered as empty. get_admin_page_title() returns null when core cannot resolve a title -- pass a literal fallback.',
				'0.5.2'
			);
		}

		return '';
	}

	/**
	 * Validate a design token, falling back to a safe default.
	 *
	 * The fallback itself is old behaviour and stays — an unknown state has
	 * always rendered as `neutral`/`info` rather than fatally. What is new
	 * is that it no longer does so SILENTLY.
	 *
	 * Why this exists (404ops-link-sentinel, fixed 2026-08-19): a call site
	 * passed `'yellow'` to chip(), which accepts only green|amber|red|neutral,
	 * so every redirect rendered as a grey "no problem here" chip instead of
	 * amber. It shipped that way for months. phpcs saw string-to-string,
	 * phpstan agreed, this kit's own test asserts the fallback is correct,
	 * and the page rendered fine — a WRONG SEVERITY SIGNAL WAS INVISIBLE TO
	 * EVERY GATE WE OWN. A design language that silently accepts a token it
	 * does not have is not a design language.
	 *
	 * Deliberately narrow about when it speaks up:
	 *  - `WP_DEBUG` only, so production sites never see it;
	 *  - never during AJAX or REST, because `_doing_it_wrong()` prints
	 *    through `trigger_error()` and text emitted ahead of a JSON body
	 *    breaks the client-side parse in a way that looks nothing like its
	 *    cause;
	 *  - `function_exists()` guarded, so the WordPress-free unit suite and
	 *    any standalone use are unaffected.
	 *
	 * @param string       $value    Caller-supplied token.
	 * @param list<string> $allowed  Accepted tokens.
	 * @param string       $fallback Token used when $value is not accepted.
	 * @param string       $method   Reporting name, e.g. "Render::chip".
	 */
	private static function assert_token( string $value, array $allowed, string $fallback, string $method ): string {
		if ( in_array( $value, $allowed, true ) ) {
			return $value;
		}

		$debug = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$ajax  = function_exists( 'wp_doing_ajax' ) && wp_doing_ajax();
		$json  = function_exists( 'wp_is_json_request' ) && wp_is_json_request();

		if ( $debug && ! $ajax && ! $json && function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong(
				esc_html( $method ),
				sprintf(
					// Not translated on purpose: a developer diagnostic in a library
					// that owns no text domain, reachable only with WP_DEBUG on.
					'Unknown token "%1$s". Accepted: %2$s. Rendered as "%3$s", which may show the wrong severity.',
					esc_html( $value ),
					esc_html( implode( '|', $allowed ) ),
					esc_html( $fallback )
				),
				'0.4.0'
			);
		}

		return $fallback;
	}

	private static function tid( string $testid ): string {
		return '' === $testid ? '' : ' data-testid="' . esc_attr( $testid ) . '"';
	}
}
