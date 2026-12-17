<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Support\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * Per-table, per-day render and interaction counters, stored locally. No
 * external analytics, no identifiers, no IP addresses -- two integers per table
 * per day, which is exactly what "is anyone actually using this table?"
 * requires and nothing more.
 *
 * `handle()` is the ONLY `nopriv` WRITE in this plugin, so its blast radius is
 * deliberately tiny: it verifies a nonce, checks the id against a REAL row
 * (see below), clamps to one increment per request, and can do nothing but
 * add 1 to an integer. It writes with `INSERT ... ON DUPLICATE KEY UPDATE`
 * against the `UNIQUE KEY (table_id, day)`, which is why `UsageTrackerTest`
 * seeds THREE days rather than one.
 *
 * Deviation from task-9-brief.md's pinned body (documented in
 * task-9-report.md): the pinned `handle()` sanitised `table_id` with
 * `absint()` but never checked it against a real `ops404_dt_tables` row.
 * `absint()` alone does not make an id "bounded" in any meaningful sense --
 * every positive integer is still accepted, and the `UNIQUE KEY (table_id,
 * day)` only stops a REPEAT of the same id from duplicating a row; it does
 * nothing to stop a `nopriv` caller sweeping table_id = 1..N and leaving N
 * new permanent rows behind, one per distinct id, forever. That is exactly
 * the "a client-supplied id list needs an ownership check, not just
 * sanitising" trap progress.md already documents for
 * `GridController::delete_rows()`. `table_exists()` closes it. The AJAX
 * response is IDENTICAL (`wp_send_json_success()`) whether the id was real
 * or not -- only the write is skipped -- because a response that differed
 * would let an unauthenticated caller enumerate which table ids exist,
 * which is its own information leak the task-9 security brief separately
 * calls out ("must not leak anything").
 *
 * The existence check lives in `handle()`, not in `record_render()` /
 * `record_interaction()` themselves: those two stay unconditional primitives
 * a trusted internal caller can use directly (matching their pinned
 * signatures exactly, and matching `GridController::set_cells()` vs.
 * `delete_rows()`'s own established split -- the check belongs at the point
 * client-supplied data crosses the trust boundary, not on every internal
 * caller of a lower-level method).
 *
 * COUNTER INTEGRITY, for whoever turns this on. The beacon's nonce is minted
 * for user 0 on a public page, so for logged-out visitors it is one shared
 * token, identical site-wide, valid ~12-24h, and printed in the HTML of every
 * page that embeds a table. It authenticates nothing about the caller and
 * throttles nothing -- anyone who can view the page can replay it. These
 * counters are therefore a "is anyone using this table?" signal, NOT an
 * auditable number: treat them the way you would a hit counter, never as
 * something to bill or report on. That is deliberate and it is not worth
 * fixing with a per-IP throttle: the only throttle that would raise the bar is
 * keyed on IP, and storing IPs -- hashed or not -- is personal data under
 * GDPR, which would hand this plugin a disclosure obligation it does not
 * currently have (see the "no identifiers, no IP addresses" claim above, which
 * is a promise the readme repeats) in exchange for protecting a vanity number.
 * The DB-write cost of a replay is also a rounding error next to the full
 * WordPress bootstrap admin-ajax.php already pays for the same request.
 *
 * @since 0.1.0
 */
final class UsageTracker {

	public const ACTION = 'ops404_dt_usage';
	public const NONCE  = 'ops404_dt_usage';

	/**
	 * Filter name for `enabled()`. Default false in 1.0.0.
	 */
	public const FILTER_ENABLED = 'ops404_dt_usage_tracking';

	/**
	 * Where the owner's own answer is stored; see `enabled()`.
	 *
	 * ITS OWN OPTION, not a key in `Support\Settings`. That bag is written
	 * with `update_option( ..., false )` -- explicitly NOT autoloaded -- and
	 * `enabled()` is called by `Frontend\Renderer` once per embedded table on
	 * every front-end request. Routing this through Settings put a real
	 * uncached DB query on the render hot path, in the one place this plugin
	 * optimises hardest and whose cost the readme promises is zero. A
	 * standalone option is autoloaded, so it arrives with the options
	 * WordPress already fetches at bootstrap and costs nothing to read.
	 *
	 * Caught by `RendererWrapperIdTest` blowing up on an unstubbed
	 * `get_option()` -- a unit test noticing a query appear where there had
	 * been none.
	 */
	public const OPTION = 'ops404_data_tables_usage_tracking';

