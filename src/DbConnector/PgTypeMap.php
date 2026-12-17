<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * The PostgreSQL data-type -> ColumnType map, in one pure class -- the PG
 * sibling of `TypeMap`, pinned to the types information_schema.columns'
 * `data_type` actually reports (verified against a PostgreSQL 16 server:
 * `integer`, `numeric`, `character varying`, `timestamp with time zone`,
 * `ARRAY`, `USER-DEFINED`, ...).
 *
 * THE MAP (base type after lowercasing and stripping any parenthesised
 * modifier and any `with(out) time zone` suffix -- `numeric(10,2)`,
 * `timestamp(3) with time zone` all reduce to their base):
 *
 * | PG base type(s)                                                     | ColumnType | Note                          |
 * |---------------------------------------------------------------------|------------|-------------------------------|
 * | smallint, integer, bigint (+ serials, int2/int4/int8 aliases)       | number     | -                             |
 * | real, double precision (+ float4/float8 aliases)                    | number     | -                             |
 * | numeric, decimal                                                    | number     | money note (exact family)     |
 * | boolean                                                             | number     | arrives as 1/0 -- see below   |
 * | date                                                                | date       | -                             |
 * | timestamp [without/with time zone]                                  | date       | time component + tz note      |
 * | time [without/with time zone]                                       | time       | -                             |
 * | uuid, json, jsonb                                                   | text       | per-family notes              |
 * | bytea                                                               | text       | binary warning                |
 * | array (any element type)                                            | text       | PG text form note ({a,b})     |
 * | user-defined (enum, composite, domain, extension types)             | text       | stored-text note              |
 * | money                                                               | text       | locale-formatted note         |
 * | everything else: text/char/varchar family, interval, inet/cidr/     | text       | - (fail-soft)                 |
 * | macaddr, xml, tsvector, geometric types, unknown types              |            |                               |
 *
 * Two judgements beyond the MySQL map's, so they cannot drift without this
 * file being edited:
 *
 * - BOOLEAN IS NUMBER. The driver pins PDO::ATTR_STRINGIFY_FETCHES, and
 *   pdo_pgsql renders a fetched boolean as `1`/`0` -- so the honest target
 *   is number, not a text `t`/`f` note (the wire decides, not the manual).
 * - TIMESTAMPTZ IS DATE, WITH A ZONE NOTE. The value arrives in the
 *   session's time zone (the server's default here -- the connector never
 *   sends a SET), so the note names the time component AND the zone caveat.
 *
 * NULL HANDLING and fail-soft-towards-text follow the MySQL TypeMap's
 * contract exactly: a NULL cell arrives in the snapshot as the empty
 * string, and a never-seen type imports as text rather than blocking a
 * snapshot whose other 20 columns are fine.
 *
 * @since 3.1.0
 */
final class PgTypeMap {

	/**
	 * Maps one PG column type (as reported by information_schema.columns'
	 * `data_type`) to the target ColumnType plus a human note (may be '').
	 *
	 * @return array{type:string, note:string}
	 */
	public static function map( string $pg_type ): array {
		$base = self::base_type( $pg_type );

		if ( isset( self::numeric()[ $base ] ) ) {
			$note = isset( self::exact_decimal_family()[ $base ] )
				? __( 'Decimal values import as numbers. If these are money values, switch the column type to Currency in the editor.', '404ops-data-tables' )
				: '';
			return array(
				'type' => ColumnType::NUMBER,
				'note' => $note,
			);
		}

		if ( 'boolean' === $base ) {
			return array(
				'type' => ColumnType::NUMBER,
				'note' => '',
			);
		}

		if ( 'date' === $base ) {
			return array(
				'type' => ColumnType::DATE,
				'note' => '',
			);
		}

		if ( 'timestamp' === $base ) {
			return array(
				'type' => ColumnType::DATE,
				'note' => __( 'Date with a time component (read in the source server\'s time zone); the table shows the date.', '404ops-data-tables' ),
			);
		}

		if ( 'time' === $base ) {
			return array(
				'type' => ColumnType::TIME,
				'note' => '',
			);
		}

		if ( 'uuid' === $base ) {
			return array(
				'type' => ColumnType::TEXT,
				'note' => __( 'UUID values imported as text.', '404ops-data-tables' ),
			);
		}

		if ( 'json' === $base || 'jsonb' === $base ) {
			return array(
				'type' => ColumnType::TEXT,
				'note' => __( 'JSON imported as raw text.', '404ops-data-tables' ),
			);
		}

		if ( 'bytea' === $base ) {
			return array(
				'type' => ColumnType::TEXT,
				'note' => __( 'Binary data imported as raw text; non-text content will not display meaningfully.', '404ops-data-tables' ),
			);
		}

		if ( 'array' === $base ) {
			return array(
				'type' => ColumnType::TEXT,
				'note' => __( 'PostgreSQL arrays imported in their text form ({a,b}).', '404ops-data-tables' ),
			);
		}

		if ( 'user-defined' === $base ) {
			return array(
				'type' => ColumnType::TEXT,
				'note' => __( 'Custom type (for example an enum) imported as its stored text.', '404ops-data-tables' ),
			);
		}

		if ( 'money' === $base ) {
			return array(
				'type' => ColumnType::TEXT,
				'note' => __( 'The PostgreSQL money type imports as locale-formatted text; switch the column to Currency in the editor if it holds money values.', '404ops-data-tables' ),
			);
		}

		// Everything else -- text/char family, interval, network types, xml,
		// full-text types, geometric types, and any future server type this
		// plugin has never seen -- imports as text with no note. Fail-soft
		// towards text, exactly like the MySQL map.
		return array(
			'type' => ColumnType::TEXT,
			'note' => '',
		);
	}

	/**
	 * The base type of a full PG data_type: lowercased, then stripped of
	 * any parenthesised modifier (`character varying(191)`,
	 * `numeric(10,2)`, `timestamp(3) with time zone`) and of the
	 * `without/with time zone` suffix, which carries no ColumnType meaning
	 * (both timestamp variants and both time variants reduce to their
	 * base). Multi-space fallout is collapsed.
	 */
	public static function base_type( string $pg_type ): string {
		$base = strtolower( trim( $pg_type ) );

		$paren = strpos( $base, '(' );
		if ( false !== $paren ) {
			$base = substr( $base, 0, $paren );
		}

		$base = (string) preg_replace( '/\s+with(?:out)?\s+time\s+zone\s*$/', '', trim( $base ) );
		$base = (string) preg_replace( '/\s+/', ' ', trim( $base ) );

		return $base;
	}

	/**
	 * @return array<string, bool>
	 */
	private static function numeric(): array {
		return array(
			'smallint'         => true,
			'integer'          => true,
			'bigint'           => true,
			// information_schema uses the spelled-out names above; the
			// aliases below are the catalog (`pg_type`/`typname`) spellings
			// a future report source might hand this map instead.
			'int2'             => true,
			'int4'             => true,
			'int8'             => true,
			'serial'           => true,
			'smallserial'      => true,
			'bigserial'        => true,
			'real'             => true,
			'double precision' => true,
			'float4'           => true,
			'float8'           => true,
			'numeric'          => true,
			'decimal'          => true,
		);
	}

	/**
	 * The exact-decimal family that gets the money note.
	 *
	 * @return array<string, bool>
	 */
	private static function exact_decimal_family(): array {
		return array(
			'numeric' => true,
			'decimal' => true,
		);
	}
}
