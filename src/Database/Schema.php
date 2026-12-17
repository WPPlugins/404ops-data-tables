<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Database;

defined( 'ABSPATH' ) || exit;

/**
 * All fifteen custom tables, created and migrated by a version-checked dbDelta
 * run guarded by an add_option() concurrency lock.
 *
 * Three rules are load-bearing and must survive every future edit:
 *
 * 1. Plain `CREATE TABLE`, never `CREATE TABLE IF NOT EXISTS`. With
 *    `IF NOT EXISTS`, dbDelta silently never ALTERs an existing table, so new
 *    columns land on fresh installs only and every upgrade path is broken.
 * 2. Every integer column declares a display width matching what MySQL stores
 *    back. `BIGINT(20) UNSIGNED` stores as `bigint(20) unsigned`;
 *    `INT(10) UNSIGNED` as `int(10) unsigned`; a SIGNED int is `INT(11)`, not
 *    `INT(10)`. dbDelta compares the declared definition against
 *    `SHOW CREATE TABLE` as TEXT, so a mismatch means a no-op `ALTER TABLE` on
 *    every `maybe_upgrade()` -- which runs on every request.
 * 3. `DATETIME NULL DEFAULT NULL`, never `DEFAULT '0000-00-00 00:00:00'`
 *    (MySQL 8 strict mode rejects zero dates). Every DATETIME value is written
 *    from `Support\Clock::now_mysql()`; no column has a time-valued default.
 *
 * 1.9.0 adds `ops404_dt_tables.folder` (dt#21 table folders, see
 * `Table\Folder`): a plain additive column plus `KEY folder`, which dbDelta
 * adds on upgrade with the default '' (Unfiled) for every existing table.
 * It is `utf8mb4_bin` on the default adapter, like the index text columns,
 * so folder labels match exactly.
 *
 * The lock's value is the FIXED constant 1, never a timestamp or request id:
 * `add_option()`'s boolean return is only a reliable acquire signal because
 * core's `INSERT ... ON DUPLICATE KEY UPDATE` reports "no rows changed" for a
 * byte-identical value. A varying value makes every acquire succeed. There is
 * no expiry -- a request that dies mid-upgrade before the `finally` holds the
 * lock until it is cleared manually; that is documented rather than papered
 * over with a TTL that would reintroduce the race.
 *
 * @since 0.1.0
 */
final class Schema {

	public const LEGACY_NAMES = 'ops404_data_tables_legacy_names';

	public const SCHEMA_VERSION      = '1.9.0';
	public const VERSION_OPTION      = 'ops404_data_tables_schema_version';
	public const UPGRADE_LOCK_OPTION = 'ops404_data_tables_schema_upgrade_lock';

	public const TABLES           = 'ops404_dt_tables';
	public const ROWS             = 'ops404_dt_rows';
	public const INDEX            = 'ops404_dt_index';
	public const INDEX_STATE      = 'ops404_dt_index_state';
	public const FACET_SETS       = 'ops404_dt_facet_sets';
	public const FACET_GROUPS     = 'ops404_dt_facet_groups';
	public const SEARCH_DOCUMENTS = 'ops404_dt_search_documents';
	public const FORMULA_ROWS     = 'ops404_dt_formula_rows';
	public const SYNC_LOG         = 'ops404_dt_sync_log';
	public const EDITS            = 'ops404_dt_edits';
	public const WRITE_LOG        = 'ops404_dt_write_log';
	public const AI_LOG           = 'ops404_dt_ai_log';
	public const SNAPSHOTS        = 'ops404_dt_snapshots';
	public const USAGE            = 'ops404_dt_usage';
	public const FORM_ENTRIES     = 'ops404_dt_form_entries';

	private const LOCK_VALUE = 1;

	public static function tables_table(): string {
		return self::prefixed( self::TABLES );
	}

	public static function rows_table(): string {
		return self::prefixed( self::ROWS );
	}

	public static function index_table(): string {
		return self::prefixed( self::INDEX );
	}

