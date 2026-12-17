<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

/** Exact public outputs and non-output computation inputs bound to one logical graph. */
final class LogicalAuthorization {
	/** @var list<string> */
	private array $columns;
	/** @var list<string> */
	private array $computation;
	private string $hash;

	/**
	 * @param list<string> $columns Public output keys in policy order.
	 * @param list<string> $computation Non-output inputs in canonical order.
	 */
	public function __construct( array $columns, array $computation, string $hash ) {
		if ( array() === $columns || count( $columns ) > 128 || count( $computation ) > 128 || ! self::keys( $columns ) || ! self::keys( $computation ) || ! self::is_hash( $hash ) ) {
			throw new \InvalidArgumentException( 'Invalid logical authorization.' );
		}
		$this->columns     = $columns;
		$this->computation = $computation;
		$this->hash        = $hash;
	}

	/** @return list<string> */
	public function columns(): array {
		return $this->columns;
	}

	/** @return list<string> */
	public function computation(): array {
		return $this->computation;
	}

	public function hash(): string {
		return $this->hash;
	}

	/** @param array<mixed> $keys */
	private static function keys( array $keys ): bool {
		if ( array_values( $keys ) !== $keys ) {
			return false;
		}
		$seen = array();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || strlen( $key ) > 191 || 1 !== preg_match( '/\A[^\x00-\x1F\x7F]+\z/uD', $key ) || isset( $seen[ $key ] ) ) {
				return false;
			}
			$seen[ $key ] = true;
		}
		return true;
	}

	private static function is_hash( string $value ): bool {
		return 64 === strlen( $value ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $value );
	}
}
