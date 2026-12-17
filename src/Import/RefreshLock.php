<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Import;

use Ops404DataTables\Database\Schema;

/**
 * Owns one table replacement on the same database session as its writes.
 *
 * Unlike a timed transient, a named lock cannot expire under a slow writer.
 * Session termination releases it. Reconnect/replay is disabled while owned:
 * a write must never resume on a new session after its lock has disappeared.
 */
final class RefreshLock {

	/** @var array<string,bool> Same-session GET_LOCK is recursive; refresh is not. */
	private static array $held = array();
	private \wpdb $db;
	private \mysqli $connection;
	private int $connection_id;
	private int $previous_retries;
	private string $name;

	public function __construct( int $table_id ) {
		global $wpdb;
		$this->db   = $wpdb;
		$this->name = 'ops404_dt_refresh:' . substr( hash( 'sha256', $wpdb->__get( 'dbname' ) . "\0" . Schema::tables_table() . "\0" . $table_id ), 0, 40 );

		// Custom database adapters may implement their own reconnect/replay.
		// Never assume the stock wpdb guard below controls such an adapter.
		if ( \wpdb::class !== get_class( $wpdb ) ) {
			throw new ImportException( esc_html__( 'This database adapter does not support guarded table refreshes.', '404ops-data-tables' ) );
		}
		if ( isset( self::$held[ $this->name ] ) ) {
			throw self::busy();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session-scoped ownership must never be cached.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->name ) );
		if ( '0' === $acquired ) {
			throw self::busy();
		}
		if ( '1' !== $acquired ) {
			throw new ImportException( esc_html__( 'The database could not reserve this table for refresh. Try again.', '404ops-data-tables' ) );
		}

		$this->connection       = $wpdb->__get( 'dbh' );
		$this->connection_id    = $this->connection->thread_id;
		$this->previous_retries = (int) $wpdb->__get( 'reconnect_retries' );
		// wpdb exposes these properties through its backwards-compatible accessors.
		$wpdb->__set( 'reconnect_retries', 0 );
		self::$held[ $this->name ] = true;
		add_filter( 'query', array( $this, 'guard_connection' ), PHP_INT_MAX );
	}

	public function guard_connection( string $query ): string {
		global $wpdb;
		try {
			if ( $wpdb !== $this->db || $wpdb->__get( 'dbh' ) !== $this->connection || $this->connection->thread_id !== $this->connection_id || 0 !== $wpdb->__get( 'reconnect_retries' ) ) {
				throw self::lost();
			}
		} catch ( \Throwable $e ) {
			throw self::lost();
		}
		return $query;
	}

	public function assert_owned(): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- validate the live session's ownership before publication.
		$owner = $this->db->get_var( $this->db->prepare( 'SELECT IS_USED_LOCK(%s)', $this->name ) );
		if ( (string) $this->connection_id !== $owner ) {
			throw self::lost();
		}
	}

	public function release(): void {
		remove_filter( 'query', array( $this, 'guard_connection' ), PHP_INT_MAX );
		try {
			if ( $this->db->__get( 'dbh' ) === $this->connection && $this->connection->thread_id === $this->connection_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- release only this session's named lock, with replay still disabled.
				$released = $this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name ) );
				if ( '1' !== $released ) {
					throw self::lost();
				}
			} else {
				throw self::lost();
			}
		} catch ( \Throwable $e ) {
			throw self::lost();
		} finally {
			$this->db->__set( 'reconnect_retries', $this->previous_retries );
			unset( self::$held[ $this->name ] );
		}
	}

	private static function busy(): ImportException {
		return new ImportException( esc_html__( 'This table is already being refreshed. Wait for that refresh to finish, then try again.', '404ops-data-tables' ), ImportException::REFRESH_BUSY );
	}

	private static function lost(): ImportException {
		return new ImportException( esc_html__( 'The refresh lost its database connection and stopped. Reload the table to check its current data, then try again.', '404ops-data-tables' ), ImportException::REFRESH_LOST );
	}
}
