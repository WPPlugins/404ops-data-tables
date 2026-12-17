<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The LIVE query-through descriptor: the marker that turns one DB_MYSQL
 * table from a snapshot into a table whose rows are read AT REQUEST TIME
 * from the external source through the connector's Driver.
 *
 * WHAT THE DESCRIPTOR IS: one table setting, `self::SETTING`, holding the
 * source column each physical column key (`c1..cN`) reads from -- the
 * projection map. The table's `columns_json` stays the single source of
 * truth for labels, types and display flags (the admin may rename a label
 * without breaking the mapping), while THIS map pins which source column
 * each key reads, so a live read is reproducible even after a rename. A
 * mapped key the table no longer has is simply not read; a table key not
 * in the map is not a source column and never reaches the source.
 *
 * WHAT THE DESCRIPTOR IS NOT: it carries no credentials and no endpoint.
 * The connection id lives in the table's `source_ref` (`{id}:{table}`,
 * `parse_ref()` splits on the FIRST colon), and the credentials stay in the
 * connection registry behind `DriverFactory` -- the live path adds no
 * second way to reach a password.
 *
 * FREE KEEPS SNAPSHOTS: this class lives in the free tree because the
 * descriptor, the creation screen and the "no stored rows" honesty all have
 * to exist even with the add-on absent (a live table on a free-only site
 * renders the bounded unavailable state -- never a fatal, never empty-looking
 * partial data). SERVING is the licensed add-on's (`LiveQuery` in Pro): free
 * code never opens a connection at render time, and free consults only the
 * `ops404_data_tables_live_query_available` filter to decide whether to
 * offer the "Serve live" action at all.
 *
 * @since 2.9.0
 */
final class LiveTables {

	/** The live descriptor's table setting key. */
	public const SETTING = 'db_live';

	/**
	 * The filter the connector screen consults before offering "Serve live".
	 * Free's default answer is false (FREE keeps snapshots); the licensed
	 * add-on answers true. Also re-consulted at POST time, so a form field
	 * can never outlive the licence that offered it.
	 */
	public const AVAILABLE_FILTER = 'ops404_data_tables_live_query_available';

	/**
	 * Whether this table is a live query-through table. Fail-closed: only a
	 * well-formed, enabled descriptor counts -- a hand-edited setting that
	 * lost its map degrades to "not live" (the table then reads as the
	 * snapshot-shaped thing it structurally still is: source_type DB_MYSQL,
	 * no stored rows), never to "live with a broken map".
	 *
	 * @param TableDef $table
	 */
	public static function applies( TableDef $table ): bool {
		return null !== self::descriptor( $table );
	}

	/**
	 * The validated live descriptor, or null when this table is not live
	 * (or the descriptor is malformed -- see applies()).
	 *
	 * @return array{enabled:true, version:string, columns:array<string,string>}|null
	 */
	public static function descriptor( TableDef $table ): ?array {
		$raw = $table->setting( self::SETTING );

		if ( ! is_array( $raw ) || true !== ( $raw['enabled'] ?? null ) ) {
			return null;
		}

		$version = $raw['version'] ?? '';
		if ( ! is_string( $version ) || 1 !== preg_match( '/^[a-f0-9-]{36}$/D', $version ) ) {
			return null;
		}

		$columns = $raw['columns'] ?? null;
		if ( ! is_array( $columns ) || array() === $columns ) {
			return null;
		}

		$map = array();
		foreach ( $columns as $key => $source ) {
			if ( ! is_string( $key ) || ! is_string( $source ) || '' === $key || '' === $source ) {
				return null;
			}
			$map[ $key ] = $source;
		}

		return array(
			'enabled' => true,
			'version' => $version,
			'columns' => $map,
		);
	}

	/**
	 * Splits a DB_MYSQL `source_ref` on the FIRST colon -- connection ids
	 * never contain colons (see `Connections::new_id()`), so a source table
	 * named with a colon stays unambiguous. The same rule SnapshotImporter
	 * documents; duplicated as a parser here because the live path parses
	 * the ref on every request, not just at import.
	 *
	 * @return array{connection:string, table:string}|null
	 */
	public static function parse_ref( string $source_ref ): ?array {
		$colon = strpos( $source_ref, ':' );

		if ( false === $colon || 0 === $colon || $colon + 1 >= strlen( $source_ref ) ) {
			return null;
		}

		$connection = substr( $source_ref, 0, $colon );
		$table      = substr( $source_ref, $colon + 1 );

		// Both parts are provably non-empty here: 0 !== $colon above means
		// the connection half is at least one character, and the length
		// guard means at least one character follows the colon.

		return array(
			'connection' => $connection,
			'table'      => $table,
		);
	}

	/**
	 * The read order for one live read: the table's physical keys that are
	 * BOTH still in the stored ColumnSet AND mapped to a source column in
	 * the descriptor, in the table's own column order. This is the
	 * projection -- the only source columns a live read ever names.
	 *
	 * @param TableDef $table
	 * @return list<array{key:string, source:string}>
	 */
	public static function projection( TableDef $table ): array {
		$descriptor = self::descriptor( $table );

		if ( null === $descriptor ) {
			return array();
		}

		$out = array();
		foreach ( $table->columns() as $column ) {
			$source = $descriptor['columns'][ $column->key() ] ?? null;
			if ( null !== $source ) {
				$out[] = array(
					'key'    => $column->key(),
					'source' => $source,
				);
			}
		}

		return $out;
	}

	/**
	 * The new live table's descriptor for storage. `$pairs` is the ordered
	 * key => source-column map the creator built from the source's own
	 * column listing -- stored verbatim as the projection.
	 *
	 * @param array<string,string> $pairs
	 * @return array{enabled:true, version:string, columns:array<string,string>}
	 */
	public static function make_descriptor( array $pairs ): array {
		return array(
			'enabled' => true,
			'version' => wp_generate_uuid4(),
			'columns' => $pairs,
		);
	}

	/**
	 * The new live table's name, shaped exactly like a snapshot's
	 * (`SnapshotImporter::table_name()`): `{connection name} — {source
	 * table}`. The connection NAME is the prefix so list views stay free of
	 * endpoint detail.
	 */
	public static function table_name( ConnectionRecord $connection, string $table ): string {
		$name = trim( $connection->name() );

		return sprintf( '%s — %s', '' !== $name ? $name : $connection->id(), $table );
	}
}
