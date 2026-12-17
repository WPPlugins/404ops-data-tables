<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Support\Settings;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\PageLength;

defined( 'ABSPATH' ) || exit;

/**
 * Pure translation from one `WpDataTableSource::load()` snapshot into the
 * shape `Import\WpDataTableImporter` feeds to the existing `Importer` -- a
 * mapped `ColumnSet`, table settings, and human notes naming everything that
 * did and did not carry across.
 *
 * Same rule as `TablePressMapper`: no WordPress I/O here, so every mapping
 * decision is unit-testable against a literal. `__()` is the one
 * WordPress-shaped call, stubbed in unit tests via Brain Monkey.
 *
 * THE HONESTY CONTRACT this class implements (the estate's dt#23 wording:
 * "mapped ONLY where semantics are provably identical -- otherwise named as
 * not-migrated, never approximated silently"):
 * - wpDataTables' closed `column_type` enum (from their own activation
 *   schema) maps exactly onto this plugin's eight types where a real
 *   equivalent exists, and ONLY there. 'datetime' has NO equivalent here
 *   (this plugin's date type is date-only) and is imported as text WITH A
 *   NAMED NOTE, never as date. 'formula' columns are SKIPPED and named --
 *   their expression language is wpDataTables' own, its results are not
 *   stored anywhere this importer can read, and pretending a formula's last
 *   rendered output is data would be the silent approximation this class
 *   exists to prevent. 'autodetect' is resolved from real sample values via
 *   this plugin's own `TypeDetector`, the same detector the CSV import uses.
 * - Every wpDataTables-only column and table feature (conditional
 *   formatting, decorations, per-device visibility, default sort, sum rows,
 *   charts, server-side processing, the editing engine, {var} placeholders)
 *   is reported per table when actually used, and once globally via
 *   `always_unmapped()` -- never guessed at.
 *
 * @since 2.3.0
 */
final class WpDataTableMapper {

	/** wpDataTables' fixed visitor length menu (aLengthMenu); 0 = their "All" (-1). */
	public const LENGTH_MENU = array( 1, 5, 10, 25, 50, 100, 0 );

	/**
	 * wpDataTables column_type => this plugin's ColumnType. Exactly the
	 * members of their enum (minus 'autodetect'/'formula', handled
	 * separately) for which an identical sort/filter/display semantic exists
	 * here: int/float sort numerically and filter by range here as there;
	 * link/email/image render and validate the same way.
	 */
	public const TYPE_MAP = array(
		'string' => 'text',
		'int'    => 'number',
		'float'  => 'number',
		'date'   => 'date',
		'time'   => 'time',
		'link'   => 'url',
		'email'  => 'email',
		'image'  => 'image',
	);

	/**
	 * wpDataTables filter_type => this plugin's filter control. 'null_str'
	 * (their "no filter") is represented by null, meaning "filterable off".
	 * 'checkbox' has no checkbox filter here; the closest control this
	 * plugin has is a text filter, and that substitution is deliberately
	 * visible in this table -- which the dry-run screen renders verbatim --
	 * rather than silent.
	 */
	public const FILTER_MAP = array(
		'null_str'       => null,
		'text'           => 'text',
		'number'         => 'range',
		'number-range'   => 'range',
		'date-range'     => 'range',
		'datetime-range' => 'range',
		'time-range'     => 'range',
		'select'         => 'select',
		'checkbox'       => 'text',
	);

	/**
	 * The one mapped filter value that needs a numeric-type check before it
	 * is used -- separated from FILTER_MAP's keys because the map's VALUES
	 * are already this plugin's filter names.
	 */
	private const IS_RANGE = 'range';

