<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Import;

/**
 * Bounded recursive JSON scanner. Native JSON decodes string escapes only;
 * numeric tokens are retained verbatim. Objects and arrays stay distinct,
 * including {} versus [], and duplicate object properties are rejected.
 */
final class JsonReader {
	public const MAX_BYTES = 524288;
	public const MAX_DEPTH = 32;
	public const MAX_NODES = 50000;

	private string $input;
	private int $offset = 0;
	private int $nodes  = 0;

	private function __construct( string $input ) {
		$this->input = $input;
	}

	/** @return mixed JSON tree with JsonNumber leaves and stdClass objects. */
	public static function decode( string $input ) {
		if ( '' === $input || strlen( $input ) > self::MAX_BYTES || ! mb_check_encoding( $input, 'UTF-8' ) ) {
			throw new ImportException( esc_html__( 'The JSON is empty, too large, or is not valid UTF-8.', '404ops-data-tables' ) );
		}
		$reader = new self( $input );
		$value  = $reader->value( 0 );
		$reader->whitespace();
		if ( strlen( $input ) !== $reader->offset ) {
			throw self::invalid();
		}
		return $value;
	}

	/** @return mixed */
	private function value( int $depth ) {
		++$this->nodes;
		if ( $depth > self::MAX_DEPTH || $this->nodes > self::MAX_NODES ) {
			throw new ImportException( esc_html__( 'The JSON exceeds the nesting or value-count limit.', '404ops-data-tables' ) );
		}
		$this->whitespace();
		$char = $this->input[ $this->offset ] ?? '';
		if ( '"' === $char ) {
			return $this->string_value();
		}
		if ( '{' === $char || '[' === $char ) {
			return $this->container( $depth, '{' === $char );
		}
		foreach ( array(
			'true'  => true,
			'false' => false,
			'null'  => null,
		) as $token => $value ) {
			if ( substr( $this->input, $this->offset, strlen( $token ) ) === $token ) {
				$this->offset += strlen( $token );
				return $value;
			}
		}
		if ( 1 === preg_match( '/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', $this->input, $match, 0, $this->offset ) ) {
			$this->offset += strlen( $match[0] );
			return new JsonNumber( $match[0] );
		}
		throw self::invalid();
	}

	/** @return \stdClass|array<int,mixed> */
	private function container( int $depth, bool $is_object ) {
		++$this->offset;
		$end    = $is_object ? '}' : ']';
		$result = $is_object ? new \stdClass() : array();
		$this->whitespace();
		if ( ( $this->input[ $this->offset ] ?? '' ) === $end ) {
			++$this->offset;
			return $result;
		}
		while ( true ) {
			$this->whitespace();
			if ( $result instanceof \stdClass ) {
				$key = $this->string_value();
				if ( property_exists( $result, $key ) || false !== strpos( $key, "\0" ) ) {
					throw self::invalid();
				}
				$this->whitespace();
				if ( ':' !== ( $this->input[ $this->offset ] ?? '' ) ) {
					throw self::invalid();
				}
				++$this->offset;
				$result->{$key} = $this->value( $depth + 1 );
			} else {
				$result[] = $this->value( $depth + 1 );
			}
			$this->whitespace();
			$separator = $this->input[ $this->offset ] ?? '';
			++$this->offset;
			if ( $separator === $end ) {
				return $result;
			}
			if ( ',' !== $separator ) {
				throw self::invalid();
			}
		}
	}

	private function string_value(): string {
		if ( '"' !== ( $this->input[ $this->offset ] ?? '' ) ) {
			throw self::invalid();
		}
		$start = $this->offset;
		++$this->offset;
		$length = strlen( $this->input );
		while ( $this->offset < $length ) {
			$char = $this->input[ $this->offset ];
			++$this->offset;
			if ( '\\' === $char ) {
				++$this->offset;
			} elseif ( '"' === $char ) {
				try {
					$value = json_decode( substr( $this->input, $start, $this->offset - $start ), false, 2, JSON_THROW_ON_ERROR );
				} catch ( \JsonException $error ) {
					throw self::invalid();
				}
				if ( ! is_string( $value ) ) {
					throw self::invalid();
				}
				return $value;
			}
		}
		throw self::invalid();
	}

	private function whitespace(): void {
		$this->offset += strspn( $this->input, " \t\r\n", $this->offset );
	}

	private static function invalid(): ImportException {
		return new ImportException( esc_html__( 'The source is not a valid, unambiguous JSON document.', '404ops-data-tables' ) );
	}
}
