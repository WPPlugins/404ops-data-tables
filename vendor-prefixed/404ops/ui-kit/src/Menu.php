<?php
/** @package Ops404\Ui */
namespace Ops404\DataTables\Vendor\Ops404\Ui;

defined( 'ABSPATH' ) || exit;

/**
 * The single shared "404ops" top-level admin menu (design spec:
 * `docs/specs/2026-08-14-admin-menu-unification.md` in
 * `wp-plugins/plugin-factory`). With the whole suite installed, every
 * 404ops plugin was claiming its OWN top-level sidebar slot -- ~20 of
 * them, pushing WordPress's own menus into the middle of the list, on top
 * of a four-way slug/label inconsistency across the estate. `parent()`
 * gives every plugin ONE shared top-level item instead.
 *
 * ONE MENU ACROSS COPIES: every 404ops plugin bundles its OWN
 * namespace-prefixed copy of this kit (ui-kit #1), so on a real site there
 * are N classes called `...\Menu`, each with its own statics. They still
 * produce exactly ONE top-level "404ops" entry and ONE landing page listing
 * every plugin, through the contract in `Contract` (docs/MENU-CONTRACT.md):
 *
 * - `parent()` is idempotent PER COPY (call it from every plugin's bootstrap;
 *   the first call in a copy hooks that copy's `admin_menu` listener and
 *   records the copy's candidacy in an unprefixed, request-scoped global).
 * - `register_plugin()` writes the plugin's entry into the shared registry,
 *   also an unprefixed global, so the landing page lists plugins registered
 *   through ANY copy.
 * - On `admin_menu` (priority 9) every copy runs the same election and only
 *   the winner -- highest contract schema, then highest kit version, then
 *   lowest class name -- adds the top-level menu and renders the landing
 *   page from the merged registry. The others only register.
 *
 * Nothing here may depend on another copy being the same code, the same
 * version or loaded first: the contract is the only thing the copies share.
 * (Before 0.6.0 the copies were NOT prefixed, PHP's global class table made
 * the first-loaded copy win for the whole request, and its statics were the
 * one registry. That arrangement is gone; the removed `method_exists()`
 * guard helpers and the mu-plugin loader existed only to survive it.)
 *
 * TEXT DOMAIN: every string this class renders itself (the landing page's
 * own copy) is translated under the literal placeholder domain
 * `'ops404-lib'`, never a variable. A string literal is what
 * `wp i18n make-pot` and WordPress.org's Plugin Check both require, and the
 * placeholder is not a real domain: a vendored library's own domain could
 * never have a catalogue, because catalogues are keyed to a plugin slug. The
 * placeholder is rewritten to the CONSUMING plugin's own `Text Domain`
 * header by the consumer's `bin/strauss.sh`, in the same step that writes the
 * prefixed copy into `vendor-prefixed/` (plugin-starter
 * `docs/namespace-prefixing.md`, "Text domains"), so a shipped copy speaks
 * its plugin's domain and its strings land in that plugin's `.pot`. Each copy
 * is only ever rewritten to the plugin that bundles it, so the landing page
 * still speaks the winning copy's plugin's domain, exactly as it did when
 * `parent()` captured the first caller's domain at runtime (it no longer
 * does: the `$text_domain` argument is ignored, see `parent()`).
 * `register_plugin()`'s `$label` / `$description` are supplied
 * already-resolved-or-deferred BY THE CALLING PLUGIN (see REGISTRY
 * below), so they carry no separate per-call domain of their own --
 * exactly like `Ops404\Ai\KeyStore::register_plugin()`.
 *
 * REGISTRY / LAZY LABELS: `register_plugin()` mirrors
 * `Ops404\Ai\KeyStore::register_plugin()`'s shape and rationale exactly,
 * including its lazy-resolution handling for `$label` and `$description`
 * -- either may be a plain string OR a `callable(): string`, resolved
 * ONLY when the landing page actually renders (`known_plugins()` /
 * `render()`), never at registration time. This exists for the exact
 * hazard KeyStore's own docblock documents: WordPress 6.7+ emits a
 * "translation loaded too early" notice for any `__()` call before
 * `init`, and a live migration's `display_errors`-on incident showed that
 * notice can corrupt later `header()`/redirect calls in the same request.
 * A plugin that must self-register before `init` can pass
 * `static fn() => __( 'Label', $domain )` instead of a pre-resolved
 * string, deferring the real translation lookup to render time -- always
 * well after `init`.
 *
 * LANDING PAGE / SINGLE-PLUGIN REACHABILITY: the parent's own page (the
 * callback given to `add_menu_page()`) always renders something useful --
 * an informative empty state when no plugin has registered yet,
 * otherwise a linked row per registered plugin (label, description,
 * dashicon) -- see `render()`. This is deliberately how this class
 * satisfies the design spec's "a plugin installed alone must still be
 * obvious and reachable": a single registered plugin still yields a
 * single, clearly linked row on that landing page.
 *
 * (WordPress core separately auto-inserts a same-labelled duplicate
 * top-level link as an actual sidebar SUBMENU row the first time any
 * plugin calls `add_submenu_page()` under this parent -- a cosmetic wart
 * many plugins simply live with. Reliably suppressing it would require
 * THIS class to win an `admin_menu` priority race against every
 * consuming plugin's OWN `add_submenu_page()` call -- exactly the kind of
 * registration-order dependence the design spec explicitly warns against
 * for menu POSITION, and not worth reintroducing here for a purely
 * cosmetic wrinkle that is, besides, outside `ui-kit`'s control: the
 * `add_submenu_page()` calls themselves belong to each plugin's own
 * bootstrap, never to this file.)
 */
