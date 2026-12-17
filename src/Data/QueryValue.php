<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TypeCaster;
use Ops404DataTables\Support\Money;

/**
 * Explicit indexed-preview domain; never relies on MySQL coercion or rounding.
 * Text uses the existing lowercase sort key and utf8mb4_bin (accent sensitive).
 * Numbers have at most 30 integral and 12 fractional digits. Currency is minor
 * units and must fit the existing Money integer domain, without truncation.
 * Blank numeric cells retain the existing zero sort key. Other invalid values
 * are unsupported, rather than being silently converted to zero.
 */
final class QueryValue {
	public const VERSION        = 'strict-v3-formula-decimal-42-12';
	public const MAX_TEXT_BYTES = 16384;

	/**
	 * Predicate normalization for STATEFUL (materialized formula) columns,
	 * whose typed index stores MAJOR-unit precision decimals --
	 * `MaterializedCell::storage_decimal()`, e.g. a currency-at-precision-4
	 * formula value of 19.98 is indexed as 19.9800, NOT as 1998 minor units
	 * the way a SOURCE currency column is.
	 *
	 * `normalize()` converts currency predicates to minor units, which is
	 * correct for source columns and 100x wrong for formula columns: the
	 * concurrent-perf harness's row assertions caught a `gte 1000` on a
	 * currency formula column matching ZERO rows against a half-full table
	 * (and the single-reader `7.2 ms formula filter` recorded on #2 was
	 * timing that empty scan). Formula cells keep the engine's own decimal
	 * scale, so the predicate stays in major units too.
	 */
	public static function normalize_stateful( ColumnDef $column, string $raw, string $date_order = 'mdy' ): string {
		if ( ColumnType::CURRENCY === $column->type() ) {
			if ( strlen( $raw ) > self::MAX_TEXT_BYTES || ! mb_check_encoding( $raw, 'UTF-8' ) ) {
				throw self::unsupported();
			}
			$trimmed = trim( $raw );
			if ( '' === $trimmed ) {
				return '0';
			}
			return self::decimal( self::ungroup( $trimmed ) );
		}
		return self::normalize( $column, $raw, $date_order );
	}

	public static function normalize( ColumnDef $column, string $raw, string $date_order = 'mdy' ): string {
		if ( strlen( $raw ) > self::MAX_TEXT_BYTES || ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			throw self::unsupported();
		}
		$raw = trim( $raw );
		if ( ! ColumnType::is_numeric( $column->type() ) ) {
			$value = ( new TypeCaster( $date_order ) )->sort_key( $column, $raw );
			if ( strlen( $value ) > self::MAX_TEXT_BYTES ) {
				throw self::unsupported();
			}
			return $value;
		}
		if ( '' === $raw ) {
			return '0';
		}
		switch ( $column->type() ) {
			case ColumnType::NUMBER:
				return self::decimal( self::ungroup( $raw ) );
			case ColumnType::CURRENCY:
				return self::currency( $column, $raw );
			case ColumnType::DATE:
				return self::date( $raw, $date_order );
			case ColumnType::TIME:
				return self::time( $raw );
		}
		throw self::unsupported();
	}

	/** Full display text, kept separately from URL/image and typed sort keys. */
	public static function search_value( ColumnDef $column, string $raw, string $date_order = 'mdy' ): string {
		$value = ( new TypeCaster( $date_order ) )->search_text( $column, $raw );
		if ( strlen( $value ) > self::MAX_TEXT_BYTES || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			throw self::unsupported();
		}
		return $value;
	}

	public static function search_term( string $raw ): string {
		if ( ! mb_check_encoding( $raw, 'UTF-8' ) || mb_strlen( $raw, 'UTF-8' ) > 191 ) {
			throw self::unsupported();
		}
		return mb_strtolower( trim( $raw ), 'UTF-8' );
	}

	/** Global presentation or PHP Unicode-casing changes make old text stale. */
	public static function presentation_fingerprint(): string {
		return hash( 'sha256', (string) wp_json_encode( array( get_option( 'date_format', 'F j, Y' ), get_option( 'time_format', 'g:i a' ), PHP_VERSION_ID ) ) );
	}

	private static function ungroup( string $raw ): string {
		if ( 1 !== preg_match( '/^-?(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.[0-9]+)?$/D', $raw ) ) {
			throw self::unsupported();
		}
		return str_replace( ',', '', $raw );
	}

