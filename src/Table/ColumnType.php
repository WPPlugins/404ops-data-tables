<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * The closed set of eight column types from the product spec. A column's type
 * controls three things and nothing else: its sort key, its display format, and
 * its default filter control. All three live in `TypeCaster`, which is the only
 * consumer of this class's semantics.
 *
 * @since 0.1.0
 */
final class ColumnType {

	public const TEXT     = 'text';
	public const NUMBER   = 'number';
	public const CURRENCY = 'currency';
	public const DATE     = 'date';
	public const TIME     = 'time';
	public const URL      = 'url';
	public const IMAGE    = 'image';
	public const EMAIL    = 'email';

	/**
	 * @return string[]
	 */
	public static function all(): array {
		return array(
			self::TEXT,
			self::NUMBER,
			self::CURRENCY,
			self::DATE,
			self::TIME,
			self::URL,
			self::IMAGE,
			self::EMAIL,
		);
	}

	public static function is_valid( string $type ): bool {
		return in_array( $type, self::all(), true );
	}

	/**
	 * Whether this type's sort key is a number rather than a string. Drives
	 * `data-sortable-numeric` on the rendered <th>, which is what stops a
	 * currency column sorting $9.99 above $10.00.
	 */
	public static function is_numeric( string $type ): bool {
		return in_array( $type, array( self::NUMBER, self::CURRENCY, self::DATE, self::TIME ), true );
	}

	public static function label( string $type ): string {
		$labels = array(
			self::TEXT     => __( 'Text', '404ops-data-tables' ),
			self::NUMBER   => __( 'Number', '404ops-data-tables' ),
			self::CURRENCY => __( 'Currency', '404ops-data-tables' ),
			self::DATE     => __( 'Date', '404ops-data-tables' ),
			self::TIME     => __( 'Time', '404ops-data-tables' ),
			self::URL      => __( 'URL', '404ops-data-tables' ),
			self::IMAGE    => __( 'Image', '404ops-data-tables' ),
			self::EMAIL    => __( 'Email', '404ops-data-tables' ),
		);

		return $labels[ $type ] ?? $labels[ self::TEXT ];
	}

	/**
	 * What `filter => 'auto'` resolves to.
	 */
	public static function default_filter( string $type ): string {
		return self::is_numeric( $type ) ? 'range' : 'text';
	}
}
