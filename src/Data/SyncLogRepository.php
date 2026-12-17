<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Support\Clock;

/**
 * The per-run history of a table's syncs.
 *
 * `ops404_dt_tables` already carries `last_status`, `last_error` and
 * `last_sync_at` -- the CURRENT state, one row, overwritten every run. That
 * answers "is it working now" and nothing else, and the questions an admin
 * actually asks about an unattended job are historical: has this been failing
 * all week, did the row count fall off a cliff on Tuesday, is it flapping.
 * `ops404_dt_sync_log` was in the schema from the start for that, with
 * `rows_in`/`rows_out` and a `(table_id, started_at)` index; nothing had ever
 * written to it.
 *
 * @since 1.2.0
 */
final class SyncLogRepository {

	/**
	 * How many runs to keep per table.
	 *
	 * A log nobody trims is a table that grows forever on a site whose owner
	 * never looks at it: hourly on ten tables is 87,600 rows a year. Thirty
	 * covers "the last day or so of hourly runs, or a month of daily ones",
	 * which is the window in which anyone diagnoses a sync.
	 */
	public const KEEP_PER_TABLE = 30;

	public const STATUS_OK      = 'ok';
	public const STATUS_FAILED  = 'failed';
	public const STATUS_SKIPPED = 'skipped';

	/**
	 * The word an admin reads, not the value the database stores.
	 *
	 * `ucfirst()` on the raw status rendered "Ok" -- neither a word nor an
	 * answer to the question the column asks. It lives here, next to the
	 * constants, because two screens show these (the tables list's Status
	 * column and the editor's Source tab) and a status that reads "Synced" in
	 * one place and "Ok" in the other is the same defect twice.
	 *
	 * An EMPTY status is its own case, and the most informative of the four.
	 * A run is logged in two halves -- opened before, closed after -- so a row
	 * with a `started_at` and no status is the shape a run killed mid-flight
	 * leaves: a PHP timeout, a fatal, a worker killed by the host. "It stopped
	 * and never came back" is a different problem from "the source rejected
	 * us", and this is the only place it can be seen.
	 */
	public static function status_label( string $status ): string {
		return match ( $status ) {
			self::STATUS_OK      => __( 'Synced', '404ops-data-tables' ),
			self::STATUS_FAILED  => __( 'Failed', '404ops-data-tables' ),
			self::STATUS_SKIPPED => __( 'Nothing to sync', '404ops-data-tables' ),
			default              => __( 'Did not finish', '404ops-data-tables' ),
		};
	}

	/**
	 * Opens a run and returns its id, or 0 if the row could not be written.
	 *
	 * A run is logged in two halves deliberately. Writing one row at the END
	 * would lose exactly the runs worth having: a sync killed by a PHP timeout
	 * or a fatal leaves no trace at all, and "the log is empty" is
	 * indistinguishable from "it never ran". An open row with no `finished_at`
	 * says what actually happened -- it started and did not come back.
	 */
	public function start( int $table_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		$result = $wpdb->insert(
			Schema::sync_log_table(),
			array(
				'table_id'   => $table_id,
				'started_at' => Clock::now_mysql(),
				'status'     => '',
				'reason'     => '',
				'message'    => '',
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);

		return false === $result ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Closes a run.
	 *
	 * @param int    $log_id   From {@see self::start()}; 0 is accepted and ignored,
	 *                         so a failed log write never breaks the sync it logs.
	 * @param string $status   One of the STATUS_* constants.
	 * @param string $reason   Short machine-ish code, e.g. `http_404`, `no_source`.
	 * @param string $message  Human sentence, shown to the admin.
	 */
	public function finish( int $log_id, string $status, string $reason, string $message, int $rows_in = 0, int $rows_out = 0 ): bool {
		if ( $log_id <= 0 ) {
			return false;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		return false !== $wpdb->update(
			Schema::sync_log_table(),
			array(
				'finished_at' => Clock::now_mysql(),
				'status'      => $status,
				'reason'      => substr( $reason, 0, 40 ),
				'message'     => $message,
				'rows_in'     => max( 0, $rows_in ),
				'rows_out'    => max( 0, $rows_out ),
			),
			array( 'id' => $log_id ),
			array( '%s', '%s', '%s', '%s', '%d', '%d' ),
			array( '%d' )
		);
	}

	/**
	 * @return array<int,array<string,mixed>> Newest first.
	 */
	public function recent( int $table_id, int $limit = 10 ): array {
		global $wpdb;

		$table = Schema::sync_log_table();
		$limit = max( 1, min( self::KEEP_PER_TABLE, $limit ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant from Schema; both values go through placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE table_id = %d ORDER BY started_at DESC, id DESC LIMIT %d", $table_id, $limit ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Drops everything older than the newest {@see self::KEEP_PER_TABLE} runs.
	 *
	 * Two statements rather than a subquery on the same table, which MySQL
	 * refuses in a DELETE ("You can't specify target table ... for update in
	 * FROM clause") without a derived-table wrapper that reads worse than
	 * this does.
	 */
	public function trim( int $table_id ): void {
		global $wpdb;

		$table = Schema::sync_log_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; both values are placeholders.
		$cutoff = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE table_id = %d ORDER BY started_at DESC, id DESC LIMIT 1 OFFSET %d", $table_id, self::KEEP_PER_TABLE ) );

		if ( null === $cutoff ) {
			return;
		}

		// `id <=` rather than `started_at <`: two runs inside the same second
		// share a timestamp, and a timestamp comparison would either keep both
		// forever or delete the one still being written.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- as above.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE table_id = %d AND id <= %d", $table_id, (int) $cutoff ) );
	}

	/** Used by table deletion; the log has no meaning without its table. */
	public function delete_for_table( int $table_id ): bool {
		global $wpdb;

		$table = Schema::sync_log_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; the id is a placeholder.
		return false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE table_id = %d", $table_id ) );
	}
}