	public static function index_state_table(): string {
		return self::prefixed( self::INDEX_STATE );
	}

	public static function search_documents_table(): string {
		return self::prefixed( self::SEARCH_DOCUMENTS );
	}

	public static function formula_rows_table(): string {
		return self::prefixed( self::FORMULA_ROWS );
	}

	public static function facet_sets_table(): string {
		return self::prefixed( self::FACET_SETS );
	}

	public static function facet_groups_table(): string {
		return self::prefixed( self::FACET_GROUPS );
	}

	public static function sync_log_table(): string {
		return self::prefixed( self::SYNC_LOG );
	}

	public static function write_log_table(): string {
		return self::prefixed( self::WRITE_LOG );
	}

	public static function edits_table(): string {
		return self::prefixed( self::EDITS );
	}

	public static function ai_log_table(): string {
		return self::prefixed( self::AI_LOG );
	}

	public static function snapshots_table(): string {
		return self::prefixed( self::SNAPSHOTS );
	}

	public static function usage_table(): string {
		return self::prefixed( self::USAGE );
	}

	public static function form_entries_table(): string {
		return self::prefixed( self::FORM_ENTRIES );
	}

	/**
	 * @return string[]
	 */
	public static function all_tables(): array {
		return array(
			self::tables_table(),
			self::rows_table(),
			self::index_table(),
			self::index_state_table(),
			self::search_documents_table(),
			self::formula_rows_table(),
			self::facet_groups_table(),
			self::facet_sets_table(),
			self::sync_log_table(),
			self::write_log_table(),
			self::edits_table(),
			self::ai_log_table(),
			self::snapshots_table(),
			self::usage_table(),
			self::form_entries_table(),
		);
	}

	private static function prefixed( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . $name;
	}

	/**
	 * Called DIRECTLY from Plugin::boot(), never via add_action(). See that
	 * call site's own comment.
	 */
	public static function register(): void {
		self::maybe_upgrade();
	}

	public static function activate(): void {
		self::record_legacy_names();
		if ( self::create_tables() ) {
			update_option( self::VERSION_OPTION, self::target_version(), false );
		}
	}

	public static function maybe_upgrade(): void {
		self::record_legacy_names();
		if ( self::target_version() === get_option( self::VERSION_OPTION ) ) {
			return;
		}

		// A caller that fails to acquire backs off completely: no dbDelta, no
		// version write, no blocking.
		if ( ! add_option( self::UPGRADE_LOCK_OPTION, self::LOCK_VALUE, '', false ) ) {
			return;
		}

		try {
			if ( self::create_tables() ) {
				update_option( self::VERSION_OPTION, self::target_version(), false );
			}
		} finally {
			delete_option( self::UPGRADE_LOCK_OPTION );
		}
	}

	/** Capture whether this site used the old public names before creating its schema. */
	private static function record_legacy_names(): void {
		if ( false === get_option( self::LEGACY_NAMES, false ) ) {
			add_option( self::LEGACY_NAMES, get_option( self::VERSION_OPTION ) ? 'yes' : 'no', '', true );
		}
	}

	/** Adapter changes must trigger the optional index-storage migration. */
	private static function target_version(): string {
		return self::indexed_adapter() ? self::SCHEMA_VERSION : self::SCHEMA_VERSION . '-legacy-adapter';
	}

	private static function indexed_adapter(): bool {
		global $wpdb;
		return is_object( $wpdb ) && \wpdb::class === get_class( $wpdb ) && $wpdb->__get( 'dbh' ) instanceof \mysqli;
	}

