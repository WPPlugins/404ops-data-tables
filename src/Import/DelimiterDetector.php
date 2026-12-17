<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Picks a delimiter by CONSISTENCY OF FIELD COUNT, not by raw frequency.
 *
 * The frequency heuristic is the obvious one and it is wrong: a European
 * semicolon-delimited price list is full of decimal commas, so `,` wins on
 * count while producing a ragged, meaningless parse. Scoring on "how many lines
 * agree on the same field count, and is that count > 1" picks `;` correctly.
 *
 * @since 0.1.0
 */
final class DelimiterDetector {

	public const CANDIDATES = array( ',', ';', "\t", '|' );

	private const SAMPLE_LINES = 20;

	public static function detect( string $sample ): string {
		$lines = array();

		$split = preg_split( '/\r\n|\r|\n/', $sample );
		$split = false === $split ? array() : $split;

		foreach ( $split as $line ) {
			if ( '' !== trim( $line ) ) {
				$lines[] = $line;
			}
			if ( count( $lines ) >= self::SAMPLE_LINES ) {
				break;
			}
		}

		if ( array() === $lines ) {
			return ',';
		}

		$best       = ',';
		$best_score = -1;

		foreach ( self::CANDIDATES as $candidate ) {
			$counts = array();

			foreach ( $lines as $line ) {
				// Explicit enclosure/escape: PHP 8.1+ deprecates relying on str_getcsv()'s
				// implicit $escape default; '"' and '\\' reproduce that default exactly.
				$fields   = str_getcsv( $line, $candidate, '"', '\\' );
				$counts[] = count( $fields );
			}

			$modal = self::modal( $counts );

			// A single-field parse means this candidate does not appear at all.
			if ( $modal < 2 ) {
				continue;
			}

			$agreeing = count(
				array_filter(
					$counts,
					static function ( int $n ) use ( $modal ): bool {
						return $n === $modal;
					}
				)
			);

			// Consistency first, then field count as the tiebreak.
			$score = ( $agreeing * 1000 ) + $modal;

			if ( $score > $best_score ) {
				$best_score = $score;
				$best       = $candidate;
			}
		}

		return $best;
	}

	/**
	 * @param int[] $counts
	 */
	private static function modal( array $counts ): int {
		if ( array() === $counts ) {
			return 0;
		}

		$freq = array_count_values( $counts );
		arsort( $freq );

		return (int) array_key_first( $freq );
	}
}
