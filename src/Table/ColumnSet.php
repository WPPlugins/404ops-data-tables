<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * An ordered, immutable collection of ColumnDefs. Stored as JSON in
 * `ops404_dt_tables.columns_json`.
 *
 * Pure PHP, no WordPress dependency -- this whole `Table` namespace is unit
 * tested as bare `PHPUnit\Framework\TestCase`s with no WordPress loaded, so a
 * WordPress call here would fatal. `to_json()`/`from_json()` therefore use
 * native `json_encode()`/`json_decode()` rather than `wp_json_encode()`.
 *
 * `fingerprint()` is order-, key-, type- AND label-sensitive, and an EMPTY set
 * still fingerprints to a non-empty string. That last property is
 * load-bearing: a sibling plugin shipped a fingerprint that collapsed to `''`
 * for any empty target, so an AI approval token proposed against one empty
 * target could be replayed against a different one. `TableDef::fingerprint()`
 * additionally mixes in the table id, so identity is bound as well as content.
 *
 * @implements \IteratorAggregate<int,ColumnDef>
 *
 * @since 0.1.0
 */
final class ColumnSet implements \IteratorAggregate, \Countable {

	/**
	 * @var ColumnDef[]
	 */
	private array $columns;

	/**
	 * @param ColumnDef[] $columns
	 */
	public function __construct( array $columns ) {
		$this->columns = array_values( $columns );
	}

	public static function from_json( string $json ): self {
		$decoded = json_decode( $json, true );

		if ( ! is_array( $decoded ) ) {
			return new self( array() );
		}

		$columns = array();
		foreach ( $decoded as $raw ) {
			if ( is_array( $raw ) ) {
				$columns[] = ColumnDef::from_array( $raw );
			}
		}

		return new self( $columns );
	}

	public function to_json(): string {
		$data = $this->to_array();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- this class is pure PHP by design (see class docblock); it is unit-tested as a bare PHPUnit\Framework\TestCase with no WordPress loaded, so wp_json_encode() is unavailable and would fatal.
		$encoded = json_encode( $data );

		if ( ! is_string( $encoded ) ) {
			// Native json_encode() has no equivalent of wp_json_encode()'s
			// _wp_json_sanity_check() malformed-UTF-8 repair (unavailable here
			// for the same reason noted above). One bad byte in one column's
			// label -- realistic given CSV imports with a wrong or absent
			// charset are a primary input path for this plugin -- must not
			// discard every other column, so every string is coerced to valid
			// UTF-8 and the encode is retried before '[]' is ever returned.
			// '[]' means "no columns," never "encoding failed."
			$data = self::sanitize_utf8( $data );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- see above.
			$encoded = json_encode( $data );
		}

		return is_string( $encoded ) ? $encoded : '[]';
	}

	/**
	 * Coerces every string leaf of a to_array()-shaped structure to valid
	 * UTF-8 in place, so a subsequent json_encode() cannot fail on a
	 * malformed byte sequence.
	 *
	 * @param array<int,array<string,mixed>> $data
	 * @return array<int,array<string,mixed>>
	 */
	private static function sanitize_utf8( array $data ): array {
		array_walk_recursive(
			$data,
			static function ( &$value ): void {
				if ( is_string( $value ) ) {
					$value = self::sanitize_utf8_string( $value );
				}
			}
		);

		return $data;
	}

	private static function sanitize_utf8_string( string $value ): string {
		if ( function_exists( 'mb_convert_encoding' ) ) {
			// mb_convert_encoding() called with a string $string (not an
			// array) always returns a string, never false -- so unlike the
			// preg_replace() calls elsewhere in this codebase, no is_string()
			// guard is needed here.
			return mb_convert_encoding( $value, 'UTF-8', 'UTF-8' );
		}

		// No mbstring available: strip every non-ASCII byte instead. Blunt
		// compared to mb_convert_encoding()'s substitution, but plain ASCII is
		// always valid UTF-8, so the retried encode cannot fail for this
		// reason again -- matching this codebase's existing function_exists()
		// guard for mbstring (see TypeCaster::lower()) rather than assuming
		// the extension is loaded.
		$stripped = preg_replace( '/[\x80-\xFF]/', '', $value );

		return is_string( $stripped ) ? $stripped : '';
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function to_array(): array {
		return array_map(
			static function ( ColumnDef $col ): array {
				return $col->to_array();
			},
			$this->columns
		);
	}

	public function get( string $key ): ?ColumnDef {
		foreach ( $this->columns as $col ) {
			if ( $col->key() === $key ) {
				return $col;
			}
		}

		return null;
	}

	/**
	 * @return string[]
	 */
	public function keys(): array {
		return array_map(
			static function ( ColumnDef $col ): string {
				return $col->key();
			},
			$this->columns
		);
	}

	public function visible(): self {
		return new self(
			array_filter(
				$this->columns,
				static function ( ColumnDef $col ): bool {
					return $col->is_visible();
				}
			)
		);
	}

	public function with( ColumnDef $col ): self {
		$replaced = false;
		$next     = array();

		foreach ( $this->columns as $existing ) {
			if ( $existing->key() === $col->key() ) {
				$next[]   = $col;
				$replaced = true;
				continue;
			}
			$next[] = $existing;
		}

		if ( ! $replaced ) {
			$next[] = $col;
		}

		return new self( $next );
	}

	public function without( string $key ): self {
		return new self(
			array_filter(
				$this->columns,
				static function ( ColumnDef $col ) use ( $key ): bool {
					return $col->key() !== $key;
				}
			)
		);
	}

	public function count(): int {
		return count( $this->columns );
	}

	/**
	 * @return \ArrayIterator<int,ColumnDef>
	 */
	public function getIterator(): \ArrayIterator {
		return new \ArrayIterator( $this->columns );
	}

	/**
	 * Order-sensitive digest. The 'cs1:' prefix guarantees an empty set still
	 * produces a non-empty, non-degenerate digest -- see this class's docblock.
	 *
	 * Each field is length-prefixed (`strlen($x) . ':' . $x`, a netstring/
	 * Bencode-style encoding) rather than joined with a plain delimiter.
	 * `label` is free-text and unvalidated, so a delimiter join is forgeable:
	 * a label of `"A\nc2|text|B"` would otherwise hash identically to a
	 * genuinely different two-column set, letting a crafted label reproduce
	 * another set's exact fingerprint. Length-prefixing every field -- not
	 * just `label` -- makes decoding position unambiguous regardless of what
	 * bytes any field contains, so no input can forge a collision this way.
	 */
	public function fingerprint(): string {
		$parts = array( 'cs1' );

		foreach ( $this->columns as $col ) {
			$parts[] = self::encode_field( $col->key() ) . self::encode_field( $col->type() ) . self::encode_field( $col->label() );
		}

		return hash( 'sha256', implode( "\n", $parts ) );
	}

	/**
	 * Length-prefixes a field for `fingerprint()`. Unambiguous to decode
	 * (know the length before reading the bytes) no matter what characters
	 * `$value` itself contains -- including digits, colons, or newlines.
	 */
	private static function encode_field( string $value ): string {
		return strlen( $value ) . ':' . $value;
	}
}
