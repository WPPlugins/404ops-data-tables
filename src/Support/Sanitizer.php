<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers (no WordPress dependency) — ideal for fast unit tests.
 * Unit tests define ABSPATH in their bootstrap so this guard stays consistent.
 */
final class Sanitizer {

	/**
	 * Normalize an arbitrary string into a lowercase hyphenated slug.
	 *
	 * @param string $raw Raw input.
	 * @return string Slug containing only [a-z0-9-].
	 */
	public static function clean_slug( string $raw ): string {
		$lower = strtolower( trim( $raw ) );
		$slug  = preg_replace( '/[^a-z0-9]+/', '-', $lower );
		return trim( (string) $slug, '-' );
	}
}