	private static function decimal( string $raw ): string {
		if ( 1 !== preg_match( '/^(-?)([0-9]+)(?:\.([0-9]+))?$/D', $raw, $parts ) ) {
			throw self::unsupported();
		}
		$whole    = ltrim( $parts[2], '0' );
		$whole    = '' === $whole ? '0' : $whole;
		$fraction = rtrim( $parts[3] ?? '', '0' );
		if ( strlen( $whole ) > 30 || strlen( $fraction ) > 12 ) {
			throw self::unsupported();
		}
		$sign = '0' === $whole && '' === $fraction ? '' : $parts[1];
		return $sign . $whole . ( '' === $fraction ? '' : '.' . $fraction );
	}

	private static function currency( ColumnDef $column, string $raw ): string {
		// Accept the currency's own existing display prefix, or a plain amount.
		$display  = Money::format( 0, $column->currency() );
		$prefix   = preg_replace( '/[0-9.,]+$/', '', $display );
		$negative = '-' === substr( $raw, 0, 1 );
		$amount   = $negative ? substr( $raw, 1 ) : $raw;
		if ( is_string( $prefix ) && '' !== $prefix && 0 === strpos( $amount, $prefix ) ) {
			$amount = substr( $amount, strlen( $prefix ) );
		}
		if ( '-' === substr( $amount, 0, 1 ) ) {
			throw self::unsupported();
		}
		$normalized = self::decimal( self::ungroup( $amount ) );
		$parts      = explode( '.', $normalized );
		$units      = Money::minor_units( $column->currency() );
		$fraction   = $parts[1] ?? '';
		if ( strlen( $fraction ) > $units ) {
			throw self::unsupported();
		}
		$minor   = ltrim( $parts[0] . str_pad( $fraction, $units, '0' ), '0' );
		$minor   = '' === $minor ? '0' : $minor;
		$maximum = (string) PHP_INT_MAX;
		if ( strlen( $minor ) > strlen( $maximum ) || ( strlen( $minor ) === strlen( $maximum ) && strcmp( $minor, $maximum ) > 0 ) ) {
			throw self::unsupported();
		}
		return $negative && '0' !== $minor ? '-' . $minor : $minor;
	}

	private static function date( string $raw, string $order ): string {
		if ( 1 === preg_match( '/^([0-9]{4})-([0-9]{1,2})-([0-9]{1,2})$/D', $raw, $parts ) ) {
			$year  = (int) $parts[1];
			$month = (int) $parts[2];
			$day   = (int) $parts[3];
		} elseif ( 1 === preg_match( '#^([0-9]{1,2})[/.-]([0-9]{1,2})[/.-]([0-9]{2}|[0-9]{4})$#D', $raw, $parts ) ) {
			$year  = (int) $parts[3];
			$year  = $year < 100 ? $year + ( $year < 70 ? 2000 : 1900 ) : $year;
			$month = (int) $parts[ 'dmy' === $order ? 2 : 1 ];
			$day   = (int) $parts[ 'dmy' === $order ? 1 : 2 ];
		} else {
			throw self::unsupported();
		}
		if ( ! checkdate( $month, $day, $year ) ) {
			throw self::unsupported();
		}
		return sprintf( '%04d%02d%02d', $year, $month, $day );
	}

	private static function time( string $raw ): string {
		if ( 1 !== preg_match( '/^([0-9]{1,2}):([0-9]{2})(?::([0-9]{2}))?\s*(am|pm)?$/iD', $raw, $parts ) ) {
			throw self::unsupported();
		}
		$hour   = (int) $parts[1];
		$minute = (int) $parts[2];
		$second = (int) ( $parts[3] ?? 0 );
		$suffix = strtolower( $parts[4] ?? '' );
		if ( $minute > 59 || $second > 59 || ( '' === $suffix ? $hour > 23 : $hour < 1 || $hour > 12 ) ) {
			throw self::unsupported();
		}
		if ( '' !== $suffix ) {
			$hour = $hour % 12 + ( 'pm' === $suffix ? 12 : 0 );
		}
		return (string) ( $hour * 3600 + $minute * 60 + $second );
	}

	public static function unsupported(): QueryException {
		return new QueryException( 'query_unsupported_value', __( 'A value is outside the indexed format: a cell must fit 16 KiB of UTF-8 text; numbers must be exact decimals; dates and times must use explicit calendar formats. Search terms may contain at most 191 characters.', '404ops-data-tables' ) );
	}
}