	/**
	 * @param array<string,mixed>          $def     Normalized shape from WpDataTableSource::load().
	 * @param array<string,string[]>       $samples orig_header => sample cell values, used to resolve 'autodetect' columns through this plugin's own TypeDetector.
	 * @param string                       $date_order Date order derived from wpDataTables' global wdtDateFormat option by the importer.
	 * @return array{
	 *     columns: ColumnSet,
	 *     skipped: array<int,array{header:string,reason:string}>,
	 *     column_notes: string[],
	 *     settings: array<string,mixed>,
	 *     sortable_all_false: bool,
	 *     not_migrated: array<string,string>,
	 *     notes: string[]
	 * }
	 */
	public static function map( array $def, array $samples, string $date_order ): array {
		$columns      = array();
		$skipped      = array();
		$column_notes = array();
		$not_migrated = array();
		$group_keys   = array();
		$seq          = 0;
		$seen_headers = array();
		$duplicates   = array();
		$flags        = array(
			'formatting'    => 0,
			'decorated'     => 0,
			'device_hiding' => 0,
			'sum'           => 0,
			'default_sort'  => 0,
			'id_column'     => 0,
			'values'        => 0,
		);

		foreach ( $def['columns'] as $col ) {
			$header = '' !== $col['orig_header'] ? $col['orig_header'] : $col['display_header'];

			if ( isset( $seen_headers[ $header ] ) ) {
				$duplicates[] = $header;
			}
			$seen_headers[ $header ] = true;

			if ( '' !== $col['formatting_rules'] ) {
				++$flags['formatting'];
			}
			if ( '' !== $col['css_class'] || '' !== $col['text_before'] || '' !== $col['text_after'] || '' !== $col['width'] ) {
				++$flags['decorated'];
			}
			if ( $col['hide_on_phones'] || $col['hide_on_tablets'] ) {
				++$flags['device_hiding'];
			}
			if ( $col['sum_column'] ) {
				++$flags['sum'];
			}
			if ( $col['sort_column'] ) {
				++$flags['default_sort'];
			}
			if ( $col['id_column'] ) {
				++$flags['id_column'];
			}
			if ( '' !== $col['possible_values'] || '' !== $col['default_value'] ) {
				++$flags['values'];
			}

			// Formula columns: skipped and NAMED, never approximated. Their
			// values are computed at render time by wpDataTables' own
			// expression engine and are not stored in any form this importer
			// can honestly read.
			if ( 'formula' === $col['column_type'] || '' !== $col['calc_formula'] ) {
				$skipped[] = array(
					'header' => $header,
					'reason' => __( 'a formula column; wpDataTables computes its values at render time and they are not stored anywhere readable, so neither the formula nor its values can carry across', '404ops-data-tables' ),
				);
				continue;
			}

			++$seq;
			$mapped    = self::map_column( $col, $header, isset( $samples[ $header ] ) ? $samples[ $header ] : array(), $seq, $column_notes );
			$columns[] = $mapped;

			if ( $col['group_column'] ) {
				$group_keys[] = $mapped->key();
			}
		}

		$mapped_settings    = self::map_settings( $def, $group_keys, $date_order, $not_migrated );
		$settings           = $mapped_settings['settings'];
		$sortable_all_false = $mapped_settings['sortable_all_false'];

		$notes = $column_notes;

		if ( array() !== $skipped ) {
			$notes[] = sprintf(
				/* translators: %s: comma-separated column names. */
				__( '%s: skipped because wpDataTables formula columns cannot be migrated. The remaining columns were imported.', '404ops-data-tables' ),
				implode(
					', ',
					array_map(
						static function ( array $s ): string {
							return $s['header'];
						},
						$skipped
					)
				)
			);
		}

		if ( array() !== $duplicates ) {
			$notes[] = sprintf(
				/* translators: %s: comma-separated column names. */
				__( 'These column name(s) appeared more than once in the source: %s. Each occurrence became its own column, but cell values are matched by name, so the later column\'s value is shown under both.', '404ops-data-tables' ),
				implode( ', ', array_unique( $duplicates ) )
			);
		}

		if ( $flags['formatting'] > 0 ) {
			$not_migrated[ __( 'Conditional formatting', '404ops-data-tables' ) ] = sprintf(
				/* translators: %d: number of columns with rules. */
				__( '%d column(s) carried conditional-formatting rules; there is no rule-based cell styling here.', '404ops-data-tables' ),
				$flags['formatting']
			);
		}
		if ( $flags['decorated'] > 0 ) {
			$not_migrated[ __( 'Column styling', '404ops-data-tables' ) ] = sprintf(
				/* translators: %d: number of columns. */
				__( '%d column(s) had a custom width, CSS class or text before/after; none of those decorations exist here.', '404ops-data-tables' ),
				$flags['decorated']
			);
		}
		if ( $flags['device_hiding'] > 0 ) {
			$not_migrated[ __( 'Per-device column visibility', '404ops-data-tables' ) ] = sprintf(
				/* translators: %d: number of columns. */
				__( '%d column(s) were hidden on phones or tablets; this plugin\'s responsive mode decides collapsing itself, per column priority.', '404ops-data-tables' ),
				$flags['device_hiding']
			);
		}
		if ( $flags['sum'] > 0 ) {
			$not_migrated[ __( 'Totals row', '404ops-data-tables' ) ] = __( 'The source showed a column total in the table footer; footer totals are not rendered here.', '404ops-data-tables' );
		}
		if ( $flags['default_sort'] > 0 ) {
			$not_migrated[ __( 'Default sort', '404ops-data-tables' ) ] = __( 'The table opened pre-sorted by a specific column; there is no default-sort setting here, so the table opens in source order.', '404ops-data-tables' );
		}
		if ( $flags['id_column'] > 0 ) {
			$not_migrated[ __( 'ID column', '404ops-data-tables' ) ] = __( 'The source marked one column as its row identity for editing; row identity here is internal and needs no marked column.', '404ops-data-tables' );
		}
		if ( $flags['values'] > 0 ) {
			$not_migrated[ __( 'Possible/default values', '404ops-data-tables' ) ] = __( 'Editor dropdown value lists and defaults are editing-engine configuration, which does not carry across (editing here is configured per table after import).', '404ops-data-tables' );
		}
		if ( ( '' !== $def['chart'] && 'none' !== $def['chart'] ) || '' !== $def['chart_title'] ) {
			$not_migrated[ __( 'Legacy per-table chart setting', '404ops-data-tables' ) ] = __( 'The table row carries the old one-line chart setting (a bare bar/column/line/pie/area strip stored on the table itself, not a chart-wizard chart). It is named here and does not become a chart; the chart wizard\'s own charts migrate through the chart migration section below the table list.', '404ops-data-tables' );
		}
		if ( $def['editable'] || $def['inline_editing'] || ( isset( $def['editor_roles'] ) && '' !== (string) $def['editor_roles'] ) ) {
			$not_migrated[ __( 'Editing configuration', '404ops-data-tables' ) ] = __( 'The source table was editable (roles, inline editing or row ownership); editing here is disabled by default and configured per table after import.', '404ops-data-tables' );
		}
		if ( $def['server_side'] ) {
			$not_migrated[ __( 'Server-side processing', '404ops-data-tables' ) ] = __( 'The source rendered via wpDataTables\' server-side processing; rendering here is this plugin\'s own and needs no such flag. No action needed, listed so the difference is visible.', '404ops-data-tables' );
		}

		return array(
			'columns'            => new ColumnSet( $columns ),
			'skipped'            => $skipped,
			'column_notes'       => $column_notes,
			'settings'           => $settings,
			'sortable_all_false' => $sortable_all_false,
			'not_migrated'       => $not_migrated,
			'notes'              => $notes,
		);
	}

