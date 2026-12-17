<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Frontend\EmbedIndex;
use Ops404DataTables\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Testable cleanup. On a single site, business-value data (tables, options,
 * postmeta) is behind a DEFAULT-OFF toggle (`general.delete_data_on_uninstall`);
 * ephemera (cron, transients/caches) is cleared regardless. On multisite the
 * uninstaller deliberately preserves all state.
 *
 * `options()` is exhaustive for FIXED-key options only. Two option FAMILIES
 * have one row per item and cannot appear as a single row there --
 * `Ai\ApprovalToken`'s per-token single-use marker and
 * `Admin\LargeTableNotice`'s per-table dismissal. Both are swept by
 * `option_prefixes()` with a LIKE, never enumerated. Task 25's
 * `UninstallCoverageTest` statically scans `src/` and fails the build if a new
 * option write site joins neither list.
 *
 * Postmeta is a THIRD kind of persistent state this plugin writes, outside
 * both of the above: `Frontend\EmbedIndex` (Task 10) tags every post that
 * embeds a table with one `EmbedIndex::META_KEY` row per referenced table id.
 * That is ordinary WordPress postmeta, not one of this plugin's own tables,
 * so `Schema::all_tables()`'s DROP TABLE sweep cannot touch it and a stale
 * `delete_option()` list would never have caught it either -- found during
 * the v1 ship pass by reading every persistence call site under `src/`, not
 * by a test (`UninstallCoverageTest`'s own scanner only ever looked at
 * options; see its class docblock for the same gap named explicitly).
 * `purge_postmeta()` below closes it; `postmeta_keys()` is this list's
 * postmeta counterpart to `options()`, for the same static-scan reason.
 *
 * @since 1.0.0
 */
final class Uninstaller {

