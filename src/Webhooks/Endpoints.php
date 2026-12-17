<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Webhooks;

defined( 'ABSPATH' ) || exit;

/**
 * The administrator's webhook endpoints (dt#29): where table changes are
 * announced, which kinds, for which tables, and whether row values ride
 * along. Stored in one option (`OPTION`, at most MAX_ENDPOINTS entries) and
 * written only by `Admin\WebhooksScreen`'s capability + nonce checked
 * handler.
 *
 * Each endpoint: `id` (8 hex), `url` (passed `UrlGuard` when saved),
 * `secret` (32 random bytes, hex -- the HMAC key every delivery is signed
 * with; shown to the administrator once, when minted or rotated), `events`
 * (a subset of EVENTS), `tables` (table ids; empty = every table),
 * `include_rows` (false by default: a payload then carries ids and counts,
 * never values), `active`, `created_at`.
 *
 * The option autoloads: the change feed asks "is any endpoint active?" on
 * every request that writes a table, and one autoloaded read is cheaper
 * than a query each time. Nothing here is sent anywhere by itself.
 */
final class Endpoints {

	public const OPTION        = 'ops404_data_tables_webhooks';
	public const MAX_ENDPOINTS = 10;

	/**
	 * The change kinds an endpoint can subscribe to, keyed by the event name
	 * a payload carries.
	 */
	public const EVENTS = array( 'rows.changed', 'table.data_replaced', 'table.refresh_failed', 'table.changed', 'table.deleted' );

	/**
	 * @return list<array{id:string,url:string,secret:string,events:list<string>,tables:list<int>,include_rows:bool,active:bool,created_at:string}>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $raw ) {
			$endpoint = self::normalize( $raw );
			if ( null !== $endpoint ) {
				$out[] = $endpoint;
			}
		}

		return $out;
	}

	/**
	 * @return array{id:string,url:string,secret:string,events:list<string>,tables:list<int>,include_rows:bool,active:bool,created_at:string}|null
	 */
	public static function find( string $id ): ?array {
		foreach ( self::all() as $endpoint ) {
			if ( hash_equals( $endpoint['id'], $id ) ) {
				return $endpoint;
			}
		}

		return null;
	}

	/** Whether any endpoint is active (the change feed's cheap gate). */
	public static function any_active(): bool {
		foreach ( self::all() as $endpoint ) {
			if ( $endpoint['active'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The active endpoints subscribed to $event for $table_id.
	 *
	 * @return list<array{id:string,url:string,secret:string,events:list<string>,tables:list<int>,include_rows:bool,active:bool,created_at:string}>
	 */
	public static function matching( string $event, int $table_id ): array {
		return array_values(
			array_filter(
				self::all(),
				static fn ( array $endpoint ): bool => $endpoint['active'] && in_array( $event, $endpoint['events'], true ) && ( array() === $endpoint['tables'] || in_array( $table_id, $endpoint['tables'], true ) )
			)
		);
	}

	/**
	 * Adds an endpoint. The URL must pass `UrlGuard`.
	 *
	 * @param list<string> $events
	 * @param list<int>    $tables
	 * @return array{id:string,url:string,secret:string,events:list<string>,tables:list<int>,include_rows:bool,active:bool,created_at:string}|string The endpoint, or a refusal code.
	 */
	public static function add( string $url, array $events, array $tables, bool $include_rows ) {
		$url = esc_url_raw( trim( $url ), array( 'http', 'https' ) );
		$why = UrlGuard::refusal( $url );
		if ( null !== $why ) {
			return $why;
		}
		$events = array_values( array_intersect( self::EVENTS, $events ) );
		if ( array() === $events ) {
			return 'no_events';
		}
		$all = self::all();
		if ( count( $all ) >= self::MAX_ENDPOINTS ) {
			return 'too_many';
		}

		$endpoint = array(
			'id'           => bin2hex( random_bytes( 4 ) ),
			'url'          => $url,
			'secret'       => bin2hex( random_bytes( 32 ) ),
			'events'       => $events,
			'tables'       => array_values( array_unique( array_filter( array_map( 'intval', $tables ), static fn ( int $id ): bool => $id > 0 ) ) ),
			'include_rows' => $include_rows,
			'active'       => true,
			'created_at'   => gmdate( 'Y-m-d H:i:s' ),
		);
		$all[]    = $endpoint;

		return self::store( $all ) ? $endpoint : 'write_failed';
	}

	/**
	 * Applies $change to one endpoint (`active`, or a new `secret`).
	 *
	 * @param array<string,mixed> $change
	 * @return array{id:string,url:string,secret:string,events:list<string>,tables:list<int>,include_rows:bool,active:bool,created_at:string}|null The updated endpoint, or null when it does not exist or the write failed.
	 */
	public static function update( string $id, array $change ): ?array {
		$all     = self::all();
		$updated = null;
		foreach ( $all as $index => $endpoint ) {
			if ( ! hash_equals( $endpoint['id'], $id ) ) {
				continue;
			}
			if ( array_key_exists( 'active', $change ) ) {
				$endpoint['active'] = (bool) $change['active'];
			}
			if ( ! empty( $change['rotate'] ) ) {
				$endpoint['secret'] = bin2hex( random_bytes( 32 ) );
			}
			$all[ $index ] = $endpoint;
			$updated       = $endpoint;
		}

		return null !== $updated && self::store( $all ) ? $updated : null;
	}

	public static function delete( string $id ): bool {
		$all  = self::all();
		$kept = array_values( array_filter( $all, static fn ( array $endpoint ): bool => ! hash_equals( $endpoint['id'], $id ) ) );

		return count( $kept ) < count( $all ) && self::store( $kept );
	}

	/**
	 * @param list<array<string,mixed>> $all
	 */
	private static function store( array $all ): bool {
		// update_option() answers false for "no change" as well as for a
		// failed write; a re-read tells the two apart.
		update_option( self::OPTION, $all, true );

		return get_option( self::OPTION ) === $all;
	}

	/**
	 * @param mixed $raw
	 * @return array{id:string,url:string,secret:string,events:list<string>,tables:list<int>,include_rows:bool,active:bool,created_at:string}|null
	 */
	private static function normalize( $raw ): ?array {
		if ( ! is_array( $raw ) || ! isset( $raw['id'], $raw['url'], $raw['secret'] ) || ! is_string( $raw['id'] ) || ! is_string( $raw['url'] ) || ! is_string( $raw['secret'] ) || 1 !== preg_match( '/^[a-f0-9]{8}$/', $raw['id'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $raw['secret'] ) ) {
			return null;
		}

		return array(
			'id'           => $raw['id'],
			'url'          => $raw['url'],
			'secret'       => $raw['secret'],
			'events'       => array_values( array_intersect( self::EVENTS, is_array( $raw['events'] ?? null ) ? $raw['events'] : array() ) ),
			'tables'       => array_values( array_map( 'intval', is_array( $raw['tables'] ?? null ) ? $raw['tables'] : array() ) ),
			'include_rows' => true === ( $raw['include_rows'] ?? false ),
			'active'       => true === ( $raw['active'] ?? false ),
			'created_at'   => is_string( $raw['created_at'] ?? null ) ? $raw['created_at'] : '',
		);
	}
}