	/**
	 * One column definition. `filter_type` is only honoured where it is
	 * meaningful for the mapped type: a range filter on a column that became
	 * plain text (the datetime case) would be a control that cannot work, so
	 * it degrades to the text filter that column actually supports.
	 *
	 * @param array<string,mixed> $col
	 * @param string[]            $sample
	 * @param string[]            $column_notes
	 * @return ColumnDef
	 */
	private static function map_column( array $col, string $header, array $sample, int $seq, array &$column_notes ): ColumnDef {
		$wdt_type = $col['column_type'];
		$type     = self::TYPE_MAP[ $wdt_type ] ?? null;
		// The name a person reading the notes knows the column by: their
		// display header first, the source header as fallback.
		$label = '' !== trim( $col['display_header'] ) ? $col['display_header'] : ( '' !== $header ? $header : sprintf( 'Column %d', $seq ) );

		if ( null === $type ) {
			if ( 'autodetect' === $wdt_type || '' === $wdt_type ) {
				$detected = TypeDetector::detect( $sample );
				$type     = $detected['type'];
			} elseif ( 'datetime' === $wdt_type ) {
				$type           = ColumnType::TEXT;
				$column_notes[] = sprintf(
					/* translators: %s: column name. */
					__( 'Column "%s" is a date-and-time column. There is no date-and-time type here, so it was imported as plain text and will not sort chronologically.', '404ops-data-tables' ),
					$label
				);
			} else {
				$type           = ColumnType::TEXT;
				$column_notes[] = sprintf(
					/* translators: 1: column name, 2: source type string. */
					__( 'Column "%1$s" had unsupported source type "%2$s" and was imported as plain text.', '404ops-data-tables' ),
					$label,
					$wdt_type
				);
			}
		}

		$filter     = 'auto';
		$filterable = true;
		if ( array_key_exists( $col['filter_type'], self::FILTER_MAP ) ) {
			$mapped_filter = self::FILTER_MAP[ $col['filter_type'] ];
			if ( null === $mapped_filter ) {
				$filterable = false;
			} elseif ( self::IS_RANGE === $mapped_filter && ! ColumnType::is_numeric( $type ) ) {
				// A range control only works on columns this plugin treats as
				// numeric; on the datetime-as-text case, keep the control
				// that column can actually use.
				$filter = 'text';
			} else {
				$filter = $mapped_filter;
			}
		}

		return new ColumnDef(
			'c' . $seq,
			$label,
			$type,
			'USD',
			$col['visible'],
			true,
			$filterable,
			$filter
		);
	}

