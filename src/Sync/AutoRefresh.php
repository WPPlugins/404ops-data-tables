<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Support\Clock;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The cron event that refreshes RETAINED sources on their schedule. THE
 * TIMED HALF of the refresh story.
 *
 * dt#18 shipped manual refresh for retained file sources, the registered
 * PHP-array sources, this site's own content snapshots and the private
 * Sheets source, and named the schedule as the follow-up decision. This is
 * that decision. The manual path stays the manual path: this class adds
 * ONLY the timer, the due selection and the bookkeeping around it.
 *
 * ONE REFRESH PATH. The event runs {@see FileRefreshService::refresh()} --
 * literally the same object and method the tables list' "Refresh source"
 * action runs -- so a scheduled refresh cannot drift from a manual one: the
 * same source readers, the same caps, the same atomic batch promotion, the
 * same "failure leaves the previous batch live" contract. This class never
 * re-implements a row of the replace pipeline, and it never touches the SYNC
 * columns: `next_sync_at` and `sync_schedule` belong to `SyncRunner`'s
 * feature, refreshable source kinds and syncable source kinds are disjoint
 * vocabularies, and `FileRefreshService::record()` already leaves them alone.
 *
 * ONE EVENT, BOUNDED. `ops404_data_tables_auto_refresh` is a single hourly
 * WordPress event that scans for DUE tables (settings-carried
 * `auto_refresh_next_at` at or before now) and runs at most
 * {@see self::MAX_PER_RUN} of them, oldest-refreshed-first: a table whose
 * last auto-refresh is furthest in the past -- never-refreshed counting as
 * the oldest -- goes first, so a site that adds more scheduled tables than
 * one tick can finish degrades to "everything runs, some of it late", never
 * to "the same first few run forever". Whatever is left over is still due on
 * the next tick, because only a table that actually ran has its
 * `auto_refresh_next_at` moved forward.
 *
 * PER-SOURCE OPT-IN. A table auto-refreshes only when its own setting says
 * so AND its source kind is one `FileRefreshService::refreshable_source_types()`
 * can re-read -- the same gate the manual link is drawn behind, so a source
 * that cannot refresh by hand can never auto-refresh either. The gate runs
 * at SELECTION time, not just at save time: a table whose source kind
 * changed after its schedule was stored (a CSV table re-pointed at a URL,
 * say) is skipped, never run against a source it no longer has. Live MySQL
 * tables are exempt by construction -- db_mysql is not a refreshable kind;
 * their data IS current, read at view time, and the Source tab says so.
 *
 * HONEST STATE. Every run writes when it ran, what happened (ok / failed /
 * stopped) and, on a failure, the reason -- the same admin-ready sentence
 * the manual path would have shown. A failed refresh has already left the
 * previous batch live (that is `Importer::resync()`'s contract, not ours);
 * what this class adds is the record that the SCHEDULED attempt happened
 * and why it produced nothing.
 *
 * THE MAX-ATTEMPTS GUARD. A permanently broken source on an hourly schedule
 * would otherwise be re-read every hour forever. A table may carry a cap:
 * after that many CONSECUTIVE failed scheduled attempts, auto-refresh turns
 * itself off for the table (the setting reads off; the failure and the stop
 * stay recorded). A success resets the streak. Re-saving the Source tab's
 * schedule resets it too -- an admin action is the "try again" signal.
 *
 * @since 3.1.0
 */
final class AutoRefresh {

	/**
	 * The single cron event. Listed in `Uninstaller::cron_hooks()` so an
	 * uninstall clears it whether or not this file is ever loaded again.
	 */
	public const HOOK = 'ops404_data_tables_auto_refresh';

	/**
	 * Tables per tick. A cap, not a queue: the rest stay due for the next
	 * tick. Ten retained-file reads are local work; even ten Sheets fetches
	 * stay far inside a default max_execution_time, and an estate larger
	 * than that simply spills into the next hour rather than timing out
	 * mid-run and starving the tail.
	 */
	public const MAX_PER_RUN = 10;

	/**
	 * Best-effort throttle for overlapping ticks, the same shape as the Pro
	 * sync scheduler's lock. Atomic per-table ownership lives in
	 * `Importer::resync()`; this transient only stops two ticks from racing
	 * through the same due list.
	 */
	public const LOCK_TRANSIENT = 'ops404_dt_auto_refresh_lock';

	/** Long enough to cover a full capped run, short enough to self-heal. */
	public const LOCK_SECONDS = 900;

	/**
	 * Upper bound on the per-table max-attempts guard a form may store.
	 * Big enough to be meaningless for an hourly table (100 failures is
	 * four days of trying), small enough that a crafted POST cannot store
	 * an absurd integer.
	 */
	public const MAX_ATTEMPTS_CAP = 100;

	/**
	 * The table-setting keys this feature owns, under ONE prefix so they
	 * read as a group in the settings JSON and so `patch_auto_refresh()` can
	 * refuse to write anything else.
	 */
	public const KEY_SCHEDULE     = 'auto_refresh';
	public const KEY_MAX_ATTEMPTS = 'auto_refresh_max_attempts';
	public const KEY_NEXT_AT      = 'auto_refresh_next_at';
	public const KEY_LAST_AT      = 'auto_refresh_last_at';
	public const KEY_OUTCOME      = 'auto_refresh_last_outcome';
	public const KEY_ERROR        = 'auto_refresh_last_error';
	public const KEY_FAILURES     = 'auto_refresh_failures';

	/** @var string[] Every key this class may write through the repository patch. */
	public const SETTING_KEYS = array(
		self::KEY_SCHEDULE,
		self::KEY_MAX_ATTEMPTS,
		self::KEY_NEXT_AT,
		self::KEY_LAST_AT,
		self::KEY_OUTCOME,
		self::KEY_ERROR,
		self::KEY_FAILURES,
	);

	/** Outcome values recorded with {@see self::KEY_OUTCOME}. */
	public const OUTCOME_OK      = 'ok';
	public const OUTCOME_FAILED  = 'failed';
	public const OUTCOME_STOPPED = 'stopped';

	private TableRepository $tables;
	private FileRefreshService $refresher;

	public function __construct( TableRepository $tables, FileRefreshService $refresher ) {
		$this->tables    = $tables;
		$this->refresher = $refresher;
	}

	public function register(): void {
		// Wrapped rather than hooked directly, for the same reason the Pro
		// sync scheduler wraps: run_due() answers how many tables it ran,
		// which is what makes it testable, and an action callback that
		// returns a value is a WordPress contract violation -- do_action()
		// discards it.
		add_action( self::HOOK, array( $this, 'on_cron' ) );

		// Scheduled on BOTH activation and boot. The activation hook alone
		// is lost forever on an upgrade (it never re-runs) and on a site
		// restored from a database dump whose cron option came across
		// without the event; boot alone would leave a fresh activation
		// unscheduled until the next full request. `ensure_scheduled()` is
		// its own no-double-schedule guard, so both callers are safe.
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Idempotent by inspection: the wp_next_scheduled check IS the
	 * no-double-schedule discipline, the same shape the Pro sync scheduler
	 * and every cron registration in this estate uses.
	 */
	public static function ensure_scheduled(): void {
		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		// HOURLY IS THE FLOOR, not the resolution: the finest preset an
		// hourly-floored event can honour is one hour, and the event must
		// fire at least that often for the hourly preset to mean anything.
		// The per-table due moment lives in the table's settings, so the
		// event firing more often than any table needs costs one paged scan
		// that finds nothing due.
		wp_schedule_event( time(), 'hourly', self::HOOK );
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** The hook callback. See register() for why this is not run_due() itself. */
	public function on_cron(): void {
		$this->run_due();
	}

	/**
	 * Runs every due table the per-tick cap allows, oldest-refreshed first.
	 *
	 * @return int How many tables were actually run.
	 */
	public function run_due(): int {
		if ( ! $this->acquire_lock() ) {
			return 0;
		}

		try {
			$due = $this->due_tables( Clock::now_mysql() );

			foreach ( $due as $table ) {
				// No try around this call, and for the same reason the Pro
				// sync scheduler gives: run_one() catches \Throwable itself
				// and records a state on every path, so a broken table
				// returns rather than throws and has its next moment moved
				// forward before it does -- that is what stops one broken
				// table from starving the queue.
				$this->run_one( $table );
			}

			return count( $due );
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Refreshes ONE table through the manual path and records the schedule's
	 * own honest state. Public so an admin-side caller and the test suite
	 * drive exactly what the event drives.
	 *
	 * @return array{outcome:string,message:string,rows:int,stopped:bool}
	 */
	public function run_one( TableDef $table ): array {
		$now = Clock::now_mysql();

		try {
			// THE SAME PATH the tables list' "Refresh source" action runs.
			// On success this has already promoted the new batch and written
			// the table's shared last_status/last_error; on failure it has
			// already recorded the failure there and thrown with the
			// admin-ready sentence, the previous batch still live.
			$outcome = $this->refresher->refresh( $table );

			return $this->record( $table, $now, self::OUTCOME_OK, SyncLogRepository::STATUS_OK, '', $outcome['rows'] );
		} catch ( ImportException $error ) {
			return $this->record( $table, $now, self::OUTCOME_FAILED, SyncLogRepository::STATUS_FAILED, $error->getMessage(), 0 );
		} catch ( \Throwable $error ) {
			// The catch-all exists because this runs unattended, and the
			// message is deliberately NOT $e->getMessage(): an arbitrary
			// throwable's message can carry a path or a query, and this
			// string renders in wp-admin. `SyncRunner` logs the detail to
			// the error log on the same reasoning.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the admin gets a safe sentence; the detail has to go somewhere, and the log is the only channel that can hold it.
			error_log( sprintf( '404ops Data Tables: scheduled refresh of table %d failed unexpectedly: %s', $table->id(), $error->getMessage() ) );

			return $this->record(
				$table,
				$now,
				self::OUTCOME_FAILED,
				SyncLogRepository::STATUS_FAILED,
				esc_html__( 'The scheduled refresh stopped unexpectedly. The table still shows its previous data. Check your site’s error log for the details.', '404ops-data-tables' ),
				0
			);
		}
	}

	/**
	 * Writes the schedule's own state: when it last ran, what happened, the
	 * failure streak, and the next due moment -- measured from the moment
	 * THIS run happened, never from the stale stored one (see
	 * `RefreshSchedules::next_run()` for why). Scheduled forward after a
	 * failure too: retrying a struggling source on every tick is exactly the
	 * behaviour the guard exists to end, not a feature to emulate.
	 *
	 * The ledger is read FRESH, not from the TableDef this run started with:
	 * the failure streak only means anything if it counts the attempts the
	 * store already recorded, and the schedule read back is the one stored
	 * NOW -- an admin who re-saved the schedule while this refresh ran has
	 * said something about the future that this bookkeeping must not
	 * overwrite.
	 *
	 * @return array{outcome:string,message:string,rows:int,stopped:bool}
	 */
	private function record( TableDef $table, string $now, string $outcome, string $status, string $message, int $rows ): array {
		$current  = $this->tables->find( $table->id() );
		$settings = null !== $current ? $current->settings() : $table->settings();
		$schedule = RefreshSchedules::sanitize( (string) ( $settings[ self::KEY_SCHEDULE ] ?? RefreshSchedules::OFF ) );
		$max      = self::max_attempts_of( $settings );
		$failures = self::int_of( $settings[ self::KEY_FAILURES ] ?? 0 );

		if ( self::OUTCOME_OK === $outcome ) {
			$failures = 0;
		} else {
			++$failures;
		}

		$stopped = self::OUTCOME_FAILED === $outcome && $max > 0 && $failures >= $max;
		$next    = RefreshSchedules::next_run( $schedule, $now );

		if ( $stopped ) {
			// The guard trips by turning the setting OFF -- the one state
			// every reader (the select, the due scan, this class) already
			// treats as "do not run", so there is no third state to forget.
			// The failure stays recorded underneath, and the sentence says
			// what happened and what re-enables it.
			$schedule = RefreshSchedules::OFF;
			$next     = null;
			$message  = sprintf(
				/* translators: 1: the failure reason. 2: the attempt cap. */
				_x( '%1$s Auto-refresh has been switched off after %2$d failed attempts; fix the source and set a schedule again to re-enable it.', 'auto-refresh guard stop notice', '404ops-data-tables' ),
				$message,
				$max
			);
		}

		$this->tables->patch_auto_refresh(
			$table->id(),
			array(
				self::KEY_SCHEDULE => $schedule,
				self::KEY_NEXT_AT  => $next,
				self::KEY_LAST_AT  => $now,
				self::KEY_OUTCOME  => $stopped ? self::OUTCOME_STOPPED : $outcome,
				self::KEY_ERROR    => $message,
				self::KEY_FAILURES => $failures,
			)
		);

		/**
		 * Fires after a SCHEDULED auto-refresh outcome is recorded, with
		 * what was written. Nothing in this plugin listens yet: the failure
		 * email is the named future slice that coordinates with dt#12's
		 * sync-failure email policy. Manual refreshes do not fire this --
		 * the person who clicked the link is watching the report already,
		 * the same reasoning `SyncHealth` applies to manual syncs.
		 *
		 * @param TableDef    $table   The table that ran, as this run saw it.
		 * @param string      $status  A SyncLogRepository status constant.
		 * @param string      $outcome ok, failed, or stopped (the guard tripped).
		 * @param string      $message Human sentence recorded with it; '' on success.
		 * @param string|null $next    The next due moment this run stored, or null.
		 */
		do_action( 'ops404_data_tables_auto_refresh_recorded', $table, $status, $stopped ? self::OUTCOME_STOPPED : $outcome, $message, $next );

		return array(
			'outcome' => $stopped ? self::OUTCOME_STOPPED : $outcome,
			'message' => $message,
			'rows'    => $rows,
			'stopped' => $stopped,
		);
	}

	/**
	 * The due tables this tick should run: scheduled, refreshable-kind, due,
	 * oldest-refreshed-first, capped.
	 *
	 * A paged light scan rather than one grand query -- the schedule lives in
	 * the table's settings JSON on purpose (per-table config travels with the
	 * table, duplicates with it, and dies with it; no schema column or index
	 * is added for it), so "which tables are due" is a scan. The scan reads
	 * id, source type and settings only -- no column definitions, no rows --
	 * and the cap means a huge estate pays a few bounded pages per tick,
	 * never an unbounded walk.
	 *
	 * @return TableDef[] At most MAX_PER_RUN, oldest-refreshed first.
	 */
	private function due_tables( string $now_mysql ): array {
		$candidates = array();
		$offset     = 0;

		do {
			$page = $this->tables->scan_settings( TableRepository::MAX_LIMIT, $offset );

			foreach ( $page as $row ) {
				// The SAME gate the manual link is drawn behind, checked at
				// run time and not just at save time: a source kind that
				// cannot refresh by hand cannot auto-refresh, and a table
				// whose kind changed after its schedule was stored is
				// skipped rather than run against a source it no longer
				// has. Live MySQL tables are not a refreshable kind at all:
				// their data IS current, read at view time.
				if ( ! in_array( $row['source_type'], FileRefreshService::refreshable_source_types(), true ) ) {
					continue;
				}

				$schedule = RefreshSchedules::sanitize( (string) ( $row['settings'][ self::KEY_SCHEDULE ] ?? RefreshSchedules::OFF ) );
				if ( RefreshSchedules::OFF === $schedule ) {
					continue;
				}

				$next = $row['settings'][ self::KEY_NEXT_AT ] ?? null;
				if ( ! is_string( $next ) || '' === $next || Clock::is_before( $now_mysql, $next ) ) {
					// Never scheduled, or not due yet. (The stored moments
					// are this plugin's own 'Y-m-d H:i:s' writes; anything
					// else in the key is treated as not-due rather than
					// guessed at.)
					continue;
				}

				// Oldest-refreshed-first: never-run counts as the oldest.
				// The tie-breaks make the order fully deterministic, so a
				// capped tick runs the same tables on two identical sites.
				$last                     = $row['settings'][ self::KEY_LAST_AT ] ?? '';
				$candidates[ $row['id'] ] = array(
					is_string( $last ) && '' !== $last ? $last : '0000-00-00 00:00:00',
					$next,
					$row['id'],
				);
			}

			$offset    += TableRepository::MAX_LIMIT;
			$page_count = count( $page );
		} while ( TableRepository::MAX_LIMIT === $page_count );

		uasort(
			$candidates,
			static function ( array $a, array $b ): int {
				return $a <=> $b;
			}
		);

		$chosen = array_slice( array_keys( $candidates ), 0, self::MAX_PER_RUN, true );

		$out = array();
		foreach ( $chosen as $id ) {
			$table = $this->tables->find( $id );
			if ( null !== $table ) {
				$out[] = $table;
			}
		}

		return $out;
	}

	/** @param array<string,mixed> $settings */
	private static function max_attempts_of( array $settings ): int {
		return min( self::MAX_ATTEMPTS_CAP, max( 0, self::int_of( $settings[ self::KEY_MAX_ATTEMPTS ] ?? 0 ) ) );
	}

	/** A settings-JSON integer that refuses to be anything else. */
	private static function int_of( mixed $value ): int {
		return is_int( $value ) ? $value : ( is_numeric( $value ) ? (int) $value : 0 );
	}

	private function acquire_lock(): bool {
		if ( false !== get_transient( self::LOCK_TRANSIENT ) ) {
			return false;
		}

		set_transient( self::LOCK_TRANSIENT, time(), self::LOCK_SECONDS );

		return true;
	}

	private function release_lock(): void {
		delete_transient( self::LOCK_TRANSIENT );
	}
}
