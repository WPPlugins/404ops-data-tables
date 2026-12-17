<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;

/**
 * Serializes an index operation with every repository write for that table.
 * Reentrant calls share the outer session guard. Legacy operations on custom
 * adapters retain their previous behavior; indexed queries reject those adapters.
 * Reconnect/replay is disabled while held, including inside RefreshLock.
 */
final class QueryLock {
	/** @var array<string,self> */
	private static array $held = array();
	private \wpdb $db;
	private \mysqli $connection;
	private int $connection_id;
	private int $previous_retries;
	private string $name;

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function run( int $table_id, callable $callback ) {
		global $wpdb;
		if ( ! self::supported() ) {
			return $callback();
		}
		$name = 'ops404_dt_query:' . substr( hash( 'sha256', $wpdb->__get( 'dbname' ) . "\0" . Schema::tables_table() . "\0" . $table_id ), 0, 40 );
		if ( isset( self::$held[ $name ] ) ) {
			self::$held[ $name ]->guard_connection( '' );
			return $callback();
		}
		$lock                = new self( $name );
		self::$held[ $name ] = $lock;
		try {
			$result = $callback();
			$lock->assert_owned();
			return $result;
		} finally {
			unset( self::$held[ $name ] );
			$lock->release();
		}
	}

	public static function supported(): bool {
		global $wpdb;
		return is_object( $wpdb ) && \wpdb::class === get_class( $wpdb ) && $wpdb->__get( 'dbh' ) instanceof \mysqli;
	}

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function mutate( int $table_id, callable $callback, ?int $batch_id = null ) {
		return self::run(
			$table_id,
			static function () use ( $table_id, $callback, $batch_id ) {
				if ( self::supported() ) {
					self::invalidate( $table_id, $batch_id );
				}
				return $callback();
			}
		);
	}

	/** Required BEFORE data changes. Failed invalidation forbids the write. */
	private static function invalidate( int $table_id, ?int $batch_id ): void {
		global $wpdb;
		$table = Schema::index_state_table();
		// Always perform the conditional write. An outer caller can roll back
		// a transaction or savepoint while retaining this advisory lock; a
		// PHP memo would then incorrectly treat the rolled-back invalidation
		// as durable and permit new cells under an old ready generation.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition.
		$sql = $wpdb->prepare( "UPDATE {$table} SET state = 'dirty', generation = %s, build_token = '', reason = 'data_changed' WHERE table_id = %d AND state <> 'dirty'", bin2hex( random_bytes( 16 ) ), $table_id );
		if ( null !== $batch_id ) {
			$sql .= $wpdb->prepare( ' AND batch_id = %d', $batch_id );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. $sql was prepared above from fixed Schema identifiers and placeholders (no request data reaches the identifier); a statement run through query() (write, transaction or session control) has nothing to cache.
		if ( false === $wpdb->query( $sql ) ) {
			throw QueryException::database();
		}
	}

	/** Compatibility seam: invalidations are no longer memoized across writes. */
	public static function reset_invalidation_memos(): void {
	}

	private function __construct( string $name ) {
		global $wpdb;
		$this->db   = $wpdb;
		$this->name = $name;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session or advisory-lock statement: it names no table and returns no stored rows, so there is nothing to escape or cache.
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
		if ( '0' === $acquired ) {
			throw new QueryException( 'query_busy', esc_html__( 'This table is being updated. Wait a moment, then try again.', '404ops-data-tables' ), 409 );
		}
		if ( '1' !== $acquired ) {
			throw QueryException::database();
		}
		$this->connection       = $wpdb->__get( 'dbh' );
		$this->connection_id    = $this->connection->thread_id;
		$this->previous_retries = (int) $wpdb->__get( 'reconnect_retries' );
		$wpdb->__set( 'reconnect_retries', 0 );
		add_filter( 'query', array( $this, 'guard_connection' ), PHP_INT_MAX );
	}

	public function guard_connection( string $query ): string {
		global $wpdb;
		try {
			if ( $wpdb !== $this->db || $wpdb->__get( 'dbh' ) !== $this->connection || $this->connection->thread_id !== $this->connection_id || 0 !== $wpdb->__get( 'reconnect_retries' ) ) {
				throw QueryException::database();
			}
		} catch ( \Throwable $error ) {
			throw QueryException::database();
		}
		return $query;
	}

	private function assert_owned(): void {
		$owner = $this->db->get_var( $this->db->prepare( 'SELECT IS_USED_LOCK(%s)', $this->name ) );
		if ( (string) $this->connection_id !== $owner ) {
			throw QueryException::database();
		}
	}

	private function release(): void {
		try {
			global $wpdb;
			if ( $this->connection->thread_id !== $this->connection_id ) {
				throw QueryException::database();
			}
			if ( $wpdb === $this->db && $this->db->__get( 'dbh' ) === $this->connection && 0 === $this->db->__get( 'reconnect_retries' ) ) {
				$released = $this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name ) );
			} else {
				// A replaced global must fail the operation, but cleanup still
				// releases only this original, positively identified session.
				// No replacement wpdb handle or reconnect path is involved.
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
		} catch ( \Throwable $error ) {
			throw QueryException::database();
		} finally {
			remove_filter( 'query', array( $this, 'guard_connection' ), PHP_INT_MAX );
			$this->db->__set( 'reconnect_retries', $this->previous_retries );
		}
	}
}
