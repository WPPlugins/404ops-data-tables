<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * The MySQL data-type -> ColumnType map, in one pure class.
 *
 * THE MAP (base type after stripping length/precision/unsigned/zerofill --
 * `decimal(10,2)`, `int unsigned`, `varchar(191)` all reduce to their base):
 *
 * | MySQL base type(s)                                          | ColumnType | Note                        |
 * |-------------------------------------------------------------|------------|-----------------------------|
 * | tinyint, smallint, mediumint, int, integer, bigint, year    | number     | -                           |
 * | decimal, numeric, dec, fixed, float, double, real           | number     | money note (decimal family) |
 * | bit                                                         | number     | raw integer value           |
 * | date                                                        | date       | -                           |
 * | datetime, timestamp                                         | date       | time component note         |
 * | time                                                        | time       | -                           |
 * | everything else: char/varchar/text family, enum, set, json, | text       | per-family notes            |
 * | binary/varbinary/blob family, geometry, unknown types       |            |                             |
 *
 * Two deliberate judgements, so the map cannot drift without this file
 * being edited:
 *
 * - DECIMAL IS NUMBER, NOT CURRENCY. A decimal column is not necessarily
 *   money, and this plugin's currency type formats WITH a currency symbol;
 *   silently stamping one on would misrepresent data. The note tells the
 *   admin to switch the column to Currency in the editor when the values
 *   are money.
 * - DATETIME IS DATE (with a note). ColumnType has no datetime; the
 *   `YYYY-MM-DD HH:MM:SS` string sorts correctly as a date sort key and the
 *   note names the time component so nobody is surprised the display hides
 *   it.
 *
 * BLOBS/BINARY import as TEXT: the snapshot reads raw bytes through a
 * utf8mb4 connection, so genuinely binary payloads will read as garbage --
 * named in the note rather than silently skipped. ENUM/SET are their stored
 * string values. JSON columns import as the raw JSON text.
 *
 * NULL HANDLING (contract, not a mapping): a SQL NULL cell arrives in the
 * snapshot as the EMPTY STRING, exactly as a CSV importer's empty cell
 * would. The table model has no null cell state, so inventing one per-source
 * would make MySQL imports behave differently from every other import.
 *
 * CHARSET BASICS: the driver connects with utf8mb4, so the SERVER converts
 * each column's own charset (latin1, utf8, ...) into utf8mb4 on the wire --
 * non-ASCII text arrives correctly without this plugin transcoding anything.
 * Invalid-for-utf8mb4 source bytes are replaced by the server per its own
 * rules; they never fatal the import.
 *
 * @since 2.6.0
 */
final class TypeMap {

	/**
	 * Maps one MySQL column type (as reported by SHOW FULL COLUMNS, e.g.
	 * `varchar(191)`, `decimal(10,2) unsigned`) to the target ColumnType
	 * plus a human note (may be '').
	 *
	 * @return array{type:string, note:string}
	 */
	public static function map( string $mysql_type ): array {
		$base = self::base_type( $mysql_type );

		if ( isset( self::numeric()[ $base ] ) ) {
			$note = isset( self::decimal_family()[ $base ] )
				? __( 'Decimal values import as numbers. If these are money values, switch the column type to Currency in the editor.', '404ops-data-tables' )
				: '';
			return array(
				'type' => ColumnType::NUMBER,
				'note' => $note,
			);
		}

		if ( 'date' === $base ) {
			return array(
				'type' => ColumnType::DATE,
				'note' => '',
			);
		}

		if ( 'datetime' === $base || 'timestamp' === $base ) {
			return array(
				'type' => ColumnType::DATE,
				'note' => __( 'Date with a time component; the table shows the date.', '404ops-data-tables' ),
			);
		}

		if ( 'time' === $base ) {
			return array(
				'type' => ColumnType::TIME,
				'note' => '',
			);
		}

		if ( 'json' === $base ) {
			return array(
				'type' => ColumnType::TEXT,
				'note' => __( 'JSON imported as raw text.', '404ops-data-tables' ),
			);
		}

		if ( isset( self::binary_family()[ $base ] ) ) {
			return array(
				'type' => ColumnType::TEXT,
				'note' => __( 'Binary data imported as raw text; non-text content will not display meaningfully.', '404ops-data-tables' ),
			);
		}

		if ( 'enum' === $base || 'set' === $base ) {
			return array(
				'type' => ColumnType::TEXT,
				'note' => '',
			);
		}

		// Everything else -- char/varchar/text family, spatial types, and
		// any future server type this plugin has never seen -- imports as
		// text with no note. The map fails SOFT towards text: a never-seen
		// type must not block a snapshot whose other 20 columns are fine.
		return array(
			'type' => ColumnType::TEXT,
			'note' => '',
		);
	}

	/**
	 * The base type of a full MySQL column type: lowercased, then stripped
	 * of any parenthesised length/precision and any trailing `unsigned` /
	 * `zerofill` / display-width attributes.
	 */
	public static function base_type( string $mysql_type ): string {
		$base = strtolower( trim( $mysql_type ) );

		$paren = strpos( $base, '(' );
		if ( false !== $paren ) {
			$base = substr( $base, 0, $paren );
		}

		$base = trim( $base );

		foreach ( array( 'unsigned', 'zerofill', 'signed' ) as $attr ) {
			$base = trim( preg_replace( '/\s+' . $attr . '\b/', '', $base ) ?? $base );
		}

		return $base;
	}

	/**
	 * @return array<string, bool>
	 */
	private static function numeric(): array {
		return array(
			'tinyint'   => true,
			'smallint'  => true,
			'mediumint' => true,
			'int'       => true,
			'integer'   => true,
			'bigint'    => true,
			'year'      => true,
			'bit'       => true,
			'decimal'   => true,
			'numeric'   => true,
			'dec'       => true,
			'fixed'     => true,
			'float'     => true,
			'double'    => true,
			'real'      => true,
		);
	}

	/**
	 * The exact-decimal family that gets the money note.
	 *
	 * @return array<string, bool>
	 */
	private static function decimal_family(): array {
		return array(
			'decimal' => true,
			'numeric' => true,
			'dec'     => true,
			'fixed'   => true,
		);
	}

	/**
	 * @return array<string, bool>
	 */
	private static function binary_family(): array {
		return array(
			'binary'     => true,
			'varbinary'  => true,
			'tinyblob'   => true,
			'blob'       => true,
			'mediumblob' => true,
			'longblob'   => true,
		);
	}
}
