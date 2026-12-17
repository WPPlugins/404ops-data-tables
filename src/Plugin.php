<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables;

defined( 'ABSPATH' ) || exit;

/**
 * Central wiring. Idempotent.
 *
 * @since 0.1.0
 */
final class Plugin {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		Automation\ReadStatus::register();

		$catalog_loader = dirname( OPS404_DATA_TABLES_FILE ) . '/languages/bundled.php';
		if ( is_file( $catalog_loader ) ) {
			require_once $catalog_loader;
		}

		// Called DIRECTLY, NOT via add_action( 'plugins_loaded', ... ).
		//
		// boot() is itself a plugins_loaded:10 callback, and
		// WP_Hook::apply_filters() iterates a by-value snapshot of
		// $callbacks[$priority] taken BEFORE dispatch. A callback added to the
		// hook currently running, at the same priority, is silently dropped --
		// and plugins_loaded fires once per request, so there is no second
		// chance. The failure is invisible on a fresh install, because
		// register_activation_hook() still creates the tables; it bites only
		// when an ALREADY-ACTIVE site needs to migrate. This exact mistake
		// shipped a Critical in a sibling plugin.
		Database\Schema::register();
		add_action( 'init', array( Export\DocxTemplates::class, 'migrate' ) );

		// Unconditional, UNLIKE the is_admin()-gated block below: this is the
		// one nopriv-capable AJAX action in the plugin (Frontend\UsageTracker,
		// Task 9), and it must be reachable from a plain front-end page load's
		// beacon POST to admin-ajax.php. Placing it inside is_admin() would
		// still work in practice today -- admin-ajax.php always defines
		// WP_ADMIN, so is_admin() is true there even for an anonymous
		// request -- but that is a non-obvious WordPress quirk to lean on for
		// a feature whose whole point is to work for a logged-out visitor.
		// Ajax\GridController below is deliberately different: it registers
		// wp_ajax_ ONLY, never nopriv, so nesting it inside is_admin() is
		// exactly right for what it is.
		//
		// Wired NOW rather than deferred to Task 10, unlike Frontend\Assets
		// (see task-8-report.md's own deviation note): T8 already emits
		// data-usage-nonce unconditionally in Renderer::wrapper_attributes(),
		// so the moment ANY code renders a table -- which will not exist
		// until Task 10's Shortcode/Block ships, but the wiring itself costs
		// nothing before then -- table.js's beacon() must have a real
		// handler to call, or usage tracking is dead on arrival exactly the
		// way task-9-brief.md's own motivating bug describes.
		//
		// Task 10 confirmed this note before adding Assets/Shortcode/Block/
		// EmbedIndex below, and deliberately did NOT register UsageTracker a
		// second time here: task-10-brief.md's OWN pinned Step 5 snippet
		// still contains a `( new Frontend\UsageTracker() )->register();`
		// line, written before Task 9 existed. That line is dead weight now
		// -- registering it twice would call handle() twice per request,
		// DOUBLE-COUNTING every render and interaction. See task-10-report.md.
		( new Frontend\UsageTracker() )->register();

		// WordPress exposes suggested text under Settings -> Privacy. Tables
		// can contain personal data chosen by the site owner, optional source
		// and AI features can send selected data to services the owner
		// configures, and visitor editing can use a signed email cookie. Make
		// those facts available where a site owner writes their own policy.
		Support\PrivacyPolicy::register();

		// Also unconditional, for the same reason UsageTracker is: an
		// ordinary front-end page load needs the [ops404_dt_table] shortcode and
		// the ops404/data-table block to work, and a post save that adds or
		// removes an embed can happen through the REST API (the block
		// editor's own save path), where is_admin() is false. None of
		// Shortcode, Block, or EmbedIndex depend on anything in the
		// is_admin() block below, so constructing them first is safe.
		//
		// Frontend\Assets is wired HERE rather than by Task 8 itself -- see
		// that task's own deviation note: nothing called Renderer::render()
		// from a real request until Shortcode/Block existed, so registering
		// Assets any earlier would have enqueued nothing a visitor could
		// ever trigger. $tables/$rows/$renderer are shared with the
		// is_admin() block below (TableRepository/RowRepository hold no
		// per-instance state -- every read hits $wpdb directly -- so reusing
		// one instance across the whole request is exactly as correct as
		// building a fresh one per consumer, and one fewer object per
		// request).
		$tables   = new Data\TableRepository();
		$rows     = new Data\RowRepository();
		$renderer = new Frontend\Renderer( $tables, $rows );

