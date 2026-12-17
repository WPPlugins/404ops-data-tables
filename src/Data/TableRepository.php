<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Support\Clock;
use Ops404DataTables\Support\Settings;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes `ops404_dt_tables`.
 *
 * Every read method takes limit/offset from the start. Retrofitting a
 * no-LIMIT repository interface later is a frozen-contract problem, and an
 * unbounded list screen on an agency site with 400 tables is a memory fault
 * rather than a slow page.
 *
 * `bump_revision()` and `next_column_key()` must never let two concurrent AI
 * transforms both see revision 4 and both write 5. A plain `UPDATE x = x + 1`
 * followed by a separate `SELECT x` is NOT sufficient for that: the UPDATE is
 * atomic but the SELECT is a second round trip, so a second caller's UPDATE
 * can land in between and both callers' SELECTs then read the same final
 * value. Both methods instead use `UPDATE ... SET x = LAST_INSERT_ID(x + 1)`
 * followed by `SELECT LAST_INSERT_ID()` — `LAST_INSERT_ID()` is a
 * per-CONNECTION session value, so each caller's read reflects only the value
 * ITS OWN UPDATE set, never a sibling connection's, regardless of what either
 * UPDATE landed first.
 *
 * @since 0.1.0
 */
final class TableRepository {

	public const MAX_LIMIT = 200;

	/**
	 * The source-rules settings (dt#29) only update_source_pipeline() and a
	 * refresh's promotion write: transformations, the local-edit overlay,
	 * and the last refresh's outcome.
	 */
	public const SOURCE_PIPELINE_SETTINGS = array( \Ops404DataTables\Table\SourceTransforms::SETTING, \Ops404DataTables\Table\SourceOverlay::SETTING, \Ops404DataTables\Import\SourcePipeline::LAST );

	public function find( int $id, bool $current = false ): ?TableDef {
		global $wpdb;
		$table = Schema::tables_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema identifier and closed optional locking clause; id is prepared. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d' . ( $current && QueryLock::supported() ? ' FOR UPDATE' : '' ), $table, $id ), ARRAY_A );
		if ( $current && '' !== $wpdb->last_error ) {
			throw QueryException::database();
		}

		return is_array( $row ) ? TableDef::from_row( $row ) : null;
	}

	public function find_by_slug( string $slug ): ?TableDef {
		global $wpdb;
		$table = Schema::tables_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name is a fixed constant from Schema, never user input. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE slug = %s', $table, $slug ), ARRAY_A );

		return is_array( $row ) ? TableDef::from_row( $row ) : null;
	}