	/**
	 * Table-level settings. Only true equivalents move; everything else is
	 * named in $not_migrated by the caller's flag block or `always_unmapped()`.
	 *
	 * @param array<string,mixed> $def
	 * @param string[]            $group_keys Column keys flagged group_column in the source, in column order.
	 * @param string              $date_order Date order derived from wpDataTables' global date format.
	 * @param array<string,string> $not_migrated
	 * @return array{settings: array<string,mixed>, sortable_all_false: bool}
	 */
	private static function map_settings( array $def, array $group_keys, string $date_order, array &$not_migrated ): array {
		$settings           = Settings::table_defaults();
		$sortable_all_false = false;

		if ( ! $def['filtering'] ) {
			$settings['global_search'] = false;
		}

		$length     = (int) $def['display_length'];
		$pagination = ! array_key_exists( 'pagination', $def ) || (bool) $def['pagination'];
		if ( $length > 0 && $pagination ) {
			$settings['page_size'] = $length;
		} else {
			// 0 and -1 both mean "all rows on one page" in wpDataTables
			// (their fillFromData() disables pagination for anything != >0),
			// and so does their advanced `pagination` switch turned off;
			// page_size 0 is this plugin's "no pagination".
			$settings['page_size'] = 0;
		}

		// Their visitor length menu (dt#29): with pagination on and a
		// non-zero length (-1 keeps the menu, with All selected), the
		// `showRowsPerPage` switch draws DataTables' "Show N entries" over
		// their fixed aLengthMenu -- 1, 5, 10, 25, 50, 100, All
		// (WPDataTable::getJsonDescription()). The same menu, here.
		if ( $pagination && 0 !== $length && ( ! array_key_exists( 'rows_per_page', $def ) || (bool) $def['rows_per_page'] ) ) {
			$settings[ PageLength::SETTING ]       = true;
			$settings[ PageLength::SIZES_SETTING ] = PageLength::sizes( self::LENGTH_MENU );
		}

		if ( ! $def['sorting'] ) {
			$sortable_all_false = true;
		}

		if ( $def['scrollable'] ) {
			$settings['responsive'] = 'scroll';
		} elseif ( ! $def['responsive'] ) {
			$not_migrated[ __( 'Non-responsive layout', '404ops-data-tables' ) ] = __( 'The source table was fixed-width (no responsive collapsing); this plugin\'s responsive mode has no "off" -- the default priority mode was kept.', '404ops-data-tables' );
		}

		$exports                = array(
			'csv'   => $def['tools'],
			'copy'  => $def['tools'],
			'print' => $def['tools'],
		);
		$settings['exports']    = $exports;
		$settings['date_order'] = $date_order;
		if ( $def['tools'] ) {
			$not_migrated[ __( 'Table tools buttons', '404ops-data-tables' ) ] = __( 'wpDataTables\' button bar (copy/print/CSV/Excel/PDF) was mapped onto the export buttons this plugin has (CSV, copy, print); the Excel and PDF buttons have no equivalent here.', '404ops-data-tables' );
		}

		// Row grouping: wpDataTables marks the single column to group by with
		// group_column=1; this plugin's group_by holds a column key. A true
		// equivalent when exactly one column is marked.
		if ( 1 === count( $group_keys ) ) {
			$settings['group_by'] = $group_keys[0];
		} elseif ( count( $group_keys ) > 1 ) {
			$not_migrated[ __( 'Row grouping', '404ops-data-tables' ) ] = __( 'More than one column was flagged for grouping in the source; grouping here takes a single column, so it was left unset.', '404ops-data-tables' );
		}

		return array(
			'settings'           => $settings,
			'sortable_all_false' => $sortable_all_false,
		);
	}

