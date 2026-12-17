<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * A server-side execution cap for one SELECT, where the server supports one.
 *
 * The site's own database is shared with the site itself, so a builder query
 * that scans a huge postmeta table must not hold a connection for minutes:
 *
 *  - MariaDB >= 10.1.2: `SET STATEMENT max_statement_time=<s> FOR SELECT ...`
 *    (MariaDB ignores MySQL's optimizer hint, and has no MAX_EXECUTION_TIME).
 *  - MySQL >= 5.7.8: the `/*+ MAX_EXECUTION_TIME(<ms>) *\/` optimizer hint
 *    right after SELECT (it applies to read-only SELECTs, which is all this
 *    builder ever runs).
 *  - Anything older or unrecognised: the statement runs UNCHANGED, bounded
 *    only by its LIMIT and PHP's own timeouts -- a named limit, stated in
 *    docs/query-builder.md, never a pretended cap.
 *
 * Applied AFTER `$wpdb->prepare()`, to a statement the Compiler built and
 * proved read-only; the wrapper adds only integers this class formats.
 *
 * Pure PHP.
 *
 * @since 3.19.0
 */
final class ExecutionTimeout {

	/**
	 * @param string $sql         A prepared statement that starts with `SELECT `.
	 * @param string $server_info `$wpdb->db_server_info()`, e.g. `8.0.36` or `5.5.5-10.11.6-MariaDB-1:10.11.6+maria~ubu2204`.
	 * @param int    $ms          The cap in milliseconds (at least 1).
	 */
	public static function wrap( string $sql, string $server_info, int $ms ): string {
		$ms = max( 1, $ms );
		if ( 0 !== strncasecmp( $sql, 'SELECT ', 7 ) ) {
			return $sql;
		}

		$mode = self::mode( $server_info );
		if ( 'mariadb' === $mode ) {
			return sprintf( 'SET STATEMENT max_statement_time=%s FOR %s', number_format( $ms / 1000, 3, '.', '' ), $sql );
		}
		if ( 'mysql' === $mode ) {
			return sprintf( 'SELECT /*+ MAX_EXECUTION_TIME(%d) */ %s', $ms, substr( $sql, 7 ) );
		}

		return $sql;
	}

	/**
	 * `mariadb`, `mysql` or `none` for a server version string.
	 */
	public static function mode( string $server_info ): string {
		if ( false !== stripos( $server_info, 'mariadb' ) ) {
			// MariaDB behind the MySQL 5.5 replication prefix reports "5.5.5-10.x.y-MariaDB".
			$info = (string) preg_replace( '/^5\.5\.5-/', '', $server_info );
			if ( 1 === preg_match( '/^([0-9]+)\.([0-9]+)\.([0-9]+)/', $info, $m ) && version_compare( $m[1] . '.' . $m[2] . '.' . $m[3], '10.1.2', '>=' ) ) {
				return 'mariadb';
			}

			return 'none';
		}
		if ( 1 === preg_match( '/^([0-9]+)\.([0-9]+)\.([0-9]+)/', $server_info, $m ) && version_compare( $m[1] . '.' . $m[2] . '.' . $m[3], '5.7.8', '>=' ) ) {
			return 'mysql';
		}

		return 'none';
	}
}
