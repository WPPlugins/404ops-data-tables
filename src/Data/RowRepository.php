<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Support\Clock;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TypeCaster;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes `ops404_dt_rows`.
 *
 * `data` holds the RAW source string per column key, verbatim and unparsed.
 * Nothing in this class interprets a cell; `Table\TypeCaster` does that at read
 * time. That is what makes retyping a column a settings change rather than a
 * re-import, and what makes export byte-faithful to what was imported.
 *
 * `purge_batch()` REFUSES to delete a table's active batch. It is the only
 * method here whose predicate is a hard precondition rather than a filter,
 * because the rows table looks like a cache and is not: promoting a batch is
 * how a sync stays atomic, and deleting the live one takes the front end down
 * with no path back.
 *
 * @since 0.1.0
 */
final class RowRepository {

	public const MAX_LIMIT = 5000;

	/** Fixed name; see apply()'s docblock for why this is a SAVEPOINT, not always a full transaction. */
	private const APPLY_SAVEPOINT = 'ops404_dt_apply';

	/**
	 * A `NOT IN` predicate for the ids a VISITOR must not read (dt#23 /
	 * P12's hidden rows), or '' for none. The ids are cast to positive ints
	 * and inlined -- they come from `Table\HiddenRows`, which is already
	 * bounded to `HiddenRows::MAX`, and never from a request.
	 *
	 * @param list<int> $exclude_ids
	 */
	private static function exclusion( array $exclude_ids ): string {
		$ids = array_values( array_filter( array_map( 'intval', $exclude_ids ), static fn ( int $id ): bool => $id >= 1 ) );

		return array() === $ids ? '' : ' AND id NOT IN (' . implode( ',', $ids ) . ')';
	}

