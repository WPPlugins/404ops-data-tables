<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's admin menu.
 *
 * `hooks()` maps each page's hook suffix to its slug so every mutation handler
 * can attach at `load-{$page_hook}` rather than inside a render callback. That
 * distinction is this estate's #1 defect class: by render time
 * `admin-header.php` has already emitted HTML, so `wp_safe_redirect()` silently
 * fails on hosts with output_buffering=Off and a file download dumps inline into
 * the admin page instead of downloading.
 *
 * `manage_options` on every screen, never varied.
 *
 * @since 0.1.0
 */
final class Menu {

	public const SLUG         = '404ops-data-tables';
	public const SLUG_NEW     = 'ops404-data-tables-new';
	public const SLUG_EDIT    = 'ops404-data-tables-edit';
	public const SLUG_LICENSE = 'ops404-data-tables-license';

	/**
	 * The "Import from TablePress" screen. Registered with `self::SLUG` as
	 * its parent -- the exact same "hidden but working" shape `SLUG_NEW`
	 * already uses (see that constant's own hook-suffix machinery below):
	 * `self::SLUG` is ITSELF a submenu of the shared "404ops" parent, and
	 * WordPress draws exactly two levels of admin menu, so a page parented to
	 * `self::SLUG` never appears in the sidebar on its own. It registers,
	 * capability-checks, and dispatches `load-{$hook}` correctly regardless;
	 * `page_nav()` below is what keeps it reachable, same as `SLUG_NEW`.
	 */
	public const SLUG_IMPORT_TABLEPRESS = 'ops404-data-tables-import-tablepress';

	/**
	 * The "Import from wpDataTables" screen (dt#23). Same hidden-but-working
	 * shape as SLUG_IMPORT_TABLEPRESS above: parented to self::SLUG, so it
	 * registers, capability-checks and dispatches `load-{$hook}` correctly
	 * and is reached through `page_nav()`, which lists it below.
	 */
	public const SLUG_IMPORT_WPDATA_TABLES = 'ops404-data-tables-import-wpdatatables';

	/**
	 * The "Import from Ninja Tables" screen. Same hidden-but-working shape
	 * as the two import slugs above: parented to self::SLUG and reached
	 * through `page_nav()`.
	 *
	 * @since 3.17.0
	 */
	public const SLUG_IMPORT_NINJA_TABLES = 'ops404-data-tables-import-ninjatables';

	/**
	 * The "Import from Visualizer" screen (dt#28). Same hidden-but-working
	 * shape as the import slugs above: parented to self::SLUG and reached
	 * through `page_nav()`.
	 *
	 * @since 3.22.0
	 */
	public const SLUG_IMPORT_VISUALIZER = 'ops404-data-tables-import-visualizer';

	/**
	 * The "Import from forms" screen (dt#22 P11): every registered
	 * form-entries source (the built-in capture-hook store, Gravity Forms
	 * while its API class is loaded, anything registered through the
	 * `ops404_dt_form_entry_sources` filter). Same hidden-but-working shape
	 * as the two import slugs above.
	 *
	 * @since 2.8.0
	 */
	public const SLUG_IMPORT_FORMS = 'ops404-data-tables-import-forms';

	/**
	 * The "Database connections" screen (dt#19 P03): manage external MySQL
	 * connections and snapshot their tables in. Same hidden-but-working
	 * shape as the two import slugs above.
	 *
	 * @since 2.6.0
	 */
	public const SLUG_DB_CONNECTORS = 'ops404-data-tables-db-connectors';

	/**
	 * The "Google Sheets" screen (dt#20 P02): store the site's Google
	 * service account and import a private spreadsheet as a snapshot table.
	 * Same hidden-but-working shape as the two import slugs above.
	 *
	 * @since 2.9.0
	 */
	public const SLUG_GOOGLE_SHEETS = 'ops404-data-tables-google-sheets';

	/**
	 * The "Join tables" screen (dt#19 P03, first slice): build a new table
	 * from two existing ones by key equality. Same hidden-but-working shape
	 * as the import slugs above; reached through `page_nav()`.
	 *
	 * @since 3.14.0
	 */
	public const SLUG_JOINS = 'ops404-data-tables-joins';

	/**
	 * The "Query builder" screen (dt#19 P03, second slice): build a read-only
	 * query over this site's own database by pointing and clicking, preview
	 * it, and store the result as a table. Same hidden-but-working shape as
	 * the join screen; reached through `page_nav()` and the Source tab.
	 *
	 * @since 3.19.0
	 */
	public const SLUG_QUERY_BUILDER = 'ops404-data-tables-query-builder';

	/**
	 * The "Table templates" screen (dt#17 / P01 slice 1): the saved-template
	 * list, the apply-preview panel and the delete confirmation. Same
	 * hidden-but-working shape as the import slugs above -- and the POST
	 * target of the editor's "Save as template" form, on purpose: a POST to
	 * the EDITOR's own screen would run `TableEditorSaveHandler::handle()`,
	 * whose `check_admin_referer()` is unconditional and would refuse it.
	 *
	 * @since 3.14.0
	 */
	public const SLUG_TEMPLATES = 'ops404-data-tables-templates';

