<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * Which webhook URLs this site will ever send to (dt#29). A webhook is the
 * site making requests on an administrator's say-so, so the URL is the
 * classic server-side request forgery lever: "notify http://127.0.0.1:8080/
 * admin" or the cloud metadata address. Refused unless explicitly allowed:
 *
 *  - http or https only, a host, no credentials in the URL, bounded length;
 *  - core's own `wp_http_validate_url()` (the check `wp_safe_remote_*`
 *    runs: no loopback or private IPv4 ranges, the safe ports);
 *  - and every address the host resolves to must be PUBLIC -- not private,
 *    loopback, link-local (169.254/16, the metadata address), CGNAT or
 *    otherwise reserved, IPv4 or IPv6 (`FILTER_FLAG_NO_PRIV_RANGE |
 *    FILTER_FLAG_NO_RES_RANGE`), which also covers what core's check does
 *    not (link-local, IPv6).
 *
 * Checked when an endpoint is SAVED and again before EVERY delivery (DNS
 * can change), and the request itself goes through `wp_safe_remote_post()`
 * with redirects off. The one way past it is deliberate and in code: the
 * `ALLOW_FILTER` answering true for a host (an intranet receiver, a local
 * test server) -- never a setting a form can flip.
 */
final class UrlGuard {

	/** `( bool $allow, string $host )`: true lets a private or loopback host receive webhooks. */
	public const ALLOW_FILTER = 'ops404_data_tables_webhook_allow_host';

	public const MAX_URL = 2048;

	/**
	 * Why $url may not receive webhooks (a closed reason code), or null.
	 */
	public static function refusal( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url || strlen( $url ) > self::MAX_URL ) {
			return 'invalid';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return 'invalid';
		}

		$host = strtolower( trim( (string) $parts['host'], '[]' ) );
		if ( self::allowed_private( $host ) ) {
			return null;
		}

		if ( false === wp_http_validate_url( $url ) ) {
			return 'private_host';
		}

		$addresses = filter_var( $host, FILTER_VALIDATE_IP ) ? array( $host ) : self::resolve( $host );
		if ( array() === $addresses ) {
			return 'unresolvable';
		}
		foreach ( $addresses as $address ) {
			if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || self::special( $address ) ) {
				return 'private_host';
			}
		}

		return null;
	}

	/**
	 * Whether the code-level filter lets $host (private or loopback) receive.
	 */
	public static function allowed_private( string $host ): bool {
		return true === apply_filters( self::ALLOW_FILTER, false, $host ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- ALLOW_FILTER is the constant 'ops404_data_tables_webhook_allow_host' (prefixed); the sniff cannot resolve class constants.
	}

	/** The admin-facing sentence for a refusal code. */
	public static function message( string $code ): string {
		switch ( $code ) {
			case 'private_host':
				return __( 'That address points at this server, a private network or a reserved range, which webhooks never call.', '404ops-data-tables' );
			case 'unresolvable':
				return __( 'That host name does not resolve, so nothing could be sent to it.', '404ops-data-tables' );
			default:
				return __( 'Enter a complete http:// or https:// address, without a user name or password in it.', '404ops-data-tables' );
		}
	}

	/**
	 * Ranges PHP's NO_PRIV/NO_RES flags leave open: shared address space
	 * (CGNAT, 100.64.0.0/10) and IPv4-mapped IPv6 of a private address.
	 */
	private static function special( string $address ): bool {
		if ( str_starts_with( $address, '::ffff:' ) ) {
			$mapped = substr( $address, 7 );

			return false !== filter_var( $mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && ( false === filter_var( $mapped, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || self::special( $mapped ) );
		}
		if ( false !== filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$long = ip2long( $address );

			return false !== $long && ( $long & 0xFFC00000 ) === ( ip2long( '100.64.0.0' ) & 0xFFC00000 );
		}

		return false;
	}

	/**
	 * Every IPv4 and IPv6 address a host name resolves to.
	 *
	 * @return list<string>
	 */
	private static function resolve( string $host ): array {
		$out  = array();
		$ipv4 = gethostbynamel( $host );
		if ( is_array( $ipv4 ) ) {
			$out = $ipv4;
		}
		if ( function_exists( 'dns_get_record' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed AAAA lookup is an ordinary "no IPv6 address" answer, not an error to show.
			$records = @dns_get_record( $host, DNS_AAAA );
			foreach ( is_array( $records ) ? $records : array() as $record ) {
				if ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
					$out[] = $record['ipv6'];
				}
			}
		}

		return array_values( array_unique( $out ) );
	}
}
