<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Support\Clock;

/**
 * The `sync_schedule` vocabulary, and the arithmetic that turns one into a
 * `next_sync_at`.
 *
 * The set is fixed at manual/hourly/daily because it is what the schema's
 * `sync_schedule VARCHAR(20)` and its `(sync_schedule, next_sync_at)` index
 * were built for, and because WP-Cron cannot honestly promise finer than that:
 * on a site without a real system cron, events fire when somebody visits a
 * page. Offering "every 5 minutes" would be a control that lies on most of the
 * installs that would want it.
 *
 * @since 1.2.0
 */
final class Schedules {

	public const MANUAL = 'manual';
	public const HOURLY = 'hourly';
	public const DAILY  = 'daily';

	/**
	 * The filter the add-on answers to unlock the automatic schedules.
	 *
	 * Free code NEVER asks `Pro\Gate::is_pro()` -- that is the rule this
	 * plugin is built on, and it is what makes the free path identical to a
	 * build with no add-on present. Free offers the vocabulary it can honour
	 * on its own (manual only) and lets whoever can honour more say so.
	 */
	public const FILTER = 'ops404_data_tables_sync_schedules';

	/**
	 * The stored vocabulary, separate from what it is CALLED.
	 *
	 * `is_valid()` reads this rather than `labels()` deliberately: validating
	 * a POST value should not run the translation layer, and a version that
	 * did could not be unit-tested without stubbing `__()` -- which is a
	 * signal, not an inconvenience. A stored value is not a label and must not
	 * change when somebody improves the wording or a locale loads.
	 *
	 * @var string[]
	 */
	public const VALUES = array( self::MANUAL, self::HOURLY, self::DAILY );

	/** @return array<string,string> value => label, for a <select>. */
	public static function labels(): array {
		return array(
			self::MANUAL => __( 'Only when I click Sync now', '404ops-data-tables' ),
			self::HOURLY => __( 'Every hour', '404ops-data-tables' ),
			self::DAILY  => __( 'Once a day', '404ops-data-tables' ),
		);
	}

	public static function is_valid( string $schedule ): bool {
		return in_array( $schedule, self::VALUES, true );
	}

	/**
	 * The schedules THIS SITE may actually store.
	 *
	 * Free answers manual only: without the add-on nothing registers a cron
	 * event, so storing "hourly" would be a setting that saves, displays, and
	 * never runs -- the precise class of silent no-op this whole feature was
	 * built to remove. `Pro\Sync\Scheduler` is what makes the other two
	 * honourable, so the add-on is what adds them.
	 *
	 * @return string[]
	 */
	public static function available(): array {
		/**
		 * Filters which sync schedules this site can store.
		 *
		 * @param string[] $schedules Schedule values the site can honour.
		 */
		/** @var mixed $allowed Any plugin may return anything from a filter. */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::FILTER is the literal, properly-prefixed constant 'ops404_data_tables_sync_schedules' declared above; phpcs cannot resolve a class-constant hook name statically.
		$allowed = apply_filters( self::FILTER, array( self::MANUAL ) );

		// The @var above is what makes this a live branch rather than a dead
		// one: phpstan-wordpress otherwise infers apply_filters()'s return
		// from its own second argument and calls the is_array() check always
		// true. That inference trusts every registered callback to behave,
		// which third-party code on a public hook is not obliged to do. Same
		// reasoning, same shape, as `Admin\TableEditorScreen::tabs()`.
		if ( ! is_array( $allowed ) || array() === $allowed ) {
			return array( self::MANUAL );
		}

		// Intersected with VALUES, not trusted: a filter is third-party code,
		// and an unrecognised string here would be written straight into
		// `sync_schedule` where `next_run()` cannot compute a next run for it
		// -- a table that is scheduled and permanently not due.
		$allowed = array_values( array_intersect( self::VALUES, $allowed ) );

		return array() === $allowed ? array( self::MANUAL ) : $allowed;
	}

	/**
	 * Called by the add-on to answer {@see self::FILTER} with the full set.
	 *
	 * A named method rather than the add-on writing its own closure, so the
	 * thing that unlocks scheduling is one call with one definition. It lives
	 * in free because free owns the vocabulary; only the ANSWER is paid for.
	 */
	public static function unlock(): void {
		add_filter( self::FILTER, static fn(): array => self::VALUES );
	}

	/**
	 * Anything unrecognised, or not available on this site, falls back to
	 * manual: never sync on a guess, and never store a promise this site
	 * cannot keep.
	 */
	public static function sanitize( string $schedule ): string {
		return in_array( $schedule, self::available(), true ) ? $schedule : self::MANUAL;
	}

	/**
	 * When a table on this schedule should next run, or null for manual.
	 *
	 * NULL, not a far-future date, for manual. `due_for_sync()` filters on
	 * `next_sync_at <= now` and the column is nullable, so null takes the row
	 * out of the due query entirely rather than leaving it to be re-examined
	 * on every tick forever.
	 *
	 * Measured from NOW rather than from the previous `next_sync_at`. Cron
	 * drift on a low-traffic site can leave a run hours late, and adding an
	 * hour to a timestamp that is already three hours old schedules the next
	 * run two hours in the past -- which reads as due immediately, so the
	 * table syncs on every tick until it catches up.
	 */
	public static function next_run( string $schedule, ?string $from_mysql = null ): ?string {
		// `is_valid()`, deliberately NOT `sanitize()`. This is arithmetic on a
		// schedule name -- "what does hourly mean" -- and the answer does not
		// depend on whether THIS site is licensed to store hourly. Routing it
		// through availability would make a pure calculation depend on a
		// filter, and would answer null for an hourly table on a site whose
		// licence had lapsed, quietly rewriting a stored schedule the lapse is
		// supposed to preserve.
		$interval = match ( self::is_valid( $schedule ) ? $schedule : self::MANUAL ) {
			self::HOURLY => '+1 hour',
			self::DAILY  => '+1 day',
			default      => null,
		};

		// The clock is read only when it is going to be used. A manual table
		// has no next run to compute, so asking what time it is would be a
		// pointless option read on every save -- and it is what made this
		// method impossible to test without a WordPress timezone.
		if ( null === $interval ) {
			return null;
		}

		return Clock::add( $from_mysql ?? Clock::now_mysql(), $interval );
	}
}
