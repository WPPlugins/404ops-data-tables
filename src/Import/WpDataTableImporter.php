<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\ColumnSet;

defined( 'ABSPATH' ) || exit;

/**
 * Detect -> readiness -> dry-run -> one-table import -> rollback, for
 * wpDataTables. The next migration source after `TablePressImporter`, built
 * on that importer's exact contract (read-only on the source, re-runnable,
 * a preview whose notes match what the import will report), plus the two
 * pieces dt#23's preview-first requirement adds: a DRY RUN that computes
 * every mapping decision -- column table, row count, settings, the named
 * not-migrated list -- before anything is written, and a ROLLBACK that
 * removes exactly the table the import created through the normal delete
 * path.
 *
 * READ-ONLY ON wpDataTables, ALWAYS: every read goes through
 * `WpDataTableSource`, which runs only SELECT/SHOW (see its docblock). The
 * one read that executes a stored query is guarded first by
 * `WpDataTableSource::is_read_only_select()`; a query that cannot be PROVEN
 * to be a single read-only SELECT is never run -- its table is listed as
 * not importable, with the reason. No wpDataTables table, option, file or
 * row is ever written.
 *
 * ROLLBACK SCOPE: `rollback()` deletes the ONE table this importer created,
 * through `TableRepository::delete()` -- the same call the admin tables
 * list makes, with all its dependent-row cleanup -- and refuses anything
 * whose source_type is not 'wpdatatables'. The SOURCE is never modified, so
 * "roll back and import again" is always safe.
 *
 * TWO PASSES, DELIBERATELY: `import_one()` opens the source twice -- once
 * for the sample cells the mapper needs to resolve 'autodetect' columns
 * (bounded at SAMPLE_CELLS rows), once to stream the rows. For manual
 * tables and files both passes are cheap; for an arbitrary stored SELECT
 * the second pass re-runs the query unbounded. That is the honest cost of
 * mapping columns from real data before writing anything, and the dry run
 * shows the exact row count first so the cost is never a surprise.
 *
 * @since 2.3.0
 */
final class WpDataTableImporter {

	public const SOURCE_TYPE = 'wpdatatables';

	/** How many sample cells per column feed 'autodetect' resolution. */
	public const SAMPLE_CELLS = 50;

	private WpDataTableSource $source;
	private TableRepository $tables;
	private Importer $importer;

	public function __construct( WpDataTableSource $source, TableRepository $tables, Importer $importer ) {
		$this->source   = $source;
		$this->tables   = $tables;
		$this->importer = $importer;
	}

