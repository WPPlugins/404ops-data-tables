<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;

/** Bounded concurrent MVCC reads; never impersonates an exclusive writer. */
final class QueryReadGuard {
	public const SLOTS         = 16;
	private static ?self $held = null;
	private \wpdb $db;
	private \mysqli $connection;
	private int $connection_id;
	private int $previous_retries;
	private string $site;
	private string $name = '';

	/**
	 * @template T
	 * @param callable():T $operation Owns authoritative pre/post state checks and an anchored query.
	 * @return T
	 */
	public static function run( callable $operation ) {
		if ( ! QueryLock::supported() ) {
			throw QueryException::database();
		}
		if ( null !== self::$held ) {
			self::$held->guard_connection( '' );
			return $operation();
		}
		$guard      = new self();
		self::$held = $guard;
		try {
			$result = $operation();
			$guard->assert_owned();
			return $result;
		} finally {
			self::$held = null;
			$guard->release();
		}
	}

	private function __construct() {
		global $wpdb;
		$this->db               = $wpdb;
		$this->connection       = $wpdb->__get( 'dbh' );
		$this->connection_id    = $this->connection->thread_id;
		$this->previous_retries = (int) $wpdb->__get( 'reconnect_retries' );
		$this->site             = Schema::tables_table();
		$wpdb->__set( 'reconnect_retries', 0 );
		add_filter( 'query', array( $this, 'guard_connection' ), PHP_INT_MAX );
		try {
			$this->verify_isolation();
			$prefix = 'ops404_dt_read:' . substr( hash( 'sha256', $wpdb->__get( 'dbname' ) . "\0" . $this->site ), 0, 40 ) . ':';
			$start  = random_int( 0, self::SLOTS - 1 );
			for ( $attempt = 0; $attempt < self::SLOTS; ++$attempt ) {
				$name = $prefix . ( ( $start + $attempt ) % self::SLOTS );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session or advisory-lock statement: it names no table and returns no stored rows, so there is nothing to escape or cache.
				$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
				if ( '1' === $acquired ) {
					$this->name = $name;
					return;
				}
				if ( '0' !== $acquired ) {
					throw QueryException::database();
				}
			}
			throw new QueryException( 'query_busy', __( 'This site is busy serving tables. Wait a moment, then try again.', '404ops-data-tables' ), 409 );
		} catch ( \Throwable $error ) {
			$this->release();
			throw $error;
		}
	}

	public function guard_connection( string $sql ): string {
		global $wpdb;
		try {
			if ( $wpdb !== $this->db || $wpdb->__get( 'dbh' ) !== $this->connection || $this->connection->thread_id !== $this->connection_id || 0 !== $wpdb->__get( 'reconnect_retries' ) || Schema::tables_table() !== $this->site ) {
				throw QueryException::database();
			}
		} catch ( \Throwable $error ) {
			throw QueryException::database();
		}
		return $sql;
	}

	private function verify_isolation(): void {
		// These variables describe the session default, not a one-shot
		// transaction override. Autocommit data statements use this default
		// after the preceding current-state reads consume any one-shot mode.
		// Explicit caller transactions retain those definition/state FOR
		// UPDATE locks, preventing any participating writer from invalidating
		// and changing indexed data until the caller ends its transaction.
		// Never change the caller's isolation or transaction. An actual
		// unknown-variable error alone permits the older tx_isolation alias.
		$previous = $this->db->suppress_errors( true );
		try {
			$mode = $this->db->get_var( 'SELECT @@session.transaction_isolation' );
			if ( 1193 === $this->connection->errno ) {
				$mode = $this->db->get_var( 'SELECT @@session.tx_isolation' );
			}
			if ( '' !== $this->db->last_error || ! in_array( $mode, array( 'READ-COMMITTED', 'REPEATABLE-READ' ), true ) ) {
				throw new QueryException( 'query_database_unsupported', __( 'Concurrent table reads require READ COMMITTED or REPEATABLE READ isolation. The existing table tools remain available.', '404ops-data-tables' ), 503 );
			}
		} finally {
			$this->db->suppress_errors( $previous );
		}
	}

	private function assert_owned(): void {
		$this->guard_connection( '' );
		$this->verify_isolation();
		$owner = $this->db->get_var( $this->db->prepare( 'SELECT IS_USED_LOCK(%s)', $this->name ) );
		if ( (string) $this->connection_id !== $owner ) {
			throw QueryException::database();
		}
	}

	private function release(): void {
		try {
			if ( '' !== $this->name ) {
				global $wpdb;
				if ( $this->connection->thread_id !== $this->connection_id ) {
					throw QueryException::database();
				}
				if ( $wpdb === $this->db && $this->db->__get( 'dbh' ) === $this->connection && Schema::tables_table() === $this->site && 0 === $this->db->__get( 'reconnect_retries' ) ) {
					$released = $this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name ) );
				} else {
					// A replaced global/handle must never redirect cleanup to the
					// replacement session. Release only on the captured live thread,
					// without invoking wpdb reconnect or its global query filters.
					$statement = $this->connection->prepare( 'SELECT RELEASE_LOCK(?)' );
					if ( false === $statement ) {
						throw QueryException::database();
					}
					try {
						$released = null;
						if ( ! $statement->bind_param( 's', $this->name ) || ! $statement->execute() || ! $statement->bind_result( $released ) || true !== $statement->fetch() ) {
							throw QueryException::database();
						}
					} finally {
						$statement->close();
					}
				}
				if ( '1' !== (string) $released ) {
					throw QueryException::database();
				}
			}
		} catch ( \Throwable $error ) {
			throw QueryException::database();
		} finally {
			remove_filter( 'query', array( $this, 'guard_connection' ), PHP_INT_MAX );
			$this->db->__set( 'reconnect_retries', $this->previous_retries );
		}
	}
}
