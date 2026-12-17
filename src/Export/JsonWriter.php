<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * A streaming, full-fidelity TYPED JSON document writer (dt#20).
 *
 * Document shape (one JSON object, keys in this fixed order):
 *
 *     {
 *       "meta": {
 *         "format": "404ops-data-tables.public-export",
 *         "format_version": 1,
 *         "table": { "id": 12, "name": "Invoices" },
 *         "generation": "<query generation the rows were read under>",
 *         "schema_version": "<free plugin DB schema the shapes follow>",
 *         "columns": [
 *           { "key": "c1", "label": "Client", "type": "text" },
 *           { "key": "c2", "label": "Amount", "type": "currency", "currency": "USD" }
 *         ]
 *       },
 *       "rows": [
 *         { "c1": "Acme", "c2": 1240, "f1": 2480.0000 },
 *         { "c1": "Empty row", "c2": null, "f1": null }
 *       ],
 *       "row_count": 8
 *     }
 *
 * Fidelity rules, pinned by tests:
 *
 *  - Values are the STORED TYPED values (`TypeCaster::export_cell()`), never
 *    `display()` strings: a currency exports as a bare major-unit decimal
 *    number with its stored precision, a date as its canonical ISO `Y-m-d`,
 *    and a precision-4 formula result keeps all four decimal digits.
 *  - NUMBER LITERALS ARE EMITTED VERBATIM from the validated decimal string,
 *    never through a PHP float. `(float)'2480.0000'` re-serializes as
 *    `2480.0` and `(float)'0.1+0.2-grade'` decimals drift -- writing the
 *    bytes directly is the only way json_decode(assoc) round-trips the
 *    materialized precision, which is the same discipline the formula
 *    engine's materialization and `Support\Money` enforce everywhere else.
 *  - Empty cells and formula null/error states export as JSON `null` -- the
 *    same "empty, never the code" rule the CSV path pins (error codes never
 *    leak into an export).
 *  - `row_count` comes AFTER `rows` because the writer streams: the count is
 *    only knowable once the last row has been seen.
 *
 * BOUNDED like the CSV path: `row()` returns one row's bytes, so the caller
 * writes them straight to its spool and nothing accumulates in memory.
 *
 * Deterministic bytes: fixed key order, no timestamps, no plugin version,
 * no randomness -- the same columns and rows always produce the identical
 * SHA-256.
 *
 * PHP 8.0; no WordPress functions (unit-tested as a bare TestCase).
 *
 * @since 2.1.0
 */
final class JsonWriter {

	public const FORMAT = '404ops-data-tables.public-export';

	public const FORMAT_VERSION = 1;

	private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

	/** @var list<string> */
	private array $keys = array();

	private int $rows = 0;

	/** @var string */
	private string $prologue;

	/**
	 * @param array<int,array{key:string,label:string,type:string,currency?:string}> $columns Column metadata, publication order.
	 * @param array{id:int,name:string,generation:string,schema_version:string}      $meta     Stable table/query identity.
	 */
	public function __construct( array $columns, array $meta ) {
		$encoded = array();
		foreach ( $columns as $column ) {
			$this->keys[] = $column['key'];
			$entry        = '{"key":' . self::string( $column['key'] )
				. ',"label":' . self::string( $column['label'] )
				. ',"type":' . self::string( $column['type'] );
			if ( isset( $column['currency'] ) ) {
				$entry .= ',"currency":' . self::string( $column['currency'] );
			}
			$encoded[] = $entry . '}';
		}

		$this->prologue = '{"meta":{"format":' . self::string( self::FORMAT )
			. ',"format_version":' . self::FORMAT_VERSION
			. ',"table":{"id":' . (int) $meta['id'] . ',"name":' . self::string( $meta['name'] ) . '}'
			. ',"generation":' . self::string( $meta['generation'] )
			. ',"schema_version":' . self::string( $meta['schema_version'] )
			. ',"columns":[' . implode( ',', $encoded ) . ']}'
			. ',"rows":[';
	}

	/** The document opening, emitted before the first row. */
	public function open(): string {
		return $this->prologue;
	}

	/**
	 * One row's bytes (no leading separator; open()/row() concatenate in
	 * order with `,` separators handled here).
	 *
	 * @param array<string,array{t:string,v:string|int}|null> $typed Keyed by column key, from TypeCaster::export_cell().
	 */
	public function row( array $typed ): string {
		$cells = array();
		foreach ( $this->keys as $key ) {
			$cells[] = self::string( $key ) . ':' . self::value( $typed[ $key ] ?? null );
		}
		++$this->rows;
		return ( 1 === $this->rows ? '' : ',' ) . '{' . implode( ',', $cells ) . "}\n";
	}

	/** The document close, emitted after the last row. */
	public function close(): string {
		return '],"row_count":' . $this->rows . "}\n";
	}

	/**
	 * @param array{t:string,v:string|int}|null $cell
	 */
	private static function value( ?array $cell ): string {
		if ( null === $cell ) {
			return 'null';
		}
		if ( 'num' === $cell['t'] ) {
			// VERBATIM decimal bytes. The string came from
			// TypeCaster::export_cell()'s regex-validated, zero-normalized
			// path, so it is already a legal JSON number.
			return (string) $cell['v'];
		}
		if ( 'time' === $cell['t'] ) {
			return (string) (int) $cell['v'];
		}
		return self::string( (string) $cell['v'] );
	}

	private static function string( string $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- deliberate, twice over: this class is unit-tested as a bare PHPUnit TestCase with no WordPress loaded (the same reason Export\XlsxWriter avoids WP filesystem helpers), and the document's byte determinism is its contract -- wp_json_encode() applies its own fallback ladder and would need mocking every time the bytes are pinned.
		$encoded = json_encode( $value, self::JSON_FLAGS );
		// json_encode() of a string only fails on invalid UTF-8, and the
		// substitute flag already handles that; '?' is the last-resort byte
		// so a row can never abort a streaming export mid-document.
		return false === $encoded ? '"?"' : $encoded;
	}
}
