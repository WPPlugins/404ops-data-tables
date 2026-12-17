<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Import;

/** Explicit property / array-index selection; no expressions or wildcards. */
final class JsonPointer {
	/** @var string[] */
	private array $segments;

	public function __construct( string $pointer ) {
		if ( strlen( $pointer ) > 1024 || ! mb_check_encoding( $pointer, 'UTF-8' ) || false !== strpos( $pointer, "\0" ) || ( '' !== $pointer && '/' !== $pointer[0] ) || 1 === preg_match( '/~(?![01])/', $pointer ) ) {
			throw new ImportException( esc_html__( 'A JSON field path is invalid. Use slash-separated JSON Pointer paths.', '404ops-data-tables' ) );
		}
		$this->segments = '' === $pointer ? array() : array_map(
			static function ( string $segment ): string {
				return str_replace( array( '~1', '~0' ), array( '/', '~' ), $segment );
			},
			explode( '/', substr( $pointer, 1 ) )
		);
	}

	/**
	 * Validate an incoming configuration path without rewriting any key.
	 * Stored legacy pointers still use the RFC 6901 parser directly.
	 *
	 * @param string $pointer Submitted RFC 6901 pointer.
	 * @throws ImportException If the pointer is malformed or contains angle brackets.
	 */
	public static function validate_input( string $pointer ): void {
		if ( false !== strpbrk( $pointer, '<>' ) ) {
			throw new ImportException( esc_html__( 'JSON field paths cannot contain angle brackets. Choose a plain JSON key.', '404ops-data-tables' ) );
		}
		new self( $pointer );
	}

	/**
	 * @param mixed $value Decoded JSON tree.
	 * @return array{found:bool,value:mixed} Null and missing remain distinct.
	 */
	public function select( $value ): array {
		foreach ( $this->segments as $segment ) {
			if ( $value instanceof \stdClass && property_exists( $value, $segment ) ) {
				$value = $value->{$segment};
			} elseif ( is_array( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]*)$/D', $segment ) && strlen( $segment ) <= 9 && array_key_exists( (int) $segment, $value ) ) {
				$value = $value[ (int) $segment ];
			} else {
				return array(
					'found' => false,
					'value' => null,
				);
			}
		}
		return array(
			'found' => true,
			'value' => $value,
		);
	}
}
