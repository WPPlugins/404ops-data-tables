<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Support\Clock;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The two things a scheduled sync owed its buyers and did not ship with:
 * a way to NOTICE that the schedule has stopped running, and a way to hear
 * about a failure without going to look (#12).
 *
 * Both halves answer the same failure: WP-Cron fires on page views, so on a
 * quiet site the event simply does not run, and a table keeps serving stale
 * data under a `Next run` timestamp recent enough not to question. Nothing
 * about that is visible from the table itself -- `next_sync_at` is in the
 * past either way, and a past `next_sync_at` is exactly what a HEALTHY due
 * table also looks like one second before its run. The distinction this
 * class draws is "overdue by more than one full interval": a table whose
 * next run is an hour late on an hourly schedule is not "due", it is
 * evidence the scheduler is not firing.
 *
 * MISSED-CRON NOTICE: on an admin request, the due query is re-filtered
 * against that overdue test and a warning is rendered on this plugin's own
 * screens. No new cron event -- the whole point is to notice on a site
 * whose cron is dead, which a cron-based check cannot do, and which would
 * otherwise add a second event that fails exactly when the first one did.
 * Free sites never see it: without the add-on no schedule but manual can
 * be stored, and manual keeps `next_sync_at` NULL, which the due query
 * already excludes.
 *
 * FAILURE EMAIL: `SyncRunner::record()` fires
 * `ops404_data_tables_sync_recorded` on every exit; this class listens and
 * emails the site admin when a SCHEDULED run failed. `wp_doing_cron()`
 * gates it -- a manual "Sync now" failure is seen by the person whose
 * click caused it, and emailing them about the screen they are looking at
 * is the noise the throttle would otherwise have to absorb. One email per
 * table per day: a dead source that fails hourly would otherwise be 24
 * identical emails, which trains the recipient to filter them, which is
 * the same silence this exists to remove.
 *
 * @since 1.4.0
 */
final class SyncHealth {

	/**
	 * The option holding the per-table `Y-m-d H:i:s` of the last failure
	 * email sent, as `table_id => mysql`. A literal in
	 * `Uninstaller::options()` for the same reason as every other name
	 * there: uninstall.php runs without this autoloader.
	 */
	public const THROTTLE_OPTION = 'ops404_data_tables_sync_fail_mail';

	/**
	 * How long one table's failure stays quiet after an email. 86400
	 * written out rather than WordPress's DAY_IN_SECONDS: the constant is
	 * one WordPress defines at load, and the number is the number.
	 */
	public const THROTTLE_SECONDS = 86400;

	/**
	 * Upper bound on the due query behind the overdue check. The notice is
	 * a per-request admin concern, not a reconciliation job; a site whose
	 * overdue set does not fit in this has a dead cron and will say so
	 * through its first pages of tables.
	 */
	public const SCAN_LIMIT = 100;

	private TableRepository $tables;

	public function __construct( TableRepository $tables ) {
		$this->tables = $tables;
	}

	/**
	 * Constructed unconditionally (the email listener must exist on cron
	 * requests, where `is_admin()` is false); the notice half gates itself
	 * on the admin because `admin_notices` never fires anywhere else.
	 */
	public function register(): void {
		add_action( 'ops404_data_tables_sync_recorded', array( $this, 'on_sync_recorded' ), 10, 5 );

		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'render_overdue_notice' ) );
		}
	}

	/**
	 * The tables in `$due` that are overdue by more than one interval of
	 * their own schedule -- `due_for_sync()` answers "past next_sync_at";
	 * this answers "past it by a whole interval, and nobody moved it",
	 * which is the cron-stopped signature.
	 *
	 * Pure on purpose: the input is whatever the repository produced and
	 * the output is the same objects filtered, so the detection itself is
	 * provable with no WordPress, no database and no clock beyond the
	 * `$now_mysql` the caller chose.
	 *
	 * @param array<int,mixed> $due Result of `TableRepository::due_for_sync()`.
	 *                              Typed loose, not TableDef[], because the
	 *                              method's own contract is to SKIP anything
	 *                              that is not a TableDef rather than fatal
	 *                              on it -- the intent is a repository
	 *                              result, the guarantee is not one.
	 * @return TableDef[] Overdue tables, earliest first (the due query's order).
	 */
	public static function overdue( array $due, string $now_mysql ): array {
		$overdue = array();
		foreach ( $due as $table ) {
			if ( ! $table instanceof TableDef ) {
				continue;
			}

			$next = $table->next_sync_at();
			if ( null === $next ) {
				// Manual tables (and anything else the schema keeps NULL)
				// are not in `due_for_sync()`'s result to begin with; kept
				// as a guard so this stays correct on any input.
				continue;
			}

			// `next_run()` from the STORED next, not from now: the answer is
			// "when the following run would have been due", which is the
			// grace window. A manual schedule answers null and takes the
			// table out, same arithmetic `SyncRunner::record()` already
			// trusts for the forward schedule.
			$grace_end = Schedules::next_run( $table->sync_schedule(), $next );
			if ( null === $grace_end || ! Clock::is_before( $grace_end, $now_mysql ) ) {
				continue;
			}

			$overdue[] = $table;
		}

		return $overdue;
	}

	/**
	 * `admin_notices`: the missed-cron warning, on this plugin's own
	 * screens only. A warning a third-party plugin paints on every page of
	 * wp-admin is its own defect class; the email is the channel for the
	 * admin who never comes back, and this notice is for the one who does.
	 */
	public function render_overdue_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( $screen->id, array_keys( Menu::hooks() ), true ) ) {
			return;
		}

		$overdue = self::overdue( $this->tables->due_for_sync( Clock::now_mysql(), self::SCAN_LIMIT ), Clock::now_mysql() );
		if ( array() === $overdue ) {
			return;
		}

		$lines = array();
		foreach ( $overdue as $table ) {
			$grace_end = Schedules::next_run( $table->sync_schedule(), (string) $table->next_sync_at() );
			$late_by   = null === $grace_end ? '' : human_time_diff( (int) Clock::from_mysql( $grace_end )->getTimestamp(), (int) Clock::now_local()->getTimestamp() );

			$lines[] = sprintf(
				/* translators: 1: table name, 2: already-localized duration. */
				'<li>%1$s — %2$s</li>',
				'<a href="' . esc_url(
					Menu::page_url(
						Menu::SLUG_EDIT,
						array(
							'table' => $table->id(),
							'tab'   => 'source',
						)
					)
				) . '">' . esc_html( $table->name() ) . '</a>',
				esc_html(
					sprintf(
						/* translators: %s: duration, e.g. "3 hours". */
						__( 'no scheduled run has happened for %s', '404ops-data-tables' ),
						$late_by
					)
				)
			);
		}

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
			'warning',
			'<p>' . esc_html__( 'Scheduled syncs appear to have stopped running.', '404ops-data-tables' ) . '</p><ul>' . implode( '', $lines ) . '</ul>' .
			'<p>' . esc_html__( 'WP-Cron runs when pages are visited — on a quiet site it may need a real system cron. The next attempt is still scheduled and will run as soon as cron fires.', '404ops-data-tables' ) . '</p>',
			'csv-tables-sync-overdue'
		);
	}

	/**
	 * `ops404_data_tables_sync_recorded`: email the admin about a scheduled
	 * sync failure, at most once per table per day.
	 *
	 * The `$reason`/`$message` pair is exactly what `record()` wrote to the
	 * table row and the sync log -- the email carries the same sentence the
	 * Source tab will show later, not a second wording to keep in step.
	 *
	 * @param mixed       $table  TableDef as this plugin's own runner
	 *                             dispatches it; typed loose because
	 *                             do_action() delivers whatever any future
	 *                             dispatch site passes, and the instanceof
	 *                             below is the boundary, not a redundancy.
	 * @param string      $status A SyncLogRepository status constant.
	 * @param string      $reason Machine reason code recorded with it.
	 * @param string|null $message Human sentence recorded with it.
	 * @param string|null $next   The `next_sync_at` the run scheduled.
	 * @param string|null $now_mysql The throttle's "now", site-local MySQL --
	 *                              null (always, in production) reads the
	 *                              real clock. Exists so a test can pin a
	 *                              wall clock the way it pins the timezone,
	 *                              not as a caller-facing knob.
	 */
	public function on_sync_recorded( $table, $status, $reason, $message, $next, ?string $now_mysql = null ): void {
		if ( ! $table instanceof TableDef || SyncLogRepository::STATUS_FAILED !== $status ) {
			return;
		}

		$table_id = $table->id();

		// A manual "Sync now" fails in front of the person who clicked it;
		// the email exists for the run nobody watched.
		if ( ! wp_doing_cron() ) {
			return;
		}

		$now      = $now_mysql ?? Clock::now_mysql();
		$throttle = get_option( self::THROTTLE_OPTION, array() );
		$throttle = is_array( $throttle ) ? $throttle : array();
		$last     = isset( $throttle[ $table_id ] ) ? (string) $throttle[ $table_id ] : '';
		if ( '' !== $last && ! Clock::is_before( $last, Clock::add( $now, '-' . (int) self::THROTTLE_SECONDS . ' seconds' ) ) ) {
			return;
		}

		$next_human = is_string( $next ) && '' !== $next
			? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) Clock::from_mysql( $next )->getTimestamp() )
			: '';

		$body = sprintf(
			/* translators: %s: table name. */
			__( 'The scheduled sync of the table "%s" failed. The table is still showing its previous data.', '404ops-data-tables' ),
			$table->name()
		) . "\n\n" . (string) $message . "\n\n" .
			__( 'The sync log and the table\'s Source tab have the full history:', '404ops-data-tables' ) . "\n" .
			Menu::page_url(
				Menu::SLUG_EDIT,
				array(
					'table' => $table_id,
					'tab'   => 'source',
				)
			);

		if ( '' !== $next_human ) {
			/* translators: %s: already-localized date and time. */
			$body .= "\n\n" . sprintf( __( 'The next attempt is scheduled for %s, and will run as soon as cron fires.', '404ops-data-tables' ), $next_human );
		}

		$body .= "\n\n" . __( 'You will only get one email per table per day while this keeps failing.', '404ops-data-tables' );

		$sent = wp_mail(
			(string) get_option( 'admin_email' ),
			sprintf(
				'[%s] %s',
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				sprintf(
					/* translators: %s: table name. */
					__( 'Data Tables: a scheduled sync failed for "%s"', '404ops-data-tables' ),
					$table->name()
				)
			),
			$body
		);

		if ( $sent ) {
			$throttle[ $table_id ] = $now;
			update_option( self::THROTTLE_OPTION, $throttle, false );
		}
	}
}
