<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TypeCaster;

defined( 'ABSPATH' ) || exit;

/**
 * Detect -> readiness -> preview -> one-chart import -> rollback for
 * Visualizer (dt#28), the fifth migration source, shape for shape on the
 * Ninja Tables importer: read-only on the source, two passes (validate
 * every stored value, then write), preview computed by the same methods the
 * import runs, re-runnable through the mapped `Importer::resync()`, and a
 * rollback through the normal delete path.
 *
 * WHAT A VISUALIZER CHART BECOMES: its stored data, always, as one table
 * here (one column per series, typed from the series types and checked
 * against every value). Where it is a CHART, the chart is the Pro add-on's
 * to recreate -- free owns the screen and the table; the chart definitions
 * are the Pro chart system's -- so this class asks through two filters and
 * reports whatever answers (nothing answers without the add-on, and the
 * preview says so):
 *
 * - `CHART_PLAN_FILTER` (preview): the chart's mapping against the column
 *   plan, written nowhere.
 * - `CHART_IMPORT_FILTER` (import, after the table is written): create or
 *   re-import the chart on the imported table.
 *
 * Tables in Visualizer (`tabular`, legacy `dataTable`/`table`, or anything on
 * the DataTables library) import as plain tables and never reach the filters.
 *
 * REMOTE SOURCES ARE SNAPSHOTS: a chart Visualizer fills from a URL, a JSON
 * endpoint or a database query imports the rows it STORED at its last
 * refresh -- `post_content` is exactly that -- and the source is named as
 * not carried over. Nothing in this flow fetches anything.
 *
 * READ-ONLY ON VISUALIZER, ALWAYS: every read goes through
 * `VisualizerSource` (SELECTs only). This class writes only through
 * `Import\Importer` and `Data\TableRepository`. Asserted byte-for-byte by
 * `VisualizerReadOnlyTest`.
 *
 * NAMED REFUSALS, nothing written: a chart with an edit in progress in
 * Visualizer (more than one stored revision: Visualizer itself would show
 * visitors the OLDEST, see `VisualizerSource::revision_count()`), a
 * WooCommerce report chart (Visualizer never shows those to visitors, so
 * importing would expose store reports), unreadable series or data, data
 * over the byte or row bound, and any id that is not a live chart.
 *
 * @since 3.22.0
 */
final class VisualizerImporter {

	public const SOURCE_TYPE = Sources::VISUALIZER;

	/**
	 * Filter: the Pro add-on's chart mapping for the PREVIEW. Receives
	 * `null`, the chart (`chart_payload()`) and the planned columns
	 * (`list<array{key,type,label}>`); answers
	 * `array{ok:bool, family:string, reason:string, notes:string[], not_migrated:array<string,string>}`
	 * or leaves `null` (no add-on: the preview says the chart needs it).
	 */
	public const CHART_PLAN_FILTER = 'ops404_data_tables_visualizer_chart_plan';

	/**
	 * Filter: the Pro add-on's chart IMPORT, after the table is written.
	 * Receives `null`, the chart (`chart_payload()`) and the imported
	 * table id; answers
	 * `array{status:string, chart_id:int, reason:string, notes:string[], not_migrated:array<string,string>}`
	 * (`status` one of created/replaced/refused) or leaves `null`.
	 */
	public const CHART_IMPORT_FILTER = 'ops404_data_tables_visualizer_chart_import';

	/**
	 * Rows one chart may hold to be imported from this screen -- a named
	 * bound, the Ninja Tables one.
	 */
	public const MAX_ROWS = 50000;

	private VisualizerSource $source;
	private TableRepository $tables;
	private Importer $importer;

	public function __construct( VisualizerSource $source, TableRepository $tables, Importer $importer ) {
		$this->source   = $source;
		$this->tables   = $tables;
		$this->importer = $importer;
	}