	/**
	 * The fixed list of wpDataTables features this importer deliberately does
	 * not translate, with a one-line reason each. Static and shown once,
	 * alongside per-table notes, rather than repeated for every table --
	 * same shape as `TablePressMapper::always_unmapped()`.
	 *
	 * @return array<string,string>
	 */
	public static function always_unmapped(): array {
		return array(
			__( 'Formula columns', '404ops-data-tables' )  => __( 'wpDataTables\' formula language (with its own column references) has no provably identical equivalent here; formula columns are skipped and named per table, never approximated with stale values.', '404ops-data-tables' ),
			__( 'Conditional formatting', '404ops-data-tables' ) => __( 'Rule-based cell colors and highlighting are not migrated; styling here comes from the table preset.', '404ops-data-tables' ),
			__( 'Charts (needs the Pro add-on)', '404ops-data-tables' ) => __( 'Chart-wizard charts (wp_wpdatacharts) migrate into this plugin\'s own chart system through the Pro add-on\'s preview-first chart section, shown below the table list when 404ops-data-tables-pro is active and licensed. What never carries across, there or here: chart-level filters and interactivity, graphical-format parity (exact dimensions, colors beyond the mapped ones, zoom), live-updating charts, and anything the source plugin renders with its premium engines (Highcharts/Highcharts Stock/ApexCharts). The legacy per-table chart setting is named per table and does not become a chart.', '404ops-data-tables' ),
			__( 'Advanced editing', '404ops-data-tables' ) => __( 'Editor roles, inline editing, popover tools, "edit only own rows" and user-ID columns are editing-engine configuration; editing here is configured per table after import and is off by default.', '404ops-data-tables' ),
			__( '{var1}/{var2}/{var3} placeholders', '404ops-data-tables' ) => __( 'Placeholder macros are substituted by wpDataTables at render time from request variables; an importer cannot replay them, and tables whose query uses one are listed as not importable.', '404ops-data-tables' ),
			__( 'Server-side processing', '404ops-data-tables' ) => __( 'A rendering strategy of the source plugin, not a property of the data; rendering here always handles paging its own way.', '404ops-data-tables' ),
			__( 'Table title above the table', '404ops-data-tables' ) => __( 'wpDataTables can print the table title above the rendered table; table names here are admin-side only.', '404ops-data-tables' ),
			__( 'Filter form / advanced filters', '404ops-data-tables' ) => __( 'The configurable filter FORM (filtering_form) is a wpDataTables-specific widget; filtering here is the per-column controls this plugin renders.', '404ops-data-tables' ),
			__( 'Auto-refresh', '404ops-data-tables' )     => __( 'Timed front-end auto-refresh does not exist here.', '404ops-data-tables' ),
			__( 'Fixed columns / fixed layout / word wrap', '404ops-data-tables' ) => __( 'Scroll-locked columns and layout pinning are wpDataTables rendering features with no equivalent here.', '404ops-data-tables' ),
			__( 'Custom JS/CSS', '404ops-data-tables' )    => __( 'Never imported or executed -- arbitrary JavaScript attached to a table is a security decision this importer will not make silently.', '404ops-data-tables' ),
		);
	}
}