final class Menu {

	private const PARENT_SLUG = '404ops';

	// No broader than every child needs: this is the same capability
	// `ConnectionScreen` uses for the identical class of screen (a
	// site-admin-only settings/status surface), and every 404ops plugin's
	// own admin pages already gate on it.
	private const CAPABILITY = 'manage_options';

	// Past every WordPress core item (Dashboard..Settings top out at 99,
	// itself the final core separator) so the parent never contests a
	// core slot or lands in the middle of the list -- the design spec's
	// own complaint about the CURRENT ~20-top-level-item state. A fixed
	// slug + fixed title + fixed position is also what keeps this from
	// moving between page loads: WordPress's own add_menu_page() resolves
	// a same-position collision with a deterministic hash of the slug and
	// title (wp-admin/includes/plugin.php), not registration order, so as
	// long as OUR slug/title never change, our resolved position never
	// does either, regardless of what else is active on the site.
	private const POSITION = 100;

	// The PARENT's own single sidebar icon -- unrelated to per-plugin
	// dashicons (see SUGGESTED_DASHICONS below). WordPress submenu rows
	// carry no icon of their own, so a per-plugin dashicon is only ever
	// visible on the landing page's own list, never in the sidebar.
	private const PARENT_DASHICON = 'dashicons-networking';

	/**
	 * A curated, mutually-distinct set of dashicons for `register_plugin()`
	 * callers to pick from (requirement: Agent Gate, Knowledge Base, Link
	 * Sentinel and Mail Relay currently all show `dashicons-admin-generic`
	 * because nothing coordinated the choice). Not exhaustive and not
	 * enforced -- just a shared menu so 21 plugins don't each have to
	 * invent, or grep every sibling's source to avoid colliding with,
	 * their own list.
	 *
	 * @var list<string>
	 */
	public const SUGGESTED_DASHICONS = array(
		'dashicons-shield',
		'dashicons-lock',
		'dashicons-admin-links',
		'dashicons-chart-bar',
		'dashicons-email-alt',
		'dashicons-backup',
		'dashicons-database',
		'dashicons-forms',
		'dashicons-cart',
		'dashicons-images-alt2',
		'dashicons-bell',
		'dashicons-search',
		'dashicons-clock',
		'dashicons-flag',
		'dashicons-book',
		'dashicons-megaphone',
	);

