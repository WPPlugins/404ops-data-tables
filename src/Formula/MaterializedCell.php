<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

defined( 'ABSPATH' ) || exit;

/** Closed, SQL-free formula cell crossing the optional add-on boundary. */
final class MaterializedCell {
	public const VALUE = 0;
	public const NULL  = 1;
	public const ERROR = 2;

	private const ERROR_CODES = array(
		'ERROR_COMPLEXITY',
		'ERROR_DIVIDE_BY_ZERO',
		'ERROR_INVALID_AST',
		'ERROR_INVALID_NUMBER',
		'ERROR_NODE_LIMIT',
		'ERROR_NON_FINITE',
		'ERROR_OVERFLOW',
		'ERROR_REFERENCE_LIMIT',
		'ERROR_TRIG_DOMAIN',
		'ERROR_UNRESOLVED_REFERENCE',
	);

	private string $key;
	private int $state;
	private ?string $value;
	private string $error_code;

	public function __construct( string $key, int $state, ?string $value, string $error_code = '' ) {
		if ( ! self::is_key( $key ) || ! in_array( $state, array( self::VALUE, self::NULL, self::ERROR ), true ) ) {
			throw new \InvalidArgumentException( 'Invalid formula cell.' );
		}
		if ( self::VALUE === $state ) {
			if ( ! is_string( $value ) || '' !== $error_code || ! self::is_decimal( $value ) ) {
				throw new \InvalidArgumentException( 'Invalid formula cell.' );
			}
		} elseif ( self::NULL === $state ) {
			if ( null !== $value || '' !== $error_code ) {
				throw new \InvalidArgumentException( 'Invalid formula cell.' );
			}
		} elseif ( null !== $value || ! in_array( $error_code, self::ERROR_CODES, true ) ) {
			throw new \InvalidArgumentException( 'Invalid formula cell.' );
		}
		$this->key        = $key;
		$this->state      = $state;
		$this->value      = $value;
		$this->error_code = $error_code;
	}

	public function key(): string {
		return $this->key;
	}

	public function state(): int {
		return $this->state;
	}

	public function value(): ?string {
		return $this->value;
	}

	public function error_code(): string {
		return $this->error_code;
	}

	/** Exact comparison with the widened typed-cell storage representation. */
	public function matches_storage( ?string $num_val, string $str_val, string $search_val, int $state, string $error_code, bool $searchable ): bool {
		if ( $state !== $this->state || '' !== $str_val || $error_code !== $this->error_code ) {
			return false;
		}
		if ( self::VALUE === $this->state ) {
			return self::storage_decimal( (string) $this->value ) === $num_val
				&& ( $searchable ? $this->value : '' ) === $search_val;
		}
		return null === $num_val && '' === $search_val;
	}

	/** Hash of the exact typed-store representation used by final certificates. */
	public function storage_hash( bool $searchable ): string {
		$num_val    = self::VALUE === $this->state ? self::storage_decimal( (string) $this->value ) : '';
		$search_val = self::VALUE === $this->state && $searchable ? (string) $this->value : '';
		return hash( 'sha256', $this->key . "\0" . $this->state . "\0" . $num_val . "\0\0" . $search_val . "\0" . $this->error_code );
	}

	private static function is_key( string $key ): bool {
		if ( 1 !== preg_match( '/\Ac([1-9][0-9]{0,9})\z/D', $key, $match ) ) {
			return false;
		}
		return strlen( $match[1] ) < 10 || strcmp( $match[1], '4294967295' ) <= 0;
	}

	private static function is_decimal( string $value ): bool {
		return 1 === preg_match( '/\A-?(?:0|[1-9][0-9]{0,29})(?:\.[0-9]{1,12})?\z/D', $value ) && 1 !== preg_match( '/\A-0(?:\.0+)?\z/D', $value );
	}

	private static function storage_decimal( string $value ): string {
		$parts = explode( '.', $value, 2 );
		return $parts[0] . '.' . str_pad( $parts[1] ?? '', 12, '0' );
	}
}
