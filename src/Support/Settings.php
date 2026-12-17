<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Site-wide settings, stored non-autoloaded under a single option and read by
 * dot path. `defaults()` is the pinned schema from the plan's Global
 * Constraints; a stored array is deep-merged OVER it, so adding a key in a
 * later version is automatically available to existing installs without a
 * migration.
 *
 * `table_defaults()` is the per-table settings contract stored as JSON in
 * `ops404_dt_tables.settings`. It lives here rather than on `TableDef` so that
 * `Admin\TableEditorSaveHandler` and `Data\TableRepository` merge against one
 * literal, not two.
 *
 * @since 0.1.0
 */
final class Settings {

	public const OPTION = 'ops404_data_tables_settings';

	/**
	 * A stored `edit_roles` list can never be longer than this. A WordPress
	 * site registers a handful of roles; the bound exists so a crafted form
	 * submission cannot grow the stored settings array without limit, the
	 * same stance EditPolicy's MAX_CELLS takes for `edit_columns`.
	 */
	public const MAX_EDIT_ROLES = 32;

	/**
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'general'     => array(
				'default_page_size'        => 25,
				'default_preset'           => 'clean',
				'delete_data_on_uninstall' => false,
			),
			'display'     => array(
				'default_responsive' => 'priority',
				'default_search'     => true,
			),
			'sync'        => array(
				'email_on_failure' => true,
			),
			'performance' => array(
				'server_side_threshold' => 2000,
				'cache_output'          => true,
				'cache_ttl_minutes'     => 10,
			),
			'telemetry'   => array(
				'enabled' => false,
			),
		);
	}

	/** @param array<string,mixed> $settings */
	public static function public_server_paging( array $settings ): bool {
		return in_array( $settings['public_server_paging'] ?? false, array( true, '1', 1 ), true );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function table_defaults(): array {
		return array(
			'preset'                    => 'clean',
			'accent'                    => '',
			'page_size'                 => 25,
			'public_server_paging'      => false,
			/*
			 * The visitor rows-per-page chooser (dt#3) -- see
			 * Table\PageLength. Default off: the wrapper then carries
			 * nothing new and no control is drawn.
			 */
			'page_length_choices'       => false,
			/*
			 * The admin's chosen visitor menu (dt#29) -- a closed list of
			 * whole numbers, Table\PageLength::sizes(). Empty = the
			 * standard 10/25/50/100/All menu.
			 */
			'page_length_sizes'         => array(),
			'global_search'             => true,
			'fuzzy_search'              => false,
			'filter_builder'            => false,
			'filter_presets'            => array(),
			/*
			 * Saved views (dt#19's boundary): admin-authored, table-global
			 * NAMED query views -- a FilterGrammar-validated condition set, a
			 * sort, and a visible-column subset -- shown to visitors as one
			 * selector above the table. Stored under ONE key in the settings
			 * JSON (the filter_presets precedent), bounded by
			 * Frontend\SavedViews::MAX_VIEWS, names unique per table.
			 * Sanitized in Admin\TableEditorSaveHandler::settings_from_post()
			 * through SavedViews::sanitize_for() -- whose condition sets pass
			 * FilterGrammar::conditions_node(), the SAME validation the page
			 * route enforces at request time -- and re-resolved against the
			 * CURRENT columns on every read by SavedViews::selector_views(),
			 * so a view whose column was later removed is skipped in the
			 * selector and named in the editor, never fatal and never stale.
			 */
			'saved_views'               => array(),
			/*
			 * Per-user private saved views (dt#29) -- see
			 * Frontend\PrivateViews. Default off: the route answers 403 and
			 * the wrapper carries nothing new. The views live in user meta,
			 * never here.
			 */
			'private_views'             => false,
			'exports'                   => array(
				'csv'   => false,
				'copy'  => false,
				'print' => false,
			),
			'responsive'                => 'priority',
			'group_by'                  => '',
			/*
			 * The display STRUCTURE settings (the merged-cells slice): column
			 * groups with a shared spanning header, a second header line of
			 * per-column subtitles, an optional footer row (free-text label
			 * plus optional number/currency sums), and the one designated
			 * merge column whose identical adjacent values may render as
			 * body rowspans. All four are DISPLAY-ONLY: nothing here feeds a
			 * sort key, a filter, or an export cell (exports stay the flat
			 * table by construction). Validated against the table's real
			 * columns in Admin\TableEditorSaveHandler::settings_from_post()
			 * through Table\Structure's sanitizers, re-normalized
			 * type-defensively on every read by
			 * Table\Structure::from_settings(), and summarized for the admin
			 * in the Display tab's Structure section.
			 */
			'column_groups'             => array(),
			'subheader'                 => array(),
			'footer'                    => array(
				'label' => '',
				'sums'  => false,
			),
			'merge_rows'                => '',
			/*
			 * Row ids hidden from visitors (dt#23 / P12) -- see
			 * Table\HiddenRows. Not authored through the editor form's
			 * settings save (it carries the stored value through untouched);
			 * written by the grid's visibility op and the TablePress importer.
			 */
			'hidden_row_ids'            => array(),
			/*
			 * Merged columns (dt#23 / P12 slice 2) -- see Table\CellSpans.
			 * Written by the TablePress importer only; carried through
			 * ordinary saves untouched, like `hidden_row_ids`.
			 */
			'cell_spans'                => array(),
			/*
			 * The fixed header / fixed first columns (dt#21 / P10) -- see
			 * Table\FixedLayout. One closed key (three fields, four more
			 * since dt#29: page header, its offset, end pins, footer),
			 * authored in the Display tab and re-normalized on every read.
			 */
			'fixed_layout'              => array(
				'header'      => false,
				'cols'        => 0,
				'max_height'  => 480,
				'page_header' => false,
				'page_offset' => 0,
				'end_cols'    => 0,
				'footer'      => false,
			),
			'date_order'                => 'mdy',
			'edit_roles'                => array( 'administrator' ),
			'edit_columns'              => array(),
			'edit_enabled'              => false,
			'edit_history'              => true,
			/*
			 * The parent-child table link (dt#8 / P08): this table MAY name a
			 * CHILD table whose matching rows render inside this table's row
			 * detail expansion. The triple is stored under ONE key so it can
			 * only be valid or absent as a whole -- a link is the pair of
			 * columns AND the child table, never two of the three. `table`
			 * 0 (the default for every table that never configured a link)
			 * means "no child table". Sanitized in
			 * Admin\TableEditorSaveHandler::settings_from_post() (validated
			 * against the real columns of BOTH tables there) and resolved
			 * against live data at read time by Frontend\ChildTables::link()
			 * -- a link that was valid when it saved but whose child table
			 * or a named column was later deleted degrades to "no section"
			 * on the front end and a named warning in the editor, never a
			 * fatal and never stale leakage of the old shape.
			 */
			'child_link'                => array(
				'table'         => 0,
				'parent_column' => '',
				'child_column'  => '',
			),
			/*
			 * The detail destination + heading controls (dt#8 remainder /
			 * P08): where the row detail OPENS (inline expansion, a modal
			 * dialog, or both -- inline plus a "full view" link to the
			 * dedicated `?ops404_dt_detail={table}:{row}` render), the
			 * detail TITLE template ({placeholders} name this table's
			 * visible columns, substituted with the row's values, escaped at
			 * render), the disclosure toggle's custom label ('' = the
			 * default "Show linked rows"), and whether the toggle shows on
			 * every row or only rows WITH linked children. One key so the
			 * four answers save and read as a whole; validated field by
			 * field in Admin\TableEditorSaveHandler::settings_from_post()
			 * (curated enums, visible-column placeholder validation, hard
			 * length bounds) and re-normalized at every read by
			 * Frontend\DetailDestinations / DetailTitle, so a corrupted
			 * store degrades to the defaults instead of surprising anyone.
			 *
			 * `body` (rich detail templates, first slice) is the admin's
			 * BODY template: structural HTML plus {c3} / {c3|text} /
			 * {children} placeholders, '' = none = the pre-feature detail.
			 * Cleaned at save and again at render by Frontend\DetailTemplate
			 * (docs/detail-templates.md); bounded to DetailTemplate::MAX_BODY.
			 * `variants` (array() = none) are up to
			 * DetailTemplate::MAX_VARIANTS {column, value, body} overrides
			 * chosen by a column's value (or the site language), each body
			 * through the same gate.
			 */
			'child_detail'              => array(
				'destination'   => 'inline',
				'title'         => '',
				'trigger_label' => '',
				'trigger_when'  => 'always',
				'body'          => '',
				'variants'      => array(),
			),
			/*
			 * The scheduled auto-refresh ledger (dt#18 follow-up). One flat
			 * group of keys under one `auto_refresh` prefix, owned end to end
			 * by `Sync\AutoRefresh` (which also lists them in SETTING_KEYS --
			 * the whitelist `TableRepository::patch_auto_refresh()` refuses to
			 * write outside). The schedule is per-table opt-in and stores
			 * alongside the table: it duplicates with the table's settings and
			 * dies with its row, and no schema column or index is added for
			 * it -- `AutoRefresh::due_tables()` answers "which tables are due"
			 * from a bounded paged scan instead.
			 *
			 * - auto_refresh: the preset (off | hourly | twicedaily | daily,
			 *   `Sync\RefreshSchedules`). Off is the default and "off" is a
			 *   real stored value, not an absent key: the guard writes it
			 *   back when it stops a table, and the Source tab's select reads
			 *   it verbatim.
			 * - auto_refresh_max_attempts: the optional guard cap -- after
			 *   this many CONSECUTIVE failed scheduled attempts the schedule
			 *   turns itself off. 0 means no cap.
			 * - auto_refresh_next_at: the next due moment (WP-local MySQL),
			 *   moved forward by every run and by every schedule save;
			 *   null/absent when off.
			 * - auto_refresh_last_at / _last_outcome / _last_error: the
			 *   honest report -- when the schedule last ran, what happened
			 *   (ok | failed | stopped), and the failure's admin-ready
			 *   sentence. Distinct from the shared `last_sync_at` columns so
			 *   "last manual refresh" and "last scheduled refresh" can never
			 *   be confused with each other.
			 * - auto_refresh_failures: the consecutive-failure streak the
			 *   guard counts; reset by any success and by re-saving the
			 *   schedule.
			 */
			'auto_refresh'              => 'off',
			'auto_refresh_max_attempts' => 0,
			'auto_refresh_next_at'      => null,
			'auto_refresh_last_at'      => null,
			'auto_refresh_last_outcome' => '',
			'auto_refresh_last_error'   => '',
			'auto_refresh_failures'     => 0,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? self::deep_merge( self::defaults(), $stored ) : self::defaults();
	}

	/**
	 * @param mixed $fallback
	 * @return mixed
	 */
	public static function get( string $dot_path, $fallback = null ) {
		$node = self::all();

		foreach ( explode( '.', $dot_path ) as $segment ) {
			if ( ! is_array( $node ) || ! array_key_exists( $segment, $node ) ) {
				return $fallback;
			}
			/** @var mixed $node */
			$node = $node[ $segment ];
		}

		return $node;
	}

	/**
	 * @param array<string,mixed> $patch
	 */
	public static function update( array $patch ): void {
		update_option( self::OPTION, self::deep_merge( self::all(), $patch ), false );
	}

	/**
	 * @param array<string,mixed> $base
	 * @param array<string,mixed> $overlay
	 * @return array<string,mixed>
	 */
	private static function deep_merge( array $base, array $overlay ): array {
		foreach ( $overlay as $key => $value ) {
			if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! self::is_list( $value ) ) {
				$base[ $key ] = self::deep_merge( $base[ $key ], $value );
				continue;
			}
			$base[ $key ] = $value;
		}

		return $base;
	}

	/**
	 * @param array<int|string,mixed> $arr
	 */
	private static function is_list( array $arr ): bool {
		return array() === $arr || array_keys( $arr ) === range( 0, count( $arr ) - 1 );
	}
}