	private static function create_tables(): bool {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$indexed = self::indexed_adapter();
		// Widen text and its index atomically before dbDelta tries to change a
		// VARCHAR covered by an old full-column index into a TEXT column.
		if ( $indexed && ! self::upgrade_index_values() ) {
			return false;
		}
		foreach ( self::ddl( $charset, $indexed ) as $sql ) {
			dbDelta( $sql );
		}
		if ( ! $indexed ) {
			return true;
		}
		// dbDelta compares only the CHAR(64) type token and therefore cannot
		// migrate a collation-only change from ascii_bin to utf8mb4_bin.
		// Keep this inside the existing upgrade lock and verify both tables
		// before allowing the schema version to advance.
		if ( ! self::upgrade_formula_hash_collations() ) {
			return false;
		}
		if ( ! self::upgrade_index_values( false ) ) {
			return false;
		}
		$state = self::index_state_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier; verify the new state table exists before advancing the schema version. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$fields = $wpdb->get_col( "SHOW COLUMNS FROM {$state}" );
		return is_array( $fields ) && ! self::database_failed() && array() === array_diff( array( 'table_id', 'batch_id', 'state', 'generation', 'build_token', 'definition_hash', 'formula_graph_hash', 'formula_schema_hash', 'logical_columns', 'formula_verify_cursor', 'formula_verify_rows', 'projection_hash', 'projection_columns_json', 'cursor_id', 'rows_done', 'total_rows', 'max_text_bytes', 'facet_version', 'facet_cursor', 'facet_build_ms', 'reason' ), $fields ) && self::search_documents_ready() && self::formula_materialization_ready() && self::facet_summaries_ready();
	}

