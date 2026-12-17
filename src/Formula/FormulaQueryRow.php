<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

defined( 'ABSPATH' ) || exit;

/** Restores and verifies one generation-owned formula payload before a query returns it. */
final class FormulaQueryRow {
	private MaterializedRow $row;

	public function __construct( Configuration $configuration, int $row_id, string $source_json, string $graph_hash, string $payload_json, string $payload_hash, string $verification_hash ) {
		if ( $row_id < 1 || 64 !== strlen( $verification_hash ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $verification_hash ) || strlen( $source_json ) > 65536 || strlen( $payload_json ) > MaterializedRow::MAX_PAYLOAD_BYTES ) {
			throw new \InvalidArgumentException( 'Invalid formula query row.' );
		}
		try {
			$decoded = json_decode( $payload_json, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw new \InvalidArgumentException( 'Invalid formula query row.' );
		}
		if ( ! is_array( $decoded ) || array_values( $decoded ) === $decoded || count( $decoded ) > 64 ) {
			throw new \InvalidArgumentException( 'Invalid formula query row.' );
		}
		$cells = array();
		foreach ( $decoded as $key => $value ) {
			if ( ! is_string( $key ) || ! is_array( $value ) || array_keys( $value ) !== array( 'state', 'value', 'error_code' ) || ! is_string( $value['state'] ) ) {
				throw new \InvalidArgumentException( 'Invalid formula query row.' );
			}
			if ( 'value' === $value['state'] ) {
				if ( ! is_string( $value['value'] ) || null !== $value['error_code'] ) {
					throw new \InvalidArgumentException( 'Invalid formula query row.' );
				}
				$cells[] = new MaterializedCell( $key, MaterializedCell::VALUE, $value['value'] );
			} elseif ( 'null' === $value['state'] ) {
				if ( null !== $value['value'] || null !== $value['error_code'] ) {
					throw new \InvalidArgumentException( 'Invalid formula query row.' );
				}
				$cells[] = new MaterializedCell( $key, MaterializedCell::NULL, null );
			} elseif ( 'error' === $value['state'] ) {
				if ( null !== $value['value'] || ! is_string( $value['error_code'] ) ) {
					throw new \InvalidArgumentException( 'Invalid formula query row.' );
				}
				$cells[] = new MaterializedCell( $key, MaterializedCell::ERROR, null, $value['error_code'] );
			} else {
				throw new \InvalidArgumentException( 'Invalid formula query row.' );
			}
		}
		$this->row  = new MaterializedRow( $configuration, $graph_hash, $payload_json, $payload_hash, $cells );
		$searchable = array();
		foreach ( $configuration->columns() as $column ) {
			$searchable[ $column['key'] ] = $column['searchable'];
		}
		$expected = $this->row->verification_hash( $row_id, hash( 'sha256', $source_json ), $searchable );
		if ( ! hash_equals( $expected, $verification_hash ) ) {
			throw new \InvalidArgumentException( 'Invalid formula query row.' );
		}
	}

	/**
	 * @param array<string,mixed> $source
	 * @return array{data:array<string,mixed>,states:array<string,array{state:string,value:?string,error_code:?string}>}
	 */
	public function merge( array $source ): array {
		$states = array();
		foreach ( $this->row->cells() as $cell ) {
			$state                  = array(
				MaterializedCell::VALUE => 'value',
				MaterializedCell::NULL  => 'null',
				MaterializedCell::ERROR => 'error',
			)[ $cell->state() ];
			$source[ $cell->key() ] = MaterializedCell::VALUE === $cell->state() ? $cell->value() : null;
			$states[ $cell->key() ] = array(
				'state'      => $state,
				'value'      => $cell->value(),
				'error_code' => '' === $cell->error_code() ? null : $cell->error_code(),
			);
		}
		return array(
			'data'   => $source,
			'states' => $states,
		);
	}
}