		( new Frontend\Assets() )->register();
		( new Frontend\Shortcode( $renderer, $tables ) )->register();
		( new Frontend\Block( $renderer ) )->register();
		( new Frontend\EmbedIndex() )->register();

		// Also unconditional, and for the same reason: a front-end page can
		// still carry an OLD `[table id="…" /]` Shortcode or
		// `tablepress/table` block from before a TablePress migration, and it
		// must keep rendering the moment TablePress is deactivated -- which
		// can happen on any request, not just an admin one. The shim itself
		// is a no-op for as long as TablePress stays active (see its own
		// docblock), so constructing it here costs nothing on a site that
		// still has TablePress running side by side.
		( new Compat\TablePressShim( $renderer, $tables ) )->register();
		// dt#28: `[visualizer id=N]` for MIGRATED charts once Visualizer is
		// deactivated -- off until the owner turns it on, see the class.
		( new Compat\VisualizerShim( $renderer, $tables ) )->register();

		// Also unconditional: `rest_api_init` fires on a REST request, which
		// is not an admin request (`is_admin()` is false for
		// `wp-json/...`), so this has to sit out here with Shortcode/Block
		// above rather than in the is_admin() block below -- the same reason
		// UsageTracker and the front-end trio above are both out here too.
		// Read-only by design; see Rest\TablesController's own docblock for
		// why it does not also cover writes.
		( new Rest\TablesController( $tables, $rows ) )->register();
		( new Rest\QueryController( new Data\QueryService() ) )->register();
		// dt#19 P03 second slice: the visual query builder's routes. Every
		// one is `Menu::CAPABILITY`-gated (and the service re-checks it);
		// the client sends a structured definition, never SQL.
		( new Rest\QueryBuilderController( new Sync\SiteQuerySourceService( new Import\Importer( $tables, $rows ), $tables ), $tables ) )->register();

		// The page route checks the table’s public paging mode before reading rows.
		( new Frontend\PageController() )->register();
		// dt#29: per-user private saved views. Logged-in only, per-table
		// opt-in, the boundary enforced inside the handlers before any
		// body is read -- see Frontend\PrivateViewsController.
		( new Frontend\PrivateViewsController( $tables ) )->register();

		// Parent-child linked tables (dt#8 / P08), both halves unconditional
		// for the same reasons the REST siblings above are:
		//
		// - ChildTables answers the EXISTING `ops404_data_tables_row_detail`
		//   filter, appending the linked child section to a row's drawer --
		//   client-mode pages bake it into the initial render. The listener
		//   self-gates twice (a settings read for every table with no link,
		//   a live resolution for every table with one), so an unlinked
		//   table renders its pre-P08 markup byte for byte.
		// - ChildTablesController is the server-mode expansion fetch, gated
		//   on the render-mode seam exactly like PageController above:
		//   client-mode and managed tables cannot serve rows through it.
		( new Frontend\ChildTables() )->register();
		// Rich detail templates (dt#8 / P08, first slice): the body-template
		// listener between Pro's drawer (10) and ChildTables (20). Free-tier
		// and unconditional like ChildTables; a table with no template pays
		// one array read per row and renders its pre-feature bytes.
		( new Frontend\DetailTemplate() )->register();
		( new Frontend\ChildTablesController() )->register();

		// The dedicated full-view render (dt#8 remainder / P08):
		// ?ops404_dt_detail={table}:{row} serves ONE parent row's rich
		// detail on its own page -- the same row-detail filter the inline
		// drawer bakes, the same permission classes, noindex both ways,
		// and only for a table whose detail destination opted into a page
		// (`both`). Registered unconditionally like the surfaces above: it
		// self-gates on the query var (absent on every request that never
		// asked) and then on the destination before composing any markup.
		( new Frontend\DetailPageController() )->register();

