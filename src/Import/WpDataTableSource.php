<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of wpDataTables' own storage.
 *
 * The third migration-source class in this plugin's set (after
 * `TablePressSource` and the JSON sync service), and it follows the same rule
 * every one of them documents: it never calls a wpDataTables class -- not
 * their `wpDataTable` construct, not `WDTConfigController`, nothing -- only
 * core WordPress database reads (`$wpdb->get_results()`/`get_var()`/`prepare()`
 * and `wp_get_upload_dir()`). That is what makes the read-only guarantee
 * simple to state: nothing in this file ever calls an add_/update_/delete_*()
 * WordPress function, and every query it runs is a SELECT or a SHOW.
 *
 * Mirrors wpDataTables' own storage, reverse-engineered from the plugin's
 * public schema rather than guessed:
 *
 * - `{$wpdb->prefix}wpdatatables` -- one row per table definition. Column set
 *   verified against the plugin's own activation routine
 *   (`wpdatatables_activation_create_tables()`, which CREATEs both tables via
 *   `dbDelta()`): `id`, `title`, `show_title`, `table_type`, `content`,
 *   `filtering`, `filtering_form`, `sorting`, `tools`, `server_side`,
 *   `editable`, `inline_editing`, `popover_tools`, `editor_roles`,
 *   `mysql_table_name`, `edit_only_own_rows`, `userid_column_id`,
 *   `display_length`, `auto_refresh`, `fixed_columns`, `chart`, `chart_title`,
 *   `fixed_layout`, `responsive`, `scrollable`, `word_wrap`,
 *   `hide_before_load`, `var1`..`var3`, `tabletools_config`. The commercial
 *   build adds a `sql` TEXT column for MySQL-backed tables (its
 *   "create by query"/manual-table workflows store their SELECT there, and
 *   its own transfer instructions tell site owners to copy these rows
 *   wholesale); this class reads BOTH shapes through `SELECT *` plus
 *   per-key defaults, so a missing column degrades to a default instead of a
 *   fatal.
 * - `{$wpdb->prefix}wpdatatables_columns` -- per-column settings, keyed
 *   `table_id`, ordered `pos` then `id` (their own browse controller's order).
 *   Column set from the same activation routine: `orig_header`,
 *   `display_header`, `filter_type`, `column_type`, `input_type`, ...,
 *   `visible`, `width`, `possible_values`, `default_value`, `css_class`,
 *   `text_before`, `text_after`, `formatting_rules`, `calc_formula`, `color`,
 *   `pos`.
 * - `{$wpdb->prefix}wpdatacharts` -- one row per chart-wizard chart. Column
 *   set verified against the plugin's own activation routine
 *   (`wdtActivationCreateTables()` in its `controllers/wdt_functions.php`):
 *   `id` BIGINT AUTO_INCREMENT, `wpdatatable_id` BIGINT, `title`
 *   VARCHAR(255), `engine` ENUM('google','highcharts','chartjs'), `type`
 *   VARCHAR(255) (engine-prefixed wizard types such as
 *   `google_line_chart`), and `json_render_data` TEXT (a JSON blob: the
 *   picked `selected_columns` as that table's column-row ids, a
 *   `range_type` of `all_rows`/`pick_rows` with the picked `row_range`
 *   indexes, and the computed `render_data` blob with `group_chart` and the
 *   rendered options). The Pro add-on's chart migration reads this table
 *   through the same SELECT-only discipline as the tables above.
 *
 * HOW EACH table_type HOLDS DATA (from their `fillFromData()` dispatch):
 * 'serialized' tables keep a PHP-serialized 2-D array (or a URL to one) in
 * `content`; 'csv'/'xls'/'xlsx' tables keep a server file path in `content`
 * (their `excelBasedConstruct()` calls `file_exists()` on it directly);
 * 'mysql' tables keep their SELECT in `sql`, or just the backing table name
 * in `mysql_table_name` (the plugin's own manual tables, named
 * `{prefix}wpdatatable_{id}`, always carry an AUTO_INCREMENT `id` primary
 * key -- which is what makes deterministic keyset pagination possible on
 * that path).
 *
 * @since 2.3.0
 */
final class WpDataTableSource {

	public const DEFINITIONS_TABLE = 'wpdatatables';
	public const COLUMNS_TABLE     = 'wpdatatables_columns';
	public const CHARTS_TABLE      = 'wpdatacharts';

	/**
	 * Bounds how many definitions one `list_tables()` call will surface,
	 * matching this codebase's own "no unbounded query" discipline (see
	 * `Data\TableRepository::MAX_LIMIT`). Truncation is reported, never
	 * silent.
	 */
	public const MAX_TABLES = 200;

	/** The same bound for one `charts()` listing. */
	public const MAX_CHARTS = 200;

	/** Keyset page size for manual-table (`mysql_table_name`) row streaming. */
	public const SQL_CHUNK = 500;

	/**
	 * Whether wpDataTables has left definitions behind -- active, or
	 * deactivated with its tables intact.
	 *
	 * Probed with a SELECT rather than SHOW TABLES: MariaDB does not list
	 * session-temporary tables in SHOW TABLES while MySQL does, and the
	 * integration fixtures (rewritten to CREATE TEMPORARY TABLE by the WP
	 * test suite's query filter) must be detected the same way a real
	 * install's permanent tables are. `query()` returns false only on
	 * error -- an empty table returns 0 -- so this is true for
	 * present-but-empty, which `is_available()` narrows next.
	 */
	public function exists(): bool {
		$table = $this->definitions_table();
		return $this->probe( "SELECT 1 FROM {$table} LIMIT 1" );
	}

	/**
	 * Run a one-row existence probe with $wpdb's error echo and error_log line
	 * suppressed for that one statement. A site that never ran wpDataTables is
	 * the COMMON case (this probe runs every time the import screen opens), and
	 * an unsuppressed miss wrote "Table 'wp_wpdatatables' doesn't exist" to
	 * debug.log on every visit -- found by the estate coexistence check, which
	 * treats any debug.log line as a failure. Same treatment as
	 * NinjaTablesSource::items_table_exists().
	 *
	 * @param string $sql A constant-shaped SELECT built from $wpdb->prefix and a fixed table name.
	 */
	private function probe( string $sql ): bool {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name is built from $wpdb->prefix and a fixed constant by the callers; the probe is a single-row read. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		$result = $wpdb->query( $sql );
		$wpdb->suppress_errors( $previous );

		return false !== $result;
	}

	/**
	 * Whether there is anything to offer on the import screen. A present but
	 * empty definitions table (fresh install) is "no data", not "no plugin".
	 */
	public function is_available(): bool {
		return $this->exists() && array() !== $this->definitions()['rows'];
	}

	public function definitions_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::DEFINITIONS_TABLE;
	}

	public function columns_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::COLUMNS_TABLE;
	}

	/**
	 * Every table definition row, raw (`SELECT *`), in the plugin's own list
	 * order (id ASC), bounded by MAX_TABLES.
	 *
	 * @return array{rows: array<int,array<string,mixed>>, truncated: bool}
	 */
	public function definitions(): array {
		global $wpdb;

		if ( ! $this->exists() ) {
			return array(
				'rows'      => array(),
				'truncated' => false,
			);
		}

		$table = $this->definitions_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- table name is a prefix + fixed constant; the bound is this class's own constant through a placeholder, and $sql below is the prepare() product.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id ASC LIMIT %d", self::MAX_TABLES + 1 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prepare() product of the line above. Read of another plugin's table for a one-shot, admin-initiated import (the identifier is $wpdb->prefix plus a fixed name, or a name validated above, values go through placeholders); an import must read current rows, so it is not cached.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		$rows = is_array( $rows ) ? array_values( $rows ) : array();

		return array(
			'rows'      => array_slice( $rows, 0, self::MAX_TABLES ),
			'truncated' => count( $rows ) > self::MAX_TABLES,
		);
	}

	/**
	 * One definition plus its column rows, normalized into the stable shape
	 * `WpDataTableMapper` consumes. Null when the id does not exist; a
	 * definition whose columns row set is missing entirely is returned with
	 * `columns => array()` and `is_corrupted => true` (mirroring
	 * `TablePressSource::load()`'s treatment of unreadable JSON: surfaced as
	 * broken on the preview screen, never silently dropped).
	 *
	 * @return array<string,mixed>|null
	 */
	public function load( int $wdt_id ): ?array {
		global $wpdb;

		$table = $this->definitions_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a prefix + fixed constant; the id goes through a placeholder.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $wdt_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return $this->normalize( $row, $this->columns( $wdt_id ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function columns( int $wdt_id ): array {
		global $wpdb;

		$table = $this->columns_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a prefix + fixed constant; the id goes through a placeholder. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE table_id = %d ORDER BY pos ASC, id ASC", $wdt_id ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( array_values( $rows ) as $row ) {
			$out[] = array(
				'orig_header'      => self::str( $row, 'orig_header' ),
				'display_header'   => self::str( $row, 'display_header' ),
				'column_type'      => self::str( $row, 'column_type' ),
				'filter_type'      => self::str( $row, 'filter_type' ),
				'visible'          => self::bool( $row, 'visible', true ),
				'sort_column'      => self::bool( $row, 'sort_column', false ),
				'group_column'     => self::bool( $row, 'group_column', false ),
				'id_column'        => self::bool( $row, 'id_column', false ),
				'sum_column'       => self::bool( $row, 'sum_column', false ),
				'hide_on_phones'   => self::bool( $row, 'hide_on_phones', false ),
				'hide_on_tablets'  => self::bool( $row, 'hide_on_tablets', false ),
				'width'            => self::str( $row, 'width' ),
				'possible_values'  => self::str( $row, 'possible_values' ),
				'default_value'    => self::str( $row, 'default_value' ),
				'css_class'        => self::str( $row, 'css_class' ),
				'text_before'      => self::str( $row, 'text_before' ),
				'text_after'       => self::str( $row, 'text_after' ),
				'formatting_rules' => self::str( $row, 'formatting_rules' ),
				'calc_formula'     => self::str( $row, 'calc_formula' ),
				'pos'              => self::int( $row, 'pos' ),
			);
		}

		return $out;
	}

	/**
	 * Whether wpDataTables has left any chart-wizard rows behind. A separate
	 * probe, not folded into `exists()`: the charts table was added by their
	 * chart wizard, so an old definitions-only install (or one where no
	 * chart was ever built) answers false here while `exists()` still
	 * answers true -- and the chart migration must say "no charts stored",
	 * not crash on a missing table.
	 */
	public function charts_exist(): bool {
		if ( ! $this->exists() ) {
			return false;
		}

		$table = $this->charts_table();
		return $this->probe( "SELECT 1 FROM {$table} LIMIT 1" );
	}

	public function charts_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::CHARTS_TABLE;
	}

	/**
	 * Every chart-wizard row, raw (`SELECT *`), in id ASC order (their own
	 * browse controller's default), bounded by MAX_CHARTS with truncation
	 * reported -- the same listing contract as `definitions()`. The rows are
	 * deliberately RAW: `json_render_data` is a closed-format JSON blob the
	 * Pro add-on's chart mapper is the parser of record for, and a row
	 * normalized here would silently decide field shapes the mapper exists
	 * to judge.
	 *
	 * @return array{rows: array<int,array<string,mixed>>, truncated: bool}
	 */
	public function charts(): array {
		global $wpdb;

		if ( ! $this->charts_exist() ) {
			return array(
				'rows'      => array(),
				'truncated' => false,
			);
		}

		$table = $this->charts_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- table name is a prefix + fixed constant; the bound is this class's own constant through a placeholder.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id ASC LIMIT %d", self::MAX_CHARTS + 1 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prepare() product of the line above. Read of another plugin's table for a one-shot, admin-initiated import (the identifier is $wpdb->prefix plus a fixed name, or a name validated above, values go through placeholders); an import must read current rows, so it is not cached.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		$rows = is_array( $rows ) ? array_values( $rows ) : array();

		return array(
			'rows'      => array_slice( $rows, 0, self::MAX_CHARTS ),
			'truncated' => count( $rows ) > self::MAX_CHARTS,
		);
	}

	/**
	 * One chart row, raw, or null when the id does not resolve.
	 *
	 * @return array<string,mixed>|null
	 */
	public function load_chart( int $chart_id ): ?array {
		global $wpdb;

		if ( ! $this->charts_exist() ) {
			return null;
		}

		$table = $this->charts_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a prefix + fixed constant; the id goes through a placeholder.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $chart_id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The wpDataTables column-row id => header map for one definition, in
	 * their browse order (`pos`, then `id`).
	 *
	 * Chart-wizard rows reference columns by the column-row's own `id` (the
	 * wizard's picker posts those ids into `selected_columns`), while the
	 * table importer keys everything by header -- so this map is the join
	 * the chart migration needs. It lists EVERY non-formula column row,
	 * including one whose headers are both empty: the table importer's
	 * `WpDataTableMapper::map()` also assigns that column a migrated key (its
	 * `Column %d` fallback), so dropping it here would shift every later
	 * column's position and silently bind series to the wrong columns.
	 *
	 * @return array<string,string> column-row id (as string) => header
	 */
	public function column_headers( int $wdt_id ): array {
		global $wpdb;

		$table = $this->columns_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a prefix + fixed constant; the id goes through a placeholder. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, orig_header, display_header, column_type, calc_formula FROM {$table} WHERE table_id = %d ORDER BY pos ASC, id ASC", $wdt_id ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['column_type'] ) && 'formula' === (string) $row['column_type'] ) {
				continue;
			}
			if ( isset( $row['calc_formula'] ) && '' !== (string) $row['calc_formula'] ) {
				continue;
			}
			$header                               = '' !== (string) ( $row['orig_header'] ?? '' ) ? (string) $row['orig_header'] : (string) ( $row['display_header'] ?? '' );
			$out[ (string) ( $row['id'] ?? '' ) ] = $header;
		}

		return $out;
	}

	/**
	 * Rows of a 'serialized' table. wpDataTables' own loader unserialize()s
	whatever `content` holds (or cURL-fetches it first when it is a URL).
	This importer only ever decodes a LOCAL, already-present serialized
	 * array: a URL is reported back as not importable rather than fetched,
	 * because "no data leaves the site" cuts both ways -- an import triggered
	 * from the admin screen must not start outbound HTTP requests either.
	 *
	 * `allowed_classes => false` makes PHP object injection structurally
	 * impossible: unserialize() refuses to materialize any object, so even a
	 * definition row tampered with directly in the database cannot turn this
	 * import into an object-injection vector.
	 *
	 * @return array<int,array<string,string>>|null Rows keyed by column header, or null when the content is not a local serialized array.
	 */
	public function serialized_rows( string $content ): ?array {
		$content = trim( $content );

		if ( '' === $content || 'a:' !== substr( $content, 0, 2 ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- the @ suppresses the E_WARNING a malformed stored payload deserves to raise into a null return below; allowed_classes=false makes object injection structurally impossible, and reading this specific format is the entire point of the wpDataTables migration (their own loader unserialize()s the same column).
		$decoded = @unserialize( $content, array( 'allowed_classes' => false ) ); // nosemgrep: php.lang.security.unserialize-use.unserialize-use -- DB-stored wpDataTables content column, never request input; allowed_classes=false makes object injection structurally impossible (full reasoning in the phpcs note above).

		if ( ! is_array( $decoded ) ) {
			return null;
		}

		$rows = array();
		foreach ( array_values( $decoded ) as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}

			$cells = array();
			foreach ( $row as $header => $cell ) {
				$cells[ (string) $header ] = is_scalar( $cell ) ? (string) $cell : '';
			}
			$rows[] = $cells;
		}

		return $rows;
	}

	/**
	 * The local file behind a 'csv'/'xls'/'xlsx' definition, or null. Their
	 * own `excelBasedConstruct()` treats `content` as a server path and calls
	 * `file_exists()` on it directly, but files uploaded through their
	 * upload dialog are also commonly stored relative to the uploads
	 * directory -- so both are tried. An http(s) URL is NEVER fetched: the
	 * same no-outbound-HTTP rule `serialized_rows()` documents.
	 */
	public function resolve_file( string $content ): ?string {
		$content = trim( $content );

		if ( '' === $content || 1 === preg_match( '#^https?://#i', $content ) ) {
			return null;
		}

		if ( is_file( $content ) && is_readable( $content ) ) {
			return $content;
		}

		$uploads = wp_get_upload_dir();
		$joined  = rtrim( (string) $uploads['basedir'], '/' ) . '/' . ltrim( $content, '/' );

		return ( is_file( $joined ) && is_readable( $joined ) ) ? $joined : null;
	}

	/**
	 * The data query for a 'mysql' definition: the plugin's stored SELECT
	 * when one exists, else a whole-table SELECT built from
	 * `mysql_table_name` (the shape every plugin-created manual table uses).
	 * The caller runs it only after `is_read_only_select()` has approved it
	 * (always true for the generated fallback by construction).
	 *
	 * @param array<string,mixed> $def
	 */
	public function sql_query( array $def ): ?string {
		$sql = isset( $def['sql'] ) ? trim( (string) $def['sql'] ) : '';

		if ( '' !== $sql ) {
			return $sql;
		}

		$name = isset( $def['mysql_table_name'] ) ? trim( (string) $def['mysql_table_name'] ) : '';

		if ( '' === $name || 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $name ) ) {
			return null;
		}

		return "SELECT * FROM `{$name}`";
	}

	/** Only definitions we can rebuild using bound identifiers and values are importable. */
	public static function is_read_only_select( string $sql ): bool {
		return null !== self::select_parts( $sql );
	}

	/**
	 * Recognize a table, optional column aliases and simple equality filters.
	 * @return array{columns:list<string>,column_args:list<string>,table:string,filters:list<string>}|null
	 */
	private static function select_parts( string $sql ): ?array {
		$id = '(?:[a-z_][a-z0-9_]{0,63}|`[a-z_][a-z0-9_]{0,63}`)';
		$column = $id . '(?:\s+AS\s+' . $id . ')?';
		if ( strlen( $sql ) > 16384 || ! preg_match( '/\A\s*SELECT\s+(\*|' . $column . '(?:\s*,\s*' . $column . ')*)\s+FROM\s+(' . $id . ')(?:\s+WHERE\s+(.+?))?\s*;?\s*\z/isD', $sql, $match ) ) {
			return null;
		}
		$columns = array();
		$args    = array();
		foreach ( explode( ',', $match[1] ) as $item ) {
			if ( '*' === $item ) {
				$columns[] = '*';
				continue;
			}
			$names = preg_split( '/\s+AS\s+/i', trim( $item ) );
			$columns[] = isset( $names[1] ) ? '%i AS %i' : '%i';
			foreach ( $names as $name ) {
				$args[] = trim( $name, '`' );
			}
		}
		$filters = array();
		if ( isset( $match[3] ) && '' !== $match[3] ) {
			$rest = $match[3];
			do {
				if ( ! preg_match( '/\A(' . $id . ')\s*=\s*\'([^\'\\\\;\x00-\x1f]*)\'(\s+AND\s+|$)/iD', $rest, $part ) ) {
					return null;
				}
				$filters[] = trim( $part[1], '`' );
				$filters[] = $part[2];
				$rest = substr( $rest, strlen( $part[0] ) );
				if ( '' !== $part[3] && '' === $rest ) {
					return null;
				}
			} while ( '' !== $rest );
		}
		return array( 'columns' => $columns, 'column_args' => $args, 'table' => trim( $match[2], '`' ), 'filters' => $filters );
	}

	/** @return array{string,list<string>}|null SQL template and arguments for wpdb. */
	private static function select_statement( string $source, bool $count ): ?array {
		$parts = self::select_parts( $source );
		if ( null === $parts ) {
			return null;
		}
		$projection = $count ? 'COUNT(*)' : implode( ', ', $parts['columns'] );
		$args = $count ? array() : $parts['column_args'];
		$args[] = $parts['table'];
		$query = 'SELECT ' . $projection . ' FROM %i';
		if ( array() !== $parts['filters'] ) {
			$query .= ' WHERE ' . implode( ' AND ', array_fill( 0, intdiv( count( $parts['filters'] ), 2 ), '%i = %s' ) );
			$args = array_merge( $args, $parts['filters'] );
		}
		return array( $query, $args );
	}

	/**
	 * wpDataTables' {$var1}/%VAR1% placeholders are substituted from request
	 * globals at render time ($wdt_var1..3 in their `fillFromData()`). A
	 * query containing one cannot be replayed faithfully by an importer --
	 * the value that rendered the live table never existed in the database --
	 * so such a table is named not-importable instead of executed with the
	 * literal token still in it.
	 */
	public static function has_placeholders( string $sql ): bool {
		return 1 === preg_match( '/\{\$var[123]\}|%VAR[123]%/i', $sql );
	}

	/** Return -1 for a definition the importer cannot faithfully represent. */
	public function count_sql_rows( string $sql ): int {
		global $wpdb;
		$statement = self::select_statement( $sql, true );
		if ( null === $statement ) {
			return -1;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Only fixed templates are returned by select_statement(), with identifiers and values passed separately.
		return (int) $wpdb->get_var( $wpdb->prepare( $statement[0], $statement[1] ) );
	}

	/** @return \Generator<int,array<string,string>> */
	public function sql_rows( string $sql ): \Generator {
		global $wpdb;
		$statement = self::select_statement( $sql, false );
		if ( null === $statement ) {
			return;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Only fixed templates are returned by select_statement(), with identifiers and values passed separately.
		$rows = $wpdb->get_results( $wpdb->prepare( $statement[0], $statement[1] ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();

		foreach ( $rows as $row ) {
			yield self::stringify_row( $row );
		}
	}

	/**
	 * Streams a plugin-created manual table (`{prefix}wpdatatable_{id}`)
	 * with keyset pagination. Manual tables are CREATEd by wpDataTables
	 * itself with a numeric AUTO_INCREMENT `id` primary key (its own table
	 * builder), which is what makes `WHERE id > last` both deterministic
	 * across chunk boundaries -- unlike OFFSET paging over an arbitrary
	 * query -- and cheap on large manual tables, the exact tables a
	 * migration is likeliest to meet.
	 *
	 * @return \Generator<int,array<string,string>>
	 */
	public function manual_table_rows( string $table_name ): \Generator {
		global $wpdb;

		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $table_name ) ) {
			return;
		}

		$last_id = 0;

		for ( ;; ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is validated to [A-Za-z0-9_] immediately above; both runtime values go through placeholders and the prepare() product is consumed by the get_results() on the next line. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM `{$table_name}` WHERE id > %d ORDER BY id ASC LIMIT %d", $last_id, self::SQL_CHUNK ),
				ARRAY_A
			);
			// phpcs:enable

			if ( ! is_array( $rows ) || array() === $rows ) {
				return;
			}

			foreach ( $rows as $row ) {
				$last_id = max( $last_id, self::int( $row, 'id' ) );
				yield self::stringify_row( $row );
			}

			if ( count( $rows ) < self::SQL_CHUNK ) {
				return;
			}
		}
	}

	/**
	 * Row count of one manual table. Same identifier rule as
	 * `manual_table_rows()`; -1 flags an unreadable name so callers can
	 * refuse the table rather than import a mystery zero.
	 */
	public function count_manual_table_rows( string $table_name ): int {
		global $wpdb;

		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/D', $table_name ) ) {
			return -1;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table_name is validated to [A-Za-z0-9_] immediately above. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table_name}`" );
	}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,string>
	 */
	private static function stringify_row( array $row ): array {
		$out = array();
		foreach ( $row as $key => $value ) {
			$out[ (string) $key ] = null === $value ? '' : (string) $value;
		}

		return $out;
	}

	/**
	 * @param array<string,mixed> $row
	 * @param array<int,array<string,mixed>> $columns
	 * @return array<string,mixed>
	 */
	private function normalize( array $row, array $columns ): array {
		return array(
			'id'               => self::int( $row, 'id' ),
			'title'            => self::str( $row, 'title' ),
			'table_type'       => strtolower( self::str( $row, 'table_type' ) ),
			'content'          => self::str( $row, 'content' ),
			'sql'              => self::str( $row, 'sql' ),
			'mysql_table_name' => self::str( $row, 'mysql_table_name' ),
			'show_title'       => self::bool( $row, 'show_title', true ),
			'filtering'        => self::bool( $row, 'filtering', true ),
			'filtering_form'   => self::bool( $row, 'filtering_form', false ),
			'sorting'          => self::bool( $row, 'sorting', true ),
			'tools'            => self::bool( $row, 'tools', true ),
			'server_side'      => self::bool( $row, 'server_side', false ),
			'editable'         => self::bool( $row, 'editable', false ),
			'inline_editing'   => self::bool( $row, 'inline_editing', false ),
			'editor_roles'     => self::str( $row, 'editor_roles' ),
			'display_length'   => self::int( $row, 'display_length', 10 ),
			// Two display switches wpDataTables keeps in its `advanced_settings`
			// JSON (WPDataTable::fillFromData(): each read with isset() and
			// defaulting to true): `pagination` and `showRowsPerPage` (the
			// visitor's "Show N entries" menu).
			'pagination'       => self::advanced_bool( $row, 'pagination' ),
			'rows_per_page'    => self::advanced_bool( $row, 'showRowsPerPage' ),
			'responsive'       => self::bool( $row, 'responsive', false ),
			'scrollable'       => self::bool( $row, 'scrollable', false ),
			'fixed_layout'     => self::bool( $row, 'fixed_layout', false ),
			'word_wrap'        => self::bool( $row, 'word_wrap', false ),
			'auto_refresh'     => self::int( $row, 'auto_refresh', 0 ),
			'chart'            => self::str( $row, 'chart' ),
			'chart_title'      => self::str( $row, 'chart_title' ),
			'var1'             => self::str( $row, 'var1' ),
			'var2'             => self::str( $row, 'var2' ),
			'var3'             => self::str( $row, 'var3' ),
			'columns'          => $columns,
			'is_corrupted'     => array() === $columns,
		);
	}

	/** @param array<string,mixed> $row */
	private static function str( array $row, string $key ): string {
		return isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ? (string) $row[ $key ] : '';
	}

	/** @param array<string,mixed> $row */
	private static function int( array $row, string $key, int $fallback = 0 ): int {
		return isset( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? (int) $row[ $key ] : $fallback;
	}

	/**
	 * One boolean from the `advanced_settings` JSON object, read the way
	 * wpDataTables reads it: absent (no column, no JSON, not an object, or
	 * no such key) is true, otherwise PHP's own (bool) cast of the value.
	 * The blob is bounded before it is decoded.
	 *
	 * @param array<string,mixed> $row
	 */
	private static function advanced_bool( array $row, string $key ): bool {
		$raw = $row['advanced_settings'] ?? null;
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > 65536 ) {
			return true;
		}

		$decoded = json_decode( $raw, true, 8 );
		if ( ! is_array( $decoded ) || ! array_key_exists( $key, $decoded ) || is_array( $decoded[ $key ] ) ) {
			return true;
		}

		return (bool) $decoded[ $key ];
	}

	/** @param array<string,mixed> $row */
	private static function bool( array $row, string $key, bool $fallback ): bool {
		if ( ! isset( $row[ $key ] ) ) {
			return $fallback;
		}

		return self::int( $row, $key, $fallback ? 1 : 0 ) !== 0;
	}
}