	/**
	 * @param list<int> $exclude_ids Row ids to leave out (a visitor read's hidden set); empty for every row.
	 * @return array<int,array{id:int,row_index:int,edit_revision:int,data:array<string,string>}>
	 */
	public function page( int $table_id, int $batch_id, int $limit = 100, int $offset = 0, array $exclude_ids = array() ): array {
		global $wpdb;

		$limit     = max( 1, min( self::MAX_LIMIT, $limit ) );
		$offset    = max( 0, $offset );
		$table     = Schema::rows_table();
		$exclusion = self::exclusion( $exclude_ids );

		$sql = $wpdb->prepare(
			// edit_revision is selected since P01: the render path hands the
			// row's CURRENT revision to the inline-editing UI as its CAS
			// token, and a render that always said 0 (hydrate()'s default
			// for a column never selected) would make the first edit of any
			// previously-written row a guaranteed 409.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant from Schema; every value goes through a placeholder.
			"SELECT id, row_index, edit_revision, data FROM {$table} WHERE table_id = %d AND batch_id = %d{$exclusion} ORDER BY row_index ASC, id ASC LIMIT %d OFFSET %d",
			$table_id,
			$batch_id,
			$limit,
			$offset
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared immediately above. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? array_map( array( self::class, 'hydrate' ), $rows ) : array();
	}

	/**
	 * @param list<int> $exclude_ids Row ids to leave out (a visitor read's hidden set); empty for every row.
	 * @return \Generator<int,array{id:int,row_index:int,edit_revision:int,data:array<string,string>}>
	 */
	public function stream( int $table_id, int $batch_id, array $exclude_ids = array() ): \Generator {
		$offset = 0;

		while ( true ) {
			$page = $this->page( $table_id, $batch_id, 500, $offset, $exclude_ids );

			if ( array() === $page ) {
				return;
			}

			foreach ( $page as $row ) {
				yield $row;
			}

			$offset += 500;
		}
	}

	/**
	 * Includes `table_id`/`batch_id` in the returned shape, unlike
	 * `page()`/`stream()` -- a caller taking client-supplied row ids (the
	 * public write surface) cannot check the row actually belongs to the
	 * table it claims to act on without them. (`edit_revision` every read
	 * carries since P01; see page()'s own comment.) Matching `find()`'s
	 * shape.
	 *
	 * @param int[] $row_ids
	 * @return array<int,array{id:int,table_id:int,batch_id:int,row_index:int,edit_revision:int,data:array<string,string>}>
	 */
	public function by_ids( array $row_ids ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $row_ids ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$ids   = array_slice( $ids, 0, self::MAX_LIMIT );
		$table = Schema::rows_table();
		// One %d per id -- built from a count, never from user text.
		$holders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; $holders is a generated list of %d placeholders, every id passed as a prepare() argument (phpcs cannot trace the dynamically-built placeholder count against the $ids array arg).
		$sql = $wpdb->prepare( "SELECT id, table_id, batch_id, row_index, edit_revision, data FROM {$table} WHERE id IN ({$holders}) ORDER BY row_index ASC", $ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared immediately above. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map(
			static function ( array $row ): array {
				$hydrated             = self::hydrate( $row );
				$hydrated['table_id'] = (int) $row['table_id'];
				$hydrated['batch_id'] = (int) $row['batch_id'];

				return $hydrated;
			},
			$rows
		);
	}

	/**
	 * @param list<int> $exclude_ids Row ids to leave out (a visitor read's hidden set); empty for every row.
	 */
	public function count( int $table_id, int $batch_id, array $exclude_ids = array() ): int {
		global $wpdb;
		$table     = Schema::rows_table();
		$exclusion = self::exclusion( $exclude_ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant, aggregate count; $exclusion is a cast-int list built by exclusion().
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE table_id = %d AND batch_id = %d{$exclusion}", $table_id, $batch_id ) );
	}

	/**
	 * @return array{id:int,table_id:int,batch_id:int,row_index:int,edit_revision:int,data:array<string,string>}|null
	 */
	public function find( int $row_id ): ?array {
		global $wpdb;
		$table = Schema::rows_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed constant. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, table_id, batch_id, row_index, edit_revision, data FROM {$table} WHERE id = %d", $row_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		$hydrated             = self::hydrate( $row );
		$hydrated['table_id'] = (int) $row['table_id'];
		$hydrated['batch_id'] = (int) $row['batch_id'];

		return $hydrated;
	}

	/**
	 * @param array<string,string> $data
	 * @return int the new row's id, or 0 if the insert failed. 0 is never a
	 *             real row id -- AUTO_INCREMENT starts at 1 -- so it is an
	 *             unambiguous failure signal for callers such as
	 *             `BatchWriter::drain()` that must not count a failed insert
	 *             as written.
	 */
	public function insert_row( int $table_id, int $batch_id, int $row_index, array $data, string $search_blob ): int {
		try {
			return QueryLock::mutate(
				$table_id,
				function () use ( $table_id, $batch_id, $row_index, $data, $search_blob ): int {
					return $this->insert_row_owned( $table_id, $batch_id, $row_index, $data, $search_blob );
				},
				$batch_id
			);
		} catch ( QueryException $error ) {
			return 0;
		}
	}

	/** @param array<string,string> $data */
	private function insert_row_owned( int $table_id, int $batch_id, int $row_index, array $data, string $search_blob ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		$result = $wpdb->insert(
			Schema::rows_table(),
			array(
				'table_id'      => $table_id,
				'batch_id'      => $batch_id,
				'row_index'     => $row_index,
				'data'          => (string) wp_json_encode( $data ),
				'search_blob'   => $search_blob,
				'edit_revision' => 0,
				'updated_at'    => Clock::now_mysql(),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%d', '%s' )
		);

		return false === $result ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * @return bool false when the row is gone, or the write did not land.
	 *
	 * The inline grid editor commits a cell on blur and shows nothing back.
	 * A dropped write therefore leaves the NEW text sitting in the
	 * contenteditable cell while the database still holds the old one: the
	 * edit looks saved for the rest of the session and is simply absent on
	 * the next page load. Reporting it is what lets `GridController` answer
	 * the browser honestly.
	 */
	public function update_cell( int $row_id, string $col_key, string $value, string $search_blob ): bool {
		$row = $this->find( $row_id );
		if ( null === $row ) {
			return false;
		}
		try {
			return QueryLock::mutate(
				$row['table_id'],
				function () use ( $row_id, $col_key, $value, $search_blob ): bool {
					return $this->update_cell_owned( $row_id, $col_key, $value, $search_blob );
				},
				$row['batch_id']
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	private function update_cell_owned( int $row_id, string $col_key, string $value, string $search_blob ): bool {
		global $wpdb;

		$row = $this->find( $row_id );
		if ( null === $row ) {
			return false;
		}

		$data             = $row['data'];
		$data[ $col_key ] = $value;

		// Only `false` is a failure -- 0 means the row matched and the value
		// was already what was typed, which is what re-committing an
		// unchanged cell looks like and is not worth an error.
		//
		// edit_revision advances on EVERY accepted write to a row, not just
		// the public surface's writes: the revision's whole meaning is "how
		// many writes has this row absorbed", so an admin-grid edit between
		// a visitor's read and their update must read as stale too, or the
		// admin path would be a side door around optimistic concurrency.
		$table = Schema::rows_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant from Schema; every value goes through a placeholder, and edit_revision = edit_revision + 1 is a closed arithmetic fragment (a $wpdb->update() array value cannot express column arithmetic at all).
		return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET data = %s, search_blob = %s, edit_revision = edit_revision + 1, updated_at = %s WHERE id = %d", (string) wp_json_encode( $data ), $search_blob, Clock::now_mysql(), $row_id ) );
	}

	/**
	 * @param int[] $row_ids
	 */
	public function delete_rows( array $row_ids ): int {
		global $wpdb;
		$groups = array();
		foreach ( $this->by_ids( $row_ids ) as $row ) {
			$groups[ $row['table_id'] ][] = $row['id'];
		}
		ksort( $groups, SORT_NUMERIC );
		$deleted = 0;
		foreach ( $groups as $table_id => $ids ) {
			try {
				$deleted += QueryLock::mutate(
					(int) $table_id,
					static function () use ( $table_id, $ids ): int {
						global $wpdb;
						$table   = Schema::rows_table();
						$holders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
						$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE table_id = %d AND id IN ({$holders})", array_merge( array( (int) $table_id ), $ids ) ) );
						return is_int( $result ) ? $result : 0;
					}
				);
			} catch ( QueryException $error ) {
				return $deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Compare-and-swap whole-row update for the public write surface
	 * (dt#5): the write lands ONLY when the row's stored `edit_revision`
	 * equals the revision the CLIENT SAW. One atomic UPDATE decides both
	 * "is the row still there" and "has anyone written since" -- there is
	 * no read-then-write window to race inside, which is the whole point
	 * of optimistic concurrency here.
	 *
	 * `data` is the COMPLETE next cell map (the caller merged the payload
	 * over the stored row); `search_blob` must already be computed from
	 * that same map through `BatchWriter::search_blob()`.
	 *
	 * @param array<string,string> $data Complete next row data.
	 * @return string 'stored' | 'stale' (revision moved on) | 'missing' | 'error'.
	 */
	public function update_row( int $row_id, array $data, string $search_blob, int $expect_revision ): string {
		$row = $this->find( $row_id );
		if ( null === $row ) {
			return 'missing';
		}
		try {
			$scoped = static function () use ( $row, $row_id, $data, $search_blob, $expect_revision ): string {
				global $wpdb;
				$table = Schema::rows_table();

				// Scoped like delete_row(): table_id and batch_id are IN the
				// WHERE, so the atomic update also re-proves the row still
				// belongs to the table and live batch the caller validated
				// against -- a row moved to a superseded batch by a promotion
				// between validation and this statement answers 'stale', not
				// a write to an invisible row.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant from Schema; every value goes through a placeholder, and edit_revision = edit_revision + 1 is a closed arithmetic fragment (a $wpdb->update() array value cannot express column arithmetic at all).
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET data = %s, search_blob = %s, edit_revision = edit_revision + 1, updated_at = %s WHERE table_id = %d AND batch_id = %d AND id = %d AND edit_revision = %d", (string) wp_json_encode( $data ), $search_blob, Clock::now_mysql(), $row['table_id'], $row['batch_id'], $row_id, $expect_revision ) );

				if ( false === $updated ) {
					return 'error';
				}
				return 0 === (int) $updated ? 'stale' : 'stored';
			};
			return QueryLock::mutate(
				$row['table_id'],
				$scoped,
				null
			);
		} catch ( QueryException $error ) {
			return 'error';
		}
	}

	/**
	 * Compare-and-swap delete, scoped to ONE table's LIVE batch: the WHERE
	 * carries table_id and batch_id as well as the expected revision, so a
	 * row id from another table (or a row stranded in a superseded batch
	 * after a sync promoted a new one) can never be deleted through this
	 * method no matter what the request claimed.
	 *
	 * @return string 'deleted' | 'stale' (revision moved on) | 'missing' | 'error'.
	 */
	public function delete_row( int $table_id, int $batch_id, int $row_id, int $expect_revision ): string {
		try {
			return QueryLock::mutate(
				$table_id,
				function () use ( $table_id, $batch_id, $row_id, $expect_revision ): string {
					global $wpdb;
					$table = Schema::rows_table();

					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant from Schema; every value goes through a placeholder.
					$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE table_id = %d AND batch_id = %d AND id = %d AND edit_revision = %d", $table_id, $batch_id, $row_id, $expect_revision ) );

					if ( false === $deleted ) {
						return 'error';
					}
					return 0 === (int) $deleted ? 'stale' : 'deleted';
				},
				$batch_id
			);
		} catch ( QueryException $error ) {
			return 'error';
		}
	}

	/**
	 * Deletes one superseded batch.
	 *
	 * REFUSES when $batch_id is the table's ACTIVE batch. That is not a
	 * convenience check: the active batch is what the front end reads, there is
	 * no foreign key anywhere in this schema, and a re-materialisation mints
	 * fresh AUTO_INCREMENT ids -- so orphaning is permanent and there is no
	 * path back.
	 *
	 * @return int rows deleted; 0 when the refusal fires.
	 */
	public function purge_batch( int $table_id, int $batch_id, int $active_batch_id ): int {
		try {
			return QueryLock::run(
				$table_id,
				function () use ( $table_id, $batch_id, $active_batch_id ): int {
					global $wpdb;
					if ( $batch_id === $active_batch_id ) {
						return 0;
					}
					if ( QueryLock::supported() ) {
						$tables = Schema::tables_table();
						// A locking read observes a pending promotion even when the
						// caller already owns an older REPEATABLE READ snapshot.
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed Schema identifier and prepared table ID. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
						$current = $wpdb->get_var( $wpdb->prepare( "SELECT active_batch_id FROM {$tables} WHERE id = %d FOR UPDATE", $table_id ) );
						if ( '' !== $wpdb->last_error || ( null !== $current && $batch_id === (int) $current ) ) {
							return 0;
						}
					} else {
						$live = ( new TableRepository() )->find( $table_id );
						if ( null !== $live && $batch_id === $live->active_batch_id() ) {
							return 0;
						}
					}
					// Refusal is a read-only operation. Invalidate only after the
					// active-batch guard passes, while keeping the same ownership.
					return QueryLock::mutate(
						$table_id,
						function () use ( $table_id, $batch_id ): int {
							return $this->purge_batch_owned( $table_id, $batch_id );
						},
						$batch_id
					);
				}
			);
		} catch ( QueryException $error ) {
			return 0;
		}
	}

	private function purge_batch_owned( int $table_id, int $batch_id ): int {

		global $wpdb;
		$table = Schema::rows_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; both values go through placeholders.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE table_id = %d AND batch_id = %d", $table_id, $batch_id ) );
		if ( false !== $deleted ) {
			$index = Schema::index_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$index} WHERE table_id = %d AND batch_id = %d", $table_id, $batch_id ) );
		}

		return is_int( $deleted ) ? $deleted : 0;
	}

	public function next_batch_id( int $table_id ): int {
		global $wpdb;
		$table = Schema::rows_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant, aggregate max.
		$max = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(batch_id) FROM {$table} WHERE table_id = %d", $table_id ) );

		return $max + 1;
	}

	/**
	 * Commits a ChangeSet against one batch. Column additions and removals are
	 * the caller's job (they live on the table row, not here); this applies the
	 * cell and row parts.
	 *
	 * Refuses outright -- no write attempted -- when `$set->exceeds_cap()`.
	 * `apply()` is meant to run behind a caller that already checked this at
	 * preview time, but that caller does not exist yet, so this method cannot
	 * trust one: this guard is what actually stands between an oversized
	 * ChangeSet and a half-applied write, today.
	 *
	 * The cell updates, the row deletions, and the row insertions commit or
	 * roll back TOGETHER. An insert failing partway through `rows_added` must
	 * not leave the cell updates and deletes that already ran ahead of it
	 * applied -- an orphaned partial batch with no path back, same hazard as
	 * `purge_batch()`'s active-batch refusal exists to prevent.
	 *
	 * Plain `START TRANSACTION` is not safe to use unconditionally here:
	 * MySQL implicitly commits any transaction already open on this
	 * connection the instant a new one starts, which would silently commit a
	 * CALLER's in-progress transaction out from under it -- concretely, this
	 * connection's own `WP_UnitTestCase` wrapper during integration tests,
	 * but the same hazard applies to any future production caller that
	 * composes `apply()` into a larger transactional operation. When a
	 * transaction is already open (`@@autocommit = 0`), a SAVEPOINT is used
	 * instead: it nests inside the existing transaction without ending it.
	 *
	 * NOTE ON COVERAGE: no integration test can reach the plain
	 * `START TRANSACTION` branch. `WP_UnitTestCase_Base::set_up()` calls
	 * `start_transaction()`, which runs `SET autocommit = 0` before every test
	 * body, so `$nested` is always true in the suite -- while a real request
	 * runs at MySQL's default `autocommit = 1` and always takes the plain
	 * branch. Do not add a test for it; it is structurally unreachable, not
	 * missing. It was verified out-of-suite instead, via `wp eval-file` at
	 * `@@autocommit = 1`: a forced INSERT failure after an UPDATE and a DELETE
	 * rolled all three back. That probe was itself mutation-checked -- with
	 * `ROLLBACK` replaced by a no-op, all three of its assertions failed.
	 */
	public function apply( ChangeSet $set, int $table_id, int $batch_id, ColumnSet $columns, TypeCaster $caster ): void {
		try {
			QueryLock::mutate(
				$table_id,
				function () use ( $set, $table_id, $batch_id, $columns, $caster ): void {
					$this->apply_owned( $set, $table_id, $batch_id, $columns, $caster );
				},
				$batch_id
			);
		} catch ( QueryException $error ) {
			return;
		}
	}

	private function apply_owned( ChangeSet $set, int $table_id, int $batch_id, ColumnSet $columns, TypeCaster $caster ): void {
		$ids = array_unique( array_merge( array_keys( $set->cell_updates() ), array_keys( $set->rows_removed() ) ) );
		foreach ( $ids as $row_id ) {
			$row = $this->find( (int) $row_id );
			if ( null !== $row && ( $row['table_id'] !== $table_id || $row['batch_id'] !== $batch_id ) ) {
				return;
			}
		}
		if ( $set->exceeds_cap() ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session or advisory-lock statement: it names no table and returns no stored rows, so there is nothing to escape or cache.
		$nested = 0 === (int) $wpdb->get_var( 'SELECT @@autocommit' );

		// Exactly two fixed literals each, never built from request data --
		// pre-computed so each phpcs:ignore below covers a single-literal
		// $wpdb->query() call rather than an inline ternary+concat expression.
		$begin_sql    = $nested ? 'SAVEPOINT ' . self::APPLY_SAVEPOINT : 'START TRANSACTION';
		$commit_sql   = $nested ? 'RELEASE SAVEPOINT ' . self::APPLY_SAVEPOINT : 'COMMIT';
		$rollback_sql = $nested ? 'ROLLBACK TO SAVEPOINT ' . self::APPLY_SAVEPOINT : 'ROLLBACK';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $begin_sql is one of two fixed literals (see above); transaction control, not a data query. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		$wpdb->query( $begin_sql );

		$ok = $this->apply_within_transaction( $set, $table_id, $batch_id, $columns, $caster );

		if ( $ok ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $commit_sql is one of two fixed literals (see above); transaction control, not a data query. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
			$wpdb->query( $commit_sql );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $rollback_sql is one of two fixed literals (see above); transaction control, not a data query. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
			$wpdb->query( $rollback_sql );
		}
	}

	/**
	 * The actual work of apply(), run inside the transaction/savepoint that
	 * apply() opened. Returns false the instant any write fails, so apply()
	 * knows to roll back rather than commit a half-applied ChangeSet.
	 */
	private function apply_within_transaction( ChangeSet $set, int $table_id, int $batch_id, ColumnSet $columns, TypeCaster $caster ): bool {
		global $wpdb;

		foreach ( $set->cell_updates() as $row_id => $cells ) {
			$row = $this->find( (int) $row_id );
			if ( null === $row ) {
				continue;
			}

			$data = $row['data'];
			foreach ( $cells as $col_key => $value ) {
				$data[ $col_key ] = $value;
			}

			$rows_table = Schema::rows_table();

			// edit_revision advances here for the same reason it does in
			// update_cell_owned(): every accepted write counts, whichever
			// surface made it.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant from Schema; every value goes through a placeholder, and edit_revision = edit_revision + 1 is a closed arithmetic fragment.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$rows_table} SET data = %s, search_blob = %s, edit_revision = edit_revision + 1, updated_at = %s WHERE id = %d", (string) wp_json_encode( $data ), BatchWriter::search_blob( $data, $columns, $caster ), Clock::now_mysql(), (int) $row_id ) );

			if ( false === $updated ) {
				return false;
			}
		}

		if ( array() !== $set->rows_removed() ) {
			$ids        = array_map( 'intval', array_keys( $set->rows_removed() ) );
			$holders    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$rows_table = Schema::rows_table();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema identifiers and closed SQL fragments only; every data value is prepared before composition. Own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
			if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$rows_table} WHERE table_id = %d AND batch_id = %d AND id IN ({$holders})", array_merge( array( $table_id, $batch_id ), $ids ) ) ) ) {
				return false;
			}
		}

		$next = $this->next_row_index( $table_id, $batch_id );
		foreach ( $set->rows_added() as $data ) {
			$inserted = $this->insert_row( $table_id, $batch_id, $next, $data, BatchWriter::search_blob( $data, $columns, $caster ) );
			if ( 0 === $inserted ) {
				return false;
			}
			++$next;
		}

		return true;
	}

	/**
	 * `MAX(row_index) + 1`, never `COUNT(*)`: `row_index` carries no UNIQUE
	 * constraint, and deletes make `COUNT(*)` fall below `MAX(row_index)`, so
	 * a COUNT-based "next" value collides with a surviving row instead of
	 * extending past it -- same reasoning as `next_batch_id()`. Zero-based,
	 * unlike `next_batch_id()`: an empty batch's first row is index 0
	 * (matching `BatchWriter`'s own numbering), so a NULL `MAX()` (nothing in
	 * this batch yet) returns 0, not 1.
	 *
	 * Public (not private, despite `apply_within_transaction()` above being
	 * this class's only caller until now): `Ajax\GridController::add_row()`
	 * used `count( $table_id, $batch_id )` for the exact same purpose and hit
	 * the exact bug this method's own docblock describes -- see
	 * task-7-report.md's Finding 3. `count()` and `next_row_index()` answer
	 * different questions ("how many rows exist" vs. "what index does the
	 * next one get") that happen to coincide only when no row has ever been
	 * deleted from the batch.
	 */
	public function next_row_index( int $table_id, int $batch_id ): int {
		global $wpdb;
		$table = Schema::rows_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant, aggregate max.
		$max = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(row_index) FROM {$table} WHERE table_id = %d AND batch_id = %d", $table_id, $batch_id ) );

		return null === $max ? 0 : ( (int) $max + 1 );
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array{id:int,row_index:int,edit_revision:int,data:array<string,string>}
	 */
	private static function hydrate( array $row ): array {
		$decoded = json_decode( isset( $row['data'] ) ? (string) $row['data'] : '{}', true );
		$data    = array();

		if ( is_array( $decoded ) ) {
			foreach ( $decoded as $key => $value ) {
				$data[ (string) $key ] = is_scalar( $value ) ? (string) $value : '';
			}
		}

		return array(
			'id'            => (int) ( $row['id'] ?? 0 ),
			'row_index'     => (int) ( $row['row_index'] ?? 0 ),
			'edit_revision' => (int) ( $row['edit_revision'] ?? 0 ),
			'data'          => $data,
		);
	}
}