		// The public-safe write surface (dt#5 foundation). Registered
		// unconditionally for the same reason its REST siblings are: the
		// boundary -- table exists, is not a managed view, has per-table
		// editing ENABLED (default OFF), and the visitor has a verified
		// identity -- is enforced inside the handler before any parameter is
		// parsed, so an ordinary install gets 403/404 answers and nothing
		// writes. The editing UI itself is a later slice; this is the
		// authorization + write + revision + audit foundation it builds on.
		( new Frontend\EditController() )->register();

		// dt#29: the visitor "Ask about this table" -- a per-table opt-in
		// (default OFF) that spends the site owner's own AI key, so its
		// public route self-gates before parsing anything (opt-in, AI
		// connection, table kind) and rate-limits every question
		// (Ai\VisitorAsk). Unconditional like the routes above: the form
		// renders on front-end pages and the route is a wp-json request.
		( new Frontend\VisitorAskController() )->register();
		( new Frontend\VisitorAskWidget() )->register();

		// dt#29: outbound webhooks. The delivery cron callback and the change
		// feed are registered unconditionally -- table writes and WP-Cron
		// both happen on non-admin requests -- and the feed listens to
		// nothing unless an endpoint is active (one autoloaded option read).
		( new Webhooks\Deliverer() )->register();
		( new Webhooks\ChangeFeed( $tables, $rows ) )->register();

		// Form entries (dt#22 P11): the capture listener for the public
		// `ops404_dt_form_entry` action, feeding the built-in entries store
		// (`FormEntries\EntryStore`). Unconditional, exactly like the
		// surfaces above: form submissions arrive on FRONT-END requests (a
		// glue snippet hangs the action off a form plugin's submission hook),
		// so nesting it inside is_admin() would starve the store of exactly
		// the writes it exists for. The listener refuses bad input via
		// _doing_it_wrong() rather than throwing -- it runs inside other
		// code's request flow -- and writes only to this plugin's own
		// ops404_dt_form_entries table.
		( new FormEntries\EntryStore() )->register();

		// The end-visitor email-verification flow (P06 !101, dt#17
		// completion): the first free listener for
		// `ops404_data_tables_verified_email` (EditPolicy's seam), the
		// `[ops404_dt_verify_email]` form, and the two admin-post handlers
		// that mint and confirm one-time links. Unconditional like the
		// surfaces above -- the form renders on front-end pages (is_admin()
		// false) and admin-post.php form posts arrive from logged-out
		// visitors, and the whole flow self-gates anyway: it answers only
		// what EditPolicy's seam already accepts, one verified cookie at a
		// time.
		( new Frontend\EmailVerificationController() )->register();

		// Built here and shared, not registered: the free tier can SYNC, it
		// just cannot do it on a timer. "Sync now" (Admin\TableActions) runs
		// this on demand; the add-on's `Pro\Sync\Scheduler` runs the very
		// same object from cron. One runner for both paths is deliberate -- a
		// manual sync that behaved differently from the scheduled one is how
		// a feature passes every hands-on test and fails every night.
		//
		// Constructed unconditionally, including on front-end requests,
		// because WP-Cron fires with `is_admin()` false: the add-on's
		// scheduler needs this object on exactly the requests the admin block
		// below skips.
		$importer    = new Import\Importer( $tables, $rows );
		$sync_runner = new Sync\SyncRunner(
			$tables,
			$importer,
			new Data\SyncLogRepository(),
			new Import\TablePressSource()
		);

		// dt#18 (P02): the retained-source store and the refresh service it
		// backs. One store instance per request; "Refresh source"
		// (Admin\TableActions) and the JSON file-source refresh share it, so
		// both re-read the same private copies under the same rules.
		$source_store = new Sync\SourceFileStore();
		$refresher    = new Sync\FileRefreshService(
			$tables,
			$rows,
			$importer,
			$source_store,
			new Sync\JsonSourceService( $importer, $tables, $source_store )
		);

		// #12: unregistered-looking placement is the point -- this must
		// exist on cron requests (is_admin() false) for the failure email,
		// and the notice half self-gates on the admin inside register().
		( new Sync\SyncHealth( $tables ) )->register();