	/**
	 * @return string[]
	 */
	public static function options(): array {
		return array(
			'ops404_data_tables_settings',
			'ops404_data_tables_ai',
			'ops404_data_tables_wp_ai_enabled',
			'ops404_data_tables_crypto_k',
			'ops404_data_tables_pro_active',
			// A literal, like every other name here: uninstall.php runs without
			// the plugin's autoloader, so `UsageTracker::OPTION` is not
			// loadable. Left behind, this would silently re-enable the beacon
			// for anyone who uninstalled and later reinstalled.
			'ops404_data_tables_usage_tracking',
			'ops404_data_tables_schema_version',
			'ops404_data_tables_legacy_names',
			'ops404_data_tables_schema_upgrade_lock',
			'ops404_data_tables_onboarding_done',
			'ops404_data_tables_cron_last_tick',
			'ops404_data_tables_ai_usage',
			'ops404_data_tables_telemetry_last',
			// dt#29 outbound webhooks: the endpoints (with their signing
			// secrets) and the delivery log. Literals, like the rest:
			// uninstall.php runs without the autoloader.
			'ops404_data_tables_webhooks',
			'ops404_data_tables_webhook_log',
			'ops404_data_tables_license',
			// `TablePressImportScreen::STATE_OPTION`, written as a literal for
			// the same reason as the others above: uninstall.php runs without
			// the autoloader. It records how far a TablePress migration got so
			// a site with many tables can resume, and it is deleted on
			// successful completion -- but an abandoned or failed migration
			// leaves it behind forever, holding a snapshot of the site's table
			// inventory. Missed until now because the uninstall coverage
			// scanner's own pattern required a concatenation after the
			// constant and so matched no write site in this plugin at all.
			'ops404_data_tables_tablepress_migration_state',
			// `WpDataTablesImportScreen::BATCH_OPTION`, written as a literal
			// like the others: uninstall.php runs without the autoloader.
			// Holds the last "migrate all eligible" run's per-table summary
			// for its PRG redirect; deleted as soon as it renders once, but
			// an interrupted run leaves it behind, and it names every
			// wpDataTables table the site has -- this plugin's inventory, not
			// anyone else's to keep.
			'ops404_data_tables_wpdatatables_batch_summary',
			// `NinjaTablesImportScreen::STATE_OPTION` and `::SUMMARY_OPTION`,
			// written as literals like the others: uninstall.php runs without
			// the autoloader. The first holds an interrupted "Import all"
			// run (pending Ninja table ids and names), the second a finished
			// run's per-table outcome until it renders once -- both this
			// site's migration inventory, not anyone else's to keep.
			'ops404_data_tables_ninja_migration_state',
			'ops404_data_tables_ninja_batch_summary',
			// `Charts\WpDataTableChartImporter::REGISTRY_OPTION` (the Pro
			// add-on), written as a literal like the others: uninstall.php
			// runs without any autoloader. Maps each migrated wpDataTables
			// chart to the chart definition the Pro add-on created for it;
			// after an uninstall neither side of the map exists, and it is
			// this site's migration inventory, not anyone else's to keep.
			'ops404_data_tables_wpdatatables_chart_imports',
			// `Charts\VisualizerChartImporter::REGISTRY_OPTION` (the Pro
			// add-on) and `Compat\VisualizerShim::OPTION`, literals like the
			// others: the Visualizer id -> migrated chart map and the
			// `[visualizer]` shim switch -- this plugin's, nobody else's.
			'ops404_data_tables_visualizer_chart_imports',
			'ops404_data_tables_visualizer_shim',
			// `Sync\SyncHealth::THROTTLE_OPTION`, written as a literal like
			// the others: uninstall.php runs without the autoloader. Holds
			// per-table timestamps of failure emails sent; left behind it
			// is only a stale map, but it is this plugin's stale map.
			'ops404_data_tables_sync_fail_mail',
			// `DbConnector\Connections::OPTION`, written as a literal like
			// the others: uninstall.php runs without the autoloader. Holds
			// the external connection registry, sealed passwords included;
			// this plugin's inventory of external endpoints is nobody
			// else's to keep after uninstall.
			'ops404_data_tables_db_connections',
			// `Support\SecretStore::KEY_OPTION`, a literal for the same
			// reason. The 32-byte key protecting connection passwords MUST
			// die with the uninstall: ciphertexts left behind after a
			// reinstall with a FRESH key are unreadable anyway, but leaving
			// the key itself in the options table is exactly the "key
			// outlives its purpose" leak a fail-closed design exists to
			// prevent.
			'ops404_data_tables_secret_key',
			// `Sheets\CredentialsStore::OPTION`, written as a literal like
			// the others: uninstall.php runs without the autoloader. Holds
			// the sealed Google service account key; this site's
			// credentials to Google's API are nobody else's to keep after
			// uninstall.
			'ops404_data_tables_sheets_credentials',
			// `Data\TemplateRepository::OPTION`, written as a literal like the
			// others: uninstall.php runs without the autoloader. Holds every
			// saved table template (column labels, display formats, group
			// headings) -- this site's own authoring work, gated behind the
			// delete-data toggle like the tables themselves. The apply
			// receipt transient (`ops404_data_tables_tplr_*`) needs no entry:
			// purge_transients() sweeps the whole `ops404_data_tables_` family.
			'ops404_data_tables_templates',
			// `Import\CustomerMetaPolicy::ALLOWLIST_OPTION`, a literal for the
			// same reason. The admin-entered list of user-meta keys customer
			// tables may read; it is this plugin's setting and dies with it.
			'ops404_data_tables_customer_meta_allowlist',
		);
	}

	/**
	 * @return string[]
	 */
	public static function option_prefixes(): array {
		return array(
			'ops404_data_tables_ai_approval_used_',
			'ops404_data_tables_notice_dismissed_',
			'ops404_data_tables_private_connection_',
		);
	}

	/**
	 * Fixed postmeta keys this plugin writes, swept by `purge_postmeta()`.
	 * See this class's own docblock for why postmeta is tracked separately
	 * from `options()`/`option_prefixes()`.
	 *
	 * @return string[]
	 */
	public static function postmeta_keys(): array {
		return array(
			EmbedIndex::META_KEY,
		);
	}

	/**
	 * Fixed user meta keys this plugin writes (dt#29's per-user private
	 * views), swept by `purge_usermeta()` behind the delete-data toggle:
	 * a visitor's saved views are business data, like the tables they name.
	 * A literal, like every name here: uninstall.php may run without the
	 * autoloader that could read `Frontend\PrivateViews::META_KEY`.
	 *
	 * @return string[]
	 */
	public static function usermeta_keys(): array {
		return array(
			'ops404_dt_private_views',
		);
	}

	/**
	 * @return string[]
	 */
	public static function cron_hooks(): array {
		return array(
			'ops404_data_tables_sync',
			// dt#18 follow-up: the free plugin's own auto-refresh event.
			// A literal here, like every other name in this list: uninstall.php
			// runs without this autoloader, so it cannot read AutoRefresh::HOOK.
			'ops404_data_tables_auto_refresh',
			'ops404_data_tables_private_draft_expiry',
			'ops404_data_tables_prepare_public_queries',
			'ops404_data_tables_purge_ai_log',
			'ops404_data_tables_purge_ai_markers',
			'ops404_data_tables_purge_snapshots',
			'ops404_data_tables_purge_edits',
			'ops404_data_tables_scheduled_export',
			'ops404_data_tables_telemetry',
			// dt#29: queued webhook deliveries (single events carrying their
			// delivery as an argument -- run() unschedules the whole hook).
			'ops404_data_tables_webhook_deliver',
		);
	}

