<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * Infers one column's type from a bounded sample of its values.
 *
 * Scores against NON-EMPTY values only: a mostly-blank currency column is still
 * a currency column, and scoring blanks as failures would demote it to text.
 *
 * The detected `date_order` is recorded on the column and SHOWN to the user,
 * because `3/4/24` is genuinely ambiguous. Guessing silently is how the
 * incumbent loses trust; guessing visibly, with a switch, is the product.
 *
 * @since 0.1.0
 */
final class TypeDetector {

	public const SAMPLE_ROWS = 500;
	public const CONFIDENCE  = 0.9;

	private const CURRENCY_SYMBOLS = array(
		'$' => 'USD',
		'€' => 'EUR',
		'£' => 'GBP',
		'¥' => 'JPY',
		'₹' => 'INR',
		'₩' => 'KRW',
	);

	/**
	 * @param string[] $values
	 * @return array{type:string,currency:string,date_order:string}
	 */
	public static function detect( array $values ): array {
		$sample = array();

		foreach ( array_slice( $values, 0, self::SAMPLE_ROWS ) as $value ) {
			$value = trim( $value );
			if ( '' !== $value ) {
				$sample[] = $value;
			}
		}

		$total = count( $sample );

		if ( 0 === $total ) {
			return self::result( ColumnType::TEXT, 'USD', 'mdy' );
		}

		$needed = (int) ceil( $total * self::CONFIDENCE );

		$currency = self::currency_of( $sample );
		if ( '' !== $currency && self::hits( $sample, array( self::class, 'is_currency' ) ) >= $needed ) {
			return self::result( ColumnType::CURRENCY, $currency, 'mdy' );
		}

		if ( self::hits( $sample, array( self::class, 'is_image_url' ) ) >= $needed ) {
			return self::result( ColumnType::IMAGE, 'USD', 'mdy' );
		}

		if ( self::hits( $sample, array( self::class, 'is_url' ) ) >= $needed ) {
			return self::result( ColumnType::URL, 'USD', 'mdy' );
		}

		if ( self::hits( $sample, array( self::class, 'is_email' ) ) >= $needed ) {
			return self::result( ColumnType::EMAIL, 'USD', 'mdy' );
		}

		if ( self::hits( $sample, array( self::class, 'is_date' ) ) >= $needed ) {
			return self::result( ColumnType::DATE, 'USD', self::date_order_of( $sample ) );
		}

		if ( self::hits( $sample, array( self::class, 'is_time' ) ) >= $needed ) {
			return self::result( ColumnType::TIME, 'USD', 'mdy' );
		}

		if ( self::hits( $sample, array( self::class, 'is_number' ) ) >= $needed ) {
			return self::result( ColumnType::NUMBER, 'USD', 'mdy' );
		}

		return self::result( ColumnType::TEXT, 'USD', 'mdy' );
	}

	/**
	 * @return array{type:string,currency:string,date_order:string}
	 */
	private static function result( string $type, string $currency, string $order ): array {
		return array(
			'type'       => $type,
			'currency'   => $currency,
			'date_order' => $order,
		);
	}

	/**
	 * @param string[] $sample
	 * @param callable(string):bool $test
	 */
	private static function hits( array $sample, callable $test ): int {
		$n = 0;
		foreach ( $sample as $value ) {
			if ( $test( $value ) ) {
				++$n;
			}
		}

		return $n;
	}

	/**
	 * @param string[] $sample
	 */
	private static function currency_of( array $sample ): string {
		foreach ( $sample as $value ) {
			foreach ( self::CURRENCY_SYMBOLS as $symbol => $code ) {
				if ( false !== strpos( $value, $symbol ) ) {
					return $code;
				}
			}
		}

		return '';
	}

	private static function is_currency( string $value ): bool {
		foreach ( array_keys( self::CURRENCY_SYMBOLS ) as $symbol ) {
			if ( false !== strpos( $value, $symbol ) ) {
				return 1 === preg_match( '/[0-9]/', $value );
			}
		}

		return false;
	}

	private static function is_number( string $value ): bool {
		return is_numeric( str_replace( array( ',', ' ' ), '', $value ) );
	}

	private static function is_email( string $value ): bool {
		return false !== filter_var( $value, FILTER_VALIDATE_EMAIL );
	}

	private static function is_url( string $value ): bool {
		return 1 === preg_match( '#^https?://#i', $value );
	}

	private static function is_image_url( string $value ): bool {
		return self::is_url( $value ) && 1 === preg_match( '/\.(png|jpe?g|gif|webp|svg|avif)(\?|$)/i', $value );
	}

	/**
	 * Task 4 review finding 2 (2026-07-31): the generic-separator branch used
	 * to check digit COUNT only, never range, so any `\d\d[-/.]\d\d[-/.]\d{2,4}`
	 * shape -- a SKU, a version string, a formatted ID -- misdetected as a
	 * date. `date_order` is genuinely ambiguous at this point (that is
	 * date_order_of()'s job, run only once a column is already proven DATE),
	 * so a value is accepted here when its components could be a real date
	 * under AT LEAST ONE of the three supported orders -- mirroring
	 * `TypeCaster::ymd()`'s own month(1-12)/day(1-31) bounds, so detection and
	 * parsing agree on what "a real date" means. The ISO branch has only one
	 * possible order (year always leads) but got the same range fix for the
	 * same reason: an unvalidated `\d{4}-\d{1,2}-\d{1,2}` shape accepts e.g.
	 * "1234-56-78" exactly as wrongly as the generic branch accepted the
	 * SKU-shaped values above.
	 */
	private static function is_date( string $value ): bool {
		if ( 1 === preg_match( '/^\d{4}-(\d{1,2})-(\d{1,2})$/', $value, $m ) ) {
			return self::is_real_month( (int) $m[1] ) && self::is_real_day( (int) $m[2] );
		}

		if ( 1 !== preg_match( '#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4})$#', $value, $m ) ) {
			return false;
		}

		$a = (int) $m[1];
		$b = (int) $m[2];
		$c = (int) $m[3];

		$mdy = self::is_real_month( $a ) && self::is_real_day( $b );
		$dmy = self::is_real_day( $a ) && self::is_real_month( $b );
		$ymd = self::is_real_month( $b ) && self::is_real_day( $c );

		return $mdy || $dmy || $ymd;
	}

	private static function is_real_month( int $month ): bool {
		return $month >= 1 && $month <= 12;
	}

	private static function is_real_day( int $day ): bool {
		return $day >= 1 && $day <= 31;
	}

	private static function is_time( string $value ): bool {
		return 1 === preg_match( '/^\d{1,2}:\d{2}(:\d{2})?\s*(am|pm)?$/i', $value );
	}

	/**
	 * @param string[] $sample
	 */
	private static function date_order_of( array $sample ): string {
		foreach ( $sample as $value ) {
			if ( 1 === preg_match( '/^\d{4}-/', $value ) ) {
				return 'ymd';
			}
		}

		// A first component above 12 can only be a day.
		foreach ( $sample as $value ) {
			if ( 1 === preg_match( '#^(\d{1,2})[/.\-](\d{1,2})#', $value, $m ) && (int) $m[1] > 12 ) {
				return 'dmy';
			}
		}

		return 'mdy';
	}
}