	/** Full text is stored; the 191-character prefix is only an accelerator. */
	private static function upgrade_index_values( bool $allow_missing = true ): bool {
		global $wpdb;
		$index = self::index_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $index ) ) ) ) {
			return $allow_missing && '' === $wpdb->last_error;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$fields = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$index}", ARRAY_A );
		if ( ! is_array( $fields ) || '' !== $wpdb->last_error ) {
			return false;
		}
		$map = array();
		foreach ( $fields as $field ) {
			$map[ $field['Field'] ] = $field;
		}
		$changes = array();
		foreach ( array( 'str_val', 'search_val' ) as $name ) {
			if ( ! isset( $map[ $name ] ) ) {
				$changes[] = "ADD {$name} TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL";
			} elseif ( 'text' !== strtolower( $map[ $name ]['Type'] ) || 'utf8mb4_bin' !== $map[ $name ]['Collation'] ) {
				$changes[] = "MODIFY {$name} TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin " . ( 'str_val' === $name ? 'NOT NULL' : 'NULL' );
			}
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier and index name. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$keys = $wpdb->get_results( "SHOW INDEX FROM {$index} WHERE Key_name = 'sort_str'", ARRAY_A );
		if ( ! is_array( $keys ) || self::database_failed() ) {
			return false;
		}
		$prefix = false;
		foreach ( $keys as $key ) {
			if ( 'str_val' === $key['Column_name'] && 191 === (int) $key['Sub_part'] ) {
				$prefix = true;
			}
		}
		if ( ! $prefix ) {
			if ( array() !== $keys ) {
				array_unshift( $changes, 'DROP INDEX sort_str' );
			}
			$changes[] = 'ADD KEY sort_str (table_id, batch_id, col_key, str_val(191), row_id)';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema identifier and closed migration fragments only. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		return array() === $changes || false !== $wpdb->query( "ALTER TABLE {$index} " . implode( ', ', $changes ) );
	}

	/** Verify actual storage before a schema version or projection can be ready. */
	public static function search_documents_ready(): bool {
		global $wpdb;
		$table = self::search_documents_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$fields = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$table}", ARRAY_A );
		if ( ! is_array( $fields ) || self::database_failed() ) {
			return false;
		}
		$columns = array();
		foreach ( $fields as $field ) {
			$columns[ $field['Field'] ] = $field;
		}
		if ( array() !== array_diff( array( 'table_id', 'batch_id', 'generation', 'row_id', 'search_text' ), array_keys( $columns ) ) || 'mediumtext' !== strtolower( $columns['search_text']['Type'] ) || 'utf8mb4_bin' !== $columns['search_text']['Collation'] || 'NO' !== $columns['search_text']['Null'] || 'char(32)' !== strtolower( $columns['generation']['Type'] ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier and key name. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$keys = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name = 'PRIMARY'", ARRAY_A );
		if ( ! is_array( $keys ) || self::database_failed() ) {
			return false;
		}
		usort( $keys, static fn( array $left, array $right ): int => (int) $left['Seq_in_index'] <=> (int) $right['Seq_in_index'] );
		if ( array( 'table_id', 'batch_id', 'generation', 'row_id' ) !== array_column( $keys, 'Column_name' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
		return ! self::database_failed() && 'InnoDB' === $engine;
	}

	/** Verify payload storage and the widened, state-aware typed-cell schema. */
	public static function formula_materialization_ready(): bool {
		global $wpdb;
		$definitions = array(
			self::index_table()        => array(
				'num_val'     => 'decimal(42,12)',
				'value_state' => 'tinyint',
				'error_code'  => 'varchar(32)',
			),
			self::index_state_table()  => array(
				'formula_graph_hash'    => 'char(64)',
				'formula_schema_hash'   => 'char(64)',
				'logical_columns'       => 'int',
				'formula_verify_cursor' => 'bigint',
				'formula_verify_rows'   => 'bigint',
			),
			self::formula_rows_table() => array(
				'table_id'          => 'bigint',
				'batch_id'          => 'bigint',
				'generation'        => 'char(32)',
				'row_id'            => 'bigint',
				'graph_hash'        => 'char(64)',
				'payload_json'      => 'longtext',
				'payload_hash'      => 'char(64)',
				'verification_hash' => 'char(64)',
			),
		);
		foreach ( $definitions as $table => $expected ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
			$fields = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$table}", ARRAY_A );
			if ( ! is_array( $fields ) || self::database_failed() ) {
				return false;
			}
			$actual  = array();
			$details = array();
			foreach ( $fields as $field ) {
				$actual[ $field['Field'] ]  = strtolower( (string) $field['Type'] );
				$details[ $field['Field'] ] = $field;
			}
			foreach ( $expected as $name => $type ) {
				if ( ! isset( $actual[ $name ] ) || ( in_array( $type, array( 'bigint', 'int', 'tinyint' ), true ) ? 0 !== strpos( $actual[ $name ], $type ) : $actual[ $name ] !== $type ) ) {
					return false;
				}
			}
			foreach ( array_keys( $expected ) as $name ) {
				$nullable = self::index_table() === $table && 'num_val' === $name;
				if ( ( $nullable ? 'YES' : 'NO' ) !== $details[ $name ]['Null'] ) {
					return false;
				}
			}
			foreach ( array( 'formula_graph_hash', 'formula_schema_hash', 'graph_hash', 'payload_hash', 'verification_hash' ) as $hash ) {
				if ( isset( $details[ $hash ] ) && 'utf8mb4_bin' !== $details[ $hash ]['Collation'] ) {
					return false;
				}
			}
			if ( isset( $details['payload_json'] ) && 'utf8mb4_bin' !== $details['payload_json']['Collation'] ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
			if ( self::database_failed() || 'InnoDB' !== $engine ) {
				return false;
			}
		}
		$table = self::formula_rows_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
		$keys = $wpdb->get_results( "SHOW INDEX FROM {$table} WHERE Key_name='PRIMARY'", ARRAY_A );
		if ( ! is_array( $keys ) || self::database_failed() ) {
			return false;
		}
		usort( $keys, static fn( array $left, array $right ): int => (int) $left['Seq_in_index'] <=> (int) $right['Seq_in_index'] );
		return array( 'table_id', 'batch_id', 'generation', 'row_id' ) === array_column( $keys, 'Column_name' );
	}

	/** Verify additive summary storage before marking schema/build completion. */
	public static function facet_summaries_ready(): bool {
		global $wpdb;
		$definitions = array(
			self::facet_sets_table()   => array( 'id', 'table_id', 'batch_id', 'generation', 'col_key', 'ready', 'group_count', 'total_rows', 'build_ms' ),
			self::facet_groups_table() => array( 'set_id', 'ordinal', 'representative_row_id', 'matches' ),
		);
		foreach ( $definitions as $table => $expected ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
			$fields = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$table}", ARRAY_A );
			if ( ! is_array( $fields ) || self::database_failed() || array() !== array_diff( $expected, array_column( $fields, 'Field' ) ) ) {
				return false;
			}
			foreach ( $fields as $field ) {
				if ( ! in_array( $field['Field'], $expected, true ) ) {
					continue;
				}
				$type       = strtolower( $field['Type'] );
				$valid_type = in_array( $field['Field'], array( 'generation', 'col_key', 'ready' ), true )
					? ( 'generation' === $field['Field'] ? 'char(32)' === $type : ( 'col_key' === $field['Field'] ? 'varchar(64)' === $type : 1 === preg_match( '/^tinyint(?:\([0-9]+\))? unsigned$/', $type ) ) )
					: 1 === preg_match( '/^bigint(?:\([0-9]+\))? unsigned$/', $type );
				if ( ! $valid_type || 'NO' !== $field['Null'] || ( 'id' === $field['Field'] && 'auto_increment' !== $field['Extra'] ) ) {
					return false;
				}
			}
			// The fixed ordinal range and exact set identity require these full unique keys.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
			$indexes = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );
			if ( ! is_array( $indexes ) || self::database_failed() ) {
				return false;
			}
			$required = self::facet_sets_table() === $table ? array(
				'PRIMARY'      => array( 'id' ),
				'owner_column' => array( 'table_id', 'batch_id', 'generation', 'col_key' ),
			) : array( 'PRIMARY' => array( 'set_id', 'ordinal' ) );
			foreach ( $required as $name => $key_columns ) {
				$parts = array_values( array_filter( $indexes, static fn( array $key ): bool => $name === $key['Key_name'] ) );
				usort( $parts, static fn( array $left, array $right ): int => (int) $left['Seq_in_index'] <=> (int) $right['Seq_in_index'] );
				if ( array_column( $parts, 'Column_name' ) !== $key_columns ) {
					return false;
				}
				foreach ( $parts as $part ) {
					if ( 0 !== (int) $part['Non_unique'] || null !== $part['Sub_part'] ) {
						return false;
					}
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
			if ( self::database_failed() || 'InnoDB' !== $engine ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Migrate formula hashes without rewriting their values.
	 *
	 * Each table uses one ALTER so a request interrupted between tables can
	 * safely retry: already-correct columns are skipped and the version remains
	 * old until every definition passes the postcheck.
	 */
	private static function upgrade_formula_hash_collations(): bool {
		global $wpdb;
		$tables = array(
			self::index_state_table()  => array(
				'formula_graph_hash'  => "CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT ''",
				'formula_schema_hash' => "CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT ''",
			),
			self::formula_rows_table() => array(
				'graph_hash'        => 'CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
				'payload_hash'      => 'CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL',
				'verification_hash' => "CHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT ''",
			),
		);
		foreach ( $tables as $table => $definitions ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
			$fields = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$table}", ARRAY_A );
			if ( ! is_array( $fields ) || self::database_failed() ) {
				return false;
			}
			$map = array();
			foreach ( $fields as $field ) {
				$map[ $field['Field'] ] = $field;
			}
			$changes = array();
			foreach ( $definitions as $name => $definition ) {
				$expected_default = in_array( $name, array( 'graph_hash', 'payload_hash' ), true ) ? null : '';
				if ( ! isset( $map[ $name ] ) || 'char(64)' !== strtolower( (string) $map[ $name ]['Type'] ) || 'utf8mb4_bin' !== $map[ $name ]['Collation'] || 'NO' !== $map[ $name ]['Null'] || $expected_default !== $map[ $name ]['Default'] ) {
					$changes[] = "MODIFY {$name} {$definition}";
				}
			}
			if ( $changes ) {
				$migration_sql = "ALTER TABLE {$table} " . implode( ', ', $changes );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- DDL on the fixed Schema table ($wpdb->prefix plus a constant) with column definitions from the closed map above; no request data reaches the statement, and an ALTER has nothing to cache.
				if ( false === $wpdb->query( $migration_sql ) || self::database_failed() ) {
					return false;
				}
			}
			// Re-read actual storage. A driver accepting the ALTER is not enough to
			// authorize the version write if it retained an old definition.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Fixed Schema identifier. Own-table schema probe or DDL: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, and it must observe the live schema, so it is never cached.
			$fields = $wpdb->get_results( "SHOW FULL COLUMNS FROM {$table}", ARRAY_A );
			if ( ! is_array( $fields ) || self::database_failed() ) {
				return false;
			}
			$map = array();
			foreach ( $fields as $field ) {
				$map[ $field['Field'] ] = $field;
			}
			foreach ( array_keys( $definitions ) as $name ) {
				$expected_default = in_array( $name, array( 'graph_hash', 'payload_hash' ), true ) ? null : '';
				if ( ! isset( $map[ $name ] ) || 'char(64)' !== strtolower( (string) $map[ $name ]['Type'] ) || 'utf8mb4_bin' !== $map[ $name ]['Collation'] || 'NO' !== $map[ $name ]['Null'] || $expected_default !== $map[ $name ]['Default'] ) {
					return false;
				}
			}
		}
		return true;
	}

	/** @phpstan-impure */
	private static function database_failed(): bool {
		global $wpdb;
		return '' !== $wpdb->last_error;
	}

	/**
	 * @return string[]
	 */
	private static function ddl( string $charset, bool $indexed = true ): array {
		$tables         = self::tables_table();
		$rows           = self::rows_table();
		$index          = self::index_table();
		$index_state    = self::index_state_table();
		$documents      = self::search_documents_table();
		$formula_rows   = self::formula_rows_table();
		$facet_sets     = self::facet_sets_table();
		$facet_groups   = self::facet_groups_table();
		$sync_log       = self::sync_log_table();
		$edits          = self::edits_table();
		$ai_log         = self::ai_log_table();
		$snapshots      = self::snapshots_table();
		$usage          = self::usage_table();
		$form_entries   = self::form_entries_table();
		$write_log      = self::write_log_table();
		$text_collation = $indexed ? ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin' : '';
		$text_type      = $indexed ? "TEXT{$text_collation} NOT NULL" : "VARCHAR(191) NOT NULL DEFAULT ''";
		$search_column  = $indexed ? "search_val TEXT{$text_collation} NULL," : '';
		$text_key       = $indexed ? 'str_val(191)' : 'str_val';

		$statements = array(
			"CREATE TABLE {$tables} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(191) NOT NULL DEFAULT '',
				slug VARCHAR(191) NOT NULL DEFAULT '',
				source_type VARCHAR(20) NOT NULL DEFAULT 'manual',
				source_ref TEXT NOT NULL,
				sync_schedule VARCHAR(20) NOT NULL DEFAULT 'manual',
				sync_new_cols VARCHAR(10) NOT NULL DEFAULT 'add',
				next_sync_at DATETIME NULL DEFAULT NULL,
				last_sync_at DATETIME NULL DEFAULT NULL,
				last_status VARCHAR(20) NOT NULL DEFAULT '',
				last_error TEXT NOT NULL,
				columns_json LONGTEXT NOT NULL,
				settings_json LONGTEXT NOT NULL,
				next_col_seq INT(10) UNSIGNED NOT NULL DEFAULT 1,
				active_batch_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				row_count INT(10) UNSIGNED NOT NULL DEFAULT 0,
				revision INT(10) UNSIGNED NOT NULL DEFAULT 0,
				is_template TINYINT(1) NOT NULL DEFAULT 0,
				folder VARCHAR(100){$text_collation} NOT NULL DEFAULT '',
				created_at DATETIME NULL DEFAULT NULL,
				updated_at DATETIME NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug),
				KEY next_sync (sync_schedule, next_sync_at),
				KEY folder (folder)
			) {$charset}",

			"CREATE TABLE {$rows} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				table_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				batch_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				row_index INT(10) UNSIGNED NOT NULL DEFAULT 0,
				data LONGTEXT NOT NULL,
				search_blob LONGTEXT NOT NULL,
				edit_revision INT(10) UNSIGNED NOT NULL DEFAULT 0,
				updated_at DATETIME NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY table_batch_index (table_id, batch_id, row_index)
			) {$charset}",

			"CREATE TABLE {$index} (
				table_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				batch_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				col_key VARCHAR(64) NOT NULL DEFAULT '',
				row_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				str_val {$text_type},
				{$search_column}
				num_val DECIMAL(42,12) NULL DEFAULT NULL,
				value_state TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
				error_code VARCHAR(32) NOT NULL DEFAULT '',
				PRIMARY KEY  (table_id, batch_id, col_key, row_id),
				KEY sort_str (table_id, batch_id, col_key, {$text_key}, row_id),
				KEY sort_num (table_id, batch_id, col_key, num_val, row_id)
			) {$charset}",

			"CREATE TABLE {$index_state} (
				table_id BIGINT(20) UNSIGNED NOT NULL,
				batch_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				state VARCHAR(16) NOT NULL DEFAULT 'absent',
				generation CHAR(32) NOT NULL DEFAULT '',
				build_token CHAR(32) NOT NULL DEFAULT '',
				definition_hash CHAR(64) NOT NULL DEFAULT '',
				formula_graph_hash CHAR(64){$text_collation} NOT NULL DEFAULT '',
				formula_schema_hash CHAR(64){$text_collation} NOT NULL DEFAULT '',
				logical_columns INT(10) UNSIGNED NOT NULL DEFAULT 0,
				formula_verify_cursor BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				formula_verify_rows BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				projection_hash CHAR(64) NOT NULL DEFAULT '',
				projection_columns_json LONGTEXT NULL,
				cursor_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				rows_done BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				total_rows BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				max_text_bytes INT(10) UNSIGNED NOT NULL DEFAULT 0,
				facet_version TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
				facet_cursor INT(10) UNSIGNED NOT NULL DEFAULT 0,
				facet_build_ms BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				reason VARCHAR(191) NOT NULL DEFAULT '',
				PRIMARY KEY  (table_id)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE {$documents} (
				table_id BIGINT(20) UNSIGNED NOT NULL,
				batch_id BIGINT(20) UNSIGNED NOT NULL,
				generation CHAR(32) NOT NULL,
				row_id BIGINT(20) UNSIGNED NOT NULL,
				search_text MEDIUMTEXT{$text_collation} NOT NULL,
				PRIMARY KEY  (table_id, batch_id, generation, row_id)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE {$formula_rows} (
				table_id BIGINT(20) UNSIGNED NOT NULL,
				batch_id BIGINT(20) UNSIGNED NOT NULL,
				generation CHAR(32) NOT NULL,
				row_id BIGINT(20) UNSIGNED NOT NULL,
				graph_hash CHAR(64){$text_collation} NOT NULL,
				payload_json LONGTEXT{$text_collation} NOT NULL,
				payload_hash CHAR(64){$text_collation} NOT NULL,
				verification_hash CHAR(64){$text_collation} NOT NULL DEFAULT '',
				PRIMARY KEY  (table_id,batch_id,generation,row_id)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE {$facet_sets} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				table_id BIGINT(20) UNSIGNED NOT NULL,
				batch_id BIGINT(20) UNSIGNED NOT NULL,
				generation CHAR(32) NOT NULL,
				col_key VARCHAR(64) NOT NULL,
				ready TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
				group_count BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				total_rows BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				build_ms BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY owner_column (table_id,batch_id,generation,col_key)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE {$facet_groups} (
				set_id BIGINT(20) UNSIGNED NOT NULL,
				ordinal BIGINT(20) UNSIGNED NOT NULL,
				representative_row_id BIGINT(20) UNSIGNED NOT NULL,
				matches BIGINT(20) UNSIGNED NOT NULL,
				PRIMARY KEY  (set_id,ordinal)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE {$sync_log} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				table_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				started_at DATETIME NULL DEFAULT NULL,
				finished_at DATETIME NULL DEFAULT NULL,
				status VARCHAR(20) NOT NULL DEFAULT '',
				reason VARCHAR(40) NOT NULL DEFAULT '',
				message TEXT NOT NULL,
				rows_in INT(10) UNSIGNED NOT NULL DEFAULT 0,
				rows_out INT(10) UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY table_started (table_id, started_at)
			) {$charset}",

			"CREATE TABLE {$write_log} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				table_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				row_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				op VARCHAR(16) NOT NULL DEFAULT '',
				actor_kind VARCHAR(8) NOT NULL DEFAULT '',
				actor_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				actor_email VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY table_created (table_id, created_at),
				KEY row_op (row_id, op)
			) {$charset}",

			"CREATE TABLE {$edits} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				table_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				row_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				col_key VARCHAR(64) NOT NULL DEFAULT '',
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				old_value LONGTEXT NOT NULL,
				new_value LONGTEXT NOT NULL,
				reverted TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY table_created (table_id, created_at),
				KEY row_col (row_id, col_key)
			) {$charset}",

			"CREATE TABLE {$ai_log} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				created_at DATETIME NULL DEFAULT NULL,
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				feature VARCHAR(32) NOT NULL DEFAULT '',
				provider VARCHAR(32) NOT NULL DEFAULT '',
				model VARCHAR(64) NOT NULL DEFAULT '',
				input_kind VARCHAR(32) NOT NULL DEFAULT '',
				input LONGTEXT NOT NULL,
				proposal LONGTEXT NOT NULL,
				edits LONGTEXT NOT NULL,
				decision VARCHAR(20) NOT NULL DEFAULT '',
				reject_reason VARCHAR(40) NOT NULL DEFAULT '',
				target_table_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				snapshot_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				approval_hash CHAR(64) NOT NULL DEFAULT '',
				est_cost_cents INT(10) UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY created (created_at),
				KEY target (target_table_id)
			) {$charset}",

			"CREATE TABLE {$snapshots} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				table_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				log_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				revision_before INT(10) UNSIGNED NOT NULL DEFAULT 0,
				payload LONGTEXT NOT NULL,
				applied TINYINT(1) NOT NULL DEFAULT 0,
				created_at DATETIME NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY table_created (table_id, created_at)
			) {$charset}",

			"CREATE TABLE {$usage} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				table_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				day DATE NOT NULL DEFAULT '1970-01-01',
				renders INT(10) UNSIGNED NOT NULL DEFAULT 0,
				interactions INT(10) UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				UNIQUE KEY table_day (table_id, day)
			) {$charset}",

			"CREATE TABLE {$form_entries} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				form_id VARCHAR(64) NOT NULL DEFAULT '',
				fields_json LONGTEXT NOT NULL,
				entry_json LONGTEXT NOT NULL,
				created_at DATETIME NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY form_created (form_id, created_at)
			) {$charset}",
		);
		if ( ! $indexed ) {
			// Existing Free adapters keep their eight-table SQL contract. The
			// query service cannot run there, so no readiness state can lie.
			$statements = array_values(
				array_filter(
					$statements,
					static function ( string $sql ) use ( $index_state, $documents, $formula_rows, $facet_sets, $facet_groups ): bool {
						return 0 !== strpos( $sql, "CREATE TABLE {$index_state} (" ) && 0 !== strpos( $sql, "CREATE TABLE {$documents} (" ) && 0 !== strpos( $sql, "CREATE TABLE {$formula_rows} (" ) && 0 !== strpos( $sql, "CREATE TABLE {$facet_sets} (" ) && 0 !== strpos( $sql, "CREATE TABLE {$facet_groups} (" );
					}
				)
			);
		}
		return $statements;
	}
}