	/**
	 * The persisted source -> target map an importer needs to stay
	 * re-runnable. `source_type`/`source_ref` already exist on every table
	 * for the sync feature (e.g. `'csv'`/`'a-file-name.csv'`); a migration
	 * importer for a THIRD-PARTY plugin (e.g. `'tablepress'`/`'12'`, that
	 * plugin's own table id) is just another namespace in the same two
	 * columns, not a parallel table. `ORDER BY id ASC LIMIT 1` makes this
	 * deterministic even in the pathological case of two rows somehow
	 * sharing one (source_type, source_ref) pair -- which nothing in this
	 * class can create today, since every writer here goes through create()
	 * or update_source(), never a raw INSERT -- so this is a defensive
	 * ordering, not evidence such a row can occur.
	 */
	public function find_by_source( string $source_type, string $source_ref ): ?TableDef {
		global $wpdb;
		$table = Schema::tables_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE source_type = %s AND source_ref = %s ORDER BY id ASC LIMIT 1',
				$table,
				$source_type,
				$source_ref
			),
			ARRAY_A
		);

		return is_array( $row ) ? TableDef::from_row( $row ) : null;
	}

	/**
	 * @param string|null $folder NULL = every table; '' = Unfiled only; else
	 *                            exactly that folder (dt#21, Table\Folder).
	 * @return TableDef[]
	 */
	public function all( int $limit = 50, int $offset = 0, string $search = '', ?string $folder = null ): array {
		global $wpdb;

		$limit  = max( 1, min( self::MAX_LIMIT, $limit ) );
		$offset = max( 0, $offset );
		$table  = Schema::tables_table();
		$like   = '%' . $wpdb->esc_like( $search ) . '%';

		// Four literal statements rather than a composed WHERE: every query
		// this class runs stays a fixed string a scanner can read whole.
		if ( '' === $search && null === $folder ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a fixed constant from Schema.
			$sql = $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $table, $limit, $offset );
		} elseif ( null === $folder ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a fixed constant from Schema; the search term goes through a placeholder.
			$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE name LIKE %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, $like, $limit, $offset );
		} elseif ( '' === $search ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a fixed constant from Schema; the folder goes through a placeholder.
			$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE folder = %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, $folder, $limit, $offset );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a fixed constant from Schema; both values go through placeholders.
			$sql = $wpdb->prepare( 'SELECT * FROM %i WHERE name LIKE %s AND folder = %s ORDER BY id DESC LIMIT %d OFFSET %d', $table, $like, $folder, $limit, $offset );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the result of wpdb->prepare() immediately above. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? array_map( array( TableDef::class, 'from_row' ), $rows ) : array();
	}

	/** @param string|null $folder See all(). */
	public function count( string $search = '', ?string $folder = null ): int {
		global $wpdb;
		$table = Schema::tables_table();
		$like  = '%' . $wpdb->esc_like( $search ) . '%';

		if ( '' === $search && null === $folder ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant, aggregate count.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		}
		if ( null === $folder ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; the term goes through a placeholder.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE name LIKE %s', $table, $like ) );
		}
		if ( '' === $search ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; the folder goes through a placeholder.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE folder = %s', $table, $folder ) );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; both values go through placeholders.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE name LIKE %s AND folder = %s', $table, $like, $folder ) );
	}

	/**
	 * Every folder in use, with its table count: label => count, '' for
	 * Unfiled. Bounded by Table\Folder::MAX_FOLDERS in practice; the LIMIT
	 * is the hard ceiling should a race ever overshoot it.
	 *
	 * @return array<string,int>
	 */
	public function folder_counts(): array {
		global $wpdb;
		$table = Schema::tables_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; aggregate over an indexed column, no request data. Uncached by design, like every read in this class.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT folder, COUNT(*) AS tables FROM %i GROUP BY folder LIMIT 1000', $table ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['folder'] ] = (int) $row['tables'];
		}

		return $out;
	}

	/**
	 * Puts tables into one folder ('' = Unfiled): the editor's folder field
	 * and the list's "Move to folder" bulk action both land here. The caller
	 * owns capability, nonce and label validation (Table\Folder).
	 *
	 * Deliberately NARROW: one column, no `updated_at`, no revision bump.
	 * A folder is admin organisation; nothing a visitor, a cache key or a
	 * join's data fingerprint reads moves when a table changes folder.
	 * One prepared UPDATE per id (an interpolated IN list is what Plugin
	 * Check refuses). A missing id is skipped, not counted.
	 *
	 * @param list<int> $ids
	 * @return array{moved:int,failed:int}
	 */
	public function move_to_folder( array $ids, string $folder ): array {
		global $wpdb;
		$table  = Schema::tables_table();
		$moved  = 0;
		$failed = 0;

		foreach ( $ids as $id ) {
			// get_row(), not get_var(): get_var() answers NULL for an empty
			// string, so every Unfiled table ('') read as missing and no move
			// ever started from Unfiled.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; id goes through a placeholder; uncached by design (see find()).
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT folder FROM %i WHERE id = %d', $table, (int) $id ), ARRAY_A );
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( $folder === (string) $row['folder'] ) {
				++$moved;
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: fixed Schema identifier, values through placeholders; a write has nothing to cache.
			$result = $wpdb->update( $table, array( 'folder' => $folder ), array( 'id' => (int) $id ), array( '%s' ), array( '%d' ) );
			if ( false === $result ) {
				++$failed;
			} else {
				++$moved;
			}
		}

		return array(
			'moved'  => $moved,
			'failed' => $failed,
		);
	}

	/**
	 * @param array<string,mixed> $settings
	 * @param string              $folder   Only duplicate() passes one: a copy stays beside its original.
	 *                                      Imports and template-created tables start Unfiled.
	 * @return int the new table's id, or 0 if the insert failed.
	 *
	 * The explicit 0 is HARDENING, not a fix -- and it is worth being precise
	 * about which, because the obvious reading of the old line is wrong.
	 * `$wpdb->insert_id` looks like it could hand back the last SUCCESSFUL
	 * insert's id after a failure, which on a live site would be a real,
	 * unrelated table. It does not: `wpdb::_insert_replace_helper()` sets
	 * `$this->insert_id = 0` as its first statement, before it validates
	 * anything or runs a query, on every version this plugin supports (the
	 * line is present in 7.0, the declared minimum). A failed `insert()`
	 * therefore already answered 0.
	 *
	 * What this line buys is that the 0 is OURS. The contract callers rely on
	 * -- `Importer::import()` guards this with `find( $table_id )`, and
	 * `duplicate()` refuses to copy into it -- no longer rests on the first
	 * statement of a core method that nothing in this repository tests.
	 */
	public function create( string $name, string $source_type, string $source_ref, ColumnSet $columns, array $settings, string $folder = '' ): int {
		global $wpdb;

		$now      = Clock::now_mysql();
		$settings = array_merge( Settings::table_defaults(), $settings );
		/**
		 * Lets an installed extension preserve its opaque column-key high-water
		 * mark when settings are copied into a new table. Free remains complete
		 * when nothing is registered.
		 *
		 * @param int                 $next     First sequence after physical columns.
		 * @param array<string,mixed> $settings Complete copied settings.
		 * @param ColumnSet           $columns  Physical columns only.
		 */
		$next_sequence = apply_filters( 'ops404_data_tables_next_column_sequence', $columns->count() + 1, $settings, $columns );
		$next_sequence = self::valid_next_sequence( $next_sequence, $columns->count() + 1 );
		if ( \Ops404DataTables\Sync\Sources::PRIVATE_JSON === $source_type ) {
			$settings['public_query'] = array();
		}
		// Imports, duplicates and future template copies never inherit a
		// managed view's publication; its fail-closed marker remains intact.
		$settings = \Ops404DataTables\Frontend\ManagedView::unpublished_copy( $settings );
		// ...and never inherit the auto-refresh schedule either, for the same
		// reason the insert below hardcodes `sync_schedule = 'manual'`: a
		// schedule is per-table opt-in, and a copy that silently arrived
		// hourly would multiply the cron estate behind nobody's back. Dropping
		// the keys lets the defaults (off, empty ledger) refill them; the
		// ORIGINAL keeps its schedule untouched.
		foreach ( \Ops404DataTables\Sync\AutoRefresh::SETTING_KEYS as $auto_key ) {
			unset( $settings[ $auto_key ] );
		}
		// A copy starts with nothing to review: the "recipes to review after
		// refresh" mark is about the ORIGINAL's data history. The recipes
		// themselves are copied with the columns they name (a duplicate keeps
		// the column keys); they only ever re-propose, never write.
		unset( $settings[ \Ops404DataTables\Table\CleaningRecipes::PENDING ] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		$result = $wpdb->insert(
			Schema::tables_table(),
			array(
				'name'            => $name,
				'slug'            => $this->unique_slug( $name ),
				'source_type'     => $source_type,
				'source_ref'      => $source_ref,
				'sync_schedule'   => 'manual',
				'sync_new_cols'   => 'add',
				'last_error'      => '',
				'columns_json'    => $columns->to_json(),
				'settings_json'   => (string) wp_json_encode( $settings ),
				'next_col_seq'    => $next_sequence,
				'active_batch_id' => 0,
				'row_count'       => 0,
				'revision'        => 0,
				'is_template'     => 0,
				'folder'          => $folder,
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		return false === $result ? 0 : (int) $wpdb->insert_id;
	}

	/** @param mixed $candidate */
	private static function valid_next_sequence( $candidate, int $fallback ): int {
		return is_int( $candidate ) && $candidate > 0 && $candidate <= 4294967295 ? $candidate : $fallback;
	}

	/**
	 * Appends `-2`, `-3`, ... until free. `slug` carries a UNIQUE KEY, so this
	 * is the only thing standing between two same-named tables and a
	 * `Duplicate entry` error that would surface as a raw DB error to the user.
	 */
	public function unique_slug( string $desired ): string {
		global $wpdb;

		$base = sanitize_title( $desired );
		$base = '' === $base ? 'table' : $base;
		$slug = $base;
		$n    = 1;
		$tbl  = Schema::tables_table();

		while ( true ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; slug goes through a placeholder.
			$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE slug = %s', $tbl, $slug ) );

			if ( null === $taken ) {
				return $slug;
			}

			++$n;
			$slug = $base . '-' . $n;
		}
	}

	/**
	 * Changes a table's display name, and ONLY its display name.
	 *
	 * `create()` was this class's only writer of the `name` column, so a
	 * table's name was decided once -- by `Importer` from the uploaded
	 * filename, or by `TableActions::handle_duplicate()` as "<original>
	 * (copy)" -- and could never be changed afterwards. There was no write
	 * path to change it with, so no admin screen could have offered one.
	 *
	 * THE SLUG DELIBERATELY DOES NOT MOVE WITH THE NAME, and this is the
	 * decision to read before "fixing" it. `Frontend\Shortcode` accepts
	 * `[ops404_dt_table slug="price-list"]` as well as the id form, and
	 * `find_by_slug()` is how that resolves. Regenerating the slug here would
	 * therefore silently break every already-published embed that used the
	 * slug form the moment someone corrected a typo in a table's name -- on
	 * the front end, on live pages, with `Shortcode::missing()` showing
	 * nothing at all to a logged-out visitor. A slug is an address; a name is
	 * a label. Renaming a thing does not move it.
	 *
	 * That also keeps this off `unique_slug()`, so a rename can never fail on
	 * the `slug` UNIQUE KEY and two tables are free to share a name.
	 */
	public function rename( int $id, string $name ): bool {
		global $wpdb;

		// Only `false` is a failure. `$wpdb->update()` answers 0 when the row
		// matched but nothing changed, which is an ordinary no-op -- re-saving
		// a form without touching it, a resync that promotes the batch already
		// live -- and reporting that as a failure would put an error in front
		// of a user who did nothing wrong.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		return false !== $wpdb->update(
			Schema::tables_table(),
			array(
				'name'       => $name,
				'updated_at' => Clock::now_mysql(),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	public function update_columns( int $id, ColumnSet $columns ): bool {
		try {
			return QueryLock::mutate(
				$id,
				function () use ( $id, $columns ): bool {
					return $this->update_columns_owned( $id, $columns );
				},
				null
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	private function update_columns_owned( int $id, ColumnSet $columns ): bool {
		global $wpdb;

		// Only `false` is a failure. `$wpdb->update()` answers 0 when the row
		// matched but nothing changed, which is an ordinary no-op -- re-saving
		// a form without touching it, a resync that promotes the batch already
		// live -- and reporting that as a failure would put an error in front
		// of a user who did nothing wrong.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		return false !== $wpdb->update(
			Schema::tables_table(),
			array(
				'columns_json' => $columns->to_json(),
				'updated_at'   => Clock::now_mysql(),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * @param array<string,mixed> $settings
	 */
	public function update_settings( int $id, array $settings, bool $save_public_paging = false ): bool {
		try {
			$stored = QueryLock::mutate(
				$id,
				function () use ( $id, $settings, $save_public_paging ): bool {
					return $this->update_settings_owned( $id, $settings, false, $save_public_paging );
				},
				null
			);
		} catch ( QueryException $error ) {
			$stored = false;
		}
		if ( ! $stored ) {
			/**
			 * Reports a failed write without changing the repository's bool API.
			 * The editor also hears failures from older add-ons that ignore it.
			 *
			 * @param int $id The table whose settings were not saved.
			 */
			do_action( 'ops404_data_tables_settings_write_failed', $id );
		}
		return $stored;
	}

	/** @param array<string,mixed> $settings */
	private function update_settings_owned( int $id, array $settings, bool $publication = false, bool $save_public_paging = false ): bool {
		global $wpdb;

		if ( ! $publication ) {
			// Ordinary editor/add-on saves may carry stale authoritative state.
			// Only each setting's dedicated operation can change it, including
			// removal. Re-read under this QueryLock so a form loaded before a
			// publication or formula save cannot erase, replace, or resurrect it.
			$current = $this->managed_settings( $id );
			// Background writers may hold settings from before the administrator revoked public access.
			if ( ! $save_public_paging ) {
				$settings['public_server_paging'] = Settings::public_server_paging( $current );
			}
			// The saved AI cleaning recipes and their pending-review marks
			// ride the same rule: only mutate_cleaning_recipes() writes them,
			// so a form loaded before a recipe was saved cannot erase it.
			foreach ( array( \Ops404DataTables\Frontend\ManagedView::SETTING, \Ops404DataTables\Formula\Configuration::SETTING, \Ops404DataTables\Table\HiddenRows::SETTING, \Ops404DataTables\Table\CellSpans::SETTING, \Ops404DataTables\Join\JoinSpec::SETTING, \Ops404DataTables\Table\CleaningRecipes::SETTING, \Ops404DataTables\Table\CleaningRecipes::PENDING ) as $key ) {
				unset( $settings[ $key ] );
				if ( array_key_exists( $key, $current ) ) {
					$settings[ $key ] = $current[ $key ];
				}
			}
			// The source rules (dt#29) ride the same rule: only
			// update_source_pipeline() and a refresh's own promotion write
			// them, so a stale editor form cannot erase a local edit.
			foreach ( self::SOURCE_PIPELINE_SETTINGS as $key ) {
				unset( $settings[ $key ] );
				if ( array_key_exists( $key, $current ) ) {
					$settings[ $key ] = $current[ $key ];
				}
			}
		}

		// Only `false` is a failure. `$wpdb->update()` answers 0 when the row
		// matched but nothing changed, which is an ordinary no-op -- re-saving
		// a form without touching it, a resync that promotes the batch already
		// live -- and reporting that as a failure would put an error in front
		// of a user who did nothing wrong.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		return false !== $wpdb->update(
			Schema::tables_table(),
			array(
				'settings_json' => (string) wp_json_encode( array_merge( Settings::table_defaults(), $settings ) ),
				'updated_at'    => Clock::now_mysql(),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Store an explicitly approved managed-view policy under the same write
	 * boundary as settings. The caller owns capability, nonce and intent checks.
	 * @param array<string,mixed> $policy
	 */
	public function update_managed_view( int $id, array $policy ): bool {
		try {
			return QueryLock::mutate(
				$id,
				function () use ( $id, $policy ): bool {
					$settings = $this->managed_settings( $id );
					$settings[ \Ops404DataTables\Frontend\ManagedView::SETTING ] = $policy;
					return $this->update_settings_owned( $id, $settings, true );
				}
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	/**
	 * Store the table's hidden-row set (dt#23 / P12) under the same write
	 * boundary as settings. HIDDEN ROWS ARE PUBLICATION STATE, so -- like the
	 * managed-view policy and the formula configuration -- an ordinary editor
	 * save can neither erase nor resurrect them (see update_settings_owned());
	 * only this dedicated operation changes the set. The caller owns
	 * capability, nonce and intent checks.
	 */
	public function update_hidden_rows( int $id, \Ops404DataTables\Table\HiddenRows $hidden ): bool {
		try {
			return QueryLock::mutate(
				$id,
				function () use ( $id, $hidden ): bool {
					$settings = $this->managed_settings( $id );
					$settings[ \Ops404DataTables\Table\HiddenRows::SETTING ] = $hidden->ids();
					return $this->update_settings_owned( $id, $settings, true );
				}
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	/**
	 * Store the table's merged-column map (dt#23 / P12 slice 2) under the same
	 * write boundary as settings. Like the hidden-row set it is
	 * importer-authored state that an ordinary editor save must neither erase
	 * nor forge (see update_settings_owned()); only this dedicated operation
	 * changes it. The caller owns capability, nonce and intent checks.
	 */
	public function update_cell_spans( int $id, \Ops404DataTables\Table\CellSpans $spans ): bool {
		try {
			return QueryLock::mutate(
				$id,
				function () use ( $id, $spans ): bool {
					$settings = $this->managed_settings( $id );
					$settings[ \Ops404DataTables\Table\CellSpans::SETTING ] = $spans->to_array();
					return $this->update_settings_owned( $id, $settings, true );
				}
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	/**
	 * Store a table join's definition (dt#19 P03 join slice) under the same
	 * write boundary as settings. The spec carries the join's INPUT
	 * FINGERPRINTS, which are what keeps a join dark after an input hides
	 * something (Join\JoinGuard) -- so, like the managed-view policy and the
	 * hidden-row set, an ordinary editor save can neither erase, replace nor
	 * forge it (see update_settings_owned()); only this dedicated operation
	 * writes it, and only Join\JoinBuilder / Join\JoinRefresher call it, AFTER
	 * a batch was built and verified. It changes no row, so it takes the
	 * table's lock but does not invalidate the query index. The caller owns
	 * capability, nonce and intent checks.
	 */
	public function update_join_spec( int $id, \Ops404DataTables\Join\JoinSpec $spec ): bool {
		try {
			return QueryLock::run(
				$id,
				function () use ( $id, $spec ): bool {
					$settings = $this->managed_settings( $id );
					$settings[ \Ops404DataTables\Join\JoinSpec::SETTING ] = $spec->to_array();
					return $this->update_settings_owned( $id, $settings, true );
				}
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	/**
	 * Change a table's saved AI cleaning recipes and/or their pending-review
	 * marks (dt#9) under the same write boundary as settings. Like the
	 * hidden-row set, they are state an ordinary editor save must neither
	 * erase nor resurrect (see update_settings_owned()); this is the only
	 * writer. $change sees the CURRENT stored state, re-read under the
	 * table's lock, so two admins saving recipes at once cannot lose one.
	 * It answers the new state, or null to write nothing (a refusal). No row
	 * changes, so the lock is taken without invalidating the query index.
	 * The caller owns capability, nonce and intent checks.
	 *
	 * @param callable(\Ops404DataTables\Table\CleaningRecipes, list<string>):(array{recipes:\Ops404DataTables\Table\CleaningRecipes,pending:list<string>}|null) $change
	 */
	public function mutate_cleaning_recipes( int $id, callable $change ): bool {
		try {
			return QueryLock::run(
				$id,
				function () use ( $id, $change ): bool {
					$settings = $this->managed_settings( $id );
					$recipes  = \Ops404DataTables\Table\CleaningRecipes::from_array( $settings[ \Ops404DataTables\Table\CleaningRecipes::SETTING ] ?? array() );
					$next     = $change( $recipes, $recipes->pending( $settings[ \Ops404DataTables\Table\CleaningRecipes::PENDING ] ?? array() ) );

					if ( null === $next ) {
						return false;
					}

					$settings[ \Ops404DataTables\Table\CleaningRecipes::SETTING ] = $next['recipes']->to_array();
					$settings[ \Ops404DataTables\Table\CleaningRecipes::PENDING ] = $next['recipes']->pending( $next['pending'] );

					return $this->update_settings_owned( $id, $settings, true );
				}
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	/**
	 * Change a table's SOURCE RULES (dt#29) -- its source transformations,
	 * its key-based overlay of local edits, and the last refresh's outcome --
	 * under the same write boundary as settings. Like the hidden-row set,
	 * they are state an ordinary editor save must neither erase nor
	 * resurrect (see update_settings_owned()); this, and a refresh's own
	 * promotion (`set_active_batch()`'s patch), are the only writers.
	 * $change sees the CURRENT stored settings, re-read under the table's
	 * lock, and answers the keys to write (only SOURCE_PIPELINE_SETTINGS
	 * keys are honoured), or null to write nothing (a refusal). The caller
	 * owns capability, nonce and intent checks.
	 *
	 * @param callable(array<string,mixed>):(array<string,mixed>|null) $change
	 */
	public function update_source_pipeline( int $id, callable $change ): bool {
		try {
			return QueryLock::run(
				$id,
				function () use ( $id, $change ): bool {
					$settings = $this->managed_settings( $id );
					$next     = $change( $settings );
					if ( null === $next ) {
						return false;
					}
					foreach ( self::SOURCE_PIPELINE_SETTINGS as $key ) {
						if ( array_key_exists( $key, $next ) ) {
							$settings[ $key ] = $next[ $key ];
						}
					}

					return $this->update_settings_owned( $id, $settings, true );
				}
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	/** @return array<string,mixed> */
	private function managed_settings( int $id ): array {
		global $wpdb;
		$table = Schema::tables_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema identifier and closed optional locking clause; id is prepared. Own-table read taken with FOR UPDATE inside the surrounding transaction: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; an object-cache hit would bypass the lock.
		$json = $wpdb->get_var( $wpdb->prepare( 'SELECT settings_json FROM %i WHERE id = %d' . ( QueryLock::supported() ? ' FOR UPDATE' : '' ), $table, $id ) );
		if ( '' !== $wpdb->last_error ) {
			throw QueryException::database();
		}
		$settings = is_string( $json ) ? json_decode( $json, true ) : array();
		return is_array( $settings ) ? $settings : array();
	}

	public function update_source( int $id, string $source_type, string $source_ref, string $schedule, string $new_cols ): bool {
		global $wpdb;

		// Only `false` is a failure. `$wpdb->update()` answers 0 when the row
		// matched but nothing changed, which is an ordinary no-op -- re-saving
		// a form without touching it, a resync that promotes the batch already
		// live -- and reporting that as a failure would put an error in front
		// of a user who did nothing wrong.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		return false !== $wpdb->update(
			Schema::tables_table(),
			array(
				'source_type'   => $source_type,
				'source_ref'    => $source_ref,
				'sync_schedule' => in_array( $schedule, array( 'manual', 'hourly', 'daily' ), true ) ? $schedule : 'manual',
				'sync_new_cols' => 'ignore' === $new_cols ? 'ignore' : 'add',
				'updated_at'    => Clock::now_mysql(),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Sets only `next_sync_at`.
	 *
	 * Separate from `update_source()` because the two change for different
	 * reasons and at different times. `update_source()` is an admin editing a
	 * form; this is the clock moving -- written by the save handler when a
	 * schedule changes, and by `Sync\SyncRunner` after every run, success or
	 * failure. Folding it into `update_source()` would mean every sync had to
	 * restate the source type and ref it is not touching, and one stale copy
	 * of those would silently re-point a table.
	 *
	 * NULL is a real value here, not "no change": it is what takes a manual
	 * table out of `due_for_sync()`'s `next_sync_at IS NOT NULL` predicate.
	 *
	 * @since 1.2.0
	 */
	public function schedule_next( int $id, ?string $next_sync_at ): bool {
		global $wpdb;

		// Only `false` is a failure; see rename() for why 0 is not.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		return false !== $wpdb->update(
			Schema::tables_table(),
			array(
				'next_sync_at' => $next_sync_at,
				'updated_at'   => Clock::now_mysql(),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * A light, paged scan for schedulers: every table's id, source type and
	 * decoded settings map, in id order -- no columns_json, no row data, no
	 * hydration. `Sync\AutoRefresh` walks this page by page to answer "which
	 * tables are due", which a settings-carried schedule cannot answer in SQL
	 * without marrying the feature to one database's JSON functions. The page
	 * size is this class's own MAX_LIMIT, so one scan of an estate is a
	 * handful of bounded reads, and every caller keeps its per-tick cap.
	 *
	 * @return array<int,array{id:int,source_type:string,settings:array<string,mixed>}>
	 * @since 3.1.0
	 */
	public function scan_settings( int $limit = 200, int $offset = 0 ): array {
		global $wpdb;

		$limit  = max( 1, min( self::MAX_LIMIT, $limit ) );
		$offset = max( 0, $offset );
		$table  = Schema::tables_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is a fixed constant from Schema; limit and offset go through placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source_type, settings_json FROM %i ORDER BY id ASC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$settings = json_decode( (string) ( $row['settings_json'] ?? '{}' ), true );
			$out[]    = array(
				'id'          => (int) ( $row['id'] ?? 0 ),
				'source_type' => (string) ( $row['source_type'] ?? '' ),
				'settings'    => is_array( $settings ) ? $settings : array(),
			);
		}

		return $out;
	}

	/**
	 * Patches ONLY the auto-refresh bookkeeping keys of one table's settings,
	 * read-modify-write under the table's own QueryLock.
	 *
	 * A dedicated narrow writer rather than `update_settings()` for the same
	 * reason `schedule_next()` is separate from `update_source()`: this is a
	 * clock and a ledger moving, not an admin editing a form, and the two
	 * change at different times for different reasons. The lock-and-merge
	 * shape is `update_managed_view()`'s: the CURRENT settings are read under
	 * the lock so a concurrent editor save (display presets, child links)
	 * written between this caller's read and write survives, and only keys in
	 * `AutoRefresh::SETTING_KEYS` are touched -- a caller cannot smuggle an
	 * unrelated setting, still less a managed view or formula configuration,
	 * through a schedule write.
	 *
	 * @param array<string,mixed> $patch Keys from `AutoRefresh::SETTING_KEYS`.
	 * @since 3.1.0
	 */
	public function patch_auto_refresh( int $id, array $patch ): bool {
		try {
			return QueryLock::mutate(
				$id,
				function () use ( $id, $patch ): bool {
					global $wpdb;

					$settings = $this->managed_settings( $id );
					foreach ( $patch as $key => $value ) {
						if ( in_array( $key, \Ops404DataTables\Sync\AutoRefresh::SETTING_KEYS, true ) ) {
							$settings[ $key ] = $value;
						}
					}

					// Only `false` is a failure; see rename() for why 0 is not.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
					return false !== $wpdb->update(
						Schema::tables_table(),
						array(
							'settings_json' => (string) wp_json_encode( array_merge( Settings::table_defaults(), $settings ) ),
							'updated_at'    => Clock::now_mysql(),
						),
						array( 'id' => $id ),
						array( '%s', '%s' ),
						array( '%d' )
					);
				}
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	/**
	 * THE atomic swap. A refreshed batch and optional reconciled columns publish in one write;
	 * a failure anywhere before this leaves the previous batch live and the
	 * front end unaffected.
	 *
	 * @param array<string,mixed> $settings_patch See set_active_batch_owned().
	 */
	public function set_active_batch( int $id, int $batch_id, int $row_count, ?ColumnSet $columns = null, array $settings_patch = array() ): bool {
		try {
			return QueryLock::mutate(
				$id,
				function () use ( $id, $batch_id, $row_count, $columns, $settings_patch ): bool {
					return $this->set_active_batch_owned( $id, $batch_id, $row_count, $columns, $settings_patch );
				},
				null
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	/**
	 * @param array<string,mixed> $settings_patch Row-keyed state a refresh
	 *   recomputed against the new batch (dt#29: hidden rows, merged cells,
	 *   the source overlay -- `Import\SourcePipeline::settle()`), merged over
	 *   the CURRENT settings re-read under this lock and written in the SAME
	 *   update that promotes the batch, so no reader ever sees the new rows
	 *   against stale ids. Empty = settings untouched (the pre-dt#29 write).
	 */
	private function set_active_batch_owned( int $id, int $batch_id, int $row_count, ?ColumnSet $columns = null, array $settings_patch = array() ): bool {
		global $wpdb;

		// Only `false` is a failure. `$wpdb->update()` answers 0 when the row
		// matched but nothing changed, which is an ordinary no-op -- re-saving
		// a form without touching it, a resync that promotes the batch already
		// live -- and reporting that as a failure would put an error in front
		// of a user who did nothing wrong.
		$data    = array(
			'active_batch_id' => $batch_id,
			'row_count'       => $row_count,
			'updated_at'      => Clock::now_mysql(),
		);
		$formats = array( '%d', '%d', '%s' );
		if ( null !== $columns ) {
			$data['columns_json'] = $columns->to_json();
			$formats[]            = '%s';
		}
		if ( array() !== $settings_patch ) {
			$data['settings_json'] = (string) wp_json_encode( array_merge( Settings::table_defaults(), array_merge( $this->managed_settings( $id ), $settings_patch ) ) );
			$formats[]             = '%s';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		return false !== $wpdb->update(
			Schema::tables_table(),
			$data,
			array( 'id' => $id ),
			$formats,
			array( '%d' )
		);
	}

	public function record_sync( int $id, string $status, string $reason, string $message, ?string $next_sync_at ): bool {
		global $wpdb;

		// Only `false` is a failure. `$wpdb->update()` answers 0 when the row
		// matched but nothing changed, which is an ordinary no-op -- re-saving
		// a form without touching it, a resync that promotes the batch already
		// live -- and reporting that as a failure would put an error in front
		// of a user who did nothing wrong.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		return false !== $wpdb->update(
			Schema::tables_table(),
			array(
				'last_status'  => '' === $status ? $reason : $status,
				'last_error'   => $message,
				'last_sync_at' => Clock::now_mysql(),
				'next_sync_at' => $next_sync_at,
				'updated_at'   => Clock::now_mysql(),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * `LAST_INSERT_ID(expr)` sets a per-CONNECTION session value as a side
	 * effect of the UPDATE; `SELECT LAST_INSERT_ID()` (no table involved) then
	 * reads that session value back. Two concurrent callers on two different
	 * connections therefore each read only what THEIR OWN UPDATE set, never a
	 * sibling's, no matter which UPDATE the server happened to run first. A
	 * plain `SELECT revision FROM …` here would instead read whatever the
	 * row currently holds -- which can be a value a DIFFERENT caller's UPDATE
	 * just wrote. See this class's docblock.
	 */
	public function bump_revision( int $id ): int {
		global $wpdb;
		$table = Schema::tables_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; LAST_INSERT_ID(expr) makes the new value a session-scoped read, immune to a concurrent caller's UPDATE landing before this connection's own SELECT.
		$bumped = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revision = LAST_INSERT_ID(revision + 1) WHERE id = %d', $table, $id ) );

		// The read below is the whole reason this needs a guard. LAST_INSERT_ID()
		// is a SESSION value: when the UPDATE does not land -- an error, or a
		// table deleted between the request arriving and this line -- it does
		// not go empty, it answers whatever this connection last set, which is
		// another table's revision or an unrelated insert's id. Serving that as
		// this table's revision hands the front end a cache key that has
		// already been used, so a visitor is served the version from BEFORE the
		// edit and nothing ever expires it. 0 is not a revision the bump can
		// legitimately produce (`revision + 1` starts at 1), so callers can
		// tell "did not happen" from "happened".
		if ( ! $bumped ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no user input; reads this connection's own session value, not a row.
		$revision = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );

		/**
		 * Fires after a table's revision moved: every UI and automation write
		 * path bumps it after a change it made (dt#29: the outbound webhooks'
		 * catch-all "the table changed" signal).
		 *
		 * @param int $id       The table.
		 * @param int $revision Its new revision.
		 */
		do_action( 'ops404_data_tables_revision_bumped', $id, $revision );

		return $revision;
	}

	/**
	 * @see self::bump_revision() for why LAST_INSERT_ID() is used here.
	 * @return string the next free column key, or '' if the sequence could not
	 *                be advanced.
	 *
	 * The empty string matters more here than the stale revision does. This
	 * key is what a new column is filed under, and every existing row's data
	 * is a map keyed by it. Handing back a stale sequence mints a key that a
	 * column ALREADY OWNS: `ColumnSet::with()` replaces that column's
	 * definition, so the user adds "Notes" and their "Price" column becomes a
	 * text column called Notes, still holding the prices, with no way back
	 * short of a backup.
	 */
	public function next_column_key( int $id ): string {
		global $wpdb;
		$table = Schema::tables_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed constant; LAST_INSERT_ID(expr) makes the new value a session-scoped read, immune to a concurrent caller's UPDATE landing before this connection's own SELECT.
		$bumped = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_col_seq = LAST_INSERT_ID(next_col_seq + 1) WHERE id = %d', $table, $id ) );

		if ( ! $bumped ) {
			return '';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no user input; reads this connection's own session value, not a row.
		$seq = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );

		return 'c' . ( $seq - 1 );
	}

	public function duplicate( int $id, string $new_name ): int {
		try {
			return QueryLock::run(
				$id,
				function () use ( $id, $new_name ): int {
					return $this->duplicate_owned( $id, $new_name );
				}
			);
		} catch ( QueryException $error ) {
			return 0;
		}
	}

	private function duplicate_owned( int $id, string $new_name ): int {
		$source = $this->find( $id );

		if ( null === $source ) {
			return 0;
		}

		$new_id = $this->create( $new_name, $source->source_type(), \Ops404DataTables\Sync\Sources::PRIVATE_JSON === $source->source_type() ? '' : $source->source_ref(), $source->columns(), $source->settings(), $source->folder() );

		// `Importer::import()` has had this guard from the start (its null
		// check on find()); duplicate() never did. Without it a failed create
		// carried on: `insert_row()` wrote every one of the source's rows
		// under `table_id = 0`, `set_active_batch( 0, ... )` matched nothing,
		// and the 0 was handed to `TableActions::handle_duplicate()`, which
		// announced "Table duplicated." and sent the admin to `table=0`. A
		// table that does not exist, a success notice, and a pile of orphaned
		// rows that only a manual DELETE will ever remove.
		if ( 0 === $new_id ) {
			return 0;
		}

		$rows      = new RowRepository();
		$new_batch = $rows->next_batch_id( $new_id );
		$written   = 0;

		foreach ( $rows->stream( $id, $source->active_batch_id() ) as $row ) {
			if ( 0 === $rows->insert_row( $new_id, $new_batch, $row['row_index'], $row['data'], BatchWriter::search_blob( $row['data'], $source->columns(), $source->caster() ) ) ) {
				$this->delete( $new_id );
				return 0;
			}
			++$written;
		}

		if ( ! $this->set_active_batch( $new_id, $new_batch, $written ) ) {
			$this->delete( $new_id );
			return 0;
		}
		return $new_id;
	}

	/**
	 * The table post is being permanently deleted, so every dependent row goes
	 * with it. This is the ONLY caller allowed to delete rows without a batch
	 * predicate; `RowRepository::purge_batch()` covers every other case and
	 * refuses to touch the active batch.
	 */
	public function delete( int $id ): bool {
		try {
			return QueryLock::mutate(
				$id,
				function () use ( $id ): bool {
					return $this->delete_owned( $id );
				},
				null
			);
		} catch ( QueryException $error ) {
			return false;
		}
	}

	private function delete_owned( int $id ): bool {
		global $wpdb;
		$source = $this->find( $id, true );

		$dependents = array( Schema::rows_table(), Schema::index_table(), Schema::edits_table(), Schema::usage_table(), Schema::snapshots_table(), Schema::sync_log_table(), Schema::write_log_table() );
		// Schema omits both optional index tables on custom adapters. Keep
		// their deletes behind the same capability boundary used by creation.
		if ( QueryLock::supported() ) {
			FacetSummaries::delete_table( $id );
			$dependents[] = Schema::index_state_table();
			$dependents[] = Schema::search_documents_table();
			$dependents[] = Schema::formula_rows_table();
		}
		foreach ( $dependents as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are fixed constants from Schema.
			$dropped = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE table_id = %d', $table, $id ) );

			if ( false === $dropped ) {
				// Logged, not returned. The user asked for a TABLE to go, and
				// whether it went is decided by the row below. Dependent rows
				// left behind are invisible to them -- nothing reads rows for
				// a table that no longer exists -- so failing the whole call
				// here would report a deletion that did happen as one that
				// did not. Uninstall drops these tables wholesale.
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- there is no admin surface for a partial delete; the log is the only channel.
				error_log( sprintf( '404ops Data Tables: could not delete dependent rows for table %d from %s: %s', $id, $table, $wpdb->last_error ) );
			}
		}

		// THIS is the deletion. A false here means the table is still listed
		// after the admin was told it was removed, and clicking it reopens a
		// table whose rows have just been deleted out from under it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		$removed = $wpdb->delete( Schema::tables_table(), array( 'id' => $id ), array( '%d' ) );
		if ( is_int( $removed ) && $removed > 0 && null !== $source && \Ops404DataTables\Sync\Sources::PRIVATE_JSON === $source->source_type() && ! \Ops404DataTables\Sync\PrivateSourceCleanup::deleted_table( $id, $source->source_ref() ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Safe literal diagnostic; never prints the encrypted option, URL or provider data.
			error_log( '404ops Data Tables: table removed; its private connection cleanup could not confirm ownership.' );
		}
		if ( is_int( $removed ) && $removed > 0 ) {
			do_action( 'ops404_data_tables_table_deleted', $id );
		}
		return false !== $removed;
	}

	/**
	 * @return TableDef[]
	 */
	public function due_for_sync( string $now_mysql, int $limit = 20 ): array {
		global $wpdb;

		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );
		$table = Schema::tables_table();

		$sql = $wpdb->prepare(
			"SELECT * FROM %i
			 WHERE sync_schedule <> 'manual'
			   AND next_sync_at IS NOT NULL
			   AND next_sync_at <= %s
			 ORDER BY next_sync_at ASC
			 LIMIT %d",
			$table,
			$now_mysql,
			$limit
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the result of wpdb->prepare() immediately above. Own-table read: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; uncached by design: this engine writes the table through $wpdb directly, with no cache-invalidation seam, so a persistent object cache could serve a stale row.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? array_map( array( TableDef::class, 'from_row' ), $rows ) : array();
	}
}
