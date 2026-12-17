<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Import;

/** A validated JSON numeric token. Never converted through a PHP float. */
final class JsonNumber {

	private string $lexeme;

	public function __construct( string $lexeme ) {
		if ( 1 !== preg_match( '/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?$/D', $lexeme ) ) {
			throw new ImportException( esc_html__( 'The JSON contains an invalid number.', '404ops-data-tables' ) );
		}
		$this->lexeme = $lexeme;
	}

	public function text(): string {
		return $this->lexeme;
	}

	/** Expand an exponent using strings, with a strict allocation bound. */
	public function decimal(): string {
		if ( 1 !== preg_match( '/^(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]+))?$/D', $this->lexeme, $parts ) ) {
			throw self::unsupported();
		}
		$exponent = $parts[4] ?? '0';
		$digits   = $parts[2] . ( $parts[3] ?? '' );
		if ( '' === trim( $digits, '0' ) ) {
			return '0';
		}
		// The indexed number domain is only 20 integral / 10 fractional digits.
		// A larger expansion is rejected; Text still preserves the exact token.
		if ( strlen( ltrim( $exponent, '+-0' ) ) > 3 || abs( (int) $exponent ) > 512 ) {
			throw self::unsupported();
		}
		$point = strlen( $parts[2] ) + (int) $exponent;
		if ( $point <= 0 ) {
			$whole    = '0';
			$fraction = str_repeat( '0', -$point ) . $digits;
		} elseif ( $point >= strlen( $digits ) ) {
			$whole    = $digits . str_repeat( '0', $point - strlen( $digits ) );
			$fraction = '';
		} else {
			$whole    = substr( $digits, 0, $point );
			$fraction = substr( $digits, $point );
		}
		$whole    = ltrim( $whole, '0' );
		$whole    = '' === $whole ? '0' : $whole;
		$fraction = rtrim( $fraction, '0' );
		if ( strlen( $whole ) > 20 || strlen( $fraction ) > 10 ) {
			throw self::unsupported();
		}
		return $parts[1] . $whole . ( '' === $fraction ? '' : '.' . $fraction );
	}

	private static function unsupported(): ImportException {
		return new ImportException( esc_html__( 'A JSON number exceeds the supported exact numeric range. Map this field as Text to preserve its original value.', '404ops-data-tables' ) );
	}
}