	/**
	 * One row per Visualizer chart for the admin list: type, library, rows
	 * and columns, the source kind, the readiness verdict and whether it was
	 * already imported. Decodes each chart's stored data once (Visualizer
	 * data is chart-sized; the byte bound in `VisualizerSource` keeps it so).
	 *
	 * @return array{rows: list<array<string,mixed>>, truncated: bool}
	 */
	public function preview(): array {
		$listing = $this->source->chart_ids();
		$out     = array();

		foreach ( $listing['ids'] as $post_id ) {
			$raw = $this->source->load( $post_id );
			if ( null === $raw ) {
				continue;
			}

			$def       = VisualizerMapper::definition( $raw );
			$readiness = $this->readiness( $def );
			$existing  = $this->tables->find_by_source( self::SOURCE_TYPE, (string) $post_id );

			$out[] = array(
				'id'                => (string) $post_id,
				'title'             => self::display_title( $def ),
				'type'              => $def['type'],
				'type_label'        => VisualizerMapper::type_label( $def['type'] ),
				'library'           => $def['library'],
				'library_label'     => VisualizerMapper::library_label( $def['library'] ),
				'kind'              => $def['kind'],
				'rows'              => $readiness['rows'],
				'columns'           => $readiness['columns'],
				'remote'            => $def['remote'],
				'readiness'         => array(
					'ok'     => $readiness['ok'],
					'reason' => $readiness['reason'],
				),
				'already_imported'  => null !== $existing,
				'target_table_id'   => null !== $existing ? $existing->id() : 0,
				'target_table_name' => null !== $existing ? $existing->name() : '',
			);
		}

		return array(
			'rows'      => $out,
			'truncated' => $listing['truncated'],
		);
	}

