<?php
/** Guarded aggregate-only status adapters. @package Ops404DataTables\Automation */
namespace Ops404DataTables\Automation;

defined( 'ABSPATH' ) || exit;

/** Reads fixed counts without entering model migration or delivery paths. */
final class ReadStatus {
	/** Wire adapters without reading settings or business data. */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'ops404_read_status_providers', array( self::class, 'providers' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( '404ops-data-tables status', array( self::class, 'command' ) );
		}
	}
	/** Register only the safe native REST method. */
	public static function routes(): void {
		register_rest_route(
			'404ops-data-tables/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'read' ),
				'permission_callback' => array( self::class, 'allowed' ),
			)
		);
	}
	/** Native REST authentication establishes identity before this capability check. */
	public static function allowed(): bool {
		return current_user_can( 'manage_options' );
	}
	/**
	 * @param array<string,callable> $providers Existing guarded local providers.
	 * @return array<string,callable>
	 */
	public static function providers( array $providers ): array {
		$providers['404ops-data-tables'] = array( self::class, 'read' );
		return $providers;
	}
	/**
	 * Show bounded stored observations without probes or settings changes.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format. Only json is supported.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 * ---
	 *
	 * @param string[] $args Positional arguments (none supported).
	 * @param array<string,string> $assoc_args Named arguments.
	 */
	public static function command( array $args, array $assoc_args ): void {
		if ( ! class_exists( 'WP_CLI' ) ) {
			return;
		}
		if ( ! self::allowed() ) {
			\WP_CLI::error( 'Use --user with an account allowed to manage this plugin.' );
			return;
		}
		if ( array() !== $args || 'json' !== ( $assoc_args['format'] ?? 'json' ) || array() !== array_diff( array_keys( $assoc_args ), array( 'format' ) ) ) {
			\WP_CLI::error( 'Only --format=json and no positional arguments are supported.' );
			return;
		}
		$result = self::read();
		if ( $result instanceof \WP_Error ) {
			\WP_CLI::error( __( 'Plugin status is unavailable.', '404ops-data-tables' ) );
			return;
		}
		$json = wp_json_encode( $result );
		if ( false === $json ) {
			\WP_CLI::error( 'Plugin status could not be encoded.' );
			return;
		}
		\WP_CLI::line( $json );
	}

	/** @return array<string,mixed>|\WP_Error */
	public static function read() {
		if ( ! self::allowed() ) {
			return new \WP_Error( 'ops404_status_forbidden', __( 'You are not allowed to read plugin status.', '404ops-data-tables' ), array( 'status' => rest_authorization_required_code() ) );
		}
		try {
			$schema = get_option( 'ops404_data_tables_schema_version', false );
			if ( ! in_array( $schema, array( \Ops404DataTables\Database\Schema::SCHEMA_VERSION, \Ops404DataTables\Database\Schema::SCHEMA_VERSION . '-legacy-adapter' ), true ) ) {
				return self::unavailable();
			}
			global $wpdb;
			$data                       = array( 'runtime_loaded' => true );
			$data['stored_table_count'] = self::count_rows( $wpdb->prefix . \Ops404DataTables\Database\Schema::TABLES );
			$data['stored_row_count']   = self::count_rows( $wpdb->prefix . \Ops404DataTables\Database\Schema::ROWS );
		} catch ( \Throwable $failure ) {
			return self::unavailable();
		}
		return array(
			'schema_version' => 1,
			'plugin'         => '404ops-data-tables',
			'version'        => OPS404_DATA_TABLES_VERSION,
			'data'           => $data,
		);
	}

	/**
	 * A failed aggregate is unknown, never an apparent empty table.
	 *
	 * @param string $table Internal prefix-scoped table name, never request input.
	 * @return int
	 */
	private static function count_rows( string $table ): int {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh aggregate; no records or content are materialized.
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			if ( '' !== $wpdb->last_error || ( ! is_string( $value ) && ! is_int( $value ) ) ) {
				throw new \UnexpectedValueException();
			}
			$text = (string) $value;
			if ( ! preg_match( '/^(0|[1-9][0-9]*)$/D', $text ) || (string) (int) $text !== $text ) {
				throw new \UnexpectedValueException();
			}
			return (int) $text;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/** Fixed machine error; SQL and exception details stay outside adapters. */
	private static function unavailable(): \WP_Error {
		return new \WP_Error( 'ops404_status_unavailable', __( 'Plugin status is unavailable.', '404ops-data-tables' ), array( 'status' => 503 ) );
	}
}
