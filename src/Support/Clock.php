<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Support;

defined( 'ABSPATH' ) || exit;

/**
 * THE time helper. Every DATETIME this plugin writes comes from here, and no
 * column anywhere in `Database\Schema` carries a time-valued SQL default.
 *
 * The rule this class exists to enforce: never mix the MySQL server clock with
 * WP-local time. A column defaulting to the DB server clock and compared
 * against a WP-local cutoff silently disables scans on any positive-offset
 * timezone -- a defect this estate has already shipped once.
 *
 * `now_mysql()` is WP-LOCAL, because every stored timestamp in this plugin is
 * WP-local and is compared against other WP-local values. `now_utc()` exists
 * only for callers that genuinely need an absolute instant (cron scheduling,
 * which WordPress itself keeps in UTC).
 *
 * @since 0.1.0
 */
final class Clock {

	public const MYSQL = 'Y-m-d H:i:s';

	public static function utc(): \DateTimeZone {
		return new \DateTimeZone( 'UTC' );
	}

	public static function site_timezone(): \DateTimeZone {
		return wp_timezone();
	}

	public static function now_utc(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', self::utc() );
	}

	public static function now_local(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', self::site_timezone() );
	}

	/**
	 * WP-LOCAL 'Y-m-d H:i:s'. This is what every DATETIME column stores.
	 */
	public static function now_mysql(): string {
		return self::now_local()->format( self::MYSQL );
	}

	public static function mysql( \DateTimeImmutable $dt ): string {
		return $dt->format( self::MYSQL );
	}

	/**
	 * Interprets a stored 'Y-m-d H:i:s' as WP-local, matching what
	 * `now_mysql()` wrote.
	 */
	public static function from_mysql( string $sql ): \DateTimeImmutable {
		try {
			return new \DateTimeImmutable( $sql, self::site_timezone() );
		} catch ( \Exception $e ) {
			return self::now_local();
		}
	}

	/**
	 * Applies a relative modifier to a stored MySQL string and returns a stored
	 * MySQL string, so callers never have to leave the string domain.
	 */
	public static function add( string $mysql, string $modifier ): string {
		$moved = self::from_mysql( $mysql )->modify( $modifier );

		return false === $moved ? $mysql : $moved->format( self::MYSQL );
	}

	/**
	 * Chronological comparison of two stored MySQL strings. Lexicographic
	 * comparison happens to agree for this format, but callers should not have
	 * to know that.
	 */
	public static function is_before( string $a, string $b ): bool {
		return self::from_mysql( $a ) < self::from_mysql( $b );
	}
}