	/**
	 * One row per wpDataTables definition, for the admin screen's list: an
	 * honest readiness verdict (importable now / importable with named
	 * losses / not importable, reason given) computed from the definition
	 * and its columns only -- no data-row reads beyond at most one COUNT,
	 * so listing tables stays cheap. Full column mapping and exact row
	 * counts live in `dry_run()`.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function preview(): array {
		$out = array();

		foreach ( $this->source->definitions()['rows'] as $row ) {
			$id  = isset( $row['id'] ) && is_numeric( $row['id'] ) ? (string) (int) $row['id'] : '0';
			$def = $this->source->load( (int) $id );

			if ( null === $def ) {
				continue;
			}

			$existing = $this->tables->find_by_source( self::SOURCE_TYPE, $id );

			$out[] = array(
				'id'                => $id,
				'name'              => $def['title'],
				'type'              => $def['table_type'],
				'readiness'         => $this->readiness( $def ),
				'already_imported'  => null !== $existing,
				'target_table_id'   => null !== $existing ? $existing->id() : 0,
				'target_table_name' => null !== $existing ? $existing->name() : '',
			);
		}

		return $out;
	}

	/**
	 * The full pre-import report for ONE table: the column mapping table,
	 * the row count the import will write, the settings that will be
	 * applied, and the named not-migrated list. Never writes anything.
	 *
	 * @return array{
	 *     def: array<string,mixed>,
	 *     readiness: array{ok:bool,reason:string,notes:string[]},
	 *     columns: array<int,array<string,mixed>>,
	 *     skipped: array<int,array{header:string,reason:string}>,
	 *     row_count: int|null,
	 *     settings: array<string,mixed>,
	 *     sortable_all_false: bool,
	 *     not_migrated: array<string,string>,
	 *     notes: string[],
	 *     always_unmapped: array<string,string>,
	 *     already_imported: bool,
	 *     target_table_id: int
	 * }
	 * @throws ImportException When the table does not exist.
	 */
	public function dry_run( string $wdt_id ): array {
		$def       = $this->load_def( $wdt_id );
		$readiness = $this->readiness( $def );

		$samples   = array();
		$row_count = null;

		if ( $readiness['ok'] ) {
			$samples   = $this->open_samples( $def );
			$row_count = $this->count_rows( $def );
		}

		$mapped = WpDataTableMapper::map( $def, $samples, self::date_order() );

		$existing = $this->tables->find_by_source( self::SOURCE_TYPE, (string) $def['id'] );

		return array(
			'def'                => $def,
			'readiness'          => $readiness,
			'columns'            => self::mapping_table( $def['columns'], self::column_rows( $mapped['columns'] ), $mapped['skipped'] ),
			'skipped'            => $mapped['skipped'],
			'row_count'          => $row_count,
			'settings'           => $mapped['settings'],
			'sortable_all_false' => $mapped['sortable_all_false'],
			'not_migrated'       => $mapped['not_migrated'],
			'notes'              => $mapped['notes'],
			'always_unmapped'    => WpDataTableMapper::always_unmapped(),
			'already_imported'   => null !== $existing,
			'target_table_id'    => null !== $existing ? $existing->id() : 0,
		);
	}

