<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Support\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * The append-only audit log for accepted public writes (dt#5 foundation):
 * WHO made WHAT KIND OF change to WHICH ROW of WHICH TABLE, and WHEN --
 * and deliberately nothing else.
 *
 * The values a write carried are CUSTOMER DATA and are never recorded
 * here. An audit row that quoted the cells would turn every visitor-edit
 * log into a second copy of the table's content -- one that ignores the
 * table's own retention (rows deleted by an editor would survive, quoted,
 * in the log), one more surface to think about on export and privacy
 * requests, and one whose size is unbounded in the value dimension no
 * matter what cap the table carries. WHO/WHEN/TABLE/ROW/OP is the
 * question this log exists to answer: "who changed this row, and when".
 *
 * APPEND-ONLY: rows are inserted and trimmed, never updated. There is no
 * method here that writes an existing row.
 *
 * BOUNDED like `SyncLogRepository`: at most KEEP_PER_TABLE entries per
 * table, trimmed after each append, so a table whose visitors edit hourly
 * cannot grow this log forever.
 *
 * @since 1.10.0
 */
final class WriteLogRepository {

	/**
	 * How many entries to keep per table. Generous next to the sync log's
	 * thirty: a public write surface is exactly the thing a site owner
	 * audits AFTER noticing something odd, and "who touched this row" is
	 * worth a deeper window than "did the sync run".
	 */
	public const KEEP_PER_TABLE = 500;

	public const OP_CREATE = 'create';
	public const OP_UPDATE = 'update';
	public const OP_DELETE = 'delete';

	public const KIND_EDITOR = 'editor';
	public const KIND_OWNER  = 'owner';
	/** An AI agent's approved write through Agent Gate (`Agent\RowWriter`); the user id is the acting user. */
	public const KIND_AGENT = 'agent';

	/**
	 * Appends one entry, then trims. Returns the entry's id, or 0 when the
	 * row could not be written -- the callers treat the audit log as
	 * best-effort (a write that landed is not un-written because its log
	 * line did not), so the 0 is for tests and diagnostics, not control
	 * flow.
	 *
	 * @param int    $table_id The table written to.
	 * @param int    $row_id   The row written (the DELETED row's id, for deletes).
	 * @param string $op       One OP_* constant.
	 * @param string $kind     KIND_EDITOR or KIND_OWNER -- how the actor was authorized.
	 * @param int    $user_id  Logged-in user id, 0 for a verified-email actor.
	 * @param string $email    Verified email, '' for a user actor.
	 */
	public function record( int $table_id, int $row_id, string $op, string $kind, int $user_id, string $email ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		$result = $wpdb->insert(
			Schema::write_log_table(),
			array(
				'table_id'    => $table_id,
				'row_id'      => $row_id,
				'op'          => substr( $op, 0, 16 ),
				'actor_kind'  => substr( $kind, 0, 8 ),
				'actor_id'    => $user_id,
				'actor_email' => substr( $email, 0, 191 ),
				'created_at'  => Clock::now_mysql(),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( false === $result ) {
			return 0;
		}

		$this->trim( $table_id );
		$logged = (int) $wpdb->insert_id;

		/**
		 * Fires after an accepted row write was logged (the public edit
		 * surface, the agent tools). dt#29: the outbound webhooks' row-level
		 * signal -- ids and the operation only, like the log itself.
		 *
		 * @param int    $table_id The table written to.
		 * @param int    $row_id   The row written (the deleted row's id, for deletes).
		 * @param string $op       One OP_* constant.
		 * @param string $kind     The actor kind (KIND_*).
		 */
		do_action( 'ops404_data_tables_row_written', $table_id, $row_id, $op, $kind );

		return $logged;
	}

	/**
	 * @return array<int,array<string,mixed>> Newest first.
	 */
	public function recent( int $table_id, int $limit = 10 ): array {
		global $wpdb;

		$table = Schema::write_log_table();
		$limit = max( 1, min( self::KEEP_PER_TABLE, $limit ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant from Schema; both values go through placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE table_id = %d ORDER BY created_at DESC, id DESC LIMIT %d", $table_id, $limit ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Drops everything older than the newest KEEP_PER_TABLE entries -- the
	 * same two-statement shape (and for the same MySQL reason) as
	 * `SyncLogRepository::trim()`.
	 */
	public function trim( int $table_id ): void {
		global $wpdb;

		$table = Schema::write_log_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; both values go through placeholders.
		$cutoff = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE table_id = %d ORDER BY created_at DESC, id DESC LIMIT 1 OFFSET %d", $table_id, self::KEEP_PER_TABLE ) );

		if ( null === $cutoff ) {
			return;
		}

		// `id <=`, not a timestamp comparison: two writes inside the same
		// second share one, and `created_at <` would keep both forever or
		// delete the entry being written.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- as above.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE table_id = %d AND id <= %d", $table_id, (int) $cutoff ) );
	}

	/** Used by table deletion; the audit of a table's rows has no meaning without it. */
	public function delete_for_table( int $table_id ): bool {
		global $wpdb;

		$table = Schema::write_log_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; the id is a placeholder.
		return false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE table_id = %d", $table_id ) );
	}
}
