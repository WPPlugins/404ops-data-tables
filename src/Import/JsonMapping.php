<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Import;

use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\QueryValue;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;

/** Stable explicit projection. Neither property order nor new fields change it. */
final class JsonMapping {
	public const MAX_FIELDS     = 100;
	public const MAX_CELL_BYTES = 65536;

	/** @var array<string,array{key:string,label:string,path:string,type:string,required:bool,currency:string}> */
	private array $fields = array();
	/** @var array<string,JsonPointer> */
	private array $pointers = array();

	/** @param array<mixed> $fields */
	public function __construct( array $fields ) {
		if ( array() === $fields || count( $fields ) > self::MAX_FIELDS || array_values( $fields ) !== $fields ) {
			throw self::invalid();
		}
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || array_diff( array_keys( $field ), array( 'key', 'label', 'path', 'type', 'required', 'currency' ) ) ) {
				throw self::invalid();
			}
			foreach ( array( 'key', 'label', 'path' ) as $required ) {
				if ( ! isset( $field[ $required ] ) || ! is_string( $field[ $required ] ) ) {
					throw self::invalid();
				}
			}
			$type     = $field['type'] ?? ColumnType::TEXT;
			$required = $field['required'] ?? false;
			$currency = $field['currency'] ?? 'USD';
			if ( ! is_string( $type ) || ! ColumnType::is_valid( $type ) || ! is_bool( $required ) || ! is_string( $currency ) || 1 !== preg_match( '/^[A-Z]{3}$/D', $currency ) || 1 !== preg_match( '/^c[1-9][0-9]{0,8}$/D', $field['key'] ) || isset( $this->fields[ $field['key'] ] ) || '' === trim( $field['label'] ) || strlen( $field['label'] ) > 512 || ! mb_check_encoding( $field['label'], 'UTF-8' ) ) {
				throw self::invalid();
			}
			$label = sanitize_text_field( $field['label'] );
			if ( '' === $label ) {
				throw self::invalid();
			}
			$this->fields[ $field['key'] ]   = array(
				'key'      => $field['key'],
				'label'    => $label,
				'path'     => $field['path'],
				'type'     => $type,
				'required' => $required,
				'currency' => $currency,
			);
			$this->pointers[ $field['key'] ] = new JsonPointer( $field['path'] );
		}
	}

	/** @return array<int,array{key:string,label:string,path:string,type:string,required:bool,currency:string}> */
	public function fields(): array {
		return array_values( $this->fields );
	}

	/** Preserve existing order, labels and all display settings on refresh. */
	public function columns( ?ColumnSet $existing = null ): ColumnSet {
		if ( null === $existing ) {
			$columns = array();
			foreach ( $this->fields as $key => $field ) {
				if ( 'c' . ( count( $columns ) + 1 ) !== $key ) {
					throw self::invalid();
				}
				$columns[] = new ColumnDef( $key, $field['label'], $field['type'], $field['currency'] );
			}
			return new ColumnSet( $columns );
		}
		if ( $existing->count() !== count( $this->fields ) ) {
			throw self::changed();
		}
		foreach ( $existing as $column ) {
			$field = $this->fields[ $column->key() ] ?? null;
			if ( null === $field || $field['type'] !== $column->type() || $field['currency'] !== $column->currency() ) {
				throw self::changed();
			}
		}
		return $existing;
	}

	/** @return string[] */
	public function project( \stdClass $record, ColumnSet $columns, string $date_order = 'mdy' ): array {
		$row = array();
		foreach ( $columns as $column ) {
			$field    = $this->fields[ $column->key() ];
			$selected = $this->pointers[ $column->key() ]->select( $record );
			$value    = $selected['value'];
			if ( ! $selected['found'] || null === $value ) {
				if ( $field['required'] ) {
					throw new ImportException( esc_html__( 'A required JSON field is missing or null. No replacement was published.', '404ops-data-tables' ) );
				}
				$row[] = '';
				continue;
			}
			if ( $value instanceof JsonNumber ) {
				$cell = in_array( $column->type(), array( ColumnType::NUMBER, ColumnType::CURRENCY ), true ) ? $value->decimal() : $value->text();
			} elseif ( is_string( $value ) ) {
				$cell = $value;
			} elseif ( is_bool( $value ) ) {
				$cell = $value ? 'true' : 'false';
			} else {
				throw new ImportException( esc_html__( 'A mapped JSON field contains an object or array. Select a scalar field path instead.', '404ops-data-tables' ) );
			}
			if ( strlen( $cell ) > self::MAX_CELL_BYTES ) {
				throw new ImportException( esc_html__( 'A mapped JSON value exceeds the cell size limit.', '404ops-data-tables' ) );
			}
			if ( ColumnType::is_numeric( $column->type() ) ) {
				try {
					$expected = QueryValue::normalize( $column, $cell, $date_order );
					if ( ColumnType::CURRENCY === $column->type() && ( new \Ops404DataTables\Table\TypeCaster( $date_order ) )->sort_key( $column, $cell ) !== $expected ) {
						throw QueryValue::unsupported();
					}
				} catch ( QueryException $error ) {
					throw new ImportException( esc_html__( 'A JSON value does not fit its mapped numeric, currency, date or time type. Correct the mapping or use Text; no replacement was published.', '404ops-data-tables' ) );
				}
			}
			$row[] = $cell;
		}
		return $row;
	}

	private static function invalid(): ImportException {
		return new ImportException( esc_html__( 'The JSON column mapping is invalid. Select unique stable column keys, scalar paths and supported types.', '404ops-data-tables' ) );
	}

	private static function changed(): ImportException {
		return new ImportException( esc_html__( 'The table columns no longer match this JSON mapping. Update the mapping before refreshing.', '404ops-data-tables' ) );
	}
}
