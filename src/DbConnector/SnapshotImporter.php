<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\Report;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

	/**
	 * Snapshot import of one external database table into the standard
	 * table model -- SNAPSHOT semantics this slice: rows are copied in once
	 * per import and are not re-read between imports. Live query-through
	 * (rows read at request time, no copy) is the live slice's
	 * `LiveTableCreator` / `LiveTables` next door; the two coexist on one
	 * source table, and this importer's "existing table" lookup deliberately
	 * skips live tables.
	 *
	 * SINGLE PATH, BOTH DIRECTIONS, BOTH DRIVERS: `import()` creates a new
	 * table when none carries this source tag yet, and RE-SNAPSHOTs
	 * (Importer::resync, the same batch/promotion machinery a CSV refresh
	 * uses) when one does. "Refresh = re-snapshot through the same import
	 * path" is literally true: there is no second, refresh-only pipeline to
	 * drift out of sync with the create path. The DRIVER is chosen by the
	 * connection's discriminator in `DriverFactory` (MySQL or PostgreSQL),
	 * and the source_type stored on the created table records which kind of
	 * server the snapshot came from -- the import pipeline itself is shared.
	 *
	 * TYPING: column types come from the SOURCE's declared types through
	 * the driver's TypeMap (`TypeMap` for MySQL, `PgTypeMap` for
	 * PostgreSQL), not from value sniffing -- the database already knows a
	 * column is a date; sniffing 500 sample rows to re-derive what the
	 * server declares would only add ways to be wrong. Column keys are this
	 * plugin's own stable `c1..cN`; labels are the source column names.
	 *
	 * READ-ONLY ON THE SOURCE, ALWAYS: every read goes through the `Driver`
	 * contract (SELECT-only per driver dialect, whitelist-checked
	 * identifiers -- see MysqlDriver's and PgDriver's docblocks). Nothing
	 * on the source is ever written, and the importer re-validates the
	 * table against the live listing at every import, so a table dropped
	 * from the source refuses to re-snapshot instead of silently importing
	 * zero rows.
	 *
	 * @since 2.6.0
	 */
final class SnapshotImporter {

	/**
	 * DB dates arrive as `YYYY-MM-DD[ HH:MM:SS]` from every MySQL date
	 * type, so this snapshot's date parsing order is ymd by construction --
	 * not a setting, and not sniffed: sniffing would re-derive a fact the
	 * wire format already guarantees.
	 */
	private const DATE_ORDER = 'ymd';

	private TableRepository $tables;
	private Importer $importer;
	private DriverFactory $drivers;

	public function __construct( TableRepository $tables, Importer $importer, DriverFactory $drivers ) {
		$this->tables   = $tables;
		$this->importer = $importer;
		$this->drivers  = $drivers;
	}

	/**
	 * The `source_ref` for one connection table: `{connection_id}:{table}`,
	 * split on the FIRST colon when parsed -- connection ids never contain
	 * colons, so a source table named with a colon stays unambiguous.
	 */
	public static function source_ref( string $connection_id, string $table ): string {
		return $connection_id . ':' . $table;
	}

	/**
	 * The source_type a connection's driver stores on its snapshot/live
	 * tables: one fact ("which KIND of external server"), read by no logic
	 * beyond `Sources::is_db()`-scoped scans -- every real decision routes
	 * through the Driver contract.
	 */
	public static function source_type_for_driver( string $driver ): string {
		return ConnectionRecord::DRIVER_POSTGRES === $driver ? Sources::DB_POSTGRES : Sources::DB_MYSQL;
	}

	/**
	 * @param string[] $listed The connection's live table listing; the whitelist
	 *                         the requested table is validated against.
	 * @return array{table_id:int, created:bool, report:Report, notes:string[]}
	 * @throws ConnectorException When the connection fails or the table is not listed.
	 * @throws ImportException    When the standard import pipeline rejects the snapshot.
	 */
	public function import( ConnectionRecord $connection, string $table, array $listed ): array {
		if ( ! in_array( $table, $listed, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %s: table name. */ esc_html__( '"%s" is not a table this connection lists in the configured database. Import only tables the connection test shows.', '404ops-data-tables' ), esc_html( $table ) ), ConnectorException::KIND_NOT_FOUND );
		}

		$driver      = $this->drivers->for_connection( $connection );
		$close       = static function () use ( $driver ): void {
			$driver->close();
		};
		$source_type = self::source_type_for_driver( $connection->driver() );

