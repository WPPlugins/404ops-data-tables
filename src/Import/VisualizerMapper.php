<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * Pure decisions for the Visualizer migration (dt#28): what a stored chart
 * IS (its type, library and source, decoded from the raw strings
 * `VisualizerSource` hands over), which columns its series become, how each
 * stored value becomes a cell, and what is named as not migrated.
 *
 * THE HONESTY CONTRACT is Ninja Tables' (`NinjaTablesMapper`): a series type
 * is only a CANDIDATE column type; the importer's validation pass checks
 * every stored value with `TypeCaster::is_valid_value()`, and one value that
 * does not fit makes the column text, with a note. Values are never changed
 * to fit a type.
 *
 * CELLS ARE WHAT VISITORS SAW. Visualizer's own reader
 * (`Visualizer_Module::get_chart_data()`) recounts string lengths before it
 * decodes (see `SerializedValue::repair_string_lengths()`) and runs
 * `stripslashes()` over every string cell after; this class does the same,
 * in the same order, so an imported cell reads exactly as the chart showed
 * it -- and says so when either step changed anything.
 *
 * Every decision here is against arguments only (no WordPress I/O beyond
 * `__()`), so `VisualizerMapperTest` pins each one with literals.
 *
 * @since 3.22.0
 */
final class VisualizerMapper {

	/** The series types Visualizer itself accepts (`Visualizer_Source::$allowed_types`). */
	public const SERIES_TYPES = array( 'string', 'number', 'boolean', 'date', 'datetime', 'timeofday' );

	/** Chart types that ARE tables in Visualizer, including the pre-3.x names their upgrade renames. */
	public const TABLE_TYPES = array( 'tabular', 'dataTable', 'table' );

	/** Libraries as their own `visualizer-chart-library` meta stores them. */
	public const LIBRARY_GOOGLE    = 'GoogleCharts';
	public const LIBRARY_CHARTJS   = 'ChartJS';
	public const LIBRARY_DATATABLE = 'DataTable';
	public const LIBRARY_D3        = 'd3';

	/** Source classes whose stored rows are the whole truth (an upload or the editor). */
	private const LOCAL_SOURCES = array( '', 'Visualizer_Source_Csv', 'Visualizer_Source_Xlsx' );

	/**
	 * A meta value that is a plain scalar string, as add/update_post_meta()
	 * store one (`'line'`, `'GoogleCharts'`, `'1'`). A value that is itself
	 * serialized is decoded strictly and accepted only when it is a scalar;
	 * anything else reads as ''.
	 */
	public static function scalar_meta( string $raw ): string {
		$raw = trim( $raw );

		if ( 1 === preg_match( '/^(?:[sibdaOC]:|N;)/', $raw ) ) {
			$decoded = SerializedValue::decode( $raw );
			if ( ! $decoded['ok'] ) {
				// Not serialized after all -- or refused (an object): an
				// array/object-shaped value is never a usable scalar.
				return 1 === preg_match( '/^(?:a|O|C):/', $raw ) ? '' : $raw;
			}
			return is_scalar( $decoded['value'] ) ? trim( (string) $decoded['value'] ) : '';
		}

		return $raw;
	}

	/**
	 * A raw `VisualizerSource::load()` record turned into a definition: every
	 * meta value decoded strictly, the library normalized as Visualizer's own
	 * `load_chart_class_name()` does (empty means GoogleCharts, or DataTable
	 * for the legacy `dataTable` type), and the source classified.
	 *
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	public static function definition( array $raw ): array {
		$meta = is_array( $raw['meta'] ?? null ) ? $raw['meta'] : array();

		$type    = self::scalar_meta( (string) ( $meta[ VisualizerSource::META_TYPE ] ?? '' ) );
		$library = self::library( $type, self::scalar_meta( (string) ( $meta[ VisualizerSource::META_LIBRARY ] ?? '' ) ) );

		$series = null;
		if ( isset( $meta[ VisualizerSource::META_SERIES ] ) ) {
			$decoded = SerializedValue::decode( (string) $meta[ VisualizerSource::META_SERIES ] );
			if ( $decoded['ok'] && is_array( $decoded['value'] ) ) {
				$series = $decoded['value'];
			}
		}

		$settings       = array();
		$settings_valid = true;
		if ( isset( $meta[ VisualizerSource::META_SETTINGS ] ) && '' !== trim( (string) $meta[ VisualizerSource::META_SETTINGS ] ) ) {
			$decoded        = SerializedValue::decode( (string) $meta[ VisualizerSource::META_SETTINGS ] );
			$settings_valid = $decoded['ok'] && is_array( $decoded['value'] );
			$settings       = $settings_valid ? $decoded['value'] : array();
		}

		$source_class = self::scalar_meta( (string) ( $meta[ VisualizerSource::META_SOURCE ] ?? '' ) );

		return array(
			'id'             => (int) ( $raw['id'] ?? 0 ),
			'title'          => (string) ( $raw['title'] ?? '' ),
			'type'           => $type,
			'library'        => $library,
			'kind'           => self::is_table_type( $type ) || self::LIBRARY_DATATABLE === $library ? 'table' : 'chart',
			'series'         => $series,
			'settings'       => $settings,
			'settings_valid' => $settings_valid,
			'source_class'   => $source_class,
			'remote'         => self::remote_kind( $source_class, $meta ),
			'woocommerce'    => self::flag( self::scalar_meta( (string) ( $meta[ VisualizerSource::META_WOO_SOURCE ] ?? '' ) ) ),
			'sample_data'    => self::flag( self::scalar_meta( (string) ( $meta[ VisualizerSource::META_DEFAULT_DATA ] ?? '' ) ) ),
			'content'        => (string) ( $raw['content'] ?? '' ),
			'content_bytes'  => (int) ( $raw['content_bytes'] ?? 0 ),
			'oversized_meta' => is_array( $raw['oversized_meta'] ?? null ) ? $raw['oversized_meta'] : array(),
			'revisions'      => (int) ( $raw['revisions'] ?? 0 ),
		);
	}

	public static function is_table_type( string $type ): bool {
		return in_array( $type, self::TABLE_TYPES, true );
	}

	/**
	 * Visualizer's own library resolution (`load_chart_class_name()`): an
	 * empty library is GoogleCharts, except the legacy `dataTable` type.
	 */
	public static function library( string $type, string $library ): string {
		if ( '' === $library ) {
			return 'dataTable' === $type ? self::LIBRARY_DATATABLE : self::LIBRARY_GOOGLE;
		}

		return $library;
	}

	/** A human label for the library, for the preview list. */
	public static function library_label( string $library ): string {
		switch ( $library ) {
			case self::LIBRARY_GOOGLE:
				return __( 'Google Charts', '404ops-data-tables' );
			case self::LIBRARY_CHARTJS:
				return __( 'Chart.js', '404ops-data-tables' );
			case self::LIBRARY_DATATABLE:
				return __( 'DataTables (table)', '404ops-data-tables' );
			case self::LIBRARY_D3:
				return __( 'D3 (AI-built custom chart)', '404ops-data-tables' );
			default:
				return $library;
		}
	}

	/** A human label for the stored chart type. */
	public static function type_label( string $type ): string {
		$labels = array(
			'tabular'     => __( 'Table', '404ops-data-tables' ),
			'dataTable'   => __( 'Table', '404ops-data-tables' ),
			'table'       => __( 'Table', '404ops-data-tables' ),
			'line'        => __( 'Line', '404ops-data-tables' ),
			'area'        => __( 'Area', '404ops-data-tables' ),
			'bar'         => __( 'Bar', '404ops-data-tables' ),
			'column'      => __( 'Column', '404ops-data-tables' ),
			'pie'         => __( 'Pie/Donut', '404ops-data-tables' ),
			'scatter'     => __( 'Scatter', '404ops-data-tables' ),
			'bubble'      => __( 'Bubble', '404ops-data-tables' ),
			'geo'         => __( 'Geo', '404ops-data-tables' ),
			'gauge'       => __( 'Gauge', '404ops-data-tables' ),
			'candlestick' => __( 'Candlestick', '404ops-data-tables' ),
			'timeline'    => __( 'Timeline', '404ops-data-tables' ),
			'combo'       => __( 'Combo', '404ops-data-tables' ),
			'polarArea'   => __( 'Polar area', '404ops-data-tables' ),
			'radar'       => __( 'Radar', '404ops-data-tables' ),
		);

		return $labels[ $type ] ?? ( '' !== $type ? $type : __( '(no type stored)', '404ops-data-tables' ) );
	}

	/**
	 * Where Visualizer last filled the chart from, when that is NOT the
	 * stored rows themselves: '' for an upload or the editor, else a label
	 * naming the remote source. The marker meta counts as evidence on its
	 * own, so a chart whose source class was lost still names its URL/query.
	 *
	 * @param array<string,string> $meta Raw meta strings.
	 */
	public static function remote_kind( string $source_class, array $meta ): string {
		$has = static function ( string $key ) use ( $meta ): bool {
			return isset( $meta[ $key ] ) && '' !== self::scalar_meta( (string) $meta[ $key ] );
		};

		switch ( $source_class ) {
			case 'Visualizer_Source_Csv_Remote':
			case 'Visualizer_Source_Xlsx_Remote':
				return __( 'a remote file URL', '404ops-data-tables' );
			case 'Visualizer_Source_Json':
				return __( 'a JSON/REST endpoint', '404ops-data-tables' );
			case 'Visualizer_Source_Query':
				return __( 'a database query', '404ops-data-tables' );
			case 'Visualizer_Source_Query_Params':
				return __( 'a WordPress posts query (Visualizer Pro)', '404ops-data-tables' );
		}

		if ( $has( VisualizerSource::META_DB_QUERY ) ) {
			return __( 'a database query', '404ops-data-tables' );
		}
		if ( $has( VisualizerSource::META_JSON_URL ) ) {
			return __( 'a JSON/REST endpoint', '404ops-data-tables' );
		}
		if ( $has( VisualizerSource::META_CHART_URL ) ) {
			return __( 'a remote file URL', '404ops-data-tables' );
		}

		if ( ! in_array( $source_class, self::LOCAL_SOURCES, true ) ) {
			return sprintf(
				/* translators: %s: the stored Visualizer source class name. */
				__( 'an unrecognised source (%s)', '404ops-data-tables' ),
				$source_class
			);
		}

		return '';
	}

	/**
	 * The column plan from the stored series: one column per series, in
	 * order, with its candidate type. Null (with the reason) when the series
	 * meta is missing, not a list, or holds an entry without a usable type.
	 *
	 * | Visualizer type | Candidate here | Why |
	 * |---|---|---|
	 * | string | Text | -- |
	 * | number | Number | every value checked |
	 * | date | Date | every value checked; m/d before d/m, as their own format guess orders it |
	 * | datetime | Text, named | a Date column would drop the time of day |
	 * | timeofday | Time | stored as `[h, m, s, ms]`, imported as `HH:MM:SS` |
	 * | boolean | Text | 'true'/'false', as Visualizer shows them |
	 *
	 * @param mixed $series Decoded `visualizer-series`.
	 * @return array{columns: list<array{label:string,source_type:string,candidate:string,demoted:string}>|null, reason:string}
	 */
	public static function columns( $series ): array {
		if ( ! is_array( $series ) || array() === $series || array_keys( $series ) !== range( 0, count( $series ) - 1 ) ) {
			return array(
				'columns' => null,
				'reason'  => __( 'This chart\'s column definitions (its "series") are missing or could not be read safely, so its stored values cannot be matched to columns. Nothing can be imported; open and re-save the chart in Visualizer first.', '404ops-data-tables' ),
			);
		}

		$out = array();
		foreach ( $series as $index => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['type'] ) || ! is_string( $entry['type'] ) ) {
				return array(
					'columns' => null,
					'reason'  => __( 'This chart\'s column definitions (its "series") are missing or could not be read safely, so its stored values cannot be matched to columns. Nothing can be imported; open and re-save the chart in Visualizer first.', '404ops-data-tables' ),
				);
			}

			$label = isset( $entry['label'] ) && is_scalar( $entry['label'] ) ? trim( (string) $entry['label'] ) : '';
			if ( '' === $label ) {
				$label = sprintf(
					/* translators: %d: 1-based column number. */
					__( 'Column %d', '404ops-data-tables' ),
					$index + 1
				);
			}

			$source_type = $entry['type'];
			$candidate   = ColumnType::TEXT;
			$demoted     = '';

			switch ( $source_type ) {
				case 'number':
					$candidate = ColumnType::NUMBER;
					break;
				case 'date':
					$candidate = ColumnType::DATE;
					break;
				case 'timeofday':
					$candidate = ColumnType::TIME;
					break;
				case 'datetime':
					$demoted = sprintf(
						/* translators: %s: column name. */
						__( 'Column "%s" holds dates with a time of day in Visualizer; it was imported as text so the time is kept exactly. Nothing was changed or dropped.', '404ops-data-tables' ),
						$label
					);
					break;
				case 'string':
				case 'boolean':
					break;
				default:
					$demoted = sprintf(
						/* translators: 1: column name, 2: the stored type string. */
						__( 'Column "%1$s" has a type Visualizer does not define ("%2$s"); it was imported as text.', '404ops-data-tables' ),
						$label,
						$source_type
					);
			}

			$out[] = array(
				'label'       => $label,
				'source_type' => $source_type,
				'candidate'   => $candidate,
				'demoted'     => $demoted,
			);
		}

		return array(
			'columns' => $out,
			'reason'  => '',
		);
	}

	/**
	 * The stored rows: `post_content` decoded strictly; if that refuses, the
	 * same content after Visualizer's own length repair, decoded strictly
	 * again (`repaired` true then). The result must be a list of lists.
	 *
	 * @return array{ok:bool, rows:list<array<int|string,mixed>>, repaired:bool}
	 */
	public static function decode_rows( string $content ): array {
		$fail = array(
			'ok'       => false,
			'rows'     => array(),
			'repaired' => false,
		);

		if ( '' === trim( $content ) ) {
			return $fail;
		}

		$repaired = false;
		$decoded  = SerializedValue::decode( $content );

		if ( ! $decoded['ok'] ) {
			$fixed = SerializedValue::repair_string_lengths( $content );
			if ( null === $fixed || $fixed === $content ) {
				return $fail;
			}
			$decoded  = SerializedValue::decode( $fixed );
			$repaired = true;
		}

		if ( ! $decoded['ok'] || ! is_array( $decoded['value'] ) ) {
			return $fail;
		}

		$rows = array();
		foreach ( $decoded['value'] as $row ) {
			if ( ! is_array( $row ) ) {
				return $fail;
			}
			$rows[] = $row;
		}

		return array(
			'ok'       => true,
			'rows'     => $rows,
			'repaired' => $repaired,
		);
	}

	/**
	 * One stored row as cells, one per column, plus what had to be done to
	 * get there. Visualizer pads a short row with nulls
	 * (`_normalizeData()`), so a missing value is an empty cell; values past
	 * the last series are never shown by Visualizer and are counted, not
	 * imported.
	 *
	 * @param array<int|string,mixed>                $row
	 * @param list<array{source_type:string}>         $columns
	 * @return array{cells:string[], structured:int, extra:int, unslashed:int, nonfinite:int}
	 */
	public static function cells( array $row, array $columns ): array {
		$values = array_values( $row );
		$out    = array(
			'cells'      => array(),
			'structured' => 0,
			'extra'      => max( 0, count( $values ) - count( $columns ) ),
			'unslashed'  => 0,
			'nonfinite'  => 0,
		);

		foreach ( $columns as $index => $column ) {
			$value = $values[ $index ] ?? null;

			if ( null === $value ) {
				$out['cells'][] = '';
			} elseif ( is_bool( $value ) ) {
				$out['cells'][] = $value ? 'true' : 'false';
			} elseif ( is_int( $value ) ) {
				$out['cells'][] = (string) $value;
			} elseif ( is_float( $value ) ) {
				if ( ! is_finite( $value ) ) {
					++$out['nonfinite'];
					$out['cells'][] = '';
				} else {
					$out['cells'][] = self::plain_number( $value );
				}
			} elseif ( is_string( $value ) ) {
				$shown = stripslashes( $value );
				if ( $shown !== $value ) {
					++$out['unslashed'];
				}
				$out['cells'][] = $shown;
			} elseif ( 'timeofday' === $column['source_type'] && self::is_time_tuple( $value ) ) {
				$out['cells'][] = sprintf( '%02d:%02d:%02d', (int) $value[0], (int) $value[1], (int) $value[2] );
			} else {
				++$out['structured'];
				$out['cells'][] = '';
			}
		}

		return $out;
	}

	/**
	 * A float as a plain decimal string with every digit PHP's shortest
	 * round-trip form carries (the `serialize_precision = -1` form Visualizer
	 * wrote) -- never exponent notation, which this plugin's Number type
	 * does not read, and never a rounded 14-digit `(string)` cast.
	 */
	public static function plain_number( float $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the shortest round-trip float repr, not JSON output; wp_json_encode() adds nothing for a float.
		$repr = (string) json_encode( $value );

		if ( 1 === preg_match( '/^(-?)(\d+)(?:\.(\d+))?[eE]([+-]?\d+)$/', $repr, $m ) ) {
			$sign   = $m[1];
			$digits = $m[2] . $m[3];
			$point  = strlen( $m[2] ) + (int) $m[4];
			$digits = ltrim( $digits, '0' );
			$point -= strlen( $m[2] . $m[3] ) - strlen( $digits );
			$length = strlen( $digits );
			if ( '' === $digits ) {
				return '0';
			}
			if ( $point <= 0 ) {
				$repr = '0.' . str_repeat( '0', -$point ) . $digits;
			} elseif ( $point >= $length ) {
				$repr = $digits . str_repeat( '0', $point - $length );
			} else {
				$repr = substr( $digits, 0, $point ) . '.' . substr( $digits, $point );
			}
			$repr = $sign . $repr;
		}

		if ( false !== strpos( $repr, '.' ) ) {
			$repr = rtrim( rtrim( $repr, '0' ), '.' );
		}

		return '-0' === $repr ? '0' : $repr;
	}

	/**
	 * The mapped column set and everything the preview and the import
	 * report about the TABLE: column rows, settings, notes and the named
	 * not-migrated list. The chart is the Pro add-on's to map.
	 *
	 * @param array<string,mixed>                                                     $def
	 * @param list<array{label:string,source_type:string,candidate:string,demoted:string}> $columns
	 * @param array<int,bool>                                                         $contradicted Column index => a value did not fit its candidate.
	 * @param array<string,int>                                                       $stats
	 * @return array{columns:ColumnSet, column_rows:list<array<string,mixed>>, settings:array<string,mixed>, notes:string[], not_migrated:array<string,string>}
	 */
	public static function map( array $def, array $columns, array $contradicted, string $date_order, array $stats ): array {
		$defs      = array();
		$rows      = array();
		$notes     = array();
		$has_dates = false;
		$settings  = self::map_settings( $def );
		$sortable  = ! ( isset( $settings['sortable'] ) && false === $settings['sortable'] );
		unset( $settings['sortable'] );

		foreach ( $columns as $index => $column ) {
			$type = $column['candidate'];
			$note = $column['demoted'];

			if ( ColumnType::TEXT !== $type && ! empty( $contradicted[ $index ] ) ) {
				$note = sprintf(
					/* translators: 1: column name, 2: the type it was declared as. */
					__( 'Column "%1$s" is a %2$s series in Visualizer, but not every stored value is one, so it was imported as plain text. Nothing was changed or dropped; set its type in the Columns tab once the values are cleaned up.', '404ops-data-tables' ),
					$column['label'],
					$column['source_type']
				);
				$type = ColumnType::TEXT;
			}

			if ( ColumnType::DATE === $type ) {
				$has_dates = true;
			}

			if ( '' !== $note ) {
				$notes[] = $note;
			}

			$defs[] = new ColumnDef( 'c' . ( $index + 1 ), $column['label'], $type, 'USD', true, $sortable );
			$rows[] = array(
				'source'      => $column['label'],
				'source_type' => $column['source_type'],
				'target_type' => $type,
				'key'         => 'c' . ( $index + 1 ),
			);
		}

		$settings['date_order'] = $has_dates ? $date_order : 'mdy';

		return array(
			'columns'      => new ColumnSet( $defs ),
			'column_rows'  => $rows,
			'settings'     => $settings,
			'notes'        => array_merge( $notes, self::data_notes( $def, $stats ) ),
			'not_migrated' => self::not_migrated( $def ),
		);
	}

	/**
	 * The table display settings with a provable equivalent, from a
	 * DataTables-library table only (the other libraries draw charts, and
	 * their settings are the chart's): pagination on with a page length →
	 * that page size; "Disable Sort" → columns not sortable. Absent keys
	 * keep this plugin's defaults.
	 *
	 * @param array<string,mixed> $def
	 * @return array<string,mixed>
	 */
	public static function map_settings( array $def ): array {
		$out = array();

		if ( self::LIBRARY_DATATABLE !== $def['library'] ) {
			return $out;
		}

		$settings = is_array( $def['settings'] ) ? $def['settings'] : array();

		if ( isset( $settings['paging_bool'] ) && 'true' === $settings['paging_bool'] ) {
			$length = isset( $settings['pageLength_int'] ) && is_numeric( $settings['pageLength_int'] ) ? (int) $settings['pageLength_int'] : 10;
			if ( $length >= 1 && $length <= 1000 ) {
				$out['page_size'] = $length;
			}
		}

		if ( isset( $settings['ordering_bool'] ) && 'false' === $settings['ordering_bool'] ) {
			$out['sortable'] = false;
		}

		return $out;
	}

	/**
	 * Per-chart facts the preview and import report: what the reader had to
	 * do to the stored values, and where the data came from.
	 *
	 * @param array<string,mixed> $def
	 * @param array<string,int>   $stats
	 * @return string[]
	 */
	private static function data_notes( array $def, array $stats ): array {
		$notes = array();

		if ( '' !== $def['remote'] ) {
			$notes[] = sprintf(
				/* translators: %s: the kind of remote source, e.g. "a database query". */
				__( 'Visualizer filled this chart from %s. Only the data it stored at its last refresh is imported -- the source itself is NOT carried over, and this plugin does not fetch it. To keep the table current, set up the equivalent source here (URL import, JSON import or the database connector) yourself.', '404ops-data-tables' ),
				$def['remote']
			);
		}

		if ( $def['sample_data'] ) {
			$notes[] = __( 'This chart still holds Visualizer\'s built-in sample data (no data was ever uploaded to it). It imports exactly as stored.', '404ops-data-tables' );
		}

		if ( ! empty( $stats['repaired'] ) ) {
			$notes[] = __( 'Some stored text values had length markers that disagree with their content (WordPress alters post content on save). They were recounted exactly as Visualizer\'s own reader does before showing the chart.', '404ops-data-tables' );
		}

		if ( ! empty( $stats['unslashed'] ) ) {
			$notes[] = sprintf(
				/* translators: %d: number of cells. */
				__( '%d text value(s) contain backslashes that Visualizer removes when it shows the chart; they were imported as shown.', '404ops-data-tables' ),
				(int) $stats['unslashed']
			);
		}

		if ( ! empty( $stats['structured'] ) ) {
			$notes[] = sprintf(
				/* translators: %d: number of cells. */
				__( '%d stored value(s) were structured data rather than a single value and were imported as empty cells.', '404ops-data-tables' ),
				(int) $stats['structured']
			);
		}

		if ( ! empty( $stats['nonfinite'] ) ) {
			$notes[] = sprintf(
				/* translators: %d: number of cells. */
				__( '%d stored number(s) were not finite (infinity or NaN) and were imported as empty cells.', '404ops-data-tables' ),
				(int) $stats['nonfinite']
			);
		}

		if ( ! empty( $stats['extra'] ) ) {
			$notes[] = sprintf(
				/* translators: %d: number of values. */
				__( '%d stored value(s) sit beyond the chart\'s last column; Visualizer never shows them, so they were not imported.', '404ops-data-tables' ),
				(int) $stats['extra']
			);
		}

		if ( ! $def['settings_valid'] ) {
			$notes[] = __( 'This chart\'s settings could not be read safely, so none of them carry over; the data is unaffected.', '404ops-data-tables' );
		}

		return $notes;
	}

	/**
	 * What does not migrate from this table, by name, when it is used.
	 *
	 * @param array<string,mixed> $def
	 * @return array<string,string>
	 */
	public static function not_migrated( array $def ): array {
		$settings = is_array( $def['settings'] ) ? $def['settings'] : array();
		$out      = array();

		if ( '' !== $def['remote'] ) {
			$out[ __( 'Remote data source', '404ops-data-tables' ) ] = __( 'The URL, endpoint or query is not copied and is never fetched from here: the import is a snapshot.', '404ops-data-tables' );
		}

		if ( ! empty( $settings['customcss'] ) ) {
			$out[ __( 'Custom CSS', '404ops-data-tables' ) ] = __( 'Per-chart colours and fonts set in Visualizer\'s custom CSS section are not imported; style the table here instead.', '404ops-data-tables' );
		}

		if ( ! empty( $settings['actions'] ) ) {
			$out[ __( 'Front-end action buttons', '404ops-data-tables' ) ] = __( 'Visualizer\'s print/copy/download buttons are not recreated; this plugin\'s own export options are set per table.', '404ops-data-tables' );
		}

		if ( self::LIBRARY_DATATABLE === $def['library'] ) {
			foreach ( array( 'fixedHeader_bool', 'responsive_bool', 'scrollX', 'scrollY_int', 'pagingType' ) as $key ) {
				if ( isset( $settings[ $key ] ) && '' !== $settings[ $key ] && 'false' !== $settings[ $key ] ) {
					$out[ __( 'DataTables layout options', '404ops-data-tables' ) ] = __( 'Fixed header, responsive mode, scrolling and the pager style are DataTables options with no stored equivalent here; this plugin\'s own responsive layout applies.', '404ops-data-tables' );
					break;
				}
			}
		}

		if ( ! empty( $def['oversized_meta'] ) ) {
			$out[ __( 'Oversized settings', '404ops-data-tables' ) ] = __( 'A stored Visualizer setting was larger than this importer reads and was skipped.', '404ops-data-tables' );
		}

		return $out;
	}

	/**
	 * The features no stored value reveals, listed once on the screen.
	 *
	 * @return array<string,string>
	 */
	public static function always_unmapped(): array {
		return array(
			__( 'Visualizer Pro permissions', '404ops-data-tables' ) => __( 'Visualizer Pro can limit who sees or edits a chart; that is stored by the Pro add-on, not in the chart. An imported table is visible wherever it is embedded -- review it before publishing.', '404ops-data-tables' ),
			__( 'Scheduled refreshes', '404ops-data-tables' ) => __( 'Remote sources are imported as a snapshot; Visualizer\'s refresh schedule is not carried over.', '404ops-data-tables' ),
			__( 'Visualizer Pro data filters and editing', '404ops-data-tables' ) => __( 'Front-end editing and Pro data filters belong to Visualizer Pro and are not imported.', '404ops-data-tables' ),
		);
	}

	/** @param mixed $value */
	private static function is_time_tuple( $value ): bool {
		if ( ! is_array( $value ) || count( $value ) < 3 ) {
			return false;
		}
		$values = array_values( $value );
		foreach ( array( 0, 1, 2 ) as $i ) {
			if ( ! is_int( $values[ $i ] ) && ! ( is_string( $values[ $i ] ) && ctype_digit( $values[ $i ] ) ) ) {
				return false;
			}
		}
		return (int) $values[0] < 24 && (int) $values[1] < 60 && (int) $values[2] < 60;
	}

	private static function flag( string $value ): bool {
		return in_array( strtolower( $value ), array( '1', 'true', 'yes' ), true );
	}
}
