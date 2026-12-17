<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one webhook delivery (dt#29), from WP-Cron: never inside the request
 * that changed the table, so a slow or dead receiver can never slow down or
 * fail a save.
 *
 * SIGNED. The body is exactly the JSON the change feed built; the request
 * carries `X-CSV-Tables-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of
 * "<t>.<body>" under the endpoint's secret>` (the timestamp is inside the
 * MAC, so a receiver can refuse a replayed delivery), plus
 * `X-CSV-Tables-Event` and `X-CSV-Tables-Delivery` (a stable id across
 * retries, for idempotent receivers).
 *
 * SAFE. Before every attempt the endpoint must still exist and be active,
 * and its URL must still pass `UrlGuard` (DNS can change after saving);
 * then `wp_safe_remote_post()` -- core's own unsafe-URL rejection -- with
 * redirects OFF (a 3xx is a failure, never followed to wherever it points),
 * a short timeout and a bounded response read. Only a host the code-level
 * `UrlGuard::ALLOW_FILTER` explicitly allows goes through
 * `wp_remote_post()` instead.
 *
 * BOUNDED RETRIES. A network error, 408, 425, 429 or 5xx is retried, at
 * most MAX_ATTEMPTS attempts in all, after the BACKOFF delays (1 min, 5
 * min, 30 min, 2 h); any other answer is final. Every attempt writes one
 * `DeliveryLog` line; nothing else about the attempt is kept.
 */
final class Deliverer {

	public const CRON_HOOK    = 'ops404_data_tables_webhook_deliver';
	public const MAX_ATTEMPTS = 5;

	/** Seconds before attempt 2, 3, 4, 5. */
	public const BACKOFF = array( 60, 300, 1800, 7200 );

	public const TIMEOUT          = 5;
	public const SIGNATURE_HEADER = 'X-CSV-Tables-Signature';
	public const EVENT_HEADER     = 'X-CSV-Tables-Event';
	public const DELIVERY_HEADER  = 'X-CSV-Tables-Delivery';

	public function register(): void {
		add_action( self::CRON_HOOK, array( $this, 'deliver' ) );
	}

	/**
	 * Schedules one delivery attempt.
	 *
	 * @param array{id:string,endpoint:string,event:string,table_id:int,attempt:int,body:string} $delivery
	 */
	public static function schedule( array $delivery, int $when ): bool {
		return true === wp_schedule_single_event( $when, self::CRON_HOOK, array( $delivery ) );
	}

	/**
	 * The signature header's value for a body.
	 */
	public static function sign( string $secret, int $timestamp, string $body ): string {
		return 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
	}

	/**
	 * The cron callback: one attempt, then a retry or a final log line.
	 *
	 * @param mixed $delivery The scheduled delivery.
	 */
	public function deliver( $delivery ): void {
		if ( ! is_array( $delivery ) || ! isset( $delivery['id'], $delivery['endpoint'], $delivery['event'], $delivery['table_id'], $delivery['attempt'], $delivery['body'] ) || ! is_string( $delivery['body'] ) ) {
			return;
		}
		$delivery = array(
			'id'       => (string) $delivery['id'],
			'endpoint' => (string) $delivery['endpoint'],
			'event'    => (string) $delivery['event'],
			'table_id' => (int) $delivery['table_id'],
			'attempt'  => max( 1, (int) $delivery['attempt'] ),
			'body'     => $delivery['body'],
		);

		$result  = $this->attempt( $delivery );
		$outcome = $result['outcome'];

		if ( $result['retry'] && $delivery['attempt'] < self::MAX_ATTEMPTS ) {
			$next            = $delivery;
			$next['attempt'] = $delivery['attempt'] + 1;
			$outcome         = self::schedule( $next, time() + self::BACKOFF[ $delivery['attempt'] - 1 ] ) ? 'retrying' : 'failed';
		} elseif ( $result['retry'] ) {
			$outcome = 'failed';
		}

		DeliveryLog::add(
			array(
				'delivery' => $delivery['id'],
				'endpoint' => $delivery['endpoint'],
				'event'    => $delivery['event'],
				'table_id' => $delivery['table_id'],
				'attempt'  => $delivery['attempt'],
				'outcome'  => $outcome,
				'code'     => $result['code'],
			)
		);
	}

	/**
	 * One attempt, no retry decision: the outcome, its closed code, and
	 * whether the failure is worth retrying.
	 *
	 * @param array{id:string,endpoint:string,event:string,table_id:int,attempt:int,body:string} $delivery
	 * @return array{outcome:string,code:string,retry:bool}
	 */
	public function attempt( array $delivery ): array {
		$endpoint = Endpoints::find( $delivery['endpoint'] );
		if ( null === $endpoint ) {
			return self::result( 'dropped', 'endpoint_removed', false );
		}
		if ( ! $endpoint['active'] ) {
			return self::result( 'dropped', 'endpoint_disabled', false );
		}
		if ( null !== UrlGuard::refusal( $endpoint['url'] ) ) {
			return self::result( 'failed', 'unsafe_url', false );
		}

		$timestamp = time();
		$args      = array(
			'body'                => $delivery['body'],
			'headers'             => array(
				'Content-Type'         => 'application/json; charset=utf-8',
				'User-Agent'           => 'CSV-Tables-Webhooks/' . OPS404_DATA_TABLES_VERSION . '; ' . home_url( '/' ),
				self::EVENT_HEADER     => $delivery['event'],
				self::DELIVERY_HEADER  => $delivery['id'],
				self::SIGNATURE_HEADER => self::sign( $endpoint['secret'], $timestamp, $delivery['body'] ),
			),
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'limit_response_size' => 1024,
			'data_format'         => 'body',
		);

		$host     = strtolower( trim( (string) wp_parse_url( $endpoint['url'], PHP_URL_HOST ), '[]' ) );
		$response = UrlGuard::allowed_private( $host ) ? wp_remote_post( $endpoint['url'], $args ) : wp_safe_remote_post( $endpoint['url'], $args );

		if ( is_wp_error( $response ) ) {
			return self::result( 'failed', 'network', true );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			return self::result( 'delivered', (string) $status, false );
		}
		if ( $status >= 300 && $status < 400 ) {
			return self::result( 'failed', 'redirect_refused', false );
		}

		return self::result( 'failed', (string) $status, in_array( $status, array( 408, 425, 429 ), true ) || $status >= 500 );
	}

	/**
	 * @return array{outcome:string,code:string,retry:bool}
	 */
	private static function result( string $outcome, string $code, bool $retry ): array {
		return array(
			'outcome' => $outcome,
			'code'    => $code,
			'retry'   => $retry,
		);
	}
}