	private static bool $registered = false;

	/**
	 * Registers this copy's candidacy for the shared "404ops" parent menu on
	 * its first call, and arms its `admin_menu` listener; every later call in
	 * the same copy is a safe no-op. Whichever copy wins the election adds the
	 * ONE top-level entry (see the class docblock). Always returns the parent
	 * slug -- first call or not, winner or not -- so every caller can use the
	 * return value directly as `add_submenu_page()`'s `$parent_slug`, exactly
	 * where the design spec's own sketch calls it:
	 *
	 *     $parent = \Ops404\DataTables\Vendor\Ops404\Ui\Menu::parent( '404ops-link-sentinel' );
	 *     add_submenu_page( $parent, $title, $title, 'manage_options', '404ops-link-sentinel', $cb );
	 *
	 * (In a plugin that bundles a prefixed copy, `\Ops404\DataTables\Vendor\Ops404\Ui\Menu` is the
	 * plugin's own prefixed name for it.)
	 *
	 * @param string $text_domain Ignored since 0.6.1: this class's strings use
	 *                            the literal placeholder domain, which the
	 *                            consumer's build rewrites to its own (class
	 *                            docblock, "TEXT DOMAIN"). Kept so every
	 *                            existing call site compiles unchanged; its
	 *                            removal is a named deferral for the next
	 *                            consumer sweep.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- kept for call-site compatibility until the next consumer sweep; see the @param.
	public static function parent( string $text_domain ): string {
		if ( self::$registered ) {
			return self::PARENT_SLUG;
		}

		self::$registered = true;

		// One claim per copy (this class name is unique per copy); the
		// election itself runs in add_menu_page(), long after every plugin's
		// bootstrap has claimed.
		Contract::claim( self::class, Contract::SCHEMA, Ui::VERSION );

		// Priority 9, deliberately, not the default 10.
		//
		// WordPress builds a submenu's hook suffix at REGISTRATION time, and
		// derives the `<parent>_page_` prefix from $admin_page_hooks -- an
		// array only add_menu_page() ever writes to. So a plugin whose
		// add_submenu_page() runs BEFORE this parent is registered binds its
		// render callback to `admin_page_<slug>`, a hookname WordPress never
		// dispatches for it: the screen comes up BLANK. That is a different
		// failure from the 403 you get when the parent never registers at all,
		// and a nastier one to read.
		//
		// Every consumer registers its own admin_menu listener at the default
		// 10, so running at 9 makes the parent exist first no matter what
		// order the plugins bootstrapped in. Without this the correctness of
		// the whole fleet rests on each plugin happening to call
		// Menu::parent() before its own add_action( 'admin_menu', ... ) --
		// true today, but one refactor away from a blank screen nobody
		// connects to menu registration.
		add_action( 'admin_menu', array( self::class, 'add_menu_page' ), 9 );

		return self::PARENT_SLUG;
	}

	/**
	 * Declares a plugin for the landing page (design spec requirement:
	 * the parent's landing page must be "useful, not a stub" -- a list of
	 * what's installed, linking to each). Mirrors
	 * `Ops404\Ai\KeyStore::register_plugin()`'s shape and lazy-label
	 * handling exactly -- see the class docblock's "REGISTRY / LAZY
	 * LABELS" section. Safe to call every request (e.g. from the calling
	 * plugin's own bootstrap, alongside `parent()`); a later call for the
	 * same `$plugin_slug` from the same copy simply replaces the earlier
	 * one. The entry goes into the registry every copy shares (see
	 * `Contract::register()` for what happens when two copies write one slug).
	 *
	 * @param string                    $plugin_slug  Unique plugin
	 *                                                 identifier (e.g.
	 *                                                 `404ops-link-sentinel`).
	 * @param string|callable():string $label        Display name. A
	 *                                                 callable is resolved
	 *                                                 lazily, never by
	 *                                                 this method itself
	 *                                                 -- see the class
	 *                                                 docblock.
	 * @param string                    $submenu_slug The slug the plugin
	 *                                                 passed as its own
	 *                                                 `add_submenu_page()`
	 *                                                 `$menu_slug` (under
	 *                                                 the parent
	 *                                                 `parent()` returned)
	 *                                                 -- the landing page
	 *                                                 links here.
	 * @param string|callable():string $description  Optional one-line
	 *                                                 description shown
	 *                                                 under the label.
	 *                                                 Lazily resolved,
	 *                                                 same as `$label`.
	 * @param string                    $dashicon     Optional dashicon
	 *                                                 class for the
	 *                                                 landing-page row
	 *                                                 (e.g.
	 *                                                 `dashicons-shield`;
	 *                                                 see
	 *                                                 `SUGGESTED_DASHICONS`).
	 *                                                 Falls back to
	 *                                                 WordPress's own
	 *                                                 generic icon when
	 *                                                 omitted or blank.
	 * @param string                    $capability   Optional capability a
	 *                                                 user needs for the
	 *                                                 landing page to list
	 *                                                 this plugin's row --
	 *                                                 name the one the
	 *                                                 plugin's own
	 *                                                 `add_submenu_page()`
	 *                                                 uses. Defaults to
	 *                                                 `manage_options`.
	 */
	public static function register_plugin( string $plugin_slug, $label, string $submenu_slug, $description = '', string $dashicon = Contract::DEFAULT_DASHICON, string $capability = Contract::DEFAULT_CAPABILITY ): void {
		Contract::register( self::class, Ui::VERSION, $plugin_slug, $label, $submenu_slug, $description, $dashicon, $capability );
	}

