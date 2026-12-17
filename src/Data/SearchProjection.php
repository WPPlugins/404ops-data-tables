<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

use Ops404DataTables\Table\TableDef;

/** Immutable ordered display projection. Callers own authorization, never SQL. */
final class SearchProjection {
	public const VERSION   = 'ordered-display-v1';
	public const MAX_BYTES = QueryService::MAX_COLUMNS * QueryValue::MAX_TEXT_BYTES + QueryService::MAX_COLUMNS - 1;
	/** @var list<string> */
	private array $keys;
	private string $hash;
	private string $presentation;

	/** @param array<mixed> $keys Exact authorized order, including blank/detail fields. */
	public function __construct( array $keys, string $context ) {
		if ( array() === $keys || array_values( $keys ) !== $keys || count( $keys ) > QueryService::MAX_COLUMNS || 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,128}$/D', $context ) ) {
			throw self::invalid();
		}
		$seen = array();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9_-]{1,64}$/D', $key ) || isset( $seen[ $key ] ) ) {
				throw self::invalid();
			}
			$seen[ $key ] = true;
		}
		$this->keys         = $keys;
		$this->presentation = QueryValue::presentation_fingerprint();
		$this->hash         = hash( 'sha256', self::VERSION . ':' . QueryValue::VERSION . ':' . $this->presentation . ':' . $context . ':' . $this->columns_json() );
	}

	/** @return list<string> */
	public function keys(): array {
		return $this->keys;
	}

	public function hash(): string {
		return $this->hash;
	}

	public function columns_json(): string {
		return (string) wp_json_encode( $this->keys );
	}

	public function validate( TableDef $table ): void {
		if ( ! hash_equals( $this->presentation, QueryValue::presentation_fingerprint() ) ) {
			throw self::invalid();
		}
		foreach ( $this->keys as $key ) {
			if ( null === $table->columns()->get( $key ) ) {
				throw self::invalid();
			}
		}
	}

	/** @param array<string,mixed> $display Already normalized complete display values. */
	public function document( array $display ): string {
		$parts = array();
		foreach ( $this->keys as $key ) {
			if ( ! array_key_exists( $key, $display ) || ! is_string( $display[ $key ] ) || strlen( $display[ $key ] ) > QueryValue::MAX_TEXT_BYTES || ! mb_check_encoding( $display[ $key ], 'UTF-8' ) ) {
				throw QueryValue::unsupported();
			}
			$parts[] = $display[ $key ];
		}
		$document = implode( ' ', $parts );
		if ( strlen( $document ) > self::MAX_BYTES ) {
			throw QueryValue::unsupported();
		}
		return $document;
	}

	private static function invalid(): QueryException {
		return new QueryException( 'query_stale', __( 'The search projection changed. Rebuild it, then reload the preview.', '404ops-data-tables' ), 409 );
	}
}
