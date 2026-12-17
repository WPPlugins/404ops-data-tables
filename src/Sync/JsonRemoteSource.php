<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\JsonPointer;
use Ops404DataTables\Import\JsonReader;

/** Bounded public HTTPS GETs; no redirects, cookies or credential headers. */
final class JsonRemoteSource {
	public const MAX_PAGES       = 20;
	public const MAX_TOTAL_BYTES = 10485760;
	public const BUDGET_SECONDS  = 30;

	/** Syntax only; WordPress safe-URL validation also runs on every request. */
	public static function validate_url( string $url ): void {
		$parts = wp_parse_url( $url );
		if ( strlen( $url ) > 2048 || false === filter_var( $url, FILTER_VALIDATE_URL ) || ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) || ( isset( $parts['port'] ) && 443 !== $parts['port'] ) || 1 === preg_match( '/[\x00-\x20\x7f]/', rawurldecode( $url ) ) ) {
			throw self::unsafe();
		}
		// Public query parameters are supported; credential-bearing URLs are not.
		if ( isset( $parts['query'] ) && 1 === preg_match( '/(?:^|&)(?:access_token|api[_-]?key|token|secret|password|authorization|signature)=/i', rawurldecode( $parts['query'] ) ) ) {
			throw self::unsafe();
		}
	}

	/** @return mixed Decoded JSON tree. */
	public static function fetch_page( string $url, float $deadline, int &$bytes = 0 ) {
		self::validate_url( $url );
		if ( $deadline <= microtime( true ) || false === wp_http_validate_url( $url ) ) {
			throw self::unsafe();
		}
		// URL validation can involve DNS; do not reuse a pre-validation budget.
		$remaining = $deadline - microtime( true );
		if ( $remaining <= 0 ) {
			throw self::unsafe();
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => min( 10, $remaining ),
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => JsonReader::MAX_BYTES + 1,
				'headers'             => array(
					'Accept'          => 'application/json',
					'Accept-Encoding' => 'identity',
				),
				'decompress'          => false,
				'cookies'             => array(),
			)
		);
		if ( is_wp_error( $response ) || microtime( true ) > $deadline ) {
			throw new ImportException( esc_html__( 'The JSON source could not be reached within its time limit. Existing data was retained.', '404ops-data-tables' ) );
		}
		$status = wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			throw new ImportException( esc_html__( 'The JSON source returned an unsuccessful HTTP status or a redirect. Use a public final HTTPS URL.', '404ops-data-tables' ) );
		}
		$body  = wp_remote_retrieve_body( $response );
		$bytes = strlen( $body );
		return JsonReader::decode( $body );
	}

	/** @return \Generator<int,mixed> Each page is bounded and released after projection. */
	public static function pages( JsonSourceConfig $config ): \Generator {
		$url      = $config->url();
		$origin   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$seen     = array();
		$total    = 0;
		$deadline = microtime( true ) + self::BUDGET_SECONDS;
		$pointer  = null === $config->next_pointer() ? null : new JsonPointer( $config->next_pointer() );
		for ( $page = 0; $page < self::MAX_PAGES; ++$page ) {
			self::validate_url( $url );
			if ( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $origin || isset( $seen[ $url ] ) ) {
				throw self::unsafe();
			}
			$seen[ $url ] = true;
			$bytes        = 0;
			$tree         = self::fetch_page( $url, $deadline, $bytes );
			$total       += $bytes;
			if ( $total > self::MAX_TOTAL_BYTES ) {
				throw new ImportException( esc_html__( 'The JSON source exceeds the total download limit. No partial replacement was published.', '404ops-data-tables' ) );
			}
			yield $tree;
			if ( null === $pointer ) {
				return;
			}
			$next = $pointer->select( $tree );
			if ( ! $next['found'] || ( null !== $next['value'] && ! is_string( $next['value'] ) ) ) {
				throw new ImportException( esc_html__( 'The JSON pagination field is missing or invalid. No partial replacement was published.', '404ops-data-tables' ) );
			}
			if ( null === $next['value'] ) {
				return;
			}
			$url = $next['value'];
			unset( $tree );
		}
		throw new ImportException( esc_html__( 'The JSON source exceeds the page limit. No partial replacement was published.', '404ops-data-tables' ) );
	}

	private static function unsafe(): ImportException {
		return new ImportException( esc_html__( 'The JSON URL is not permitted, repeats a page, or changes origin. Use a public HTTPS URL without credentials.', '404ops-data-tables' ) );
	}
}