		try {
			$columns = $driver->columns( $table );

			if ( array() === $columns ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
				throw new ConnectorException( sprintf( /* translators: %s: table name. */ esc_html__( '"%s" has no columns visible to this user, so there is nothing to import.', '404ops-data-tables' ), esc_html( $table ) ), ConnectorException::KIND_NOT_FOUND );
			}

			$mapped = self::map_columns( $columns, $connection->driver() );
			$ref    = self::source_ref( $connection->id(), $table );
			$names  = array_map(
				static function ( array $column ): string {
					return $column['name'];
				},
				$columns
			);

			$existing = $this->find_snapshot( $ref, $source_type );

			if ( null !== $existing ) {
				try {
					$report = $this->importer->resync( $existing, $driver->rows( $table, $names ), false, $mapped['columns'] );
				} catch ( ImportException $error ) {
					if ( ImportException::REFRESH_LOST === $error->getCode() ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
						throw new ImportException( sprintf( /* translators: 1: table name, 2: imported table name. */ esc_html__( 'The source table "%1$s"\'s columns changed after it was first imported as "%2$s", so it cannot be re-snapshotted in place. Delete "%2$s" here and import it again to pick up the new columns.', '404ops-data-tables' ), esc_html( $table ), esc_html( $existing->name() ) ) );
					}
					throw $error;
				}

				return array(
					'table_id' => $existing->id(),
					'created'  => false,
					'report'   => $report,
					'notes'    => array(),
				);
			}

			$result = $this->importer->create_from_rows(
				$driver->rows( $table, $names ),
				self::table_name( $connection, $table ),
				$source_type,
				$ref,
				false,
				self::DATE_ORDER,
				$mapped['columns']
			);

			return array(
				'table_id' => $result['table_id'],
				'created'  => true,
				'report'   => $result['report'],
				'notes'    => $mapped['notes'],
			);
		} finally {
			$close();
		}
	}

	/**
	 * The snapshot table already holding this source_ref, if any -- SKIPPING
	 * live tables. A live table carries no rows to resync, so "re-snapshot"
	 * must never target one: when a source table is both snapshotted and
	 * served live, the snapshot path finds its own kind (the first non-live
	 * match of the connection's OWN source type) and creates a fresh
	 * snapshot when none exists yet, leaving the live view untouched.
	 *
	 * @param string $source_type The connection driver's source type: a MySQL
	 *                            connection's snapshot can never be confused
	 *                            with a PostgreSQL one, even in principle.
	 * @return TableDef|null
	 */
	private function find_snapshot( string $ref, string $source_type ): ?TableDef {
		foreach ( $this->tables->all( TableRepository::MAX_LIMIT ) as $candidate ) {
			if ( $source_type === $candidate->source_type() && $ref === $candidate->source_ref() && ! LiveTables::applies( $candidate ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Source columns -> this plugin's ColumnSet through the connection
	 * driver's TypeMap, plus the per-column mapping caveats (decimal-as-
	 * number, datetime, JSON, binary, PG's arrays/uuid/custom types) worth
	 * naming once in the import summary.
	 *
	 * Public static because the LIVE table creator (dt#19 P03's live slice)
	 * maps a live table's columns through the exact same rules -- a
	 * snapshot and a live view of the same source must agree on types.
	 *
	 * @param array<int, array{name:string, type:string, nullable:bool}> $columns
	 * @param string                                                     $driver The connection's driver discriminator;
	 *                                                                           picks MySQL's TypeMap or PG's PgTypeMap.
	 * @return array{columns: ColumnSet, notes: string[]}
	 */
	public static function map_columns( array $columns, string $driver = ConnectionRecord::DRIVER_MYSQL ): array {
		$out   = array();
		$notes = array();
		$seq   = 1;

		foreach ( $columns as $column ) {
			$map   = self::map_one_column( $column['type'], $driver );
			$out[] = new ColumnDef( 'c' . $seq, $column['name'], $map['type'] );
			if ( '' !== $map['note'] ) {
				$notes[] = sprintf( '%s: %s', $column['name'], $map['note'] );
			}
			++$seq;
		}

		return array(
			'columns' => new ColumnSet( $out ),
			'notes'   => $notes,
		);
	}

	/**
	 * One column's type through the RIGHT dialect's map: MySQL's TypeMap or
	 * PostgreSQL's PgTypeMap. The single place the dialect choice is made
	 * for typing -- so a snapshot and its live sibling cannot disagree.
	 *
	 * @return array{type:string, note:string}
	 */
	private static function map_one_column( string $source_type, string $driver ): array {
		if ( ConnectionRecord::DRIVER_POSTGRES === $driver ) {
			return PgTypeMap::map( $source_type );
		}

		return TypeMap::map( $source_type );
	}

	/**
	 * The new table's name: `{connection name} — {source table}`. The
	 * connection NAME (never user/host detail) is the prefix, so the tables
	 * list tells the admin where a snapshot came from without exposing
	 * endpoint detail in list views.
	 */
	private static function table_name( ConnectionRecord $connection, string $table ): string {
		$name = trim( $connection->name() );

		return sprintf( '%s — %s', '' !== $name ? $name : $connection->id(), $table );
	}
}