	/**
	 * The outbound webhooks screen (dt#29, `Admin\WebhooksScreen`). Same
	 * shape as the slugs above: parented to self::SLUG and reached through
	 * page_nav().
	 */
	public const SLUG_WEBHOOKS = 'ops404-data-tables-webhooks';

	/**
	 * Reserved slugs for the Reports (full-plan Task 24) and Settings
	 * (full-plan Task 15) screens -- NEITHER is built in this free-tier v1.
	 *
	 * SLUG_LICENSE above is deliberately NOT one of these: `Admin\LicenseScreen`
	 * is a real screen that renders on both tiers, and the estate's licence
	 * channel needs it registered on a FREE site specifically -- that is where
	 * a purchased Pro add-on renders its activation form, through the
	 * `ops404_data_tables_license_info` filter this plugin calls.
	 *
	 * SLUG_REPORTS IS NOW REGISTERED: `Admin\ReportsScreen` exists as of
	 * 1.3.0 and is constructed in `Plugin::boot()`, which is exactly the
	 * condition this note set for re-adding its `add_submenu_page()` call.
	 *
	 * SLUG_SETTINGS is still NOT registered, and stays a constant only (a few
	 * tests use it as an inert "some other slug" fixture). There is no
	 * `Admin\SettingsScreen`, and a menu item with no screen behind it is a
	 * dead control -- clicking it would dispatch
	 * `ops404_data_tables_render_screen` to zero listeners and paint a blank
	 * content area under the admin chrome, worse than the "empty
	 * <table></table>" shape this codebase's control audits already hunt for,
	 * because it is not even a wrapper. Same condition applies: build the
	 * screen first.
	 */
	public const SLUG_REPORTS  = 'ops404-data-tables-reports';
	public const SLUG_SETTINGS = 'ops404-data-tables-settings';
	public const CAPABILITY    = 'manage_options';