		// dt#18 follow-up: the scheduled auto-refresh timer. Registered
		// unconditionally for the same reason SyncHealth is -- WP-Cron fires
		// with is_admin() false, so the event's own listener has to exist on
		// exactly the requests the admin block below skips. The event runs
		// the SAME $refresher instance the tables list' "Refresh source"
		// action runs (see its construction above): one refresh path, two
		// triggers. `init` (inside register()) keeps the single event
		// scheduled; the activation hook schedules it too, in 404ops-data-tables.php.
		( new Sync\AutoRefresh( $tables, $refresher ) )->register();

		// dt#6 (P13): the authenticated automation surface — create /
		// configuration / refresh triggers / diagnostics over REST, running
		// the SAME objects the admin screens run ($importer, $sync_runner,
		// $refresher are shared above on purpose: a REST-triggered sync that
		// behaved differently from a screen-triggered one is exactly the
		// divergence this boot chain refuses to create). Registered
		// unconditionally like the REST siblings at the top of boot(): a
		// wp-json request is not an admin request. The connector pieces are
		// free-tier code (the DbConnectorScreen is free) and touch nothing
		// until a route actually runs a re-snapshot.
		$db_automation_connections = new DbConnector\Connections();
		( new Rest\AutomationController(
			$tables,
			$importer,
			$sync_runner,
			$refresher,
			$db_automation_connections,
			new DbConnector\DriverFactory( $db_automation_connections ),
			new DbConnector\SnapshotImporter( $tables, $importer, new DbConnector\DriverFactory( $db_automation_connections ) )
		) )->register();

		// dt#29: template apply over REST (list, dry-run preview, apply
		// behind the revision CAS) -- the SAME applier the templates
		// screen runs, built on the same repositories. Capability-gated on
		// every route; see Rest\TemplatesController.
		( new Rest\TemplatesController( $tables, new Data\TemplateApplier( $tables, new Data\TemplateRepository(), $rows ) ) )->register();

		// Tools for AI agents through Agent Gate (its extension API): three
		// reads and three approval-queued writes, declared on Agent Gate's
		// registration action -- which only fires when Agent Gate is active,
		// so on every other install this costs one add_action(). The writes
		// run the SAME $sync_runner and $refresher the screens and the REST
		// automation surface run. See Agent\AgentTools and docs/agent-tools.md.
		$agent_writer = new Agent\RowWriter( $tables, $rows, $sync_runner, $refresher );
		( new Agent\AgentTools( new Agent\RowReader( $tables, $rows, $agent_writer ), $agent_writer ) )->register();

