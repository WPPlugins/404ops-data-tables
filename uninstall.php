<?php
/**
 * Uninstall handler.
 *
 * @package Ops404DataTables
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_multisite() ) {
	// Core removes the shared files after this script returns. The host must
	// hold the installation-wide lease through that deletion, verify the scope
	// and honor each site's cleanup choice before the handler approves removal.
	$ops404_data_tables_removal_handler = defined( 'OPS404_DATA_TABLES_MULTISITE_UNINSTALL_HANDLER' )
		? constant( 'OPS404_DATA_TABLES_MULTISITE_UNINSTALL_HANDLER' )
		: null;
	try {
		$ops404_data_tables_removal_approved = is_string( $ops404_data_tables_removal_handler )
			&& '' !== $ops404_data_tables_removal_handler
			&& is_callable( $ops404_data_tables_removal_handler )
			&& true === $ops404_data_tables_removal_handler( plugin_basename( __DIR__ . '/404ops-data-tables.php' ) );
	} catch ( \Throwable $error ) {
		$ops404_data_tables_removal_approved = false;
	}
	if ( $ops404_data_tables_removal_approved ) {
		return;
	}

	wp_die( esc_html__( 'Use your host’s coordinated multisite removal procedure to uninstall 404ops Data Tables and protect the files and data shared by your sites.', '404ops-data-tables' ), '', array( 'response' => 409 ) );
	exit( 1 ); // A custom wp_die handler can return. Core must still stop.
}

$ops404_data_tables_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $ops404_data_tables_autoload ) ) {
	require $ops404_data_tables_autoload;
}

if ( class_exists( '\Ops404DataTables\Uninstaller' ) ) {
	\Ops404DataTables\Uninstaller::run();
}
