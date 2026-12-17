<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Support\Settings;
use Ops404DataTables\Table\CellSpans;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * Pure translation from one `NinjaTablesSource::load()` definition (plus the
 * facts the importer's validation pass gathered from its rows) into the
 * shape `Import\NinjaTablesImporter` feeds to the existing `Importer`: a
 * mapped `ColumnSet`, table settings, the visitor-visible row window, and
 * human notes naming everything that did and did not carry across.
 *
 * Same rule as `TablePressMapper` and `WpDataTableMapper`: no WordPress I/O
 * here, so every decision is unit-testable against a literal. `__()`/`_n()`
 * are the only WordPress-shaped calls (stubbed in unit tests via Brain
 * Monkey).
 *
 * THE HONESTY CONTRACT (dt#23's wording, which this importer inherits:
 * "mapped ONLY where semantics are provably identical -- otherwise named as
 * not-migrated, never approximated silently"):
 *
 * - COLUMN TYPES ARE MAPPED CONSERVATIVELY, AGAINST THE DATA. Ninja Tables'
 *   `data_type` is a presentation hint its own renderer applies to whatever
 *   string the cell holds -- a "Numeric Value" column can hold "N/A", a
 *   "Date Field" can hold "TBC" -- while this plugin's types drive sort keys
 *   and filters that would silently mangle such values. So `plan()` names a
 *   CANDIDATE type per column, the importer checks EVERY stored value
 *   against it (`TypeCaster::is_valid_value()`, the same check the editor
 *   applies), and `map()` keeps the candidate only when no value
 *   contradicted it. Anything else imports as text with a named note. Text,
 *   text area, HTML and selection columns are text here by construction.
 * - A NUMBER COLUMN with a non-"." decimal separator is text: this plugin's
 *   number type reads "," as thousands grouping, so "1,5" would sort as 15.
 * - A DATE COLUMN is a date only when its Ninja `dateFormat` resolves to one
 *   of this plugin's day/month/year orders (`date_order_for()`), has no time
 *   part (`showTime`), and agrees with the table's single date order -- the
 *   first date column decides it; a later one in the other order is text.
 * - HIDDEN MEANS HIDDEN: a column Ninja hides on every device
 *   (`breakpoints = hidden`) is hidden here; per-device hiding has no
 *   equivalent and is named. Rows outside Ninja's visitor window
 *   (`skip_rows`/`limit_rows`) are carried as rows hidden from visitors
 *   (`Table\HiddenRows`), never made visible by an import.
 * - Everything Ninja-only is reported per table when actually used, and once
 *   globally via `always_unmapped()` -- never guessed at.
 * - MERGED CELLS (dt#29) are preserved where Ninja's own renderer draws them
 *   (`scan_values()`): a `#colspan#` cell in a FooTable-engine table merges
 *   into the nearest real cell on its left, exactly as their
 *   `table-inner-html.php` lays a row out right to left. The DataTables
 *   engine has no merge handling anywhere in its renderer, so there the
 *   marker is the text its visitors saw, and stays text.
 *
 * @since 3.17.0
 */
final class NinjaTablesMapper {

	/** Ninja data_type values that are text here by construction. */
	private const TEXT_TYPES = array( 'text', 'textarea', 'html', 'selection' );

	/**
	 * Ninja data_type => the candidate type this plugin checks every stored
	 * value against. `button` (Ninja's "Button/Link") is a link when its
	 * values are all plain URLs.
	 */
	private const CANDIDATE_TYPES = array(
		'number' => ColumnType::NUMBER,
		'date'   => ColumnType::DATE,
		'image'  => ColumnType::IMAGE,
		'button' => ColumnType::URL,
	);

	/** Ninja's own fallback when a date column has no dateFormat (their ColumnHelper). */
	public const DEFAULT_DATE_FORMAT = 'MM/DD/YYYY';

	/** Their `DefaultProvider` renders this many rows per page when perPage is unset. */
	private const DEFAULT_PER_PAGE = 20;

	/**
	 * The pre-data half: per-column CANDIDATE types, the table's date order,
	 * the row order Ninja renders in, and the visitor row window.
	 *
	 * @param array<string,mixed> $def Shape from NinjaTablesSource::load().
	 * @return array{
	 *     columns: array<int,array{key:string,label:string,source_type:string,candidate:string,visible:bool,sortable:bool,demoted:string}>,
	 *     date_order: string,
	 *     order: string,
	 *     engine: string,
	 *     window: array{skip:int,limit:int},
	 *     sort_by_column: bool
	 * }
	 */
	public static function plan( array $def ): array {
		$settings       = $def['settings'];
		$global_sorting = ! array_key_exists( 'column_sorting', $settings ) || self::flag( $settings['column_sorting'] );
		$date_order     = '';
		$columns        = array();

		foreach ( $def['columns'] as $index => $col ) {
			$key         = (string) $col['key'];
			$source_type = isset( $col['data_type'] ) && is_scalar( $col['data_type'] ) && '' !== (string) $col['data_type'] ? (string) $col['data_type'] : 'text';
			$candidate   = ColumnType::TEXT;
			$demoted     = '';
			$label       = self::label( $col, $index );

			if ( isset( self::CANDIDATE_TYPES[ $source_type ] ) ) {
				$candidate = self::CANDIDATE_TYPES[ $source_type ];
			} elseif ( ! in_array( $source_type, self::TEXT_TYPES, true ) ) {
				$demoted = sprintf(
					/* translators: 1: column name, 2: Ninja Tables column type. */
					__( 'Column "%1$s" had the Ninja Tables type "%2$s", which has no equivalent here; it was imported as plain text.', '404ops-data-tables' ),
					$label,
					$source_type
				);
			}

			if ( ColumnType::NUMBER === $candidate ) {
				$decimal = isset( $col['decimalSeparator'] ) && is_scalar( $col['decimalSeparator'] ) ? (string) $col['decimalSeparator'] : '.';
				if ( '' !== $decimal && '.' !== $decimal ) {
					$candidate = ColumnType::TEXT;
					$demoted   = sprintf(
						/* translators: 1: column name, 2: decimal separator character. */
						__( 'Column "%1$s" is numeric in Ninja Tables but uses "%2$s" as its decimal separator. Numbers here use "." for decimals and read "," as thousands grouping, so it was imported as plain text to keep every value exact.', '404ops-data-tables' ),
						$label,
						$decimal
					);
				}
			}

			if ( ColumnType::DATE === $candidate ) {
				$format = isset( $col['dateFormat'] ) && is_scalar( $col['dateFormat'] ) && '' !== trim( (string) $col['dateFormat'] ) ? trim( (string) $col['dateFormat'] ) : self::DEFAULT_DATE_FORMAT;
				$order  = self::date_order_for( $format );

				if ( isset( $col['showTime'] ) && 'yes' === $col['showTime'] ) {
					$candidate = ColumnType::TEXT;
					$demoted   = sprintf(
						/* translators: %s: column name. */
						__( 'Column "%s" shows a date and a time. There is no date-and-time type here, so it was imported as plain text and will not sort chronologically.', '404ops-data-tables' ),
						$label
					);
				} elseif ( '' === $order ) {
					$candidate = ColumnType::TEXT;
					$demoted   = sprintf(
						/* translators: 1: column name, 2: Ninja Tables date format. */
						__( 'Column "%1$s" uses the date format "%2$s", which this plugin cannot read exactly (month names, two-digit-year-first or a custom pattern), so it was imported as plain text.', '404ops-data-tables' ),
						$label,
						$format
					);
				} elseif ( 'ymd' !== $order ) {
					// ISO (year-first with dashes) parses the same under
					// either order; day/month order is ONE per table here.
					if ( '' === $date_order ) {
						$date_order = $order;
					} elseif ( $date_order !== $order ) {
						$candidate = ColumnType::TEXT;
						$demoted   = sprintf(
							/* translators: %s: column name. */
							__( 'Column "%s" writes its dates in the other day/month order from an earlier date column. A table here has one date order, so this column was imported as plain text.', '404ops-data-tables' ),
							$label
						);
					}
				}
			}

			$columns[] = array(
				'key'         => $key,
				'label'       => $label,
				'source_type' => $source_type,
				'candidate'   => $candidate,
				'visible'     => ! ( isset( $col['breakpoints'] ) && 'hidden' === $col['breakpoints'] ),
				'sortable'    => $global_sorting && ! ( isset( $col['unsortable'] ) && 'yes' === $col['unsortable'] ),
				'demoted'     => $demoted,
			);
		}

		$sorting_type = isset( $settings['sorting_type'] ) && is_scalar( $settings['sorting_type'] ) ? (string) $settings['sorting_type'] : 'by_created_at';
		$engine       = NinjaTablesSource::engine( $def );

		if ( NinjaTablesSource::ENGINE_DATATABLES === $engine ) {
			// The DataTables engine orders by `__position` whatever the
			// sorting type, descending for "newest first" -- which their
			// renderer (`DataTablesRenderer::legacyRows()`) also assumes
			// when the setting is absent.
			$order = ! isset( $settings['default_sorting'] ) || 'new_first' === $settings['default_sorting'] ? NinjaTablesSource::ORDER_DT_POSITION_DESC : NinjaTablesSource::ORDER_DT_POSITION;
		} elseif ( 'manual_sort' === $sorting_type ) {
			$order = NinjaTablesSource::ORDER_MANUAL;
		} elseif ( isset( $settings['default_sorting'] ) && 'new_first' === $settings['default_sorting'] ) {
			$order = NinjaTablesSource::ORDER_NEW_FIRST;
		} else {
			$order = NinjaTablesSource::ORDER_OLD_FIRST;
		}

		return array(
			'columns'        => $columns,
			'date_order'     => '' !== $date_order ? $date_order : 'mdy',
			'order'          => $order,
			'engine'         => $engine,
			'window'         => array(
				'skip'  => self::int_setting( $settings, 'skip_rows' ),
				'limit' => self::int_setting( $settings, 'limit_rows' ),
			),
			'sort_by_column' => 'by_column' === $sorting_type,
		);
	}

	/**
	 * Resolves a Ninja (moment.js-style) date format to this plugin's date
	 * order, or '' when it cannot be read EXACTLY by `TypeCaster`'s parser:
	 * numeric day, month and a four- or two-digit year, one separator, and
	 * year-first only in the ISO dash shape that parser recognizes.
	 */
	public static function date_order_for( string $format ): string {
		if ( 1 !== preg_match( '#^(M{1,2}|D{1,2}|Y{4}|Y{2})([/.\-])(M{1,2}|D{1,2}|Y{4}|Y{2})\2(M{1,2}|D{1,2}|Y{4}|Y{2})$#', $format, $m ) ) {
			return '';
		}

		$seq = $m[1][0] . $m[3][0] . $m[4][0];

		if ( 'MDY' === $seq ) {
			return 'mdy';
		}
		if ( 'DMY' === $seq ) {
			return 'dmy';
		}
		if ( 'YMD' === $seq && 'YYYY' === $m[1] && '-' === $m[2] ) {
			return 'ymd';
		}

		return '';
	}

	/**
	 * Judges ONE raw item row of the FooTable engine's shared items table:
	 * decodes its JSON `value` and hands the object to `scan_values()`. A
	 * row whose value is not a JSON object is NOT normalized to blanks: `ok`
	 * is false and the importer refuses the whole table, naming the row.
	 *
	 * @param string   $value The item's raw `value` column.
	 * @param string[] $keys  Column keys, in column order.
	 * @return array{ok:bool, cells:string[], structured:string[], colspans:int, literal_colspans:int, spans:array<int,int>, orphans:int, html:int, shortcodes:int}
	 */
	public static function scan_row( string $value, array $keys ): array {
		$trimmed = ltrim( $value );
		$decoded = json_decode( $value, true, 64, JSON_BIGINT_AS_STRING );

		if ( '' === $trimmed || '{' !== $trimmed[0] || ! is_array( $decoded ) ) {
			return self::empty_scan();
		}

		$out   = self::scan_values( $decoded, $keys, true );
		$known = array_flip( $keys );

		foreach ( array_keys( $decoded ) as $name ) {
			if ( ! isset( $known[ (string) $name ] ) && '___id___' !== (string) $name ) {
				++$out['orphans'];
			}
		}

		return $out;
	}

	/**
	 * One DataTables-engine row, from its storage columns (see
	 * `NinjaTablesSource::dt_rows()`) to the values their own
	 * `DynamicRow::mapRowToUserKeys()` hands the renderer: each Ninja column
	 * reads the storage column `NinjaTablesSource::dt_column_name()` names
	 * (absent or NULL is ''), and a value that starts with `[` or `{` AND is
	 * valid JSON is that JSON (how they store an array), anything else the
	 * string itself. A storage column no current column claims -- left behind
	 * by a deleted Ninja column, which their `syncColumns()` never drops -- is
	 * counted as an orphan when it holds anything, and never imported.
	 *
	 * @param array<string,string|null> $columns Storage column => raw value, system columns excluded.
	 * @param string[]                   $keys    Column keys, in column order.
	 * @return array{ok:bool, cells:string[], structured:string[], colspans:int, literal_colspans:int, spans:array<int,int>, orphans:int, html:int, shortcodes:int}
	 */
	public static function dt_row( array $columns, array $keys ): array {
		// MySQL column names are case-insensitive, and so is this lookup.
		$lower   = array_change_key_case( $columns, CASE_LOWER );
		$values  = array();
		$claimed = array();

		foreach ( $keys as $key ) {
			$name             = strtolower( NinjaTablesSource::dt_column_name( $key ) );
			$claimed[ $name ] = true;
			$values[ $key ]   = self::dt_decode( $lower[ $name ] ?? null );
		}

		$out = self::scan_values( $values, $keys, false );

		foreach ( $lower as $column => $value ) {
			if ( ! isset( $claimed[ (string) $column ] ) && null !== $value && '' !== $value ) {
				++$out['orphans'];
			}
		}

		return $out;
	}

	/**
	 * Pairs of column keys that share ONE storage column in a
	 * DataTables-engine table (their sanitizer maps both to the same name,
	 * compared the way MySQL compares column names: case-insensitively).
	 * Such a table's values cannot be told apart, so the importer refuses it
	 * by name rather than guess which column a value belonged to.
	 *
	 * @param string[] $keys
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function dt_collisions( array $keys ): array {
		$seen = array();
		$out  = array();

		foreach ( $keys as $key ) {
			$name = strtolower( NinjaTablesSource::dt_column_name( $key ) );
			if ( isset( $seen[ $name ] ) ) {
				$out[] = array( $seen[ $name ], $key );
				continue;
			}
			$seen[ $name ] = $key;
		}

		return $out;
	}

	/**
	 * Their `mapRowToUserKeys()` value rule.
	 *
	 * @return mixed
	 */
	private static function dt_decode( ?string $raw ) {
		if ( null === $raw ) {
			return '';
		}

		$trimmed = ltrim( $raw );
		if ( '' !== $trimmed && ( '[' === $trimmed[0] || '{' === $trimmed[0] ) ) {
			$decoded = json_decode( $raw, true, 64, JSON_BIGINT_AS_STRING );
			if ( JSON_ERROR_NONE === json_last_error() ) {
				return $decoded;
			}
		}

		return $raw;
	}

	/**
	 * Judges one row's decoded values (keyed by column key): turns each
	 * column's value into the string cell this plugin stores, and reports
	 * what the row carried that does not survive as a plain cell.
	 *
	 * Cell rules, each Ninja's own rendering (`views/public/table-inner-html`)
	 * where one exists: a list of plain values (a multi-select) is joined
	 * with ", "; `true` is "1" and `false`/`null` empty (PHP's echo); any
	 * other structure (a Pro image or button object) has no plain-text form
	 * and is imported blank and COUNTED per column.
	 *
	 * MERGED CELLS (`$merges`, the FooTable engine only): their renderer walks
	 * a row RIGHT TO LEFT, so a `#colspan#` cell (their test: the value,
	 * tags stripped and trimmed, IS the marker) merges into the nearest real
	 * cell on its LEFT and a run of markers widens that same cell. The FIRST
	 * column is never a marker there -- they print its text as it is -- so
	 * neither is it here. Each preserved merge is `spans[ lead column index ]
	 * = width`; the marker cells become empty covered cells (the TablePress
	 * colspan rule, `docs/tablepress-merged-cells.md`). The bound is the
	 * other importers': a merge reaching `CellSpans::MAX_WIDTH` columns stops
	 * there, and every marker past it is FLATTENED (blank, counted in
	 * `colspans`) until the next real cell. Without `$merges` (the DataTables
	 * engine, whose renderer has no merge handling) the marker is the text a
	 * visitor saw: kept verbatim, counted in `literal_colspans`.
	 *
	 * @param array<string|int,mixed> $values Decoded values keyed by column key.
	 * @param string[]                $keys   Column keys, in column order.
	 * @return array{ok:bool, cells:string[], structured:string[], colspans:int, literal_colspans:int, spans:array<int,int>, orphans:int, html:int, shortcodes:int}
	 */
	public static function scan_values( array $values, array $keys, bool $merges ): array {
		$out       = self::empty_scan();
		$out['ok'] = true;
		$lead      = null;
		$widths    = array();

		foreach ( array_values( $keys ) as $index => $key ) {
			$cell = self::cell( $values[ $key ] ?? null );

			if ( null === $cell ) {
				$out['structured'][] = $key;
				$out['cells'][]      = '';
				$lead                = $index;
				$widths[ $index ]    = 1;
				continue;
			}

			if ( '#colspan#' === trim( strip_tags( $cell ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- pure class (no WordPress I/O); a marker test, not output sanitizing.
				if ( ! $merges ) {
					++$out['literal_colspans'];
				} elseif ( $index > 0 ) {
					if ( null !== $lead && $widths[ $lead ] < CellSpans::MAX_WIDTH ) {
						++$widths[ $lead ];
					} else {
						// Past the width bound: nothing left to merge into.
						++$out['colspans'];
						$lead = null;
					}
					$out['cells'][] = '';
					continue;
				}
			}

			if ( 1 === preg_match( '/<[a-zA-Z][^>]*>/', $cell ) ) {
				++$out['html'];
			}
			if ( 1 === preg_match( '/\[[a-zA-Z][a-zA-Z0-9_-]*(\s[^\]]*)?\]/', $cell ) ) {
				++$out['shortcodes'];
			}

			$out['cells'][]   = $cell;
			$lead             = $index;
			$widths[ $index ] = 1;
		}

		foreach ( $widths as $index => $width ) {
			if ( $width > 1 ) {
				$out['spans'][ $index ] = $width;
			}
		}

		return $out;
	}

	/**
	 * @return array{ok:bool, cells:string[], structured:string[], colspans:int, literal_colspans:int, spans:array<int,int>, orphans:int, html:int, shortcodes:int}
	 */
	private static function empty_scan(): array {
		return array(
			'ok'               => false,
			'cells'            => array(),
			'structured'       => array(),
			'colspans'         => 0,
			'literal_colspans' => 0,
			'spans'            => array(),
			'orphans'          => 0,
			'html'             => 0,
			'shortcodes'       => 0,
		);
	}

	/**
	 * @param mixed $value One decoded JSON value.
	 * @return string|null Null for a structure with no plain-text form.
	 */
	private static function cell( $value ): ?string {
		if ( null === $value || false === $value ) {
			return '';
		}
		if ( true === $value ) {
			return '1';
		}
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $index => $item ) {
				if ( ! is_int( $index ) || ( null !== $item && ! is_scalar( $item ) ) ) {
					return null;
				}
				$parts[] = true === $item ? '1' : (string) $item;
			}
			return implode( ', ', $parts );
		}

		return null;
	}

	/**
	 * The post-data half: the final `ColumnSet`, settings and notes.
	 *
	 * @param array<string,mixed> $def          Shape from NinjaTablesSource::load().
	 * @param array<string,bool>  $contradicted Column key => true when a stored value failed its candidate type.
	 * @param array<string,mixed> $stats        Validation-pass totals: rows, html, shortcodes, merges (preserved), colspans (flattened markers), literal_colspans, orphans, styled_rows, structured (key => count).
	 * @return array{
	 *     columns: ColumnSet,
	 *     column_rows: array<int,array<string,mixed>>,
	 *     keys: string[],
	 *     settings: array<string,mixed>,
	 *     hidden_positions: list<int>,
	 *     not_migrated: array<string,string>,
	 *     notes: string[]
	 * }
	 */
	public static function map( array $def, array $contradicted, array $stats ): array {
		$plan      = self::plan( $def );
		$settings  = self::map_settings( $def['settings'], $plan['date_order'] );
		$defs      = array();
		$rows      = array();
		$keys      = array();
		$notes     = array();
		$seq       = 0;
		$has_dates = false;

		foreach ( $plan['columns'] as $col ) {
			$type = $col['candidate'];
			$note = $col['demoted'];

			if ( ColumnType::TEXT !== $type && ! empty( $contradicted[ $col['key'] ] ) ) {
				$note = sprintf(
					/* translators: 1: column name, 2: the type it was declared as. */
					__( 'Column "%1$s" is set to %2$s in Ninja Tables, but not every stored value is one, so it was imported as plain text. Nothing was changed or dropped; set its type in the Columns tab once the values are cleaned up.', '404ops-data-tables' ),
					$col['label'],
					ColumnType::label( $type )
				);
				$type = ColumnType::TEXT;
			}

			if ( ColumnType::DATE === $type ) {
				$has_dates = true;
			}

			if ( '' !== $note ) {
				$notes[] = $note;
			}

			++$seq;
			$defs[] = new ColumnDef( 'c' . $seq, $col['label'], $type, 'USD', $col['visible'], $col['sortable'] );
			$keys[] = $col['key'];
			$rows[] = array(
				'source'      => $col['label'],
				'source_key'  => $col['key'],
				'source_type' => $col['source_type'],
				'target_type' => $type,
				'visible'     => $col['visible'],
				'sortable'    => $col['sortable'],
			);
		}

		if ( ! $has_dates ) {
			// No date column survived: nothing reads the order, so keep this
			// plugin's own default rather than one derived from a column that
			// is text now.
			$settings['date_order'] = 'mdy';
		}

		$hidden = self::hidden_positions( $plan['window'], (int) ( $stats['rows'] ?? 0 ) );

		return array(
			'columns'          => new ColumnSet( $defs ),
			'column_rows'      => $rows,
			'keys'             => $keys,
			'settings'         => $settings,
			'hidden_positions' => $hidden,
			'not_migrated'     => self::not_migrated( $def, $plan, $stats ),
			'notes'            => array_merge( $notes, self::data_notes( $stats, count( $hidden ) ) ),
		);
	}

	/**
	 * Body positions (0-based, in import order) OUTSIDE Ninja's visitor
	 * window. Their renderer fetches `limit_rows` rows after skipping
	 * `skip_rows` (`DefaultProvider::data()`), so every other row was never
	 * shown to a visitor; `0` for either means "no bound".
	 *
	 * @param array{skip:int,limit:int} $window
	 * @return list<int>
	 */
	public static function hidden_positions( array $window, int $row_count ): array {
		$skip  = max( 0, $window['skip'] );
		$limit = max( 0, $window['limit'] );

		if ( 0 === $skip && 0 === $limit ) {
			return array();
		}

		$end    = 0 === $limit ? $row_count : min( $row_count, $skip + $limit );
		$hidden = array();

		for ( $i = 0; $i < $row_count; $i++ ) {
			if ( $i < $skip || $i >= $end ) {
				$hidden[] = $i;
			}
		}

		return $hidden;
	}

	/**
	 * How many rows the window hides, without materializing the list --
	 * the readiness check's cheap form of `hidden_positions()`.
	 *
	 * @param array{skip:int,limit:int} $window
	 */
	public static function hidden_count( array $window, int $row_count ): int {
		$skip  = max( 0, $window['skip'] );
		$limit = max( 0, $window['limit'] );

		if ( 0 === $skip && 0 === $limit ) {
			return 0;
		}

		$end = 0 === $limit ? $row_count : min( $row_count, $skip + $limit );

		return $row_count - max( 0, $end - min( $skip, $row_count ) );
	}

	/**
	 * Table settings: only true equivalents move.
	 *
	 * @param array<string,mixed> $source
	 * @return array<string,mixed>
	 */
	private static function map_settings( array $source, string $date_order ): array {
		$settings = Settings::table_defaults();

		// Their RenderConfig::paging(): show_all wins, else perPage (20 when
		// unset). page_size 0 is this plugin's "every row on one page".
		if ( array_key_exists( 'show_all', $source ) && self::flag( $source['show_all'] ) ) {
			$settings['page_size'] = 0;
		} else {
			$per_page              = self::int_setting( $source, 'perPage' );
			$settings['page_size'] = $per_page > 0 ? $per_page : self::DEFAULT_PER_PAGE;
		}

		// enable_search defaults to on in their getDefaultSettings().
		$settings['global_search'] = ! array_key_exists( 'enable_search', $source ) || self::flag( $source['enable_search'] );
		$settings['date_order']    = $date_order;

		return $settings;
	}

	/**
	 * The per-table not-migrated list: only features this table actually
	 * uses, each with why.
	 *
	 * @param array<string,mixed> $def
	 * @param array<string,mixed> $plan
	 * @param array<string,mixed> $stats
	 * @return array<string,string>
	 */
	private static function not_migrated( array $def, array $plan, array $stats ): array {
		$settings = $def['settings'];
		$out      = array();
		$flags    = array(
			'device'     => array(),
			'styling'    => array(),
			'html_head'  => array(),
			'unsearched' => array(),
			'conditions' => array(),
			'transform'  => array(),
		);

		foreach ( $def['columns'] as $index => $col ) {
			$label       = self::label( $col, $index );
			$breakpoints = isset( $col['breakpoints'] ) && is_scalar( $col['breakpoints'] ) ? (string) $col['breakpoints'] : '';

			if ( '' !== $breakpoints && 'hidden' !== $breakpoints ) {
				$flags['device'][] = $label;
			}
			foreach ( array( 'classes', 'width', 'textAlign', 'contentAlign' ) as $style_key ) {
				if ( isset( $col[ $style_key ] ) && is_scalar( $col[ $style_key ] ) && '' !== trim( (string) $col[ $style_key ] ) ) {
					$flags['styling'][] = $label;
					break;
				}
			}
			if ( isset( $col['enable_html_content'] ) && self::flag( $col['enable_html_content'] ) && ! empty( $col['header_html_content'] ) ) {
				$flags['html_head'][] = $label;
			}
			if ( isset( $col['unfilterable'] ) && 'yes' === $col['unfilterable'] ) {
				$flags['unsearched'][] = $label;
			}
			if ( ! empty( $col['conditions'] ) ) {
				$flags['conditions'][] = $label;
			}
			if ( ! empty( $col['transformed_value'] ) ) {
				$flags['transform'][] = $label;
			}
		}

		if ( array() !== $flags['device'] ) {
			$out[ __( 'Per-device column visibility', '404ops-data-tables' ) ] = sprintf(
				/* translators: %s: comma-separated column names. */
				__( 'Hidden on some devices only in Ninja Tables: %s. They are visible here; this plugin\'s responsive mode decides collapsing itself, per column priority.', '404ops-data-tables' ),
				implode( ', ', $flags['device'] )
			);
		}
		if ( array() !== $flags['styling'] ) {
			$out[ __( 'Column styling', '404ops-data-tables' ) ] = sprintf(
				/* translators: %s: comma-separated column names. */
				__( 'Custom width, alignment or CSS classes on: %s. Column styling here comes from the table preset and the Columns tab.', '404ops-data-tables' ),
				implode( ', ', $flags['styling'] )
			);
		}
		if ( array() !== $flags['html_head'] ) {
			$out[ __( 'HTML column headers', '404ops-data-tables' ) ] = sprintf(
				/* translators: %s: comma-separated column names. */
				__( 'These columns showed custom HTML as their header: %s. Their plain column name was used as the label here.', '404ops-data-tables' ),
				implode( ', ', $flags['html_head'] )
			);
		}
		if ( array() !== $flags['unsearched'] ) {
			$out[ __( 'Columns excluded from search', '404ops-data-tables' ) ] = sprintf(
				/* translators: %s: comma-separated column names. */
				__( 'Excluded from the search box in Ninja Tables: %s. The search box here covers every visible column.', '404ops-data-tables' ),
				implode( ', ', $flags['unsearched'] )
			);
		}
		if ( array() !== $flags['conditions'] ) {
			$out[ __( 'Conditional formatting', '404ops-data-tables' ) ] = sprintf(
				/* translators: %s: comma-separated column names. */
				__( 'Conditional styling rules on: %s. They are not translated; this plugin has its own rules in the Columns tab.', '404ops-data-tables' ),
				implode( ', ', $flags['conditions'] )
			);
		}
		if ( array() !== $flags['transform'] ) {
			$out[ __( 'Value transformation', '404ops-data-tables' ) ] = sprintf(
				/* translators: %s: comma-separated column names. */
				__( 'Display transformations on: %s. The STORED value was imported; the transformed display was not.', '404ops-data-tables' ),
				implode( ', ', $flags['transform'] )
			);
		}
		if ( $plan['sort_by_column'] ) {
			$out[ __( 'Default sort', '404ops-data-tables' ) ] = __( 'The table opened sorted by a column. There is no default-sort setting here, so rows are imported and shown in the order they were created; visitors can still sort by clicking a heading.', '404ops-data-tables' );
		}
		if ( isset( $settings['stackable'] ) && 'yes' === $settings['stackable'] ) {
			$out[ __( 'Stacked mobile layout', '404ops-data-tables' ) ] = __( 'Ninja Tables stacked this table\'s cells on small screens. This plugin\'s own responsive mode applies instead.', '404ops-data-tables' );
		}
		if ( ! empty( $settings['hide_header_row'] ) && self::flag( $settings['hide_header_row'] ) ) {
			$out[ __( 'Hidden header row', '404ops-data-tables' ) ] = __( 'The header row was hidden in Ninja Tables. Column headings are always shown here; they carry the sort controls.', '404ops-data-tables' );
		}
		if ( ( ! empty( $settings['show_title'] ) && self::flag( $settings['show_title'] ) ) || ( ! empty( $settings['show_description'] ) && self::flag( $settings['show_description'] ) ) || '' !== trim( (string) $def['caption'] ) ) {
			$out[ __( 'Title, description or caption', '404ops-data-tables' ) ] = __( 'Ninja Tables printed a title, description or caption with the table. Table names here are admin-side (and read to screen readers only); add any visible heading to the page itself.', '404ops-data-tables' );
		}
		if ( isset( $settings['formula_support'] ) && 'yes' === $settings['formula_support'] ) {
			$out[ __( 'Formulas', '404ops-data-tables' ) ] = __( 'Formula support was on. Cells were imported exactly as stored -- a formula arrives as its literal text, never evaluated and never as a stale result.', '404ops-data-tables' );
		}
		if ( $def['has_custom_css'] || $def['has_custom_js'] ) {
			$out[ __( 'Custom CSS / JavaScript', '404ops-data-tables' ) ] = __( 'This table carried custom CSS or JavaScript. It is never imported or executed -- running foreign code from an import is a security decision this importer will not make silently.', '404ops-data-tables' );
		}
		if ( $def['has_custom_filters'] ) {
			$out[ __( 'Custom filters', '404ops-data-tables' ) ] = __( 'This table had Ninja Tables Pro custom filters. Filtering here is the search box and this plugin\'s own per-column filters.', '404ops-data-tables' );
		}
		if ( (int) ( $stats['styled_rows'] ?? 0 ) > 0 ) {
			$out[ __( 'Row and cell colours', '404ops-data-tables' ) ] = sprintf(
				/* translators: %d: number of rows with their own colours. */
				__( '%d row(s) carried their own background, text or cell colours. They are not translated; the rows themselves were imported.', '404ops-data-tables' ),
				(int) $stats['styled_rows']
			);
		}

		return $out;
	}

	/**
	 * Notes built from the validation pass: what the DATA carried.
	 *
	 * @param array<string,mixed> $stats
	 * @return string[]
	 */
	private static function data_notes( array $stats, int $hidden ): array {
		$notes = array();

		if ( $hidden > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of rows. */
				_n(
					'Ninja Tables showed visitors only part of this table (its "skip rows" / "limit rows" settings). The %d row outside that window is kept here as a row hidden from visitors: it stays in the table, the admin grid and the admin export, and no visitor-facing view, search, export or detail page shows it. Re-importing re-applies the window.',
					'Ninja Tables showed visitors only part of this table (its "skip rows" / "limit rows" settings). The %d rows outside that window are kept here as rows hidden from visitors: they stay in the table, the admin grid and the admin export, and no visitor-facing view, search, export or detail page shows them. Re-importing re-applies the window.',
					$hidden,
					'404ops-data-tables'
				),
				$hidden
			);
		}

		if ( (int) ( $stats['html'] ?? 0 ) > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of cells. */
				__( '%d cell(s) appear to contain HTML markup. Cells here are always displayed as plain text, so that markup will show up as literal text rather than being rendered.', '404ops-data-tables' ),
				(int) $stats['html']
			);
		}

		if ( (int) ( $stats['shortcodes'] ?? 0 ) > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of cells. */
				__( '%d cell(s) contain what looks like a shortcode. Ninja Tables ran shortcodes in cells; they are shown here as their literal text and never run.', '404ops-data-tables' ),
				(int) $stats['shortcodes']
			);
		}

		if ( (int) ( $stats['merges'] ?? 0 ) > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of merged cells. */
				__( '%d merged cell(s) (the Ninja Tables #colspan# marker) were preserved: each keeps its value and stretches over the marker cells to its right, which are empty. Sorting, filtering and exports still treat each column separately. Re-importing re-applies the merges.', '404ops-data-tables' ),
				(int) $stats['merges']
			);
		}

		if ( (int) ( $stats['colspans'] ?? 0 ) > 0 ) {
			$notes[] = sprintf(
				/* translators: 1: number of cells, 2: the widest merge kept, in columns, 3: the most merges one table keeps. */
				__( '%1$d #colspan# marker cell(s) could not be kept merged (a merge wider than %2$d columns, or more than %3$d merges in one table) and were imported blank; the cell they merged with keeps its own value.', '404ops-data-tables' ),
				(int) $stats['colspans'],
				CellSpans::MAX_WIDTH,
				CellSpans::MAX
			);
		}

		if ( (int) ( $stats['literal_colspans'] ?? 0 ) > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of cells. */
				__( '%d cell(s) hold the text #colspan#. Ninja Tables\' DataTables engine does not merge cells -- its visitors saw that text -- so it was imported as text, not as a merge.', '404ops-data-tables' ),
				(int) $stats['literal_colspans']
			);
		}

		$structured = isset( $stats['structured'] ) && is_array( $stats['structured'] ) ? $stats['structured'] : array();
		if ( array() !== $structured ) {
			$named = array();
			foreach ( $structured as $label => $count ) {
				$named[] = sprintf( '%s (%d)', $label, (int) $count );
			}
			$notes[] = sprintf(
				/* translators: %s: comma-separated "column (count)" list. */
				__( 'Some cells held a structured value (such as a Ninja Tables Pro image or button object) with no plain-text form, and were imported blank: %s.', '404ops-data-tables' ),
				implode( ', ', $named )
			);
		}

		if ( (int) ( $stats['orphans'] ?? 0 ) > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of stored values. */
				__( '%d stored value(s) belong to no current column (left behind when a column was deleted in Ninja Tables, which no longer shows them). They were not imported.', '404ops-data-tables' ),
				(int) $stats['orphans']
			);
		}

		return $notes;
	}

	/**
	 * The fixed list of Ninja Tables features this importer deliberately does
	 * not translate, with a one-line reason each -- shown once on the screen,
	 * like `TablePressMapper::always_unmapped()`.
	 *
	 * @return array<string,string>
	 */
	public static function always_unmapped(): array {
		return array(
			__( 'Other data sources', '404ops-data-tables' ) => __( 'Tables whose rows come from somewhere else -- a linked CSV or Google Sheet, Fluent Forms entries, WordPress posts, WooCommerce, FluentCart, a SQL query, or the drag-and-drop builder -- are listed but not imported: their data does not live in Ninja Tables. Use this plugin\'s own sources instead: CSV and URL import (a Google Sheet published to the web as CSV -- publish to web), the Google Sheets screen (a private sheet through a service account), forms, WordPress content and WooCommerce.', '404ops-data-tables' ),
			__( 'DataTables-engine tables', '404ops-data-tables' ) => __( 'Tables on Ninja Tables\' newer DataTables engine are read from their own per-table rows table, in that engine\'s order. One with "skip rows" / "limit rows" set is refused: that engine leaves the row window to its browser script, so which rows visitors saw cannot be established here.', '404ops-data-tables' ),
			__( 'Front-end editing and "own data only"', '404ops-data-tables' ) => __( 'Ninja Tables Pro\'s front-end editing -- including showing each visitor only the rows they added -- is stored by the Pro add-on and cannot be read from here. Every imported row is visible to visitors unless listed as hidden: if you used "own data only", do not publish an imported table before reviewing it.', '404ops-data-tables' ),
			__( 'Design and colour presets', '404ops-data-tables' ) => __( 'Ninja Tables\' CSS library, colour scheme, fonts and table classes are not translated; styling here comes from this plugin\'s presets.', '404ops-data-tables' ),
			__( 'Merged cells', '404ops-data-tables' )   => __( 'A #colspan# cell merges into the cell on its left, as Ninja Tables draws it, and is preserved as a merged cell here (up to 64 columns wide). Column titles cannot merge here; a #colspan# column title imports as its text.', '404ops-data-tables' ),
			__( 'Shortcodes and HTML in cells', '404ops-data-tables' ) => __( 'Cells are imported exactly as stored and shown as plain text here: markup and shortcodes are never rendered or run.', '404ops-data-tables' ),
			__( 'Custom CSS / JavaScript', '404ops-data-tables' ) => __( 'Never imported or executed.', '404ops-data-tables' ),
			__( 'Row details, pagination size picker, caching', '404ops-data-tables' ) => __( 'Ninja Tables\' row-details modal, render mode and HTML caching are rendering choices of that plugin with no stored equivalent here. Its visitor page-size picker is not in the table settings the free plugin stores (only perPage and show_all are), so nothing can be read to map it: switch on "Let visitors change the rows per page" on the Display tab after import to offer one.', '404ops-data-tables' ),
			__( 'Row owners and timestamps', '404ops-data-tables' ) => __( 'Who added each row and when is Ninja Tables\' own bookkeeping; rows are imported in their order, without it.', '404ops-data-tables' ),
			__( 'Trashed tables', '404ops-data-tables' ) => __( 'Tables in the Ninja Tables trash are not offered.', '404ops-data-tables' ),
		);
	}

	/**
	 * The name a person knows a column by: Ninja's `name`, else its key.
	 *
	 * @param array<string,mixed> $col
	 */
	public static function label( array $col, int $index ): string {
		$name = isset( $col['name'] ) && is_scalar( $col['name'] ) ? trim( (string) $col['name'] ) : '';
		$key  = isset( $col['key'] ) && is_scalar( $col['key'] ) ? trim( (string) $col['key'] ) : '';

		if ( '' !== $name ) {
			return $name;
		}

		return '' !== $key ? $key : sprintf( 'Column %d', $index + 1 );
	}

	/**
	 * Ninja stores switches as '1'/'0', 'yes'/'no', or real booleans,
	 * depending on the control and the version that saved them.
	 *
	 * @param mixed $value
	 */
	private static function flag( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'yes', 'true', 'on' ), true );
	}

	/**
	 * @param array<string,mixed> $settings
	 */
	private static function int_setting( array $settings, string $key ): int {
		return isset( $settings[ $key ] ) && is_numeric( $settings[ $key ] ) ? max( 0, (int) $settings[ $key ] ) : 0;
	}
}
