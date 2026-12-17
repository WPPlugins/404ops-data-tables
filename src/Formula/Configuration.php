<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/** Immutable, validated formula metadata exposed through the Free bridge. */
final class Configuration {
	public const MAX_COLUMNS = 64;
	/** Free-owned bridge key: ordinary settings writers must treat this as add-on authoritative. */
	public const SETTING = 'formula_config_v1';

	private string $source_schema_hash;
	private string $graph_hash;
	/** @var list<array{key:string,label:string,result_type:string,precision:int,currency:string,readable:bool,visible:bool,filterable:bool,sortable:bool,searchable:bool,dependencies:list<string>}> */
	private array $columns;

	/**
	 * @param array<mixed> $columns
	 */
	public function __construct( string $source_schema_hash, string $graph_hash, array $columns ) {
		if ( ! self::is_hash( $source_schema_hash ) || ! self::is_hash( $graph_hash ) || count( $columns ) > self::MAX_COLUMNS ) {
			throw new \InvalidArgumentException( 'Invalid formula configuration.' );
		}

		$validated = array();
		$seen      = array();
		foreach ( $columns as $column ) {
			if ( ! is_array( $column ) || array_diff( array_keys( $column ), array( 'key', 'label', 'result_type', 'precision', 'currency', 'readable', 'visible', 'filterable', 'sortable', 'searchable', 'dependencies' ) ) ) {
				throw new \InvalidArgumentException( 'Invalid formula column.' );
			}
			$key       = $column['key'] ?? null;
			$label     = $column['label'] ?? null;
			$type      = $column['result_type'] ?? null;
			$precision = $column['precision'] ?? null;
			$currency  = $column['currency'] ?? null;
			if ( ! is_string( $key ) || ! self::is_key( $key ) || isset( $seen[ $key ] ) || ! is_string( $label ) || '' === trim( $label ) || strlen( $label ) > 200 || ! self::valid_utf8( $label ) || ! is_string( $type ) || ! in_array( $type, array( 'number', 'currency' ), true ) || ! is_int( $precision ) || $precision < 0 || $precision > 12 || ! is_string( $currency ) || 1 !== preg_match( '/\A[A-Z]{3}\z/D', $currency ) ) {
				throw new \InvalidArgumentException( 'Invalid formula column.' );
			}
			foreach ( array( 'readable', 'visible', 'filterable', 'sortable', 'searchable' ) as $flag ) {
				if ( ! array_key_exists( $flag, $column ) || ! is_bool( $column[ $flag ] ) ) {
					throw new \InvalidArgumentException( 'Invalid formula column.' );
				}
			}
			$dependencies = $column['dependencies'] ?? null;
			if ( ! is_array( $dependencies ) || array_values( $dependencies ) !== $dependencies || count( $dependencies ) > 128 ) {
				throw new \InvalidArgumentException( 'Invalid formula dependencies.' );
			}
			$dependency_seen = array();
			foreach ( $dependencies as $dependency ) {
				if ( ! is_string( $dependency ) || ! self::is_key( $dependency ) || $dependency === $key || isset( $dependency_seen[ $dependency ] ) ) {
					throw new \InvalidArgumentException( 'Invalid formula dependencies.' );
				}
				$dependency_seen[ $dependency ] = true;
			}
			$seen[ $key ] = true;
			/** @var array{key:string,label:string,result_type:string,precision:int,currency:string,readable:bool,visible:bool,filterable:bool,sortable:bool,searchable:bool,dependencies:list<string>} $column */
			$validated[] = $column;
		}

		$this->source_schema_hash = $source_schema_hash;
		$this->graph_hash         = $graph_hash;
		$this->columns            = $validated;
	}

	public static function empty(): self {
		$empty = hash( 'sha256', 'formula-empty-v1' );
		return new self( $empty, $empty, array() );
	}

	public function source_schema_hash(): string {
		return $this->source_schema_hash;
	}

	public function graph_hash(): string {
		return $this->graph_hash;
	}

	/** @return list<array{key:string,label:string,result_type:string,precision:int,currency:string,readable:bool,visible:bool,filterable:bool,sortable:bool,searchable:bool,dependencies:list<string>}> */
	public function columns(): array {
		return $this->columns;
	}

	public function has_formulas(): bool {
		return array() !== $this->columns;
	}

	public static function fingerprint_source( TableDef $table ): string {
		$columns = array();
		foreach ( $table->columns() as $column ) {
			$columns[] = array(
				'key'      => $column->key(),
				'type'     => $column->type(),
				'readable' => $column->is_visible(),
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Free bridge is also exercised without WordPress loaded.
		$json = json_encode( $columns, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			throw new \InvalidArgumentException( 'Invalid source schema.' );
		}
		return hash( 'sha256', 'formula-source-v1:' . $json );
	}

	private static function is_hash( string $value ): bool {
		return 64 === strlen( $value ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/D', $value );
	}

	private static function is_key( string $key ): bool {
		if ( 1 !== preg_match( '/\Ac([1-9][0-9]*)\z/D', $key, $match ) || strlen( $match[1] ) > 10 ) {
			return false;
		}
		return strlen( $match[1] ) < 10 || strcmp( $match[1], '4294967295' ) <= 0;
	}

	private static function valid_utf8( string $value ): bool {
		return function_exists( 'mb_check_encoding' ) ? mb_check_encoding( $value, 'UTF-8' ) : 1 === preg_match( '//u', $value );
	}
}