	/**
	 * Slug => real hook suffix for NORMAL (non-null-parent) submenu screens
	 * whose hook depends on runtime state -- SLUG_NEW and SLUG_LICENSE --
	 * see hook_for()'s docblock for why this exists at all. Captured
	 * once per request, in add_menus(), from add_submenu_page()'s own return
	 * value: nothing here is ever recomputed or hardcoded.
	 *
	 * @var array<string,string>
	 */
	private static array $submenu_hooks = array();

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menus' ), 10 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'current_screen', array( $this, 'supply_hidden_screen_title' ) );
	}

	/**
	 * Gives the hidden Edit Table screen a page title, because core cannot.
	 *
	 * `wp-admin/admin-header.php` calls `get_admin_page_title()` and then
	 * `strip_tags( $title )` on the line after. For a page registered with an
	 * EMPTY parent — which is what hides SLUG_EDIT from the sidebar —
	 * `get_admin_page_parent()` returns '', so `get_admin_page_title()` takes its
	 * `empty( $parent )` branch and scans the `$menu` global: top-level entries
	 * only. A page living in `$submenu['']` is never reachable from there, no
	 * match is found, `$title` stays null, and `strip_tags( null )` raises a
	 * PHP 8.1+ deprecation. With WP_DEBUG_DISPLAY on, that prints into the admin
	 * header of the plugin's MAIN editing screen — and, because it is output,
	 * everything after it also fails with "headers already sent".
	 *
	 * Read out of core's own source after a first attempt at this went wrong:
	 * giving the page a non-empty MENU title changes nothing, because the branch
	 * core takes never looks at the submenu entry at all.
	 *
	 * `current_screen` fires in admin.php after `set_current_screen()` and before
	 * `admin-header.php` is required, so setting the global here is early enough
	 * and does not depend on a hook suffix — which this class's own docblock
	 * records as unreliable for this particular screen.
	 */
	public function supply_hidden_screen_title(): void {
		if ( ! isset( $_GET['page'] ) || self::SLUG_EDIT !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen dispatch, no state change.
			return;
		}

		if ( empty( $GLOBALS['title'] ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- $title is the documented output of get_admin_page_title(), which core assigns to this same global; this only fills it in for THIS plugin's own screen and only when core left it null. The alternative — re-parenting the page and remove_submenu_page()'ing it — would change this screen's hook suffix, which edit_screen_hook()'s docblock records as unreliable here.
			$GLOBALS['title'] = __( 'Edit Table', '404ops-data-tables' );
		}
	}

	public function add_menus(): void {
		// Was add_menu_page( ..., 'dashicons-editor-table', 30 ): this plugin
		// no longer claims a top-level sidebar slot of its own, it hangs off
		// the shared "404ops" parent with ~20 siblings. The parent is shared
		// through the kit's menu contract, not through a shared class: each
		// plugin calls its OWN prefixed copy of Menu::parent(), which is
		// idempotent and was already called for real at bootstrap by
		// Plugin::boot(); calling it here only reads the parent slug back. Page title, menu title, capability, SLUG and the
		// render callback are all unchanged, so every existing bookmark,
		// redirect target and e2e URL still resolves exactly as before.
		add_submenu_page(
			\Ops404\DataTables\Vendor\Ops404\Ui\Menu::parent( '404ops-data-tables' ),
			__( 'Data Tables', '404ops-data-tables' ),
			__( 'Data Tables', '404ops-data-tables' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render_list' )
		);

		// The two calls below are unchanged, but WordPress only ever draws
		// TWO levels of admin menu. Now that SLUG is itself a submenu, the
		// pages parented to SLUG still register, still resolve and are still
		// capability-checked -- they simply never appear in the sidebar,
		// because there is no third level to draw them on. page_nav() below
		// is what keeps them reachable; do not delete it thinking it is
		// decoration.
		add_submenu_page( self::SLUG, __( 'All Tables', '404ops-data-tables' ), __( 'All Tables', '404ops-data-tables' ), self::CAPABILITY, self::SLUG, array( $this, 'render_list' ) );
		self::remember_submenu_hook( self::SLUG_NEW, add_submenu_page( self::SLUG, __( 'Add New', '404ops-data-tables' ), __( 'Add New', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_NEW, array( $this, 'render_new' ) ) );
		self::remember_submenu_hook( self::SLUG_LICENSE, add_submenu_page( self::SLUG, __( 'License', '404ops-data-tables' ), __( 'License', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_LICENSE, array( $this, 'render_license' ) ) );
		self::remember_submenu_hook(
			self::SLUG_IMPORT_TABLEPRESS,
			add_submenu_page( self::SLUG, __( 'Import from TablePress', '404ops-data-tables' ), __( 'Import from TablePress', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_IMPORT_TABLEPRESS, array( $this, 'render_import_tablepress' ) )
		);
		self::remember_submenu_hook(
			self::SLUG_IMPORT_WPDATA_TABLES,
			add_submenu_page( self::SLUG, __( 'Import from wpDataTables', '404ops-data-tables' ), __( 'Import from wpDataTables', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_IMPORT_WPDATA_TABLES, array( $this, 'render_import_wpdatatables' ) )
		);
		self::remember_submenu_hook(
			self::SLUG_IMPORT_NINJA_TABLES,
			add_submenu_page( self::SLUG, __( 'Import from Ninja Tables', '404ops-data-tables' ), __( 'Import from Ninja Tables', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_IMPORT_NINJA_TABLES, array( $this, 'render_import_ninja_tables' ) )
		);
		self::remember_submenu_hook(
			self::SLUG_IMPORT_VISUALIZER,
			add_submenu_page( self::SLUG, __( 'Import from Visualizer', '404ops-data-tables' ), __( 'Import from Visualizer', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_IMPORT_VISUALIZER, array( $this, 'render_import_visualizer' ) )
		);
		self::remember_submenu_hook(
			self::SLUG_IMPORT_FORMS,
			add_submenu_page( self::SLUG, __( 'Import from forms', '404ops-data-tables' ), __( 'Import from forms', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_IMPORT_FORMS, array( $this, 'render_import_forms' ) )
		);
		self::remember_submenu_hook(
			self::SLUG_DB_CONNECTORS,
			add_submenu_page( self::SLUG, __( 'Database connections', '404ops-data-tables' ), __( 'Database connections', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_DB_CONNECTORS, array( $this, 'render_db_connectors' ) )
		);
		self::remember_submenu_hook(
			self::SLUG_GOOGLE_SHEETS,
			add_submenu_page( self::SLUG, __( 'Google Sheets', '404ops-data-tables' ), __( 'Google Sheets', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_GOOGLE_SHEETS, array( $this, 'render_google_sheets' ) )
		);

		self::remember_submenu_hook(
			self::SLUG_JOINS,
			add_submenu_page( self::SLUG, __( 'Join tables', '404ops-data-tables' ), __( 'Join tables', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_JOINS, array( $this, 'render_joins' ) )
		);

		self::remember_submenu_hook(
			self::SLUG_QUERY_BUILDER,
			add_submenu_page( self::SLUG, __( 'Query builder', '404ops-data-tables' ), __( 'Query builder', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_QUERY_BUILDER, array( $this, 'render_query_builder' ) )
		);

		self::remember_submenu_hook(
			self::SLUG_TEMPLATES,
			add_submenu_page( self::SLUG, __( 'Table templates', '404ops-data-tables' ), __( 'Table templates', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_TEMPLATES, array( $this, 'render_templates' ) )
		);

		self::remember_submenu_hook( self::SLUG_REPORTS, add_submenu_page( self::SLUG, __( 'Reports', '404ops-data-tables' ), __( 'Reports', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_REPORTS, array( $this, 'render_reports' ) ) );
		self::remember_submenu_hook( self::SLUG_WEBHOOKS, add_submenu_page( self::SLUG, __( 'Webhooks', '404ops-data-tables' ), __( 'Webhooks', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_WEBHOOKS, array( $this, 'render_webhooks' ) ) );

		// Settings is still deliberately NOT registered -- see
		// SLUG_SETTINGS's own docblock above. That screen is not built, and a
		// menu item with no screen behind it is a dead control.

		// The editor is reachable only from the list, so it is registered with
		// a null parent -- present and permission-checked, absent from the menu.
		// Its hook is NOT captured into $submenu_hooks: edit_screen_hook()
		// below is the correct, already-verified mechanism for this one
		// screen specifically, and capturing add_submenu_page()'s return
		// value here (admin_menu:10) does not reliably agree with it -- see
		// edit_screen_hook()'s own docblock for the empirical reasoning.
		add_submenu_page( '', __( 'Edit Table', '404ops-data-tables' ), __( 'Edit Table', '404ops-data-tables' ), self::CAPABILITY, self::SLUG_EDIT, array( $this, 'render_edit' ) );
	}

	/**
	 * @param string|false $hook_suffix add_submenu_page()'s own return value:
	 *   false only when the CURRENT user lacks $capability, in which case
	 *   WordPress denies that whole screen before any load-{$hook} could ever
	 *   fire for them -- so skipping the capture in that case is safe; no
	 *   caller ever needs this slug's hook for a user who cannot reach it.
	 */
	private static function remember_submenu_hook( string $slug, $hook_suffix ): void {
		if ( is_string( $hook_suffix ) ) {
			self::$submenu_hooks[ $slug ] = $hook_suffix;
		}
	}

	/**
	 * Enqueues this plugin's own copy of the 404ops UI kit (stylesheet and
	 * fonts served from this plugin's URL) plus its own stylesheet, and
	 * ONLY on this plugin's own screens -- gated through hooks() (the same
	 * static, authoritative hook-suffix map load-{$hook} wiring uses) rather
	 * than an unconditional enqueue, which would leak these styles onto every
	 * admin page in the install.
	 *
	 * The ENQUEUE is scoped; the CALL is not. `register()` binds this to
	 * `admin_enqueue_scripts` with no condition, so every line above the
	 * `hooks()` gate -- and everything `hooks()` itself reaches -- runs on
	 * every admin page including the Dashboard. Anything that can throw in
	 * here takes wp-admin down whole, which is why `shared_parent_hook()`
	 * exists rather than a bare `Ops404\DataTables\Vendor\Ops404\Ui\Menu::hook()` call.
	 */
	public function assets( string $hook ): void {
		if ( ! array_key_exists( $hook, self::hooks() ) ) {
			return;
		}

		\Ops404\DataTables\Vendor\Ops404\Ui\Ui::enqueue();
		if ( self::hook_for( self::SLUG_NEW ) === $hook || ( self::edit_screen_hook() === $hook && 'source' === TableEditorScreen::current_tab() ) ) {
			wp_enqueue_script( 'csv-tables-json-source', plugins_url( 'assets/js/json-source.js', OPS404_DATA_TABLES_FILE ), array( 'wp-i18n' ), OPS404_DATA_TABLES_VERSION, true );
			wp_set_script_translations( 'csv-tables-json-source', '404ops-data-tables', dirname( OPS404_DATA_TABLES_FILE ) . '/languages' );
		}

		// dt#19 P03 second slice: the visual query builder. Its own file on
		// its own screen; the markup it drives exists nowhere else.
		if ( self::hook_for( self::SLUG_QUERY_BUILDER ) === $hook ) {
			wp_enqueue_script( 'csv-tables-query-builder', plugins_url( 'assets/js/query-builder.js', OPS404_DATA_TABLES_FILE ), array( 'wp-i18n' ), OPS404_DATA_TABLES_VERSION, true );
			wp_set_script_translations( 'csv-tables-query-builder', '404ops-data-tables', dirname( OPS404_DATA_TABLES_FILE ) . '/languages' );
		}

		// dt#9: AI authoring -- the paste-anything panel on the Add New flow
		// and the "Transform with AI..." panel on the data grid. One script
		// serves both surfaces; each half no-ops when its markup is absent,
		// so the shared enqueue stays one condition on the two screens that
		// can carry either.
		if ( self::hook_for( self::SLUG_NEW ) === $hook || self::edit_screen_hook() === $hook ) {
			wp_enqueue_script( 'csv-tables-ai-authoring', plugins_url( 'assets/js/ai-authoring.js', OPS404_DATA_TABLES_FILE ), array( 'wp-i18n' ), OPS404_DATA_TABLES_VERSION, true );
			wp_set_script_translations( 'csv-tables-ai-authoring', '404ops-data-tables', dirname( OPS404_DATA_TABLES_FILE ) . '/languages' );
		}

		// plugins_url() rather than OPS404_DATA_TABLES_URL . 'assets/css/admin.css':
		// PHPStan can only auto-discover a define()'d constant when its value is a
		// literal or a magic constant (see OPS404_DATA_TABLES_VERSION/_FILE above).
		// OPS404_DATA_TABLES_URL's value is plugin_dir_url( __FILE__ ), a function
		// call, so PHPStan cannot resolve it and reports "Constant ... not found"
		// wherever it is referenced. plugins_url() is the same core mechanism
		// plugin_dir_url() is built on, keyed off OPS404_DATA_TABLES_FILE, which
		// PHPStan already resolves fine.
		// The dependency is the kit copy's OWN handle (`Ui::handle()`), never a
		// literal: the old shared `404ops-ui` handle no longer exists, and
		// WordPress refuses to print a stylesheet whose dependency is not
		// registered -- this sheet would vanish with HTTP 200.
		wp_enqueue_style(
			'csv-tables-admin',
			plugins_url( 'assets/css/admin.css', OPS404_DATA_TABLES_FILE ),
			array( \Ops404\DataTables\Vendor\Ops404\Ui\Ui::handle() ),
			OPS404_DATA_TABLES_VERSION
		);

		// Deviation from task-7-brief.md (documented in task-7-report.md):
		// that task's Step 8 creates assets/js/editor.js but no step ever
		// enqueues it, so the whole data grid -- add row, add column, find &
		// replace, inline cell edit, delete selected -- is inert on a real
		// page load despite Ajax\GridController working correctly when hit
		// directly. Scoped to the editor screen's own hook specifically,
		// unlike the stylesheet above: the grid markup only ever exists
		// there, and editor.js's own init() already no-ops when
		// .ops404-dt-grid is absent, but there is still no reason to ship the
		// file to every other plugin screen.
		if ( self::edit_screen_hook() === $hook ) {
			if ( 'query' === TableEditorScreen::current_tab() ) {
				wp_enqueue_script(
					'csv-tables-query-preview',
					plugins_url( 'assets/js/query-preview.js', OPS404_DATA_TABLES_FILE ),
					array( 'wp-i18n' ),
					OPS404_DATA_TABLES_VERSION,
					true
				);
				wp_set_script_translations( 'csv-tables-query-preview', '404ops-data-tables', dirname( OPS404_DATA_TABLES_FILE ) . '/languages' );
			}
			// Rich detail templates: the Display tab's insert chips and live
			// preview. Its own file and its own tab condition, like the query
			// preview above -- the markup it drives only exists on this tab.
			if ( 'display' === TableEditorScreen::current_tab() ) {
				wp_enqueue_script(
					'csv-tables-detail-template',
					plugins_url( 'assets/js/detail-template.js', OPS404_DATA_TABLES_FILE ),
					array(),
					OPS404_DATA_TABLES_VERSION,
					true
				);
				// The preview pane renders the visitor's markup, so it gets
				// the visitor's stylesheet: the o4dt-tpl-* layout classes,
				// the child section and the heading read as they will on
				// the page. Every rule in it is scoped to front-end class
				// names (o4dt-*) the admin screens never use.
				wp_enqueue_style(
					'csv-tables-detail-preview',
					plugins_url( 'assets/css/table.css', OPS404_DATA_TABLES_FILE ),
					array(),
					OPS404_DATA_TABLES_VERSION
				);
			}
			wp_enqueue_script(
				'csv-tables-editor',
				plugins_url( 'assets/js/editor.js', OPS404_DATA_TABLES_FILE ),
				array( 'wp-i18n' ),
				OPS404_DATA_TABLES_VERSION,
				true
			);
			// editor.js asks the user to confirm a destructive delete. Without
			// wp-i18n and this call, that sentence -- the last thing shown
			// before rows are destroyed -- can only ever be English.
			wp_set_script_translations(
				'csv-tables-editor',
				'404ops-data-tables',
				dirname( OPS404_DATA_TABLES_FILE ) . '/languages'
			);
		}
	}

	/**
	 * Each screen's render callback is a thin dispatcher: the screen classes
	 * register their own `load-{$hook}` handlers and render through these.
	 */
	public function render_list(): void {
		if ( is_multisite() && current_user_can( self::CAPABILITY ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'On multisite, the Free and Pro uninstall scripts require approval from a removal handler configured by your host. Ask your host to coordinate removal across all sites, apply each site\'s cleanup choice to its own data, and review ownership of shared uploads and legacy user metadata. Older versions and tools that skip uninstall can still remove shared plugin files.', '404ops-data-tables' ) . '</p></div>';
		}
		do_action( 'ops404_data_tables_render_screen', self::SLUG );
	}

	public function render_new(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_NEW );
	}

	public function render_import_tablepress(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_IMPORT_TABLEPRESS );
	}

	public function render_import_wpdatatables(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_IMPORT_WPDATA_TABLES );
	}

	public function render_import_ninja_tables(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_IMPORT_NINJA_TABLES );
	}

	public function render_import_visualizer(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_IMPORT_VISUALIZER );
	}

	public function render_import_forms(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_IMPORT_FORMS );
	}

	public function render_db_connectors(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_DB_CONNECTORS );
	}

	public function render_google_sheets(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_GOOGLE_SHEETS );
	}

	public function render_joins(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_JOINS );
	}

	public function render_query_builder(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_QUERY_BUILDER );
	}

	public function render_templates(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_TEMPLATES );
	}

	public function render_edit(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_EDIT );
	}

	public function render_license(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_LICENSE );
	}

	public function render_reports(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_REPORTS );
	}

	public function render_webhooks(): void {
		do_action( 'ops404_data_tables_render_screen', self::SLUG_WEBHOOKS );
	}

	/**
	 * @param array<string,string|int> $args
	 */
	public static function page_url( string $slug, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Hook suffix => slug.
	 *
	 * SLUG's own suffix WAS `toplevel_page_{slug}`, which held unconditionally
	 * while `add_menu_page()` registered it: core resolved it from
	 * `$admin_page_hooks[$slug]`, which that function sets to `'toplevel'` for
	 * the exact slug it was just called with. That stopped being true the
	 * moment this page became a submenu of the shared "404ops" parent -- core
	 * now resolves it from `$admin_page_hooks['404ops']` instead, giving
	 * `404ops_page_{slug}`. Nothing about that failure is visible: the page
	 * still returns HTTP 200, it just loads no CSS and no JS, because
	 * `assets()` gates on this map. `shared_parent_hook()` is where that
	 * suffix comes from, and the only place in this plugin that answers the
	 * question -- so if the shared parent ever moves there is one place to fix
	 * here, and MenuTest fails against real WordPress the moment it does.
	 *
	 * A NORMAL submenu's suffix (self::SLUG_NEW, the only one of these this
	 * plugin registers -- see SLUG_REPORTS/SLUG_SETTINGS's own docblock) is
	 * `{prefix}_page_{slug}`, where `{prefix}` is `sanitize_title()` of the
	 * TOP-LEVEL MENU'S TITLE ("Data Tables" -> "data-tables") -- NOT
	 * `self::SLUG` ("404ops-data-tables"). The two happen to differ in this
	 * plugin, which is what made `self::SLUG . '_page_' . $slug` look
	 * plausible and be silently wrong: `load-{that string}` never fires, and
	 * Task 7's audit found it dead on a real install (see task-7-report.md
	 * and hook_for()'s docblock). It comes from `hook_for()`, which reads
	 * WordPress's own captured answer instead.
	 *
	 * SLUG_EDIT is neither of the above: see edit_screen_hook()'s docblock.
	 *
	 * @return array<string,string>
	 */
	public static function hooks(): array {
		return array(
			self::shared_parent_hook( self::SLUG )         => self::SLUG,
			self::hook_for( self::SLUG_NEW )               => self::SLUG_NEW,
			self::hook_for( self::SLUG_LICENSE )           => self::SLUG_LICENSE,
			self::hook_for( self::SLUG_IMPORT_TABLEPRESS ) => self::SLUG_IMPORT_TABLEPRESS,
			self::hook_for( self::SLUG_IMPORT_WPDATA_TABLES ) => self::SLUG_IMPORT_WPDATA_TABLES,
			self::hook_for( self::SLUG_IMPORT_NINJA_TABLES ) => self::SLUG_IMPORT_NINJA_TABLES,
			self::hook_for( self::SLUG_IMPORT_VISUALIZER ) => self::SLUG_IMPORT_VISUALIZER,
			self::hook_for( self::SLUG_IMPORT_FORMS )      => self::SLUG_IMPORT_FORMS,
			self::hook_for( self::SLUG_DB_CONNECTORS )     => self::SLUG_DB_CONNECTORS,
			self::hook_for( self::SLUG_GOOGLE_SHEETS )     => self::SLUG_GOOGLE_SHEETS,
			self::hook_for( self::SLUG_JOINS )             => self::SLUG_JOINS,
			self::hook_for( self::SLUG_QUERY_BUILDER )     => self::SLUG_QUERY_BUILDER,
			self::hook_for( self::SLUG_REPORTS )           => self::SLUG_REPORTS,
			self::hook_for( self::SLUG_TEMPLATES )         => self::SLUG_TEMPLATES,
			self::edit_screen_hook()                       => self::SLUG_EDIT,
		);
	}

	/**
	 * The hook suffix WordPress mints for a page hung off the SHARED "404ops"
	 * parent -- self::SLUG, the only one of this plugin's screens parented
	 * there. The single entry point for that question: `hooks()` (and so
	 * `assets()`) and `TableActions::attach()` both come through here.
	 *
	 * It is this plugin's own bundled copy of `Menu::hook()`'s answer
	 * (`Ops404\DataTables\Vendor\Ops404\Ui\Menu`, vendor-prefixed/):
	 * WordPress builds a submenu's suffix as `$admin_page_hooks[$parent] .
	 * '_page_' . $slug`, and the kit's `add_menu_page()` call fixes that entry,
	 * so the result is `404ops_page_404ops-data-tables`. MenuTest pins it against core's
	 * own `get_plugin_page_hookname()`.
	 *
	 * Getting it wrong is invisible: `assets()` would stop enqueueing on the
	 * tables list (HTTP 200, no stylesheet, no scripts), and
	 * `TableActions::attach()` would bind a `load-` hook nothing dispatches,
	 * silently killing delete, duplicate and both exports.
	 *
	 * Do NOT reuse this for self::SLUG_NEW or self::SLUG_EDIT. Those hang off
	 * self::SLUG, which is ITSELF a submenu, so `$admin_page_hooks` has no
	 * entry for it and core falls through to its default page type: they get
	 * `admin_page_{slug}`, NOT `404ops_page_{slug}` -- verified against
	 * `get_plugin_page_hookname()` for the exact menu shape `add_menus()`
	 * registers. `hook_for()` and `edit_screen_hook()` are their correct
	 * sources, and neither touches the kit.
	 */
	public static function shared_parent_hook( string $slug ): string {
		return \Ops404\DataTables\Vendor\Ops404\Ui\Menu::hook( $slug );
	}

	/**
	 * This plugin's own cross-page navigation, rendered on every screen that
	 * has a header to hang it under.
	 *
	 * It exists because WordPress draws exactly TWO levels of admin menu.
	 * With SLUG now a submenu of the shared "404ops" parent, everything
	 * `add_menus()` parents to SLUG is registered and reachable but invisible
	 * in the sidebar -- so without this, "Add New", this plugin's entire
	 * onboarding flow, could only be reached by typing its URL.
	 *
	 * `Ops404\DataTables\Vendor\Ops404\Ui\Render::page_nav()` and NOT `Render::tabs()`: tabs() only
	 * flips a `tab` query arg on the page you are already on, which is what
	 * TableEditorScreen wants and this does not.
	 *
	 * SLUG_EDIT is deliberately absent. It is registered with an EMPTY parent
	 * (see `add_menus()`) precisely so it stays out of navigation, and it is
	 * entered from a row in the tables list.
	 *
	 * SLUG_REPORTS IS PRESENT. This docblock used to say it was absent because
	 * "neither screen exists", which was wrong about Reports -- `add_menus()`
	 * registers it -- and being wrong here is what kept it out of the nav, and
	 * therefore out of wp-admin entirely, since a page parented to SLUG is
	 * reachable by nothing else. SLUG_SETTINGS genuinely does not exist.
	 * EveryRegisteredPageIsReachableTest now derives both lists from the
	 * source, so a claim like the old one cannot outlive the code again.
	 *
	 * @param string $active The slug of the screen currently rendering.
	 */
	public static function page_nav( string $active ): void {
		// SLUG_IMPORT_TABLEPRESS is always offered, same as every other entry
		// here -- deliberately NOT conditioned on
		// Import\TablePressSource::is_available(). An earlier version of this
		// method made that a live get_option() read, which is wrong on two
		// counts: it puts a database read on every admin screen's nav render
		// (this method is called unconditionally by every screen that draws
		// the nav), and it makes page_nav() -- which PageNavTest deliberately
		// exercises against a bare Brain-Monkey-mocked environment with NO
		// WordPress and NO database -- reach for a WordPress function it does
		// not stub. The
		// import screen itself already renders a clear "no TablePress data
		// found" message when there is nothing to import (see
		// Admin\TablePressImportScreen::render()); a visible-but-empty nav
		// entry on a site that never ran TablePress is a far smaller cost
		// than either of those two problems.
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::page_nav(
			array(
				self::SLUG                      => __( 'All Tables', '404ops-data-tables' ),
				self::SLUG_NEW                  => __( 'Add New', '404ops-data-tables' ),
				// Reports was registered but absent from this row, and this row
				// is the ONLY thing that makes a page parented to SLUG
				// reachable -- see add_menus()'s own comment on WordPress
				// drawing exactly two menu levels. Registered, resolving, and
				// linked from nowhere in wp-admin: the usage figures existed
				// and no one could get to them without typing the slug.
				self::SLUG_REPORTS              => __( 'Reports', '404ops-data-tables' ),
				// Table templates (dt#17 / P01): registered under SLUG, so
				// this row is the only thing that makes the list, the apply
				// preview and the delete confirmation reachable.
				self::SLUG_TEMPLATES            => __( 'Table templates', '404ops-data-tables' ),
				self::SLUG_LICENSE              => __( 'License', '404ops-data-tables' ),
				self::SLUG_IMPORT_TABLEPRESS    => __( 'Import from TablePress', '404ops-data-tables' ),
				self::SLUG_IMPORT_WPDATA_TABLES => __( 'Import from wpDataTables', '404ops-data-tables' ),
				self::SLUG_IMPORT_NINJA_TABLES  => __( 'Import from Ninja Tables', '404ops-data-tables' ),
				self::SLUG_IMPORT_VISUALIZER    => __( 'Import from Visualizer', '404ops-data-tables' ),
				self::SLUG_IMPORT_FORMS         => __( 'Import from forms', '404ops-data-tables' ),
				self::SLUG_DB_CONNECTORS        => __( 'Database connections', '404ops-data-tables' ),
				// The nav label carries the mechanism, not just the name: a
				// bare "Google Sheets" is the sentence customers read as
				// "connect my account" -- this screen reads a PRIVATE sheet
				// through a stored service account, and the label says so.
				self::SLUG_GOOGLE_SHEETS        => __( 'Google Sheets (service account)', '404ops-data-tables' ),
				// A join reads two tables ALREADY imported here and writes a
				// third: the label says so, because "Join" alone reads as a
				// database query builder, which this is not.
				self::SLUG_JOINS                => __( 'Join tables', '404ops-data-tables' ),
				// The builder queries THIS SITE'S database (never an external
				// one -- that is "Database connections"), and the label says so.
				self::SLUG_QUERY_BUILDER        => __( 'Query builder (site database)', '404ops-data-tables' ),
				// dt#29: where table changes are announced to other systems.
				self::SLUG_WEBHOOKS             => __( 'Webhooks', '404ops-data-tables' ),
			),
			$active,
			'csv-tables-page-nav'
		);
	}

	/**
	 * The real hook suffix for a NORMAL (non-null-parent) submenu screen --
	 * self::SLUG_NEW and self::SLUG_LICENSE -- for `load-{$hook}` binding
	 * and `admin_enqueue_scripts` gating.
	 *
	 * Task 7's audit (task-7-report.md) found `ImportScreen::attach()` bound
	 * `'load-' . self::SLUG . '_page_' . self::SLUG_NEW` -- a hardcoded guess
	 * that assumes a submenu's hook prefix is the PARENT'S SLUG. It is not:
	 * WordPress core keys it off `sanitize_title()` of the top-level menu's
	 * TITLE ("Data Tables" -> "data-tables"), set once by `add_menu_page()`
	 * into `$admin_page_hooks[self::SLUG]` and read back by
	 * `get_plugin_page_hookname()` for every submenu of that parent. Title
	 * and slug differ here, so the guess produced a hook nothing ever fires:
	 * the CSV import path -- this plugin's primary onboarding flow -- silently
	 * did nothing on a real install. Confirmed live: `admin.css` loaded on
	 * the toplevel and Editor pages (both correct) but not Import (using the
	 * same wrong guess via `hooks()`, before this fix).
	 *
	 * Rather than recompute that prefix (which would just be a different
	 * guess, and the docblock above shows how easily "obviously correct"
	 * ones go wrong), this reads it from WordPress's OWN answer: every
	 * `add_submenu_page()` call in `add_menus()` (`admin_menu:10`) returns
	 * its real hook suffix, captured into `self::$submenu_hooks` the instant
	 * it is minted. Nothing here is ever recomputed or hardcoded. Reliable
	 * for any caller running at `admin_menu` priority 11 or later, or on
	 * `admin_enqueue_scripts` / `load-{$hook}` -- all of which run strictly
	 * after `add_menus()` in the SAME request.
	 *
	 * Returns '' if `add_menus()` has not run yet in this request (or the
	 * current user cannot access $slug at all -- see
	 * remember_submenu_hook()'s docblock) -- never a plausible-looking wrong
	 * guess a caller could mistake for a real hook.
	 */
	public static function hook_for( string $slug ): string {
		return self::$submenu_hooks[ $slug ] ?? '';
	}

	/**
	 * The editor's real hook suffix, for `load-{$hook}` and
	 * `admin_enqueue_scripts` gating.
	 *
	 * Found while building Task 7's save handler (documented in
	 * task-7-report.md): a NULL-parent `add_submenu_page()` page does NOT
	 * follow the standard `{parent}_page_{slug}` pattern the other four
	 * screens use. `get_plugin_page_hookname( $slug, '' )`'s own resolution
	 * is CONTEXT-DEPENDENT -- verified empirically by capturing
	 * `add_submenu_page()`'s real return value across two different current
	 * requests: visiting a DIFFERENT plugin screen while SLUG_EDIT is merely
	 * being registered resolves to `data-tables_page_csv-tables-edit`
	 * (truncated parent, and still wrong), while visiting the editor page
	 * ITSELF resolves to `admin_page_csv-tables-edit`. Only the
	 * second case is ever operationally reachable: `load-{$hook}` and
	 * `admin_enqueue_scripts`' `$hook` argument are both computed by
	 * WordPress within THAT SAME editor-page request, using the same global
	 * state this method reads -- so calling this at any point during that
	 * request (this class's own `admin_menu:11`, or later) reliably agrees
	 * with what core resolves. A hardcoded `self::SLUG . '_page_' .
	 * self::SLUG_EDIT` string -- the pattern the other four screens use --
	 * never matches either real value; the original task-7-brief.md
	 * reference body for `TableEditorSaveHandler::attach()` carried exactly
	 * that string, which silently left `load-{$hook}` with nothing
	 * listening. Caught by `bin/http-gate.sh`, not by any PHPUnit test: no
	 * test in this plugin dispatches through a REAL `wp-admin/admin.php`
	 * request, and the two integration tests that DID reference this hook
	 * name directly (a boot-chain test's `has_action()` check, and a
	 * `Menu::assets()` test) originally built the same wrong string by hand,
	 * so they agreed with the bug instead of catching it -- see
	 * task-7-report.md.
	 */
	public static function edit_screen_hook(): string {
		return get_plugin_page_hookname( self::SLUG_EDIT, '' );
	}
}
