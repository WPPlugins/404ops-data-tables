<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

use Ops404DataTables\Table\TableDef;

/** Validated physical-plus-formula catalogue used before any query is planned. */
final class LogicalSchema {
	public const VERSION = 'logical-schema-v1';
	/** @var array<string,LogicalColumn> */
	private array $columns = array();
	private string $hash;

	public function __construct( TableDef $table, Configuration $formulas ) {
		$marker = $table->setting( Configuration::SETTING );
		if ( null !== $marker && ! $formulas->has_formulas() ) {
			throw new \InvalidArgumentException( 'Formula provider is unavailable.' );
		}
		if ( ( null !== $marker || $formulas->has_formulas() ) && $formulas->source_schema_hash() !== Configuration::fingerprint_source( $table ) ) {
			throw new \InvalidArgumentException( 'Formula source schema is stale.' );
		}
		foreach ( $table->columns() as $column ) {
			$this->columns[ $column->key() ] = new LogicalColumn( $column->key(), $column->label(), $column->type(), $column->currency(), 0, false, true, $column->is_visible(), $column->is_visible(), $column->is_filterable(), $column->is_sortable(), true );
		}
		foreach ( $formulas->columns() as $column ) {
			if ( isset( $this->columns[ $column['key'] ] ) ) {
				throw new \InvalidArgumentException( 'Formula key conflicts with the source schema.' );
			}
			$this->columns[ $column['key'] ] = new LogicalColumn( $column['key'], $column['label'], $column['result_type'], $column['currency'], $column['precision'], true, $column['readable'], $column['readable'], $column['visible'], $column['filterable'], $column['sortable'], $column['searchable'], $column['dependencies'] );
		}
		foreach ( $this->columns as $column ) {
			foreach ( $column->dependencies() as $dependency ) {
				if ( ! isset( $this->columns[ $dependency ] ) || ! $this->columns[ $dependency ]->is_dependency_readable() ) {
					throw new \InvalidArgumentException( 'Formula dependency is not authorized.' );
				}
			}
		}
		$canonical = array_map( static fn( LogicalColumn $column ): array => $column->canonical(), array_values( $this->columns ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Free value object is also exercised without WordPress loaded.
		$json = json_encode( $canonical, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			throw new \InvalidArgumentException( 'Invalid logical schema.' );
		}
		$this->hash = hash( 'sha256', self::VERSION . ':' . $formulas->source_schema_hash() . ':' . $formulas->graph_hash() . ':' . $json );
	}

	/** @return list<LogicalColumn> */
	public function columns(): array {
		return array_values( $this->columns ); }
	public function get( string $key ): ?LogicalColumn {
		return $this->columns[ $key ] ?? null; }
	public function hash(): string {
		return $this->hash; }

	/** @param array<mixed> $keys */
	public function authorize( array $keys ): LogicalAuthorization {
		if ( array() === $keys || array_values( $keys ) !== $keys || count( $keys ) > 128 ) {
			throw new \InvalidArgumentException( 'Invalid logical projection.' );
		}
		$seen        = array();
		$visible     = false;
		$computation = array();
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || isset( $seen[ $key ] ) || ! isset( $this->columns[ $key ] ) ) {
				throw new \InvalidArgumentException( 'Invalid logical projection.' );
			}
			$column = $this->columns[ $key ];
			if ( $column->is_formula() && ! $column->is_readable() ) {
				throw new \InvalidArgumentException( 'Unreadable formula output.' );
			}
			$visible = $visible || $column->is_visible();
			foreach ( $column->dependencies() as $dependency ) {
				$computation[ $dependency ] = true; }
			$seen[ $key ] = true;
		}
		if ( ! $visible ) {
			throw new \InvalidArgumentException( 'No visible public column.' ); }
		foreach ( $seen as $key => $_selected ) {
			unset( $computation[ $key ] );
		}
		$inputs = array_keys( $computation );
		sort( $inputs, SORT_STRING );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Free value object is also exercised without WordPress loaded.
		$json = json_encode(
			array(
				'schema'      => $this->hash,
				'columns'     => $keys,
				'computation' => $inputs,
			),
			JSON_UNESCAPED_SLASHES
		);
		if ( ! is_string( $json ) ) {
			throw new \InvalidArgumentException( 'Invalid logical authorization.' );
		}
		return new LogicalAuthorization( $keys, $inputs, hash( 'sha256', 'logical-authorization-v1:' . $json ) );
	}
}
