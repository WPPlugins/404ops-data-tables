<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\DbConnector;

use Ops404DataTables\Data\TableRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the LIVE table for one connection's source table: the table
 * shell (columns mapped from the source's declared types, exactly as a
 * snapshot maps them) plus the live descriptor -- and deliberately NO rows
 * and NO batch, because a live table stores none.
 *
 * WHY A SEPARATE CREATOR AND NOT `SnapshotImporter::import()` with a flag:
 * the snapshot path's contract is "copy the rows in, then resync replaces
 * them" -- every step of it (batch build, promotion, resync) presumes local
 * rows. The live path's contract is the opposite ("store nothing"), so it
 * shares the MAPPING and the NAME, but never the pipeline. The two paths
 * coexist by design: one source table can be BOTH snapshotted (offline
 * copy) and served live (current rows), as two tables.
 *
 * COEXISTENCE, ENFORCED HERE TOO: a second live table for the same
 * connection+source is refused, not silently duplicated -- two live views
 * of the same source would render identical data under two ids and invite
 * divergent settings for no benefit. Snapshots stay unlimited (the
 * importer's re-snapshot flow owns them) and skip live tables when looking
 * for their existing target.
 *
 * READ-ONLY ON THE SOURCE, ALWAYS: the only source reads are the listing
 * (`tables()`) and the column read (`columns()`), both through the `Driver`
 * contract; the whitelist rule is identical to the snapshot import's.
 *
 * @since 2.9.0
 */
final class LiveTableCreator {

	private TableRepository $tables;
	private DriverFactory $drivers;

	public function __construct( TableRepository $tables, DriverFactory $drivers ) {
		$this->tables  = $tables;
		$this->drivers = $drivers;
	}

	/**
	 * @param string[] $listed The connection's live table listing; the whitelist
	 *                         the requested table is validated against.
	 * @return array{table_id:int, created:bool}
	 * @throws ConnectorException When the connection fails or the table is not listed.
	 */
	public function create( ConnectionRecord $connection, string $table, array $listed ): array {
		if ( ! in_array( $table, $listed, true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			throw new ConnectorException( sprintf( /* translators: %s: table name. */ esc_html__( '"%s" is not a table this connection lists in the configured database. Serve only tables the connection test shows.', '404ops-data-tables' ), esc_html( $table ) ), ConnectorException::KIND_NOT_FOUND );
		}

		$driver = $this->drivers->for_connection( $connection );

		try {
			$columns = $driver->columns( $table );

			if ( array() === $columns ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
				throw new ConnectorException( sprintf( /* translators: %s: table name. */ esc_html__( '"%s" has no columns visible to this user, so there is nothing to serve.', '404ops-data-tables' ), esc_html( $table ) ), ConnectorException::KIND_NOT_FOUND );
			}

			$mapped = SnapshotImporter::map_columns( $columns, $connection->driver() );

			$existing = $this->find_live( SnapshotImporter::source_type_for_driver( $connection->driver() ), $connection->id(), $table );
			if ( null !== $existing ) {
				return array(
					'table_id' => $existing,
					'created'  => false,
				);
			}

			$pairs = array();
			foreach ( $mapped['columns'] as $column ) {
				$pairs[ $column->key() ] = $column->label();
			}

			$settings = array(
				LiveTables::SETTING => LiveTables::make_descriptor( $pairs ),
			);

			$table_id = $this->tables->create(
				LiveTables::table_name( $connection, $table ),
				SnapshotImporter::source_type_for_driver( $connection->driver() ),
				SnapshotImporter::source_ref( $connection->id(), $table ),
				$mapped['columns'],
				$settings
			);

			if ( 0 === $table_id ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
				throw new ConnectorException( esc_html__( 'The live table could not be created here. Try again.', '404ops-data-tables' ), ConnectorException::KIND_CONFIG );
			}

			return array(
				'table_id' => $table_id,
				'created'  => true,
			);
		} finally {
			$driver->close();
		}
	}

	/**
	 * The id of the one live table already serving this connection+source,
	 * or null. Scans the stored tables for a DB row OF THIS CONNECTION'S
	 * DRIVER (`$source_type`, from `SnapshotImporter::source_type_for_driver()`)
	 * with this source_ref that carries a live descriptor --
	 * `find_by_source()` cannot express "not live", and the snapshot
	 * importer deliberately shares that limitation the other way round.
	 *
	 * @param string $source_type The connection driver's source type.
	 */
	private function find_live( string $source_type, string $connection_id, string $table ): ?int {
		$ref = SnapshotImporter::source_ref( $connection_id, $table );

		foreach ( $this->tables->all( TableRepository::MAX_LIMIT ) as $candidate ) {
			if ( $source_type === $candidate->source_type() && $ref === $candidate->source_ref() && LiveTables::applies( $candidate ) ) {
				return $candidate->id();
			}
		}

		return null;
	}
}
