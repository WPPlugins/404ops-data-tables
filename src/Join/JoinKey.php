<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * The equality a join key means -- one pure function per family, so the same
 * rule decides the uniqueness check, the hash lookup and every test.
 *
 * TEXT. `trim()` (PHP's own set: space, tab, newline, CR, NUL, VT -- NOT
 * Unicode whitespace such as a no-break space), Unicode NFC when `intl` is
 * loaded, then `mb_strtolower()`. NO accent folding and NO other confusable
 * folding: "e" and "e-acute" are different keys, "ss" and "ss-sharp" are
 * different keys, and a Turkish dotted capital I lower-cases to "i" plus a
 * combining dot (which is NOT "i"). A join must never merge two things a
 * human would not call the same.
 *
 * WHAT THE TYPED-INDEX `eq` FILTER DOES (Data\QueryValue::normalize()): the
 * text sort key is `mb_strtolower( trim() )`, compared under utf8mb4_bin --
 * accent sensitive, no normalization form. This rule is that rule PLUS one
 * step: NFC. The only difference is therefore that a key stored decomposed
 * (e + combining acute) matches its precomposed twin in a join while the
 * index filter treats them as different bytes. Pinned by JoinKeyTest, and
 * named in docs/table-joins.md.
 *
 * NUMBER. The typed index's own decimal domain (QueryValue::decimal): an
 * optionally signed decimal, thousands commas only in well-formed groups,
 * at most 30 integral and 12 fractional digits, canonicalised so 1, 1.0,
 * 01 and 1,000 vs 1000.00 agree and negative zero is zero. Unlike
 * TypeCaster::sort_key() (which coerces text such as "n/a" to 0 for
 * SORTING), an unparseable number is NOT a key: it is "unusable" and joins
 * nothing, so "n/a" can never match a real 0.
 *
 * BLANK NEVER MATCHES. A blank (empty after trim) or unusable key is null:
 * it matches nothing, including another blank.
 *
 * MULTI-COLUMN KEYS (since 3.28.0, `classify_many()`): each part is
 * normalized by ITS OWN family's rule above; a key with ANY blank part is
 * blank and ANY unusable part makes it unusable (a partial key never
 * matches). The parts are joined length-prefixed (`5:alpha|3:beta`), so no
 * pair of different part lists can collide -- a text part may contain any
 * separator a plain join would use.
 *
 * Pure PHP: unit-tested with no WordPress loaded.
 *
 * @since 3.14.0
 */
final class JoinKey {

	public const FAMILY_TEXT   = 'text';
	public const FAMILY_NUMBER = 'number';

	/** A key longer than the typed index's own text bound is not a key. */
	public const MAX_KEY_BYTES = 16384;

	public const STATE_OK       = 'ok';
	public const STATE_BLANK    = 'blank';
	public const STATE_UNUSABLE = 'unusable';

	/**
	 * The key family of a column type, or null when the type cannot be a
	 * join key (date, time, currency, url, image, email).
	 */
	public static function kind_of( string $column_type ): ?string {
		if ( ColumnType::TEXT === $column_type ) {
			return self::FAMILY_TEXT;
		}
		if ( ColumnType::NUMBER === $column_type ) {
			return self::FAMILY_NUMBER;
		}

		return null;
	}

	/**
	 * The comparison key, or null for a blank or unusable cell.
	 */
	public static function normalize( string $raw, string $family ): ?string {
		return self::classify( $raw, $family )['key'];
	}

	/**
	 * @return array{state:string,key:?string}
	 */
	public static function classify( string $raw, string $family ): array {
		$value = trim( $raw );
		if ( '' === $value ) {
			return array(
				'state' => self::STATE_BLANK,
				'key'   => null,
			);
		}

		$key = self::FAMILY_NUMBER === $family ? self::number( $value ) : self::text( $value );

		return null === $key
			? array(
				'state' => self::STATE_UNUSABLE,
				'key'   => null,
			)
			: array(
				'state' => self::STATE_OK,
				'key'   => $key,
			);
	}

	/**
	 * The composite key of several cells, each in its own family.
	 *
	 * @param list<string> $raws     The cells, in key-pair order.
	 * @param list<string> $families One family per cell.
	 * @return array{state:string,key:?string}
	 */
	public static function classify_many( array $raws, array $families ): array {
		if ( 1 === count( $raws ) ) {
			return self::classify( $raws[0], $families[0] ?? self::FAMILY_TEXT );
		}

		$parts    = array();
		$unusable = false;
		foreach ( $raws as $i => $raw ) {
			$one = self::classify( $raw, $families[ $i ] ?? self::FAMILY_TEXT );
			if ( self::STATE_BLANK === $one['state'] ) {
				return array(
					'state' => self::STATE_BLANK,
					'key'   => null,
				);
			}
			if ( null === $one['key'] ) {
				$unusable = true;
				continue;
			}
			$parts[] = strlen( $one['key'] ) . ':' . $one['key'];
		}

		return $unusable
			? array(
				'state' => self::STATE_UNUSABLE,
				'key'   => null,
			)
			: array(
				'state' => self::STATE_OK,
				'key'   => implode( '|', $parts ),
			);
	}

	private static function text( string $value ): ?string {
		if ( strlen( $value ) > self::MAX_KEY_BYTES || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return null;
		}

		$value = self::nfc( $value );
		if ( null === $value ) {
			return null;
		}

		$value = function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );

		// Lower-casing can leave a sequence that composes (rare, but cheap to
		// close): the comparison key is NFC on both sides of the fold.
		return self::nfc( $value );
	}

	private static function nfc( string $value ): ?string {
		if ( ! class_exists( \Normalizer::class ) ) {
			return $value;
		}

		$normalized = \Normalizer::normalize( $value, \Normalizer::FORM_C );

		return is_string( $normalized ) ? $normalized : null;
	}

	private static function number( string $value ): ?string {
		if ( 1 !== preg_match( '/^-?(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.[0-9]+)?$/D', $value ) ) {
			return null;
		}

		$plain = str_replace( ',', '', $value );
		if ( 1 !== preg_match( '/^(-?)([0-9]+)(?:\.([0-9]+))?$/D', $plain, $parts ) ) {
			return null;
		}

		$whole    = ltrim( $parts[2], '0' );
		$whole    = '' === $whole ? '0' : $whole;
		$fraction = rtrim( $parts[3] ?? '', '0' );
		if ( strlen( $whole ) > 30 || strlen( $fraction ) > 12 ) {
			return null;
		}

		$sign = '0' === $whole && '' === $fraction ? '' : $parts[1];

		return $sign . $whole . ( '' === $fraction ? '' : '.' . $fraction );
	}
}
