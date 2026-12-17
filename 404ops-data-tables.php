<?php
/**
 * Plugin Name:       404ops Data Tables
 * Plugin URI:        https://404ops.com/plugins/404ops-data-tables
 * Description:       Import CSV, Excel and native JSON into sortable, searchable tables. Edit by hand and embed with a block or shortcode.
 * Version:           3.30.13
 * Requires at least: 7.0
 * Requires PHP:      8.0
 * Author:            404ops
 * Author URI:        https://404ops.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       404ops-data-tables
 *
 * @package Ops404DataTables
 */

defined( 'ABSPATH' ) || exit;

define( 'OPS404_DATA_TABLES_VERSION', '3.30.13' );
define( 'OPS404_DATA_TABLES_FILE', __FILE__ );
define( 'OPS404_DATA_TABLES_DIR', plugin_dir_path( __FILE__ ) );
define( 'OPS404_DATA_TABLES_URL', plugin_dir_url( __FILE__ ) );

$ops404_data_tables_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $ops404_data_tables_autoload ) ) {
	require $ops404_data_tables_autoload;
}

// `vendor/` is gitignored, so a `git clone` into wp-content/plugins -- how this
// plugin is installed on every dev box, and how a support case is usually
// reproduced -- has no autoloader at all. The is_readable() guard above already
// declined to require one, but everything below then used classes only that
// autoloader can resolve: `\Ops404DataTables\Plugin` is PSR-4, nothing requires
// it by path. The plugins_loaded callback therefore threw
// `Error: Class "Ops404DataTables\Plugin" not found` on EVERY request, front
// end included, turning a missing build step into a site-wide fatal. Same class
// of bug, and the same single-plugin-install blind spot, as the one
// 404ops-docstore's own autoload comment records reproducing on 2026-08-19.
//
// Bailing out here rather than guarding each call site: with the autoloader
// loaded, `404ops/ui-kit` is bundled namespace-prefixed (vendor-prefixed/, in
// the same classmap), so `\Ops404\DataTables\Vendor\Ops404\Ui\Menu` is present
// whenever `\Ops404DataTables\Plugin` is. One condition covers both, and there
// is no reachable state where only one of them is missing.
if ( ! class_exists( \Ops404DataTables\Plugin::class ) ) {
	// Silence is the worse failure: with no notice, the plugin is active,
	// its menu entry is absent, and nothing anywhere says why.
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( '404ops Data Tables cannot start: its Composer dependencies are missing. Run "composer install" in the plugin directory, or install the packaged release rather than a source checkout.', '404ops-data-tables' );
			echo '</p></div>';
		}
	);

	return;
}

register_activation_hook(
	__FILE__,
	static function () {
		\Ops404DataTables\Database\Schema::activate();

		// The auto-refresh event is scheduled at BOTH activation and boot
		// (boot re-checks on `init`, from Plugin::boot() -> AutoRefresh::
		// register()): an activation-only schedule is lost on every upgrade
		// and every database restore, a boot-only one leaves a fresh
		// activation unscheduled until the next full request. ensure_
		// scheduled() is its own no-double-schedule guard, so both are safe.
		\Ops404DataTables\Sync\AutoRefresh::ensure_scheduled();
	}
);

add_action(
	'plugins_loaded',
	static function () {
		\Ops404DataTables\Plugin::boot();
	}
);
