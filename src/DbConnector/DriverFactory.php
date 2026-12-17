<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the driver for a stored connection, and is the ONLY production
 * caller of `Connections::reveal_password()`: the sealed password is
 * decrypted HERE, handed straight into the driver's config, and never
 * exists in any other object. The driver keeps it in its private config
 * array for the connect call and nothing else -- no screen, no log, no
 * report ever receives the factory's output beyond the Driver interface.
 *
 * @since 2.6.0
 */
final class DriverFactory {

	private Connections $connections;

	public function __construct( Connections $connections ) {
		$this->connections = $connections;
	}

	/**
	 * @throws ConnectorException KIND_NOT_FOUND when the record is not in the registry,
	 *                            KIND_CONFIG for an unknown driver name.
	 */
	public function for_connection( ConnectionRecord $record ): Driver {
		if ( null === $this->connections->find( $record->id() ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( esc_html__( 'That connection no longer exists. Reload the page and try again.', '404ops-data-tables' ), ConnectorException::KIND_NOT_FOUND );
		}

		switch ( $record->driver() ) {
			case ConnectionRecord::DRIVER_MYSQL:
				return new MysqlDriver(
					array(
						'name'     => $record->name(),
						'host'     => $record->host(),
						'port'     => $record->port(),
						'database' => $record->database(),
						'user'     => $record->user(),
						'password' => $this->connections->reveal_password( $record->id() ),
					)
				);

			case ConnectionRecord::DRIVER_POSTGRES:
				// The SAME config array, the SAME sealed-password path, the
				// SAME Driver contract returned: adding a driver is a new
				// case here, never a second code path in the importer, the
				// screen or the Pro live serving.
				return new PgDriver(
					array(
						'name'     => $record->name(),
						'host'     => $record->host(),
						'port'     => $record->port(),
						'database' => $record->database(),
						'user'     => $record->user(),
						'password' => $this->connections->reveal_password( $record->id() ),
					)
				);

			default:
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
				throw new ConnectorException( sprintf( /* translators: %s: driver name. */ esc_html__( '"%s" is not a database driver this version of the plugin can open.', '404ops-data-tables' ), esc_html( $record->driver() ) ), ConnectorException::KIND_CONFIG );
		}
	}
}