	/**
	 * The admin hook suffix WordPress will give a page registered under the
	 * shared parent -- i.e. what `add_submenu_page()` returns, derived
	 * rather than remembered.
	 *
	 * This exists because of a silent failure that bites every plugin
	 * moving off its own top-level menu. Screens gate their asset enqueue
	 * on the hook suffix:
	 *
	 *     if ( 'toplevel_page_my-plugin' !== $hook ) { return; }
	 *
	 * The moment that page becomes a submenu, WordPress computes a
	 * different suffix, the comparison stops matching, and every
	 * stylesheet and script for that screen silently stops loading. The
	 * page still returns HTTP 200 -- it is simply unstyled and inert, so
	 * no status-code sweep, phpcs run or unit test can see it. Nineteen
	 * such hardcoded suffixes existed across twelve plugins when the
	 * shared parent was introduced.
	 *
	 * Prefer this over hardcoding, and over storing the return value of
	 * `add_submenu_page()`: it needs no state, works from any callback,
	 * and if the parent slug ever changes there is exactly one place to
	 * fix rather than nineteen.
	 *
	 *     public function assets( string $hook ): void {
	 *         if ( Menu::hook( '404ops-link-sentinel' ) !== $hook ) {
	 *             return;
	 *         }
	 *         ...
	 *     }
	 *
	 * @param string $submenu_slug The slug passed to `add_submenu_page()`.
	 */
	public static function hook( string $submenu_slug ): string {
		return self::PARENT_SLUG . '_page_' . $submenu_slug;
	}

	/**
	 * Registered plugins -- from EVERY copy, merged by the contract -- with
	 * `$label` / `$description` resolved to plain strings: the landing page's
	 * own data source, and the inspectable form tests assert against.
	 * Resolution happens HERE, on read, never in `register_plugin()` itself --
	 * see the class docblock.
	 *
	 * @return array<string,array{label:string,submenu_slug:string,description:string,dashicon:string,capability:string}>
	 */
	public static function known_plugins(): array {
		$known = array();

		foreach ( Contract::plugins() as $slug => $entry ) {
			$known[ $slug ] = array(
				'label'        => self::resolve( $entry['label'] ),
				'submenu_slug' => $entry['submenu_slug'],
				'description'  => self::resolve( $entry['description'] ),
				'dashicon'     => $entry['dashicon'],
				'capability'   => $entry['capability'],
			);
		}

		return $known;
	}