	/**
	 * Estate policy (post-hoc correction after the original scan mistook two
	 * other plugins' opt-in-only uninstall for a defect): ephemera --
	 * scheduled cron and transients/caches -- is always cleared regardless
	 * of the delete-data toggle; a scheduled event still firing against
	 * classes an uninstalled plugin no longer defines is a genuine bug, not
	 * a preserved user choice. Only business-value data (tables, options,
	 * postmeta) stays behind `general.delete_data_on_uninstall`, default
	 * off. Previously both were gated together, so cron and transients
	 * silently survived a toggle-off uninstall too. On multisite, this method
	 * instead preserves all state, including scheduled work and credentials.
	 */
	public static function run(): void {
		// A multisite may share uploads and user metadata across sites. Preserve
		// all state, including credentials and schedules, until safe cleanup exists.
		if ( is_multisite() ) {
			return;
		}

		// Per-draft opaque ID arguments must all be removed; clear_scheduled_hook matches one argument list.
		wp_unschedule_hook( 'ops404_data_tables_private_draft_expiry' );
		wp_unschedule_hook( 'ops404_data_tables_webhook_deliver' );
		foreach ( self::cron_hooks() as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		self::purge_transients();

		if ( true !== Settings::get( 'general.delete_data_on_uninstall', false ) ) {
			return;
		}

		self::purge_everything();
	}

	/**
	 * Everything gated behind the delete-data toggle: business-value data
	 * only. Cron and transients are cleared unconditionally by run() above,
	 * before this is ever reached, so they are not repeated here.
	 */
	public static function purge_everything(): void {
		// This public helper is not a safe multisite eraser either.
		if ( is_multisite() ) {
			return;
		}

		global $wpdb;

		Export\PdfFonts::uninstall();
		Export\DocxTemplates::uninstall();

		foreach ( Schema::all_tables() as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are fixed constants from Schema, never user input; uninstall path.
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		}

		foreach ( self::options() as $option ) {
			delete_option( $option );
		}

		// dt#18 (P02): the retained source files are business data's shadow
		// -- private copies kept precisely so tables can be refreshed. With
		// the tables dropped there is nothing left to refresh, so the store
		// goes with the same toggle, and no source_ref descriptor can ever
		// point at a path outside this wipe.
		( new Sync\SourceFileStore() )->wipe();

		self::purge_prefixed_options();
		self::purge_postmeta();
		self::purge_usermeta();
	}

	/** Every user's row for each key in `usermeta_keys()` (core's delete-all form). */
	private static function purge_usermeta(): void {
		foreach ( self::usermeta_keys() as $key ) {
			delete_metadata( 'user', 0, $key, '', true );
		}
	}

	private static function purge_prefixed_options(): void {
		global $wpdb;

		foreach ( self::option_prefixes() as $prefix ) {
			$like = $wpdb->esc_like( $prefix ) . '%';
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $like is built via esc_like() and passed through prepare(); uninstall path.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		}

		// The raw DELETE bypasses delete_option()'s cache invalidation.
		wp_cache_flush();
	}

	private static function purge_transients(): void {
		global $wpdb;

		foreach ( array( '_transient_ops404_data_tables_', '_transient_timeout_ops404_data_tables_' ) as $prefix ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- compares a fixed literal prefix byte for byte, independent of LIKE escaping and collation.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE LEFT(CAST(option_name AS BINARY), %d) = CAST(%s AS BINARY)", strlen( $prefix ), $prefix ) );
		}

		wp_cache_flush();
	}

	/**
	 * A plain `delete_post_meta( $post_id, $key )` cannot be used here: this
	 * runs at uninstall, for every post that ever embedded a table, not one
	 * known post id. `delete_metadata()` with a null object id and
	 * `$delete_all = true` is core's own mechanism for exactly that -- the
	 * same primitive `delete_post_meta_by_key()` wraps for a single key,
	 * used directly here because it is one call per key rather than one
	 * `foreach`.
	 */
	private static function purge_postmeta(): void {
		foreach ( self::postmeta_keys() as $key ) {
			delete_post_meta_by_key( $key );
		}
	}
}