	/**
	 * The full pre-import report for ONE chart: readiness including the
	 * every-value validation pass, the column mapping, the row count, notes,
	 * the named not-migrated list, and -- for a chart -- the Pro add-on's
	 * chart mapping (or the fact that there is none). Writes nothing.
	 *
	 * @return array<string,mixed>
	 * @throws ImportException When the chart does not exist.
	 */
	public function preview_one( string $visualizer_id ): array {
		$def       = $this->load_def( $visualizer_id );
		$readiness = $this->readiness( $def );
		$existing  = $this->tables->find_by_source( self::SOURCE_TYPE, (string) $def['id'] );

		$out = array(
			'def'               => $def,
			'title'             => self::display_title( $def ),
			'readiness'         => array(
				'ok'     => $readiness['ok'],
				'reason' => $readiness['reason'],
			),
			'columns'           => array(),
			'row_count'         => $readiness['rows'],
			'settings'          => array(),
			'notes'             => array(),
			'not_migrated'      => array(),
			'chart'             => null,
			'already_imported'  => null !== $existing,
			'target_table_id'   => null !== $existing ? $existing->id() : 0,
			'target_table_name' => null !== $existing ? $existing->name() : '',
		);

		if ( ! $readiness['ok'] ) {
			return $out;
		}

		$scan   = $this->scan( $readiness['columns_plan'], $readiness['rows_data'] );
		$mapped = VisualizerMapper::map( $def, $readiness['columns_plan'], $scan['contradicted'], $scan['date_order'], $scan['stats'] + array( 'repaired' => $readiness['repaired'] ? 1 : 0 ) );

		$out['columns']      = $mapped['column_rows'];
		$out['settings']     = $mapped['settings'];
		$out['notes']        = $mapped['notes'];
		$out['not_migrated'] = $mapped['not_migrated'];

		if ( 'chart' === $def['kind'] ) {
			$plan = apply_filters( self::CHART_PLAN_FILTER, null, self::chart_payload( $def ), self::planned_columns( $mapped['column_rows'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::CHART_PLAN_FILTER is the literal, properly-prefixed constant 'ops404_data_tables_visualizer_chart_plan' declared above; phpcs cannot resolve a class-constant hook name statically.
			if ( is_array( $plan ) ) {
				$out['chart'] = $plan;
			}
		}

		return $out;
	}

	/**
	 * Imports (or re-imports) exactly one Visualizer chart's data as a
	 * table, through the existing `Importer` pipeline with a mapped
	 * `ColumnSet`, then asks the Pro add-on to recreate the chart on it.
	 *
	 * @return array{table_id:int, created:bool, report:Report, notes:string[], not_migrated:array<string,string>, chart:array<string,mixed>|null}
	 * @throws ImportException When the chart is missing, not importable, or a write fails.
	 */
	public function import_one( string $visualizer_id ): array {
		$def       = $this->load_def( $visualizer_id );
		$readiness = $this->readiness( $def );

		if ( ! $readiness['ok'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- every reason readiness() builds is esc_html()-escaped at construction.
			throw new ImportException( $readiness['reason'] );
		}

		$scan     = $this->scan( $readiness['columns_plan'], $readiness['rows_data'] );
		$mapped   = VisualizerMapper::map( $def, $readiness['columns_plan'], $scan['contradicted'], $scan['date_order'], $scan['stats'] + array( 'repaired' => $readiness['repaired'] ? 1 : 0 ) );
		$existing = $this->tables->find_by_source( self::SOURCE_TYPE, (string) $def['id'] );
		$cells    = $this->cells( $readiness['rows_data'], $readiness['columns_plan'] );

		if ( null !== $existing ) {
			try {
				$report = $this->importer->resync( $existing, $cells, false, $mapped['columns'] );
			} catch ( ImportException $e ) {
				if ( ImportException::REFRESH_LOST === $e->getCode() ) {
					throw new ImportException(
						esc_html__( 'The Visualizer chart\'s columns no longer match the imported table (a series was added, removed, renamed or retyped on one side, or a column\'s values no longer all fit its type), so it cannot be refreshed in place. Existing data was retained. Roll back the imported table and import again to pick up the new columns.', '404ops-data-tables' )
					);
				}
				throw $e;
			}
			$table_id = $existing->id();
			$created  = false;
		} else {
			$result   = $this->importer->create_from_rows(
				$cells,
				self::display_title( $def ),
				self::SOURCE_TYPE,
				(string) $def['id'],
				false,
				(string) $mapped['settings']['date_order'],
				$mapped['columns']
			);
			$table_id = $result['table_id'];
			$report   = $result['report'];
			$created  = true;

			// FIRST IMPORT ONLY (the TablePress precedent: by the second run
			// the table may have been customised here).
			if ( array( 'date_order' ) !== array_keys( $mapped['settings'] ) && ! $this->tables->update_settings( $table_id, $mapped['settings'] ) ) {
				throw new ImportException(
					esc_html__( 'The table rows were imported, but the mapped display settings could not be saved. Open the imported table and check its settings before publishing it.', '404ops-data-tables' )
				);
			}
		}

		$chart = null;
		if ( 'chart' === $def['kind'] ) {
			$answer = apply_filters( self::CHART_IMPORT_FILTER, null, self::chart_payload( $def ), $table_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::CHART_IMPORT_FILTER is the literal, properly-prefixed constant 'ops404_data_tables_visualizer_chart_import' declared above; phpcs cannot resolve a class-constant hook name statically.
			if ( is_array( $answer ) ) {
				$chart = $answer;
			}
		}

		return array(
			'table_id'     => $table_id,
			'created'      => $created,
			'report'       => $report,
			'notes'        => $mapped['notes'],
			'not_migrated' => $mapped['not_migrated'],
			'chart'        => $chart,
		);
	}

	/**
	 * Removes a table this importer created, through the normal delete path
	 * (which also removes every chart definition bound to it -- the Pro
	 * add-on's own table-deleted hygiene). Refuses anything not tagged
	 * 'visualizer'. The source is never touched.
	 */
	public function rollback( int $table_id ): bool {
		$table = $this->tables->find( $table_id );

		if ( null === $table || self::SOURCE_TYPE !== $table->source_type() ) {
			return false;
		}

		return $this->tables->delete( $table_id );
	}

	/**
	 * The per-chart verdict, from the stored definition and ONE decode of
	 * its data (which preview and import both need anyway). ok=false names
	 * exactly why, escaped at construction.
	 *
	 * @param array<string,mixed> $def
	 * @return array{ok:bool, reason:string, rows:int, columns:int, columns_plan:list<array{label:string,source_type:string,candidate:string,demoted:string}>, rows_data:list<array<int|string,mixed>>, repaired:bool}
	 */
	public function readiness( array $def ): array {
		$refuse = static function ( string $reason, int $columns = 0 ): array {
			return array(
				'ok'           => false,
				'reason'       => esc_html( $reason ),
				'rows'         => 0,
				'columns'      => $columns,
				'columns_plan' => array(),
				'rows_data'    => array(),
				'repaired'     => false,
			);
		};

		if ( $def['woocommerce'] ) {
			return $refuse( __( 'This is a WooCommerce report chart. Visualizer never shows those to site visitors, so importing it here would make store report data embeddable. Nothing was imported; rebuild the report from this plugin\'s WooCommerce import if you need it as a table.', '404ops-data-tables' ) );
		}

		if ( $def['revisions'] > 1 ) {
			return $refuse( __( 'This chart has an unsaved edit in progress in Visualizer (it keeps several stored revisions), and Visualizer would show visitors an older version than the one stored. Nothing was imported; open the chart in Visualizer and save or cancel the edit, then import again.', '404ops-data-tables' ) );
		}

		if ( $def['content_bytes'] > VisualizerSource::MAX_CONTENT_BYTES ) {
			return $refuse(
				sprintf(
					/* translators: 1: stored bytes, 2: the bound in bytes. */
					__( 'This chart stores %1$d bytes of data, more than the %2$d bytes this screen reads. Nothing was imported; export the chart\'s data from Visualizer as CSV and use the CSV import, which streams any size.', '404ops-data-tables' ),
					$def['content_bytes'],
					VisualizerSource::MAX_CONTENT_BYTES
				)
			);
		}

		$plan = VisualizerMapper::columns( $def['series'] );
		if ( null === $plan['columns'] ) {
			return $refuse( $plan['reason'] );
		}

		$decoded = VisualizerMapper::decode_rows( $def['content'] );
		if ( ! $decoded['ok'] ) {
			return $refuse( __( 'This chart\'s stored data could not be read safely (it is damaged, or holds something other than plain rows of values), so nothing was imported. Open and re-save the chart\'s data in Visualizer, then import again.', '404ops-data-tables' ), count( $plan['columns'] ) );
		}

		if ( count( $decoded['rows'] ) > self::MAX_ROWS ) {
			return $refuse(
				sprintf(
					/* translators: 1: row count, 2: the bound. */
					__( 'This chart has %1$d rows, more than the %2$d this screen imports in one request. Export its data from Visualizer as CSV and use the CSV import, which has no such limit.', '404ops-data-tables' ),
					count( $decoded['rows'] ),
					self::MAX_ROWS
				),
				count( $plan['columns'] )
			);
		}

		return array(
			'ok'           => true,
			'reason'       => '',
			'rows'         => count( $decoded['rows'] ),
			'columns'      => count( $plan['columns'] ),
			'columns_plan' => $plan['columns'],
			'rows_data'    => $decoded['rows'],
			'repaired'     => $decoded['repaired'],
		);
	}

	/**
	 * The validation pass: every cell checked against its column's candidate
	 * type. Date columns are checked in both day/month orders; the table
	 * takes month-first unless the first date column only reads day-first
	 * (Visualizer's own format guess tries m/d before d/m), and a date column
	 * that does not read in the chosen order is contradicted (text).
	 *
	 * @param list<array{label:string,source_type:string,candidate:string,demoted:string}> $columns
	 * @param list<array<int|string,mixed>>                                                $rows
	 * @return array{contradicted: array<int,bool>, date_order: string, stats: array<string,int>}
	 */
	private function scan( array $columns, array $rows ): array {
		$mdy    = new TypeCaster( 'mdy' );
		$dmy    = new TypeCaster( 'dmy' );
		$probes = array();
		foreach ( $columns as $index => $column ) {
			$probes[ $index ] = new ColumnDef( 'probe', '', $column['candidate'] );
		}

		$contradicted = array();
		$date_fails   = array();
		$stats        = array(
			'rows'       => 0,
			'structured' => 0,
			'extra'      => 0,
			'unslashed'  => 0,
			'nonfinite'  => 0,
		);

		foreach ( $rows as $row ) {
			$cells = VisualizerMapper::cells( $row, $columns );
			++$stats['rows'];
			foreach ( array( 'structured', 'extra', 'unslashed', 'nonfinite' ) as $key ) {
				$stats[ $key ] += $cells[ $key ];
			}

			foreach ( $columns as $index => $column ) {
				$value = $cells['cells'][ $index ];
				if ( ColumnType::DATE === $column['candidate'] ) {
					if ( ! $mdy->is_valid_value( $probes[ $index ], $value ) ) {
						$date_fails[ $index ]['mdy'] = true;
					}
					if ( ! $dmy->is_valid_value( $probes[ $index ], $value ) ) {
						$date_fails[ $index ]['dmy'] = true;
					}
					continue;
				}
				if ( ! isset( $contradicted[ $index ] ) && ! $mdy->is_valid_value( $probes[ $index ], $value ) ) {
					$contradicted[ $index ] = true;
				}
			}
		}

		$date_order = 'mdy';
		foreach ( $columns as $index => $column ) {
			if ( ColumnType::DATE !== $column['candidate'] ) {
				continue;
			}
			if ( empty( $date_fails[ $index ]['mdy'] ) ) {
				break;
			}
			if ( empty( $date_fails[ $index ]['dmy'] ) ) {
				$date_order = 'dmy';
				break;
			}
		}
		foreach ( $columns as $index => $column ) {
			if ( ColumnType::DATE === $column['candidate'] && ! empty( $date_fails[ $index ][ $date_order ] ) ) {
				$contradicted[ $index ] = true;
			}
		}

		return array(
			'contradicted' => $contradicted,
			'date_order'   => $date_order,
			'stats'        => $stats,
		);
	}

	/**
	 * The write pass: the same decoded rows, as string[] cells in column
	 * order -- one decode feeds both passes, so what was validated is what
	 * is written.
	 *
	 * @param list<array<int|string,mixed>>                                                $rows
	 * @param list<array{label:string,source_type:string,candidate:string,demoted:string}> $columns
	 * @return \Generator<int,string[]>
	 */
	private function cells( array $rows, array $columns ): \Generator {
		foreach ( $rows as $row ) {
			yield VisualizerMapper::cells( $row, $columns )['cells'];
		}
	}

	/**
	 * What the Pro add-on's chart filters receive: the chart's identity,
	 * type, library, decoded settings and series types. Never the data.
	 *
	 * @param array<string,mixed> $def
	 * @return array<string,mixed>
	 */
	public static function chart_payload( array $def ): array {
		$series = array();
		foreach ( is_array( $def['series'] ) ? $def['series'] : array() as $entry ) {
			$series[] = array(
				'label' => is_array( $entry ) && isset( $entry['label'] ) && is_scalar( $entry['label'] ) ? (string) $entry['label'] : '',
				'type'  => is_array( $entry ) && isset( $entry['type'] ) && is_string( $entry['type'] ) ? $entry['type'] : '',
			);
		}

		return array(
			'id'       => (int) $def['id'],
			'title'    => self::display_title( $def ),
			'type'     => (string) $def['type'],
			'library'  => (string) $def['library'],
			'settings' => is_array( $def['settings'] ) ? $def['settings'] : array(),
			'series'   => $series,
		);
	}

	/**
	 * @param list<array<string,mixed>> $column_rows
	 * @return list<array{key:string,type:string,label:string}>
	 */
	private static function planned_columns( array $column_rows ): array {
		$out = array();
		foreach ( $column_rows as $row ) {
			$out[] = array(
				'key'   => (string) $row['key'],
				'type'  => (string) $row['target_type'],
				'label' => (string) $row['source'],
			);
		}
		return $out;
	}

	/**
	 * The name the chart goes by: the chart title from its settings (a
	 * string for Google Charts, `title[text]` for Chart.js), else the post
	 * title, else "Visualizer #N" -- Visualizer's own default post title is
	 * the uninformative "Visualization".
	 *
	 * @param array<string,mixed> $def
	 */
	public static function display_title( array $def ): string {
		$settings = is_array( $def['settings'] ) ? $def['settings'] : array();
		$title    = $settings['title'] ?? '';
		if ( is_array( $title ) ) {
			$title = $title['text'] ?? '';
		}
		$title = is_scalar( $title ) ? trim( (string) $title ) : '';

		if ( '' === $title ) {
			$title = trim( (string) $def['title'] );
		}

		if ( '' === $title || 'Visualization' === $title ) {
			$title = sprintf( 'Visualizer #%d', (int) $def['id'] );
		}

		return $title;
	}

	/**
	 * @return array<string,mixed>
	 * @throws ImportException When the id is not a live Visualizer chart.
	 */
	private function load_def( string $visualizer_id ): array {
		$raw = 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', $visualizer_id ) ? $this->source->load( (int) $visualizer_id ) : null;

		if ( null === $raw ) {
			throw new ImportException( esc_html__( 'That Visualizer chart could not be found.', '404ops-data-tables' ) );
		}

		return VisualizerMapper::definition( $raw );
	}
}