	/**
	 * @param string|callable():string $value
	 */
	private static function resolve( $value ): string {
		// is_string() is the discriminator, not is_callable(): a plain
		// string label is ALWAYS literal text, even one that happens to
		// spell a real PHP function name (is_callable('array_map') is
		// true) -- same reasoning as KeyStore::known_plugins().
		return is_string( $value ) ? $value : (string) $value();
	}

	public static function add_menu_page(): void {
		// Another copy won the election: it adds the one top-level entry and
		// renders the landing page. This copy only registered. A copy that
		// never claimed (add_menu_page() reached without parent()) is the
		// only candidate by default, as before.
		$owner = Contract::owner();
		if ( null !== $owner && self::class !== $owner ) {
			return;
		}

		// Belt and braces: something else already put a top-level "404ops"
		// entry on this request (a copy that does not speak the contract).
		// A second one would be a duplicate sidebar item, so yield.
		global $admin_page_hooks;
		if ( is_array( $admin_page_hooks ) && isset( $admin_page_hooks[ self::PARENT_SLUG ] ) ) {
			return;
		}

		$hook_suffix = add_menu_page(
			'404ops',
			'404ops',
			self::CAPABILITY,
			self::PARENT_SLUG,
			array( self::class, 'render' ),
			self::PARENT_DASHICON,
			self::POSITION
		);

		// Real WordPress core's add_menu_page() returns false when the
		// current user lacks the capability (its own docblock: "@return
		// string|false") -- same loose-falsy guard, same reasoning, as
		// ConnectionScreen::add_menu_page(): a real hook_suffix is never
		// legitimately '', and php-stubs types this narrower (string
		// only) than core's real behaviour.
		if ( ! $hook_suffix ) {
			return;
		}

		add_action(
			'admin_enqueue_scripts',
			static function ( string $current_hook ) use ( $hook_suffix ): void {
				if ( $current_hook === $hook_suffix ) {
					Ui::enqueue();
				}
			}
		);
	}

	public static function render(): void {
		echo '<div class="wrap o4o-wrap">';

		Render::header(
			__( 'Installed plugins', '404ops-data-tables' ),
			__( 'Every 404ops plugin active on this site, in one place.', '404ops-data-tables' )
		);

		self::render_plugin_list();

		echo '</div>';
	}

	private static function render_plugin_list(): void {
		// A row is for the users who can open that plugin's own screen; the
		// landing page itself already needs `manage_options`. Outside
		// WordPress (no current_user_can()) nothing is filtered.
		$known = array_filter(
			self::known_plugins(),
			static fn( array $plugin ): bool => ! function_exists( 'current_user_can' ) || current_user_can( $plugin['capability'] )
		);

		if ( array() === $known ) {
			Render::empty_state(
				__( 'No 404ops plugins have registered yet.', '404ops-data-tables' ),
				__( 'A plugin appears here once it calls Menu::register_plugin().', '404ops-data-tables' )
			);
			return;
		}

		echo '<table class="o4o-table"><thead><tr>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html( __( 'Icon', '404ops-data-tables' ) ) . '</span></th>';
		echo '<th scope="col">' . esc_html( __( 'Plugin', '404ops-data-tables' ) ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $known as $plugin ) {
			echo '<tr>';
			echo '<td><span class="dashicons ' . esc_attr( $plugin['dashicon'] ) . '" aria-hidden="true"></span></td>';
			echo '<td><a href="' . esc_url( self::plugin_url( $plugin['submenu_slug'] ) ) . '"><strong>' . esc_html( $plugin['label'] ) . '</strong></a>';
			if ( '' !== $plugin['description'] ) {
				echo '<br /><span class="description">' . esc_html( $plugin['description'] ) . '</span>';
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	private static function plugin_url( string $submenu_slug ): string {
		return admin_url( 'admin.php?page=' . $submenu_slug );
	}
}