	/**
	 * Imports (or re-syncs) exactly one wpDataTables table through the
	 * existing `Importer` pipeline, with a mapped `ColumnSet` -- the
	 * `create_from_rows( ..., $mapped_columns )` path the JSON import
	 * already established, not a parallel pipeline.
	 *
	 * @return array{table_id:int, created:bool, report:Report, notes:string[]}
	 * @throws ImportException When the table cannot be found or is not importable.
	 */
	public function import_one( string $wdt_id ): array {
		$def       = $this->load_def( $wdt_id );
		$readiness = $this->readiness( $def );

		if ( ! $readiness['ok'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- every reason string readiness() builds is already esc_html__()-escaped at construction.
			throw new ImportException( $readiness['reason'] );
		}

		$mapped = WpDataTableMapper::map( $def, $this->open_samples( $def ), self::date_order() );

		if ( 0 === $mapped['columns']->count() ) {
			throw new ImportException(
				esc_html__( 'Every column in this wpDataTables table is a formula column, so there is nothing to import.', '404ops-data-tables' )
			);
		}

		$existing = $this->tables->find_by_source( self::SOURCE_TYPE, (string) $def['id'] );

		if ( null !== $existing ) {
			// Re-sync refreshes CONTENT only, never re-applying mapped
			// display settings -- the same first-import-only policy
			// `TablePressImporter::import_one()` documents, for the same
			// reason: by now the table may have been customised here.
			try {
				$report = $this->importer->resync( $existing, $this->rows_generator( $def ), false, $mapped['columns'] );
			} catch ( ImportException $e ) {
				if ( ImportException::REFRESH_LOST === $e->getCode() ) {
					throw new ImportException(
						esc_html__( 'The wpDataTables table\'s columns changed after it was first imported, so it cannot be refreshed in place. Roll back the imported table and import again to pick up the new columns.', '404ops-data-tables' )
					);
				}
				throw $e;
			}

			return array(
				'table_id' => $existing->id(),
				'created'  => false,
				'report'   => $report,
				'notes'    => $mapped['notes'],
			);
		}

		$name = '' !== trim( $def['title'] ) ? $def['title'] : sprintf( 'wpDataTables #%d', $def['id'] );

		$result = $this->importer->create_from_rows(
			$this->rows_generator( $def ),
			$name,
			self::SOURCE_TYPE,
			(string) $def['id'],
			false,
			self::date_order(),
			$mapped['columns']
		);

		$table_id = $result['table_id'];

		// Mapped table settings apply on the FIRST import only (see the
		// resync branch above). create_from_rows() stored a date_order
		// derived from the same option this pass used, so the two agree;
		// the guard keeps a hypothetical disagreement from stomping the
		// stored one with a stale derived value.
		$created = $this->tables->find( $table_id );
		if ( null !== $created && $created->setting( 'date_order' ) !== $mapped['settings']['date_order'] ) {
			$mapped['settings']['date_order'] = $created->setting( 'date_order' );
		}

		if ( ! $this->tables->update_settings( $table_id, $mapped['settings'] ) ) {
			throw new ImportException(
				esc_html__( 'The table rows were imported, but the mapped display settings could not be saved. Open the imported table and check its settings before publishing it.', '404ops-data-tables' )
			);
		}

		return array(
			'table_id' => $table_id,
			'created'  => true,
			'report'   => $result['report'],
			'notes'    => $mapped['notes'],
		);
	}

	/**
	 * Removes a table this importer created, through the normal delete path
	 * (`TableRepository::delete()` -- the same call the admin tables list
	 * makes, with all its dependent-row cleanup). Refuses anything whose
	 * source_type is not 'wpdatatables', so a rollback can never be pointed
	 * at an unrelated table. The SOURCE is never touched.
	 */
	public function rollback( int $table_id ): bool {
		$table = $this->tables->find( $table_id );

		if ( null === $table || self::SOURCE_TYPE !== $table->source_type() ) {
			return false;
		}

		return $this->tables->delete( $table_id );
	}

	/**
	 * The per-table readiness verdict. ok=false names exactly why the table
	 * cannot be imported; ok=true carries the mapper's flag-pass notes so
	 * the LIST screen already names what will not migrate, before anything
	 * is clicked.
	 *
	 * @param array<string,mixed> $def
	 * @return array{ok:bool,reason:string,notes:string[]}
	 */
	private function readiness( array $def ): array {
		if ( $def['is_corrupted'] ) {
			return array(
				'ok'     => false,
				'reason' => esc_html__( 'This wpDataTables table has no column definitions in wp_wpdatatables_columns, so nothing can be mapped. It may be left over from an interrupted creation.', '404ops-data-tables' ),
				'notes'  => array(),
			);
		}

		switch ( $def['table_type'] ) {
			case 'serialized':
				if ( null === $this->source->serialized_rows( $def['content'] ) ) {
					return array(
						'ok'     => false,
						'reason' => esc_html__( 'This table\'s serialized content is missing or stored at a URL. URL-backed sources are not fetched: an import from this screen never makes an outbound request.', '404ops-data-tables' ),
						'notes'  => array(),
					);
				}
				break;

			case 'csv':
			case 'xls':
			case 'xlsx':
				$file = $this->source->resolve_file( $def['content'] );
				if ( null === $file ) {
					return array(
						'ok'     => false,
						'reason' => esc_html__( 'The file this table was built from is not readable on this server (it may point to a URL, or no longer exist in the uploads folder). Nothing can be imported without it.', '404ops-data-tables' ),
						'notes'  => array(),
					);
				}
				$extension = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
				if ( ! in_array( $extension, array( 'csv', 'xlsx' ), true ) ) {
					return array(
						'ok'     => false,
						'reason' => esc_html__( 'This table\'s file is in a format this importer cannot read (only .csv and .xlsx are supported; older .xls and .ods files must be re-saved first).', '404ops-data-tables' ),
						'notes'  => array(),
					);
				}
				if ( 'xlsx' === $extension && ! XlsxReader::is_supported() ) {
					return array(
						'ok'     => false,
						'reason' => esc_html__( 'This server\'s PHP cannot read .xlsx files (no ZIP extension), so this table cannot be imported here.', '404ops-data-tables' ),
						'notes'  => array(),
					);
				}
				break;

			case 'mysql':
				if ( null === $this->source->sql_query( $def ) ) {
					return array(
						'ok'     => false,
						'reason' => esc_html__( 'This MySQL-backed table stores neither a query nor a backing table name, so there is nothing to read.', '404ops-data-tables' ),
						'notes'  => array(),
					);
				}
				if ( WpDataTableSource::has_placeholders( (string) $this->source->sql_query( $def ) ) ) {
					return array(
						'ok'     => false,
						'reason' => esc_html__( 'This table\'s query uses wpDataTables {var} placeholders, whose values only exist at render time. Replace the placeholders with literal values in wpDataTables first, then import.', '404ops-data-tables' ),
						'notes'  => array(),
					);
				}
				if ( '' !== $def['sql'] && ! WpDataTableSource::is_read_only_select( (string) $def['sql'] ) ) {
					return array(
						'ok'     => false,
						'reason' => esc_html__( 'This table\'s stored query is outside the supported single-table SELECT format. Export the source as CSV and import that file. Nothing on the site was affected.', '404ops-data-tables' ),
						'notes'  => array(),
					);
				}
				break;

			default:
				return array(
					'ok'     => false,
					'reason' => sprintf(
						/* translators: %s: the wpDataTables table_type string. */
						esc_html__( 'This is a "%s" table -- a source type this importer does not read. Only manually stored, CSV/XLSX file, and MySQL-backed tables can be migrated.', '404ops-data-tables' ),
						esc_html( $def['table_type'] )
					),
					'notes'  => array(),
				);
		}

		$probe = WpDataTableMapper::map( $def, array(), self::date_order() );

		return array(
			'ok'     => true,
			'reason' => '',
			'notes'  => $probe['notes'],
		);
	}

	/**
	 * The per-column sample cells for 'autodetect' resolution -- at most
	 * SAMPLE_CELLS rows, from a fresh, bounded read of whichever source the
	 * definition uses.
	 *
	 * @param array<string,mixed> $def
	 * @return array<string,string[]>
	 */
	private function open_samples( array $def ): array {
		$rows = array();

		switch ( $def['table_type'] ) {
			case 'serialized':
				$rows = array_slice( $this->source->serialized_rows( $def['content'] ) ?? array(), 0, self::SAMPLE_CELLS );
				break;

			case 'csv':
			case 'xls':
			case 'xlsx':
				$rows = $this->file_rows( (string) $this->source->resolve_file( $def['content'] ), self::SAMPLE_CELLS );
				break;

			case 'mysql':
				if ( '' === trim( (string) $def['sql'] ) && '' !== trim( (string) $def['mysql_table_name'] ) ) {
					$rows = self::first_rows( $this->source->manual_table_rows( trim( (string) $def['mysql_table_name'] ) ), self::SAMPLE_CELLS );
				} else {
					$rows = self::first_rows( $this->source->sql_rows( (string) $this->source->sql_query( $def ) ), self::SAMPLE_CELLS );
				}
				break;
		}

		return self::samples_from_rows( $def, $rows );
	}

	/**
	 * The row count the import will write, or null when it can only be
	 * known by streaming (it never is today: every path has a cheap count).
	 *
	 * @param array<string,mixed> $def
	 */
	private function count_rows( array $def ): ?int {
		switch ( $def['table_type'] ) {
			case 'serialized':
				return count( $this->source->serialized_rows( $def['content'] ) ?? array() );

			case 'csv':
			case 'xls':
			case 'xlsx':
				// Local file: a full second pass is the only honest count,
				// and files have no COUNT(*) shortcut.
				return count( $this->file_rows( (string) $this->source->resolve_file( $def['content'] ) ) );

			case 'mysql':
				if ( '' === trim( (string) $def['sql'] ) && '' !== trim( (string) $def['mysql_table_name'] ) ) {
					return $this->source->count_manual_table_rows( trim( (string) $def['mysql_table_name'] ) );
				}
				return $this->source->count_sql_rows( (string) $this->source->sql_query( $def ) );
		}

		return null;
	}

	/**
	 * Streams the source rows for `Importer`, as positional string[] rows
	 * in MAPPED column order with skipped (formula) columns absent, so
	 * every yielded row is exactly the mapped width.
	 *
	 * @param array<string,mixed> $def
	 * @return \Generator<int,string[]>
	 */
	private function rows_generator( array $def ): \Generator {
		$headers = array();
		foreach ( $def['columns'] as $col ) {
			if ( 'formula' === $col['column_type'] || '' !== $col['calc_formula'] ) {
				continue;
			}
			$headers[] = '' !== $col['orig_header'] ? $col['orig_header'] : $col['display_header'];
		}

		switch ( $def['table_type'] ) {
			case 'serialized':
				$rows = $this->source->serialized_rows( $def['content'] ) ?? array();
				break;
			case 'csv':
			case 'xls':
			case 'xlsx':
				$rows = $this->file_rows( (string) $this->source->resolve_file( $def['content'] ) );
				break;
			case 'mysql':
				if ( '' === trim( (string) $def['sql'] ) && '' !== trim( (string) $def['mysql_table_name'] ) ) {
					$rows = $this->source->manual_table_rows( trim( (string) $def['mysql_table_name'] ) );
				} else {
					$rows = $this->source->sql_rows( (string) $this->source->sql_query( $def ) );
				}
				break;
			default:
				$rows = array();
		}

		foreach ( $rows as $row ) {
			$out = array();
			foreach ( $headers as $header ) {
				$out[] = array_key_exists( $header, $row ) ? (string) $row[ $header ] : '';
			}
			yield $out;
		}
	}

	/**
	 * File rows re-keyed by their header row, so every source path hands
	 * the row builder the same header-keyed shape. wpDataTables' own
	 * excelBasedConstruct() treats the file's first row as the header the
	 * same way. When $limit is given, at most that many DATA rows are read
	 * -- CsvReader/XlsxReader stream lazily, so a sample read stops early
	 * on its own.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function file_rows( string $file, ?int $limit = null ) {
		$extension = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
		$stream    = 'csv' === $extension ? ( new CsvReader() )->rows( $file ) : ( new XlsxReader() )->rows( $file );

		$header = null;
		$out    = array();
		foreach ( $stream as $row ) {
			if ( null === $header ) {
				$header = $row;
				continue;
			}
			$out[] = self::positional_to_assoc( $header, $row );
			if ( null !== $limit && count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * @param \Generator<int,array<string,string>> $rows
	 * @return array<int,array<string,string>>
	 */
	private static function first_rows( \Generator $rows, int $limit ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = $row;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $def
	 * @param array<int,array<string,string>> $rows
	 * @return array<string,string[]>
	 */
	private static function samples_from_rows( array $def, array $rows ): array {
		$samples = array();
		foreach ( $def['columns'] as $col ) {
			$header = '' !== $col['orig_header'] ? $col['orig_header'] : $col['display_header'];
			$values = array();
			foreach ( $rows as $row ) {
				if ( array_key_exists( $header, $row ) ) {
					$values[] = (string) $row[ $header ];
				}
				if ( count( $values ) >= self::SAMPLE_CELLS ) {
					break;
				}
			}
			$samples[ $header ] = $values;
		}
		return $samples;
	}

	/**
	 * @param string[] $header
	 * @param string[] $row
	 * @return array<string,string>
	 */
	private static function positional_to_assoc( array $header, array $row ): array {
		$out = array();
		foreach ( $header as $index => $name ) {
			$out[ (string) $name ] = isset( $row[ $index ] ) ? (string) $row[ $index ] : '';
		}
		return $out;
	}

	/**
	 * wpDataTables stores its date format as ONE global option,
	 * wdtDateFormat (its activation routine seeds 'd/m/Y'). This plugin's
	 * date_order is the true equivalent of that one knob, so it is derived
	 * here -- provably identical semantics only: day/month/year letters
	 * (d/j, m/n/F, Y/y) map onto dmy/mdy/ymd in their spelled order;
	 * anything that does not resolve cleanly keeps this plugin's own
	 * default, never a guess.
	 */
	private static function date_order(): string {
		$format = (string) get_option( 'wdtDateFormat', 'd/m/Y' );
		$seq    = '';
		$length = strlen( $format );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $format[ $i ];
			if ( 'd' === $char || 'j' === $char ) {
				$seq .= 'd';
			} elseif ( 'm' === $char || 'n' === $char || 'F' === $char ) {
				$seq .= 'm';
			} elseif ( 'Y' === $char || 'y' === $char || 'o' === $char ) {
				$seq .= 'y';
			}
		}

		$seq = preg_replace( '/(.)\1+/', '$1', $seq ) ?? '';

		if ( 'dmy' === $seq || 'mdy' === $seq || 'ymd' === $seq ) {
			return $seq;
		}

		// No wdtDateFormat option at all is wpDataTables' own default
		// (d/m/Y, seeded on activation); an unparseable custom format keeps
		// this plugin's default instead of guessing.
		return get_option( 'wdtDateFormat' ) === false ? 'dmy' : 'mdy';
	}

	/**
	 * The mapped columns as display rows for the dry-run mapping table.
	 *
	 * @param \Ops404DataTables\Table\ColumnSet $columns
	 * @return array<int,array<string,mixed>>
	 */
	private static function column_rows( ColumnSet $columns ): array {
		$rows = array();
		foreach ( $columns as $column ) {
			$rows[] = array(
				'label'        => $column->label(),
				'target_type'  => $column->type(),
				'visible'      => $column->is_visible(),
				'filter'       => $column->is_filterable(),
				'filter_style' => $column->filter_style(),
				'migrated'     => true,
			);
		}
		return $rows;
	}

	/**
	 * Zips source columns against the mapped column stream (source order
	 * minus the skipped formula columns) into the dry-run mapping table.
	 *
	 * @param array<int,array<string,mixed>> $source_columns
	 * @param array<int,array<string,mixed>> $mapped_rows
	 * @param array<int,array{header:string,reason:string}> $skipped
	 * @return array<int,array<string,mixed>>
	 */
	private static function mapping_table( array $source_columns, array $mapped_rows, array $skipped ): array {
		$skipped_by_header = array();
		foreach ( $skipped as $entry ) {
			$skipped_by_header[ $entry['header'] ] = $entry['reason'];
		}

		$out       = array();
		$map_index = 0;
		foreach ( $source_columns as $col ) {
			$source = '' !== $col['orig_header'] ? $col['orig_header'] : $col['display_header'];

			if ( isset( $skipped_by_header[ $source ] ) ) {
				$reason = $skipped_by_header[ $source ];
				unset( $skipped_by_header[ $source ] );
				$out[] = array(
					'source'       => $source,
					'label'        => $col['display_header'],
					'source_type'  => $col['column_type'],
					'target_type'  => '',
					'visible'      => $col['visible'],
					'filter'       => false,
					'filter_style' => '',
					'migrated'     => false,
					'reason'       => $reason,
				);
				continue;
			}

			$entry = $mapped_rows[ $map_index ] ?? null;
			++$map_index;
			if ( null === $entry ) {
				continue;
			}

			$entry['source']      = $source;
			$entry['source_type'] = $col['column_type'];
			$out[]                = $entry;
		}

		return $out;
	}

	/**
	 * @return array<string,mixed>
	 * @throws ImportException When the id does not resolve.
	 */
	private function load_def( string $wdt_id ): array {
		$def = $this->source->load( (int) $wdt_id );

		if ( null === $def ) {
			throw new ImportException(
				esc_html__( 'That wpDataTables table could not be found.', '404ops-data-tables' )
			);
		}

		return $def;
	}
}