	/**
	 * Whether the front-end usage beacon runs at all.
	 *
	 * OFF by default in 1.0.0, deliberately, because 1.0.0 ships no reader for
	 * what it collects: `totals()` and `daily()` have no caller outside tests,
	 * and their consumer -- `Report\UsageReport` and the Reports screen -- is a
	 * later task that is not built. Left on, every anonymous view of an
	 * embedded table would POST to admin-ajax.php, which boots ALL of
	 * WordPress and performs a DB write, to move two integers no screen in this
	 * version can display. On a page-cached site that is worse than it sounds:
	 * the cached HTML costs zero PHP, and the beacon turns each of those free
	 * views back into a full uncached bootstrap plus a write.
	 *
	 * Everything downstream of this switch is built and tested -- the handler,
	 * the schema, the counters, the existence check. Turning it on is one line:
	 *
	 *     add_filter( 'ops404_dt_usage_tracking', '__return_true' );
	 *
	 * THE READER NOW EXISTS (`Admin\ReportsScreen`, 1.3.0) and the default is
	 * still false. That is a deliberate departure from the note this docblock
	 * used to carry -- "flip the default in the same change that ships the
	 * Reports screen" -- and the reason is in the paragraph above it, which
	 * did not stop being true when the screen arrived: on a page-cached site
	 * the beacon turns every free cached view back into a full WordPress
	 * bootstrap plus a write. Defaulting that on would impose a real cost on
	 * every site with an embedded table, including the majority who will never
	 * look at the numbers.
	 *
	 * It would also make the readme lie. "Rendering a table makes no outbound
	 * request of its own, so a cached page costs exactly nothing" is a
	 * standing promise and a genuine selling point next to competitors that
	 * phone home; a default-on beacon contradicts it in the first sentence.
	 *
	 * So it is an OPT-IN, offered where the data is -- the Reports screen
	 * explains the trade and carries the switch. The stored setting is only
	 * this filter's DEFAULT, so a site can still force it either way in code,
	 * and `add_filter( 'ops404_dt_usage_tracking', '__return_false' )` still
	 * wins over an owner who turned it on.
	 */
	public static function enabled(): bool {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::FILTER_ENABLED is the literal, properly-prefixed constant 'ops404_dt_usage_tracking' declared above; phpcs cannot resolve a class-constant hook name statically.
		return (bool) apply_filters( self::FILTER_ENABLED, (bool) get_option( self::OPTION, false ) );
	}

