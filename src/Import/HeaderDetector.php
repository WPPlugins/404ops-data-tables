<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether row 1 is a header. The answer is a DEFAULT, not a verdict --
 * `Admin\ImportScreen` renders it as a pre-checked toggle the user can
 * override, and the override is what `Importer` receives.
 *
 * @since 0.1.0
 */
final class HeaderDetector {

	/**
	 * Decides using $first ALONE: true unless it is empty, has a blank or
	 * numeric cell after trimming, or has a duplicate label. Every ambiguous
	 * case -- a single-row file, a second row that is all text, anything --
	 * resolves to "header" (true). That default is deliberate: a false
	 * negative here silently drops real column names from the import, where
	 * a false positive costs the user one click on `Admin\ImportScreen`'s
	 * pre-checked toggle.
	 *
	 * @param string[] $first
	 * @param string[] $second
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $second is pinned by task-4-brief.md's Produces signature but genuinely unused: this method's only signal is $first's shape (see docblock above), and ambiguity resolves to "header" regardless of what $second contains, so reading it here would be dead code, not a real check (task 4 review finding 1, 2026-07-31 -- the previous body DID read $second, in a loop whose every branch returned the same `true` the fallthrough already returned, so removing it changes no behaviour). Kept for the frozen Produces signature.
	public static function looks_like_header( array $first, array $second ): bool {
		if ( array() === $first ) {
			return false;
		}

		$trimmed = array_map( 'trim', $first );

		foreach ( $trimmed as $cell ) {
			if ( '' === $cell ) {
				return false;
			}
			if ( is_numeric( $cell ) ) {
				return false;
			}
		}

		if ( count( array_unique( $trimmed ) ) !== count( $trimmed ) ) {
			return false;
		}

		return true;
	}
}
