<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Fixed-window counters that cannot be raced past their limit: the bound a
 * PUBLIC surface spending the site owner's own money needs (dt#29, the
 * visitor "Ask about this table" -- every question is a paid call on the
 * owner's AI key).
 *
 * ATOMIC, NOT READ-THEN-WRITE. A get/set counter lets N concurrent requests
 * all read "4 of 5" and all pass. Here the increment and the limit check are
 * ONE statement: with a persistent object cache, `wp_cache_incr()` (atomic
 * in Redis/Memcached) against a key `wp_cache_add()` seeded; without one,
 * a single `UPDATE ... SET option_value = option_value + 1 WHERE ... <
 * limit` on the window's transient row, whose affected-row count is the
 * answer. Either way a spent window answers false to every caller.
 *
 * The windows are transients (`ops404_data_tables_rl_<digest>`), so core's
 * expired-transient sweep collects them and the uninstaller's transient
 * purge removes them; the bucket names (which may carry a hashed visitor
 * address) are hashed into the key, never stored.
 */
final class RateLimiter {

	/** Transient name prefix (carries the plugin's frozen persisted-state marker). */
	public const PREFIX = 'ops404_data_tables_rl_';

	private const GROUP = 'ops404_data_tables_rl';

	/**
	 * Takes one unit from $bucket's current window. False when the window's
	 * $limit is already spent (or $limit is not positive): the caller must
	 * then refuse, having consumed nothing.
	 *
	 * @param string $bucket What is being limited, e.g. "visitor:<hash>" or "table:12".
	 * @param int    $limit  Units per window.
	 * @param int    $window Window length in seconds.
	 */
	public static function take( string $bucket, int $limit, int $window ): bool {
		if ( $limit <= 0 || $window <= 0 ) {
			return false;
		}

		$key = self::key( $bucket, $window );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::GROUP, $window );
			$count = wp_cache_incr( $key, 1, self::GROUP );

			return false !== $count && $count <= $limit;
		}

		if ( false === get_transient( $key ) ) {
			set_transient( $key, 0, $window );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the atomic increment-under-limit IS the point: one statement decides, so concurrent requests cannot all pass; the cached copy is dropped right below. Values go through placeholders.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = option_value + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d', $wpdb->options, '_transient_' . $key, $limit ) );
		wp_cache_delete( '_transient_' . $key, 'options' );

		return 1 === (int) $updated;
	}

	/**
	 * How many units $bucket's current window has used (for tests and
	 * diagnostics; never a gate -- take() is the gate).
	 */
	public static function used( string $bucket, int $window ): int {
		$key = self::key( $bucket, $window );
		if ( wp_using_ext_object_cache() ) {
			return (int) wp_cache_get( $key, self::GROUP );
		}

		return (int) get_transient( $key );
	}

	private static function key( string $bucket, int $window ): string {
		$slot = (int) floor( time() / $window );

		return self::PREFIX . substr( hash( 'sha256', $bucket . '|' . $window . '|' . $slot ), 0, 32 );
	}
}
