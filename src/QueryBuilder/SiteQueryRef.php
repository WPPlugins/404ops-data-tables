<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * A site-query table's `source_ref`: the stored definition plus the privacy
 * fingerprint it was built under. `{"v":1,"definition":{...},"privacy":"<sha256>"}`.
 *
 * LIVE (since 3.28.0): `"live":{"ttl":<seconds>}` marks the table as served
 * LIVE -- its query runs at view time, through the Pro add-on's live path,
 * with every page result cached for `ttl` seconds (one of LiveSiteQuery::TTLS).
 * Absent means the 3.19.0 snapshot. Because it lives in the source_ref, the
 * same protection covers it: only SiteQuerySourceService writes it, and an
 * ordinary editor save can neither switch a table live nor stretch its cache.
 *
 * The definition IS the source -- a refresh re-runs it, the builder reopens
 * it -- exactly as the WordPress-content source stores its query descriptor.
 * It is written only by `Sync\SiteQuerySourceService` (create, save, refresh)
 * and the Source tab's save path refuses to re-point it
 * (`TableEditorSaveHandler::save_source()`), so an ordinary editor save can
 * neither forge a definition nor refresh a fingerprint.
 *
 * Pure PHP.
 *
 * @since 3.19.0
 */
final class SiteQueryRef {

	public const VERSION = 1;

	private Definition $definition;
	private string $privacy;
	private ?int $live_ttl;

	/**
	 * @param int|null $live_ttl Null for a snapshot; a LiveSiteQuery::TTLS value for a live table.
	 */
	public function __construct( Definition $definition, string $privacy, ?int $live_ttl = null ) {
		$this->definition = $definition;
		$this->privacy    = $privacy;
		$this->live_ttl   = $live_ttl;
	}

	/**
	 * The live cache time in seconds, or null when the table is a snapshot.
	 */
	public function live_ttl(): ?int {
		return $this->live_ttl;
	}

	public function definition(): Definition {
		return $this->definition;
	}

	public function privacy(): string {
		return $this->privacy;
	}

	public function to_json(): string {
		$out = array(
			'v'          => self::VERSION,
			'definition' => $this->definition->to_array(),
			'privacy'    => $this->privacy,
		);
		if ( null !== $this->live_ttl ) {
			$out['live'] = array( 'ttl' => $this->live_ttl );
		}

		return (string) json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure PHP by design (unit-tested with no WordPress loaded); the payload is identifiers, bounded labels/values and enums.
	}

	/**
	 * The stored ref, or null when it is missing, malformed, from another
	 * version, or its definition no longer parses -- every one of which the
	 * guard treats as BROKEN (dark), never as "no restriction".
	 */
	public static function from_json( string $json ): ?self {
		if ( strlen( $json ) > Definition::MAX_JSON_BYTES * 2 ) {
			return null;
		}
		$raw = json_decode( $json, true );
		if ( ! is_array( $raw ) || self::VERSION !== ( $raw['v'] ?? null ) || ! is_string( $raw['privacy'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $raw['privacy'] ) ) {
			return null;
		}
		$live_ttl = null;
		if ( array_key_exists( 'live', $raw ) ) {
			// A live marker that is not exactly `{"ttl": <an allowed value>}`
			// makes the whole ref unreadable (BROKEN, dark) -- never a
			// snapshot that silently stopped being live, never an
			// unbounded cache.
			$live = $raw['live'];
			if ( ! is_array( $live ) || array( 'ttl' ) !== array_keys( $live ) || ! is_int( $live['ttl'] ) || ! in_array( $live['ttl'], LiveSiteQuery::TTLS, true ) ) {
				return null;
			}
			$live_ttl = $live['ttl'];
		}
		try {
			return new self( Definition::from_array( $raw['definition'] ?? null ), $raw['privacy'], $live_ttl );
		} catch ( QueryBuilderException $error ) {
			return null;
		}
	}
}