		if ( is_admin() ) {
			// Claimed HERE, at bootstrap, and NEVER from inside an
			// `admin_menu` callback. Ops404\DataTables\Vendor\Ops404\Ui\Menu::parent() registers its
			// OWN `admin_menu` listener at priority 10, and WP_Hook's
			// dispatch loop iterates a by-value copy of $callbacks[10] taken
			// before it starts -- so a listener added at priority 10 while
			// priority 10 is already running is silently dropped, exactly
			// like the plugins_loaded hazard Schema::register() documents
			// above. The shared parent would then never register, this
			// plugin's page would be an orphan submenu reachable only by
			// URL, and the parent's own landing page would 403. It reads
			// like a capability bug and is not one.
			\Ops404\DataTables\Vendor\Ops404\Ui\Menu::parent( '404ops-data-tables' );

			// $label and $description are passed LAZILY (`static fn():
			// string => __( ... )`), which is the shape the kit's own `Menu`
			// docblock prescribes for a plugin that self-registers before
			// `init`: boot() runs at plugins_loaded, and WordPress 6.7+
			// raises a "translation loading was triggered too early"
			// _doing_it_wrong() for any __() call made before `init` once a
			// real translation file exists for the domain. The kit resolves
			// both only when the shared landing page actually renders, which
			// is always well after `init`. `wp i18n make-pot` still extracts
			// both strings, so nothing is lost from the catalogue.
			//
			// The last argument is the capability the landing page filters
			// this row by. It is Menu::CAPABILITY, the SAME constant that
			// feeds this plugin's own `add_submenu_page()` calls, so the
			// landing page lists the row for exactly the users who can open
			// it (`manage_options`, which is also the kit's default).
			\Ops404\DataTables\Vendor\Ops404\Ui\Menu::register_plugin(
				'404ops-data-tables',
				static fn(): string => __( 'Data Tables', '404ops-data-tables' ),
				Admin\Menu::SLUG,
				static fn(): string => __( 'Turn a CSV or Excel file into a fast, sortable table you can embed anywhere.', '404ops-data-tables' ),
				'dashicons-editor-table',
				Admin\Menu::CAPABILITY
			);

			( new Admin\Menu() )->register();
			// Deviation from task-6-brief.md's reference Step 10 (documented in
			// task-6-report.md): the pinned block wires only Menu, TableActions
			// and ImportScreen::register() -- it never constructs
			// Admin\TablesListScreen, so the plugin's own top-level page would
			// render an empty <div> on a real install (the same shape as the
			// gap task-25-brief.md's audit records T13's Stage 0 catching,
			// except here it would also leave this task's own
			// bin/http-gate.sh with no real export or duplicate link to
			// scrape).
			( new Admin\TablesListScreen( $tables ) )->register();
			( new Admin\TableActions( $tables, new Export\TableExporter( $tables, $rows ), $sync_runner, $refresher, new Join\JoinRefresher( $tables, $rows, $importer ) ) )->register();
			// dt#17 (P01 slice 1): reusable table templates. ONE applier is
			// shared by the templates screen's POST handler and by Add New's
			// "Start from a template", so create-from-template is the same
			// code path as apply -- never a second copy of it. Constructed
			// inside the admin block: nothing on the front end or a
			// shortcode ever reads a template (dt#29's capability-gated
			// REST apply builds its own applier on the same classes, above).
			// Slice 2 adds the built-in starters (read from the plugin's own
			// assets, never auto-written) and the empty-table create, which is
			// a create followed by that same applier's apply().
			$template_repo     = new Data\TemplateRepository();
			$template_applier  = new Data\TemplateApplier( $tables, $template_repo, $rows );
			$template_starters = new Data\StarterTemplates();
			( new Admin\TemplatesScreen( $tables, $template_applier, $template_starters ) )->register();
			( new Admin\TemplateActions( $tables, $template_repo, $template_applier, $template_starters ) )->register();

			( new Admin\ImportScreen( $importer, $tables, new Sync\FileSourceService( $importer, $source_store ), $template_applier ) )->register();
			// dt#29: "Start from a template" on every Add New source form
			// that creates a table -- the same applier, one shared step.
			$start_from = new Admin\StartFromTemplate( $template_applier );
			( new Admin\JsonImportController( new Sync\JsonSourceService( $importer, $tables, $source_store ), $tables, $source_store, $start_from ) )->register();

			// dt#18 (P02): the XML and registered-PHP-array import forms.
			// Both ride the Add New screen's existing source-forms seam and
			// its `load-{$hook}` POST pattern; neither renders a control
			// that cannot work (the PHP form renders nothing while no
			// source is registered).
			( new Admin\XmlSourceForm( new Sync\XmlSourceService( $importer, $source_store ), $start_from ) )->register();
			( new Admin\PhpArrayImportForm( new Sync\PhpArraySourceService( $importer ), $start_from ) )->register();

			// dt#21 (P10): this site's own content as a source. The form
			// rides the same source-forms seam; its service doubles as the
			// refresh engine FileRefreshService calls, so "Refresh source"
			// on the tables list re-runs the exact query the import ran.
			$wp_content_service = new Sync\WpContentSourceService( $importer );
			( new Admin\WpContentImportForm( $wp_content_service, $start_from ) )->register();

			// dt#21 (P10): the WooCommerce catalog, the integrations issue's
			// named next adapter, riding the SAME architecture -- service
			// doubles as the refresh engine, the form rides the same seam,
			// and it registers UNCONDITIONALLY: the form renders nothing
			// while WooCommerce is absent, which is the honest absence the
			// section's own docblocks name, not a boot-time decision frozen
			// before a plugin could be activated mid-request-sequence.
			$woo_product_service = new Sync\WooProductSourceService( $importer );
			( new Admin\WooProductImportForm( $woo_product_service, $start_from ) )->register();

			// P10's orders half rides the same seam: one store later, and
			// gated behind manage_woocommerce on every read, because an
			// order is customer data and has no public tail.
			$woo_order_service = new Sync\WooOrderSourceService( $importer );
			( new Admin\WooOrderImportForm( $woo_order_service, $start_from ) )->register();

			// The customers half, the same seam and the same gate: a
			// customer list is personal data with no public tail.
			$woo_customer_service = new Sync\WooCustomerSourceService( $importer );
			( new Admin\WooCustomerImportForm( $woo_customer_service, $start_from ) )->register();

			// Registered on BOTH tiers and constructed unconditionally --
			// NOT inside `if ( Pro\Gate::is_pro() )`. A site with no licence
			// is exactly the site that needs somewhere to paste one, and
			// this screen is where a purchased Pro add-on renders its
			// activation form, through the
			// `ops404_data_tables_license_info` filter the screen calls. Gate
			// it on the tier and the add-on has nowhere to render, which is
			// the shape of the gap this closes. See Admin\LicenseScreen.
			( new Admin\LicenseScreen() )->register();
			( new Admin\ReportsScreen( $tables, new Frontend\UsageTracker() ) )->register();
			// dt#29: the Refresh rules tab's admin-post handler (local edits
			// over the source, source transformations).
			( new Admin\SourceRulesTab( $tables, $rows ) )->register();
			( new Admin\WebhooksScreen( $tables ) )->register();

			$tablepress_source = new Import\TablePressSource();
			( new Admin\TablePressImportScreen(
				new Import\TablePressImporter( $tablepress_source, $tables, new Import\Importer( $tables, $rows ) ),
				$tablepress_source
			) )->register();

			// dt#23 (P12): the wpDataTables migration wedge. Preview-first
			// flow, read-only on the source, rollback through the normal
			// delete path -- see the screen's own docblock.
			$wpdatatables_source = new Import\WpDataTableSource();
			( new Admin\WpDataTablesImportScreen(
				new Import\WpDataTableImporter( $wpdatatables_source, $tables, new Import\Importer( $tables, $rows ) ),
				$wpdatatables_source
			) )->register();

			// The Ninja Tables migration: the same preview-first, read-only,
			// rollback-by-delete flow, with TablePress's batched import-all
			// -- see the screen's own docblock.
			$ninja_source = new Import\NinjaTablesSource();
			( new Admin\NinjaTablesImportScreen(
				new Import\NinjaTablesImporter( $ninja_source, $tables, new Import\Importer( $tables, $rows ) ),
				$ninja_source,
				$tables
			) )->register();

			// dt#28: the Visualizer migration -- the Ninja Tables flow per
			// chart, data as a table here, the chart through the Pro
			// add-on's filters. See the screen's own docblock.
			$visualizer_source = new Import\VisualizerSource();
			( new Admin\VisualizerImportScreen(
				new Import\VisualizerImporter( $visualizer_source, $tables, new Import\Importer( $tables, $rows ) ),
				$visualizer_source,
				$tables
			) )->register();

			// dt#19 (P03) foundation: external MySQL connections and
			// snapshot imports. The driver layer (DbConnector\) is
			// constructed unconditionally within the admin block -- the
			// screen itself capability-gates every action, and the
			// connector talks to NOTHING until an admin with a stored
			// connection asks it to.
			$db_connections = new DbConnector\Connections();
			$db_drivers     = new DbConnector\DriverFactory( $db_connections );
			( new Admin\DbConnectorScreen(
				$db_connections,
				new DbConnector\SnapshotImporter( $tables, new Import\Importer( $tables, $rows ), $db_drivers ),
				$db_drivers,
				$tables
			) )->register();

			// dt#19 (P03) first slice: materialized table joins. A join reads
			// two tables already stored here and writes a third through the
			// standard importer; the screen capability-gates and nonce-checks
			// every build and reads nothing until an administrator submits it.
			( new Admin\JoinBuilderScreen( $tables, new Join\JoinBuilder( $tables, $rows, $importer ) ) )->register();

			// dt#19 (P03) second slice: the visual query builder screen. It
			// renders the builder's mount point (and, for ?table=, the saved
			// definition to reopen); all reads and writes go through the
			// capability-gated REST routes registered above.
			( new Admin\QueryBuilderScreen( $tables ) )->register();

			// dt#20 (P02): the private Google Sheets source. One service
			// per request, shared by the screen's import form and the
			// refresh path (Sync\FileRefreshService builds its own with the
			// same defaults), so the import and every refresh read sheets
			// through one definition of what a sheet read means. The
			// credentials store is constructed here and nowhere cached --
			// its reads hit the options table only when a sheet is
			// actually being read or configured.
			$sheets_service = new Sheets\SheetsSourceService( $importer, new Sheets\CredentialsStore() );
			( new Admin\GoogleSheetsScreen( $sheets_service, null, null, $start_from ) )->register();

			// dt#22 (P11): forms -> entries -> table. One registry per
			// request, shared by the importer and the screen: the built-in
			// capture-hook store always, Gravity Forms while its API class
			// is loaded, and anything third parties add through the
			// `ops404_dt_form_entry_sources` filter. The registry is built
			// here (per request, uncached -- see its class docblock for why
			// caching would silently drop sources that boot after this
			// plugin) rather than inside the screen, so tests and later
			// consumers can drive the same import walk against the same
			// seam.
			$form_sources = FormEntries\Registry::core();
			( new Admin\FormEntriesImportScreen(
				new FormEntries\FormEntriesImporter( $form_sources, $tables, new Import\Importer( $tables, $rows ) ),
				$form_sources
			) )->register();

			// Task 7: progress.md's "Known hazard carried from the sibling
			// build" names these three -- the table editor, its save
			// handler, and the manual-grid AJAX controller -- as components
			// the plan's own Produces/Consumes walk found constructed by
			// nothing on a real install. T6 already closed the other two
			// items on that list (TablesListScreen, ImportScreen, above).
			// BootChainTest proves all three reach real hook dispatch, not
			// just hand construction.
			( new Admin\TableEditorScreen( $tables, $rows ) )->register();
			( new Admin\QueryPreviewTab() )->register();
			// Earlier add-ons register these same controls during the booted action.
			add_action( 'ops404_data_tables_booted', static function () use ( $tables ): void {
				if ( ! has_action( 'admin_post_' . Admin\PdfFontSection::ACTION ) ) {
					( new Admin\ExportTab( $tables ) )->register();
					( new Admin\PdfFontSection() )->register();
				}
				if ( ! has_action( 'admin_post_' . Admin\DocxTemplateSection::ACTION ) ) {
					( new Admin\DocxTemplateSection() )->register();
				}
			}, 20 );
			( new Admin\TableEditorSaveHandler( $tables ) )->register();
			( new Ajax\GridController( $tables, $rows ) )->register();
			// The detail-template editor's live preview: read-only, wp_ajax_
			// only, nonce then capability (GridController's convention), and
			// it renders through the SAME DetailTemplate path a visitor's
			// detail uses -- the browser holds no copy of the grammar.
			( new Ajax\DetailPreviewController( $tables, $rows ) )->register();

			( new Ajax\AiAuthoringController( $tables, $rows ) )->register();
			( new Admin\AiImportForm() )->register();
			( new Admin\AiTransformPanel() )->register();
			( new Admin\AiAskPanel() )->register();
			( new Admin\AiRulesPanel() )->register();
		}

		/**
		 * Fires once this plugin has finished wiring itself.
		 *
		 * The Pro ADD-ON boots from here and from nowhere else. Free code
		 * must never construct a Pro class itself: `Pro\Gate::is_pro()`
		 * answers from a stored option as well as a filter, so booting
		 * anything behind it from free code is a latent fatal the moment
		 * that option is flipped on an install with no add-on present.
		 *
		 * LAST LINE OF `boot()` BY CONTRACT. Every free registration above
		 * -- the shortcode, the block, the TablePress shim, the whole admin
		 * block -- is already in place before a licensed add-on's own
		 * `Bootstrap::boot()` runs from this action, so an add-on may rely
		 * on free being complete and may not rely on ordering within it.
		 *
		 * Dispatching unconditionally, on both tiers, is the point: the
		 * add-on's listener is what decides whether the licence is good,
		 * not this line. On a site with no add-on nothing is listening and
		 * this costs one empty hook dispatch.
		 *
		 * @since 1.1.0
		 */
		do_action( 'ops404_data_tables_booted' );
	}
}
