<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * The webhook delivery log (dt#29): one line per delivery ATTEMPT, newest
 * first, at most KEEP lines -- what an administrator reads on the Webhooks
 * screen to see whether a receiver is getting through.
 *
 * STATE, NEVER CONTENT: when, which endpoint, which delivery and event,
 * which table, the attempt number, the outcome (`delivered`, `retrying`,
 * `failed`, `dropped`) and a closed code -- the HTTP status, or a reason
 * kind (`network`, `unsafe_url`, `redirect_refused`, `endpoint_removed`,
 * `endpoint_disabled`). The payload, the signature, the receiver's response
 * body and any error text are never written here.
 *
 * One option, not autoloaded. Deliveries run inside WP-Cron, which runs
 * one event at a time per cron process; two overlapping cron processes can
 * still race an append, which loses a log line, never a delivery -- the log
 * is a record, the delivery is the deliverer's.
 */
final class DeliveryLog {

	public const OPTION = 'ops404_data_tables_webhook_log';
	public const KEEP   = 100;

	/**
	 * @param array{delivery:string,endpoint:string,event:string,table_id:int,attempt:int,outcome:string,code:string} $entry
	 */
	public static function add( array $entry ): void {
		$entries = self::recent( self::KEEP );
		array_unshift(
			$entries,
			array(
				'at'       => gmdate( 'Y-m-d H:i:s' ),
				'delivery' => substr( $entry['delivery'], 0, 32 ),
				'endpoint' => substr( $entry['endpoint'], 0, 8 ),
				'event'    => substr( $entry['event'], 0, 32 ),
				'table_id' => $entry['table_id'],
				'attempt'  => $entry['attempt'],
				'outcome'  => substr( $entry['outcome'], 0, 16 ),
				'code'     => substr( $entry['code'], 0, 32 ),
			)
		);
		update_option( self::OPTION, array_slice( $entries, 0, self::KEEP ), false );
	}

	/**
	 * @return list<array{at:string,delivery:string,endpoint:string,event:string,table_id:int,attempt:int,outcome:string,code:string}>
	 */
	public static function recent( int $limit = 50 ): array {
		$stored = get_option( self::OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['at'], $entry['outcome'] ) ) {
				continue;
			}
			$out[] = array(
				'at'       => (string) $entry['at'],
				'delivery' => (string) ( $entry['delivery'] ?? '' ),
				'endpoint' => (string) ( $entry['endpoint'] ?? '' ),
				'event'    => (string) ( $entry['event'] ?? '' ),
				'table_id' => (int) ( $entry['table_id'] ?? 0 ),
				'attempt'  => (int) ( $entry['attempt'] ?? 0 ),
				'outcome'  => (string) $entry['outcome'],
				'code'     => (string) ( $entry['code'] ?? '' ),
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}
}
