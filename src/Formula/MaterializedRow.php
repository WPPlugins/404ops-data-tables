<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

defined( 'ABSPATH' ) || exit;

/** Canonical payload plus the exact typed cells owned by one formula graph. */
final class MaterializedRow {
	public const MAX_PAYLOAD_BYTES = 16384;

	private string $graph_hash;
	private string $payload_json;
	private string $payload_hash;
	/** @var list<MaterializedCell> */
	private array $cells;

	/** @param array<mixed> $cells */
	public function __construct( Configuration $configuration, string $graph_hash, string $payload_json, string $payload_hash, array $cells ) {
		if ( ! $configuration->has_formulas() || ! self::is_hash( $graph_hash ) || ! hash_equals( $configuration->graph_hash(), $graph_hash ) || ! self::is_hash( $payload_hash ) || strlen( $payload_json ) > self::MAX_PAYLOAD_BYTES || ! hash_equals( hash( 'sha256', $payload_json ), $payload_hash ) || count( $cells ) !== count( $configuration->columns() ) ) {
			throw new \InvalidArgumentException( 'Invalid formula row.' );
		}
		$expected = array_column( $configuration->columns(), 'key' );
		sort( $expected, SORT_STRING );
		$validated = array();
		foreach ( $cells as $cell ) {
			if ( ! $cell instanceof MaterializedCell || isset( $validated[ $cell->key() ] ) ) {
				throw new \InvalidArgumentException( 'Invalid formula row.' );
			}
			$validated[ $cell->key() ] = $cell;
		}
		ksort( $validated, SORT_STRING );
		if ( array_keys( $validated ) !== $expected ) {
			throw new \InvalidArgumentException( 'Invalid formula row.' );
		}
		try {
			$decoded = json_decode( $payload_json, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw new \InvalidArgumentException( 'Invalid formula row.' );
		}
		$canonical = array();
		foreach ( $validated as $key => $cell ) {
			$canonical[ $key ] = array(
				'state'      => array(
					MaterializedCell::VALUE => 'value',
					MaterializedCell::NULL  => 'null',
					MaterializedCell::ERROR => 'error',
				)[ $cell->state() ],
				'value'      => $cell->value(),
				'error_code' => '' === $cell->error_code() ? null : $cell->error_code(),
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical bridge bytes are also checked in native tests without WordPress.
		$encoded = json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_array( $decoded ) || ! is_string( $encoded ) || ! hash_equals( $encoded, $payload_json ) ) {
			throw new \InvalidArgumentException( 'Invalid formula row.' );
		}
		$this->graph_hash   = $graph_hash;
		$this->payload_json = $payload_json;
		$this->payload_hash = $payload_hash;
		$this->cells        = array_values( $validated );
	}

	public function graph_hash(): string {
		return $this->graph_hash;
	}

	public function payload_json(): string {
		return $this->payload_json;
	}

	public function payload_hash(): string {
		return $this->payload_hash;
	}

	/** @return list<MaterializedCell> */
	public function cells(): array {
		return $this->cells;
	}

	/** Exact current persisted payload equality after source re-evaluation. */
	public function matches_persisted( string $graph_hash, string $payload_json, string $payload_hash ): bool {
		return self::is_hash( $graph_hash )
			&& self::is_hash( $payload_hash )
			&& hash_equals( $this->graph_hash, $graph_hash )
			&& hash_equals( $this->payload_json, $payload_json )
			&& hash_equals( $this->payload_hash, $payload_hash );
	}

	/**
	 * Bind source bytes, payload bytes and every typed-cell representation.
	 *
	 * @param array<string,mixed> $searchable Exact graph key to search policy map.
	 */
	public function verification_hash( int $row_id, string $source_hash, array $searchable ): string {
		if ( $row_id < 1 || ! self::is_hash( $source_hash ) ) {
			throw new \InvalidArgumentException( 'Invalid formula verification identity.' );
		}
		$cell_hashes = '';
		foreach ( $this->cells as $cell ) {
			if ( ! array_key_exists( $cell->key(), $searchable ) || ! is_bool( $searchable[ $cell->key() ] ) ) {
				throw new \InvalidArgumentException( 'Invalid formula verification identity.' );
			}
			$cell_hashes .= $cell->storage_hash( $searchable[ $cell->key() ] );
		}
		if ( count( $searchable ) !== count( $this->cells ) ) {
			throw new \InvalidArgumentException( 'Invalid formula verification identity.' );
		}
		$typed_hash = hash( 'sha256', $cell_hashes );
		return hash( 'sha256', $source_hash . "\0" . $this->graph_hash . "\0" . $this->payload_hash . "\0" . $typed_hash . "\0" . $row_id );
	}

	private static function is_hash( string $hash ): bool {
		return 64 === strlen( $hash ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $hash );
	}
}
