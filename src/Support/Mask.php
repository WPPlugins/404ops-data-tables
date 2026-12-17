<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Credential masking for display.
 *
 * A straight port of `404ops-mail-relay`'s `Support\Mask`, kept
 * character-for-character compatible in behaviour so the estate redacts a
 * licence key the same way everywhere. Only `key()` is carried across --
 * `email()` has no consumer here, and copying an unused method would be
 * copying dead code.
 *
 * Pure display formatting. It never touches storage, and it is never the
 * thing that keeps a secret safe -- it only decides what a human is allowed
 * to see once something else has already decided they may see anything at
 * all.
 *
 * @since 1.0.0
 */
final class Mask {

	/**
	 * Maximum number of trailing characters revealed by key(), regardless of
	 * the secret's length.
	 */
	private const REVEAL_TAIL = 4;

	/**
	 * Mask a licence key or token for display, revealing at most the last
	 * four characters and never more than half the secret's length -- so a
	 * short secret does not have the majority of itself exposed just because
	 * it is under the REVEAL_TAIL window.
	 *
	 * @return string '' for '' input; otherwise a masked marker plus up to
	 *                the last four characters (capped at floor(length/2) for
	 *                short secrets), or, for a secret of four characters or
	 *                fewer, a fully-masked string of the same length so
	 *                nothing usable leaks.
	 */
	public static function key( string $secret ): string {
		if ( '' === $secret ) {
			return '';
		}

		$length = strlen( $secret );

		if ( $length <= self::REVEAL_TAIL ) {
			return str_repeat( '•', $length );
		}

		$reveal_count = min( self::REVEAL_TAIL, (int) floor( $length / 2 ) );

		return '…' . substr( $secret, -$reveal_count );
	}
}
