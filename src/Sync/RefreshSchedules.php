<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Support\Clock;

/**
 * The AUTO-REFRESH schedule vocabulary, and the arithmetic that turns one
 * into the next due moment.
 *
 * A separate vocabulary from {@see Schedules} on purpose, despite the similar
 * shape. `Schedules` is the SYNC feature's stored promise: its values live in
 * the schema's `sync_schedule` column, its availability is the add-on's to
 * unlock, and its interval floor is what the schema's index was built for.
 * Auto-refresh is the REFRESH feature's stored promise: it lives in the
 * table's own settings JSON, it is offered on every install (the whole point
 * of this slice is that a retained copy needs no add-on to re-read), and its
 * presets are off/hourly/twicedaily/daily. Sharing a class would couple two
 * features that must be able to move separately -- and would drag the sync
 * feature's Pro-unlock seam into a setting free stores on its own.
 *
 * PRESETS ONLY, and that is a promise rather than a limitation: WP-Cron on a
 * site without a real system cron fires when somebody visits a page, so any
 * interval promise finer than "hourly" would be a control that lies on most
 * of the installs that would reach for it. Custom cron expressions were the
 * named deferral for exactly this reason (dt#18's follow-up brief); if they
 * ever arrive they arrive here as additional members of VALUES, never as
 * free-form strings -- a free-form expression stored in settings JSON is one
 * typo away from a schedule that never computes a next run at all.
 *
 * @since 3.1.0
 */
final class RefreshSchedules {

	public const OFF        = 'off';
	public const HOURLY     = 'hourly';
	public const TWICEDAILY = 'twicedaily';
	public const DAILY      = 'daily';

	/**
	 * The stored vocabulary. A stored value is not a label: validation reads
	 * this list, never `labels()`, so sanitizing a POST never runs the
	 * translation layer and the arithmetic below cannot be broken by a
	 * wording change -- the same rule `Schedules::VALUES` states for sync.
	 *
	 * @var string[]
	 */
	public const VALUES = array( self::OFF, self::HOURLY, self::TWICEDAILY, self::DAILY );

	/** @return array<string,string> value => label, for a <select>. */
	public static function labels(): array {
		return array(
			self::OFF        => __( 'Never (refresh by hand)', '404ops-data-tables' ),
			self::HOURLY     => __( 'Every hour', '404ops-data-tables' ),
			self::TWICEDAILY => __( 'Twice a day', '404ops-data-tables' ),
			self::DAILY      => __( 'Once a day', '404ops-data-tables' ),
		);
	}

	public static function is_valid( string $schedule ): bool {
		return in_array( $schedule, self::VALUES, true );
	}

	/**
	 * Anything unrecognised -- including a hand-crafted POST carrying a
	 * custom cron expression -- stores as off. Never refresh on a guess: a
	 * value this class cannot compute a next run for would otherwise sit in
	 * the settings as a schedule that neither runs nor goes away.
	 */
	public static function sanitize( string $schedule ): string {
		return self::is_valid( $schedule ) ? $schedule : self::OFF;
	}

	/**
	 * When a table on this schedule should next refresh, or null for off.
	 *
	 * Measured from NOW rather than from the stored next moment, for the same
	 * reason `Schedules::next_run()` measures from now: cron drift on a
	 * low-traffic site can run a tick hours late, and adding an interval to
	 * an already-stale timestamp would leave the table due on every tick
	 * until it caught up. The caller passes the moment the run (or the
	 * schedule save) happened; this only does the arithmetic.
	 */
	public static function next_run( string $schedule, ?string $from_mysql = null ): ?string {
		// `is_valid()`, deliberately NOT a user-facing sanitize: this is
		// arithmetic on a schedule name, and an unrecognised value behaves
		// exactly like off -- null, no next run -- rather than throwing.
		$interval = match ( self::is_valid( $schedule ) ? $schedule : self::OFF ) {
			self::HOURLY     => '+1 hour',
			self::TWICEDAILY => '+12 hours',
			self::DAILY      => '+1 day',
			default          => null,
		};

		if ( null === $interval ) {
			return null;
		}

		return Clock::add( $from_mysql ?? Clock::now_mysql(), $interval );
	}
}
