<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of Ninja Tables' own storage.
 *
 * The fourth migration-source class in this plugin's set (after
 * `TablePressSource`, the JSON sync service and `WpDataTableSource`), under the
 * same rule every one of them documents: it never calls a Ninja Tables class
 * or function -- not `ninja_table_get_table_columns()`, not their
 * `NinjaTableItem` model, nothing under `NinjaTables\` -- only core WordPress
 * reads (`get_post_meta()`, which unserializes the meta exactly as their own
 * `TableSettings::getTableColumns()` receives it) and `$wpdb` SELECTs. That is
 * what makes this class safe with Ninja Tables active, deactivated with its
 * data left behind, or never loaded on this request (its `ninja-table` post
 * type is only registered while it runs), and what makes the read-only
 * guarantee simple to state: nothing in this file ever calls an add_/update_/
 * delete_*() WordPress function, and every query it runs is a SELECT.
 *
 * Mirrors Ninja Tables' storage as its PUBLIC GPL source defines it (wp.org
 * `ninja-tables` 5.2.17, read file by file -- see
 * docs/ninja-tables-migration.md for the list), not guessed:
 *
 * - Each table is a `ninja-table` post (`app/CPT/NinjaTable.php`):
 *   `post_title` is the name, `post_content` the description (their
 *   `BaseAdapter::createTable()`).
 * - Post meta `_ninja_table_columns` is a PHP-serialized LIST of column
 *   arrays -- `key`, `name`, `data_type`, `breakpoints`, `dateFormat`, ...
 *   (their `TableSettings::getTableColumns()` reads it with a plain
 *   `get_post_meta( ..., true )`).
 * - Post meta `_ninja_table_settings` is a PHP-serialized settings array
 *   (`perPage`, `show_all`, `enable_search`, `column_sorting`,
 *   `sorting_type`, `default_sorting`, `library`, `limit_rows`, ...), with
 *   the defaults of `TableSettings::getDefaultSettings()` when absent.
 * - Post meta `_ninja_tables_data_provider` names where the rows live;
 *   absent means `'default'` (`TableSettings::getDataProvider()`).
 * - For the default provider on the FooTable engine, rows live in the shared
 *   `{prefix}ninja_table_items` table (`database/Migrations/
 *   NinjaTableItemsMigrator.php`): `id`, `position`, `table_id`, `owner_id`,
 *   `attribute`, `settings`, `value`, `created_at`, `updated_at`. `value` is
 *   ONE JSON object per row, keyed by column `key` (their
 *   `RowWriter::insertItems()` writes it with `wp_json_encode()`); `settings`
 *   is a PHP-serialized per-row style array (row/cell colours).
 * - The default provider on the DataTables engine (`library = datatables`,
 *   their `Engine::of()`) keeps its rows in a per-table
 *   `{prefix}ninja_tables_dt_{id}` table instead (dt#29; read file by file in
 *   `ninja-tables` trunk on 15 October 2026:
 *   `app/Modules/DataTables/Database/DynamicTableManager.php`,
 *   `Models/DynamicRow.php`, `Handlers/ItemsHandler.php`,
 *   `Services/Render/DataTablesRenderer.php`). That table has six system
 *   columns (`__id` auto-increment, `__position`, `__owner_id`,
 *   `__settings`, `__created_at`, `__updated_at`) plus ONE `TEXT` column per
 *   Ninja column, named by their `sanitizeColumnName()` (every character
 *   outside `a-zA-Z0-9_` becomes `_`, a leading digit gets `col_`, cut at 64)
 *   -- mirrored by `dt_column_name()`. A column is only ever ADDED there
 *   (`syncColumns()`; nothing drops one), so a deleted Ninja column leaves
 *   its storage column behind. Arrays are stored `json_encode()`d; their
 *   `DynamicRow::mapRowToUserKeys()` decodes a value that starts with `[` or
 *   `{` and is valid JSON, and reads NULL as ''. Their own reads order by
 *   `__position` (DESC only for `default_sorting = new_first`, which their
 *   renderer also assumes when the setting is absent) with an ascending
 *   `__id` tie-breaker -- `dt_rows()` uses exactly that.
 *
 * ROW ORDER is their own: `DefaultProvider::data()` orders by `position` for
 * manual sorting, else by `created_at` (oldest first unless
 * `default_sorting = new_first`). Their query has no tie-breaker; this class
 * adds `id` in the same direction so paging is deterministic -- rows that
 * share a timestamp keep their insertion order, which is also the order
 * their own `RowWriter` minted them in.
 *
 * @since 3.17.0
 */
final class NinjaTablesSource {

	public const POST_TYPE     = 'ninja-table';
	public const META_COLUMNS  = '_ninja_table_columns';
	public const META_SETTINGS = '_ninja_table_settings';
	public const META_PROVIDER = '_ninja_tables_data_provider';
	public const META_CSS      = '_ninja_tables_custom_css';
	public const META_JS       = '_ninja_tables_custom_js';
	public const META_FILTERS  = '_ninja_table_custom_filters';
	public const META_CAPTION  = '_ninja_table_caption';
	public const ITEMS_TABLE   = 'ninja_table_items';

	/** The DataTables engine's per-table rows table: this prefix plus the table id. */
	public const DT_TABLE_PREFIX = 'ninja_tables_dt_';

	/** The two row stores a default-provider table can use (their `Engine` constants). */
	public const ENGINE_FOOTABLE   = 'footable';
	public const ENGINE_DATATABLES = 'datatables';

	/** Their `DynamicTableManager::getSystemColumns()` -- bookkeeping, never a Ninja column's value. */
	public const DT_SYSTEM_COLUMNS = array( '__id', '__position', '__owner_id', '__settings', '__created_at', '__updated_at' );

	/**
	 * Bounds how many tables one listing surfaces -- this codebase's "no
	 * unbounded query" discipline (`Data\TableRepository::MAX_LIMIT`).
	 * Truncation is reported, never silent.
	 */
	public const MAX_TABLES = 500;

	/** Rows per SELECT when streaming a table's items. */
	public const CHUNK = 500;

	/**
	 * The row orders Ninja Tables itself renders with, as this class's
	 * vocabulary: manual (`position`), oldest first, newest first.
	 */
	public const ORDER_MANUAL     = 'manual';
	public const ORDER_OLD_FIRST  = 'old_first';
	public const ORDER_NEW_FIRST  = 'new_first';
	private const ORDER_BY_CLAUSE = array(
		self::ORDER_MANUAL    => 'position ASC, id ASC',
		self::ORDER_OLD_FIRST => 'created_at ASC, id ASC',
		self::ORDER_NEW_FIRST => 'created_at DESC, id DESC',
	);

	/**
	 * The DataTables engine's two orders: `__position` ascending, or
	 * descending for "newest first" -- always with their ascending `__id`
	 * tie-breaker (`DynamicRow::getAll()`).
	 */
	public const ORDER_DT_POSITION      = 'dt_position';
	public const ORDER_DT_POSITION_DESC = 'dt_position_desc';
	private const DT_ORDER_BY_CLAUSE    = array(
		self::ORDER_DT_POSITION      => '`__position` ASC, `__id` ASC',
		self::ORDER_DT_POSITION_DESC => '`__position` DESC, `__id` ASC',
	);

	/** Post statuses a migration offers: Ninja's own list minus the trash. */
	private const LIVE_STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	public function items_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::ITEMS_TABLE;
	}

	/**
	 * Whether the shared rows table exists. A SELECT probe rather than SHOW
	 * TABLES for the reason `WpDataTableSource::exists()` documents (the
	 * test suite's temporary tables are invisible to SHOW TABLES on
	 * MariaDB), with $wpdb's error echo suppressed for the one statement: a
	 * site that never ran Ninja Tables is the common case, not an error.
	 */
	public function items_table_exists(): bool {
		return $this->probe( $this->items_table() );
	}

	/**
	 * One DataTables-engine table's rows table. The id is an integer, so the
	 * name is the prefix, a fixed constant and digits -- their own
	 * `getTableName()`.
	 */
	public function dt_table( int $post_id ): string {
		global $wpdb;

		return $wpdb->prefix . self::DT_TABLE_PREFIX . max( 0, $post_id );
	}

	/** Whether a DataTables-engine table's own rows table exists (the same quiet probe). */
	public function dt_table_exists( int $post_id ): bool {
		return $this->probe( $this->dt_table( $post_id ) );
	}

	/**
	 * Which row store a definition's rows live in: the DataTables engine's
	 * per-table store only for the default provider with `library =
	 * datatables` (their `Engine::of()`), the shared items table otherwise.
	 *
	 * @param array<string,mixed> $def Shape from load().
	 */
	public static function engine( array $def ): string {
		$library = $def['settings']['library'] ?? null;

		return 'default' === ( $def['provider'] ?? 'default' ) && self::ENGINE_DATATABLES === $library ? self::ENGINE_DATATABLES : self::ENGINE_FOOTABLE;
	}

	/**
	 * The storage column a Ninja column key has in a DataTables-engine
	 * table: their `DynamicTableManager::sanitizeColumnName()`, character for
	 * character.
	 */
	public static function dt_column_name( string $key ): string {
		$name = (string) preg_replace( '/[^a-zA-Z0-9_]/', '_', $key );
		if ( 1 === preg_match( '/^[0-9]/', $name ) ) {
			$name = 'col_' . $name;
		}

		return substr( $name, 0, 64 );
	}

	/**
	 * A SELECT probe on one of OUR computed table names (prefix + constant
	 * [+ digits]); see items_table_exists().
	 */
	private function probe( string $table ): bool {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix plus a fixed constant; a single-row probe. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		$result = $wpdb->query( "SELECT 1 FROM {$table} LIMIT 1" );
		$wpdb->suppress_errors( $previous );

		return false !== $result;
	}

	/**
	 * Whether Ninja Tables left any table behind on this site -- active, or
	 * deactivated with its data intact. One bounded SELECT on core's posts
	 * table; the post type need not be registered.
	 */
	public function is_available(): bool {
		return array() !== $this->table_ids()['ids'];
	}

	/**
	 * Every non-trashed `ninja-table` post id, oldest first (Ninja's own
	 * ids ascend with creation), bounded at MAX_TABLES.
	 *
	 * @return array{ids: int[], truncated: bool}
	 */
	public function table_ids(): array {
		global $wpdb;

		[ $publish, $draft, $pending, $private, $future ] = self::LIVE_STATUSES;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a bounded, fully prepared read of core's posts table.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ( %s, %s, %s, %s, %s ) ORDER BY ID ASC LIMIT %d", self::POST_TYPE, $publish, $draft, $pending, $private, $future, self::MAX_TABLES + 1 ) );
		$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );

		return array(
			'ids'       => array_slice( $ids, 0, self::MAX_TABLES ),
			'truncated' => count( $ids ) > self::MAX_TABLES,
		);
	}

	/**
	 * One table's definition: name, description, raw column list, raw
	 * settings, provider, the presence of the features this importer names
	 * rather than migrates, and its stored row count. Null when the id is not
	 * a live `ninja-table` post. Columns or settings meta that did not
	 * unserialize to an array come back as `array()` with `columns_valid`
	 * false -- surfaced as a named refusal, never silently treated as empty.
	 * `engine` names the row store (`engine()`), and `row_count` counts THAT
	 * store's rows.
	 *
	 * @return array{
	 *     id: int,
	 *     name: string,
	 *     description: string,
	 *     columns: array<int,array<string,mixed>>,
	 *     columns_valid: bool,
	 *     settings: array<string,mixed>,
	 *     provider: string,
	 *     engine: string,
	 *     has_custom_css: bool,
	 *     has_custom_js: bool,
	 *     has_custom_filters: bool,
	 *     caption: string,
	 *     row_count: int
	 * }|null
	 */
	public function load( int $post_id ): ?array {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post || self::POST_TYPE !== $post->post_type || ! in_array( $post->post_status, self::LIVE_STATUSES, true ) ) {
			return null;
		}

		$columns  = get_post_meta( $post_id, self::META_COLUMNS, true );
		$valid    = is_array( $columns ) && array() !== $columns;
		$settings = get_post_meta( $post_id, self::META_SETTINGS, true );
		$provider = get_post_meta( $post_id, self::META_PROVIDER, true );

		$list = array();
		if ( $valid ) {
			foreach ( $columns as $column ) {
				if ( ! is_array( $column ) || ! isset( $column['key'] ) || ! is_scalar( $column['key'] ) || '' === (string) $column['key'] ) {
					// A column with no key can hold no value (rows are keyed
					// by it), so the definition as a whole is not readable.
					$valid = false;
					break;
				}
				$list[] = $column;
			}
		}

		$settings = is_array( $settings ) ? $settings : array();
		$provider = is_string( $provider ) && '' !== $provider ? $provider : 'default';
		$engine   = self::engine(
			array(
				'provider' => $provider,
				'settings' => $settings,
			)
		);

		return array(
			'id'                 => $post_id,
			'name'               => (string) $post->post_title,
			'description'        => (string) $post->post_content,
			'columns'            => $valid ? $list : array(),
			'columns_valid'      => $valid,
			'settings'           => $settings,
			'provider'           => $provider,
			'engine'             => $engine,
			'has_custom_css'     => '' !== trim( self::meta_string( $post_id, self::META_CSS ) ),
			'has_custom_js'      => '' !== trim( self::meta_string( $post_id, self::META_JS ) ),
			'has_custom_filters' => ! empty( get_post_meta( $post_id, self::META_FILTERS, true ) ),
			'caption'            => self::meta_string( $post_id, self::META_CAPTION ),
			'row_count'          => $this->count_rows( $post_id, $engine ),
		);
	}

	/**
	 * Stored rows for one table in the given engine's store; 0 when that
	 * store is absent.
	 */
	public function count_rows( int $post_id, string $engine = self::ENGINE_FOOTABLE ): int {
		global $wpdb;

		if ( self::ENGINE_DATATABLES === $engine ) {
			if ( ! $this->dt_table_exists( $post_id ) ) {
				return 0;
			}
			$table = $this->dt_table( $post_id );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix plus a fixed constant plus an integer id; no request value is interpolated.
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		}

		if ( ! $this->items_table_exists() ) {
			return 0;
		}

		$table = $this->items_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a prefix + fixed constant; the id goes through a placeholder. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE table_id = %d", $post_id ) );
	}

	/**
	 * Streams one table's item rows RAW, in the given order, CHUNK rows per
	 * SELECT. `value` and `settings` stay undecoded strings: judging them
	 * (malformed JSON, oversize, structured cells) is
	 * `NinjaTablesMapper`'s job, so a bad row is named there rather than
	 * silently normalized here.
	 *
	 * OFFSET paging is deterministic here because every order in
	 * ORDER_BY_CLAUSE ends in the unique `id`; the importer reads a table in
	 * one request, so rows are not being edited under the cursor by Ninja's
	 * own admin in between chunks in any realistic sense -- and if they were,
	 * the importer's validation pass and write pass would disagree on the
	 * count, which it checks.
	 *
	 * @return \Generator<int,array{id:int,position:int|null,owner_id:int,value:string,settings:string}>
	 */
	public function rows( int $post_id, string $order ): \Generator {
		global $wpdb;

		$order_by = self::ORDER_BY_CLAUSE[ $order ] ?? self::ORDER_BY_CLAUSE[ self::ORDER_OLD_FIRST ];
		$table    = $this->items_table();
		$offset   = 0;

		for ( ;; ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a prefix + fixed constant, $order_by comes from this class's own constant map; every runtime value goes through a placeholder. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT id, position, owner_id, value, settings FROM {$table} WHERE table_id = %d ORDER BY {$order_by} LIMIT %d OFFSET %d", $post_id, self::CHUNK, $offset ),
				ARRAY_A
			);
			// phpcs:enable

			if ( ! is_array( $rows ) || array() === $rows ) {
				return;
			}

			foreach ( $rows as $row ) {
				yield array(
					'id'       => (int) $row['id'],
					'position' => null === $row['position'] ? null : (int) $row['position'],
					'owner_id' => (int) $row['owner_id'],
					'value'    => null === $row['value'] ? '' : (string) $row['value'],
					'settings' => null === $row['settings'] ? '' : (string) $row['settings'],
				);
			}

			if ( count( $rows ) < self::CHUNK ) {
				return;
			}

			$offset += self::CHUNK;
		}
	}

	/**
	 * Streams one DataTables-engine table's rows RAW, in the given order
	 * (`ORDER_DT_POSITION` or `ORDER_DT_POSITION_DESC`), CHUNK rows per
	 * SELECT: `id` (`__id`), `settings` (`__settings`, undecoded) and
	 * `columns` -- every NON-system storage column name => its raw value
	 * (null for SQL NULL). Which storage column belongs to which Ninja
	 * column, and what a value means, is `NinjaTablesMapper::dt_values()`'s
	 * job, so a leftover column is counted there rather than dropped here.
	 * `SELECT *` because the user columns are whatever their `syncColumns()`
	 * added over the table's life -- the set this class must not guess.
	 *
	 * @return \Generator<int,array{id:int,settings:string,columns:array<string,string|null>}>
	 */
	public function dt_rows( int $post_id, string $order ): \Generator {
		global $wpdb;

		$order_by = self::DT_ORDER_BY_CLAUSE[ $order ] ?? self::DT_ORDER_BY_CLAUSE[ self::ORDER_DT_POSITION ];
		$table    = $this->dt_table( $post_id );
		$offset   = 0;
		$system   = array_flip( self::DT_SYSTEM_COLUMNS );

		for ( ;; ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a prefix + fixed constant + integer id, $order_by comes from this class's own constant map; the paging values go through placeholders. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$table} ORDER BY {$order_by} LIMIT %d OFFSET %d", self::CHUNK, $offset ),
				ARRAY_A
			);
			// phpcs:enable

			if ( ! is_array( $rows ) || array() === $rows ) {
				return;
			}

			foreach ( $rows as $row ) {
				$columns = array();
				foreach ( $row as $name => $value ) {
					if ( ! isset( $system[ (string) $name ] ) ) {
						$columns[ (string) $name ] = null === $value ? null : (string) $value;
					}
				}

				yield array(
					'id'       => (int) ( $row['__id'] ?? 0 ),
					'settings' => isset( $row['__settings'] ) ? (string) $row['__settings'] : '',
					'columns'  => $columns,
				);
			}

			if ( count( $rows ) < self::CHUNK ) {
				return;
			}

			$offset += self::CHUNK;
		}
	}

	private static function meta_string( int $post_id, string $key ): string {
		$value = get_post_meta( $post_id, $key, true );

		return is_scalar( $value ) ? (string) $value : '';
	}
}