	public function register(): void {
		// No reader, no endpoint. When the beacon is off, the nopriv action is
		// never registered at all -- `Frontend\Renderer` correspondingly stops
		// emitting `data-usage-nonce`, and `beacon()` in assets/js/table.js
		// already returns early on an empty nonce, so no request is ever sent.
		// All three facts move together; none of them is left half-on.
		if ( ! self::enabled() ) {
			return;
		}

		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ), 10 );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'handle' ), 10 );
	}

	public function handle(): void {
		check_ajax_referer( self::NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() ran above.
		$table_id = isset( $_POST['table_id'] ) ? absint( wp_unslash( $_POST['table_id'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';

		if ( 0 === $table_id ) {
			wp_send_json_error( array(), 400 );
		}

		// A nonexistent-but-well-formed id is treated EXACTLY like a real one
		// from the response's point of view (always success below); only the
		// write is skipped. See this class's own docblock.
		if ( self::table_exists( $table_id ) ) {
			// Exactly one increment per request. Nothing else happens here.
			if ( 'interaction' === $kind ) {
				$this->record_interaction( $table_id );
			} else {
				$this->record_render( $table_id );
			}
		}

		wp_send_json_success();
	}

	public function record_render( int $table_id ): void {
		$this->bump( $table_id, 'renders' );
	}

	public function record_interaction( int $table_id ): void {
		$this->bump( $table_id, 'interactions' );
	}

	/**
	 * Whether $table_id names a row that genuinely exists in
	 * `ops404_dt_tables` right now. `handle()`'s only caller for this method
	 * -- the one place client-supplied input reaches it.
	 */
	private static function table_exists( int $table_id ): bool {
		global $wpdb;
		$table = Schema::tables_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed Schema constant; the id goes through a placeholder.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d", $table_id ) );
	}

	private function bump( int $table_id, string $column ): void {
		global $wpdb;

		$table  = Schema::usage_table();
		$day    = substr( Clock::now_mysql(), 0, 10 );
		$others = 'renders' === $column ? 'interactions' : 'renders';

		// The column name is chosen from a two-entry internal set, never from
		// user input; every value goes through a placeholder.
		$sql = "INSERT INTO {$table} (table_id, day, {$column}, {$others})
				VALUES (%d, %s, 1, 0)
				ON DUPLICATE KEY UPDATE {$column} = {$column} + 1";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a fixed Schema constant; $column/$others come from this method's own two-entry set; both values use placeholders.
		$wpdb->query( $wpdb->prepare( $sql, $table_id, $day ) );
	}

	/**
	 * @return array{renders:int,interactions:int}
	 */
	public function totals( int $table_id, int $days = 30 ): array {
		global $wpdb;

		$table = Schema::usage_table();
		$since = substr( Clock::add( Clock::now_mysql(), '-' . max( 1, $days ) . ' days' ), 0, 10 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own-table read for the admin usage report: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; the report must match the live counters, so it is not cached.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed Schema constant; {$table} must stay on THIS line -- a phpcs:ignore comment only covers the line immediately below it, and phpcs attributes an interpolation error to the line the token textually sits on, not the line the string literal starts on (see progress.md's "phpcs:ignore misses by one line" trap).
				"SELECT COALESCE(SUM(renders),0) AS renders, COALESCE(SUM(interactions),0) AS interactions FROM {$table}
				 WHERE table_id = %d AND day >= %s",
				$table_id,
				$since
			),
			ARRAY_A
		);

		return array(
			'renders'      => is_array( $row ) ? (int) $row['renders'] : 0,
			'interactions' => is_array( $row ) ? (int) $row['interactions'] : 0,
		);
	}

	/**
	 * Every table's totals in ONE query.
	 *
	 * `totals()` answers for a single table, which is right for a detail view
	 * and wrong for a list: the Reports screen shows every table a site has,
	 * and calling `totals()` per row is N queries to render one page. A site
	 * with sixty tables would issue sixty aggregates for a screen that exists
	 * to answer one question.
	 *
	 * Returns only tables that have rows in the window; the screen fills in
	 * zeroes for the rest, because "this table exists and nobody looked at it"
	 * is the most useful line on the page and a JOIN that dropped it would
	 * hide exactly the tables worth deleting.
	 *
	 * @return array<int,array{renders:int,interactions:int}> Keyed by table id.
	 */
	public function totals_by_table( int $days = 30 ): array {
		global $wpdb;

		$table = Schema::usage_table();
		$since = substr( Clock::add( Clock::now_mysql(), '-' . max( 1, $days ) . ' days' ), 0, 10 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own-table read for the admin usage report: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; the report must match the live counters, so it is not cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed Schema constant; {$table} must stay on THIS line, see totals()'s note on phpcs:ignore missing by one line.
				"SELECT table_id, COALESCE(SUM(renders),0) AS renders, COALESCE(SUM(interactions),0) AS interactions FROM {$table}
				 WHERE day >= %s GROUP BY table_id",
				$since
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();

		foreach ( $rows as $row ) {
			$out[ (int) $row['table_id'] ] = array(
				'renders'      => (int) $row['renders'],
				'interactions' => (int) $row['interactions'],
			);
		}

		return $out;
	}

	/**
	 * @return array<int,array{day:string,renders:int,interactions:int}>
	 */
	public function daily( int $table_id, int $days = 30 ): array {
		global $wpdb;

		$table = Schema::usage_table();
		$since = substr( Clock::add( Clock::now_mysql(), '-' . max( 1, $days ) . ' days' ), 0, 10 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own-table read for the admin usage report: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; the report must match the live counters, so it is not cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed Schema constant.
				"SELECT day, renders, interactions FROM {$table}
				 WHERE table_id = %d AND day >= %s ORDER BY day ASC LIMIT 366",
				$table_id,
				$since
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'day'          => (string) $row['day'],
					'renders'      => (int) $row['renders'],
					'interactions' => (int) $row['interactions'],
				);
			},
			$rows
		);
	}
}
