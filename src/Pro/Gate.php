<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Pro;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for Pro entitlement. Option-backed, with a dev-only
 * constant override and a filter.
 *
 * FREE-TIER CODE NEVER CALLS THIS. Free code consults the pinned filters
 * (`ops404_data_tables_render_mode`, `_row_classes`, `_cell_classes`,
 * `_row_detail`, `_editable_columns`), which Pro answers only when it is
 * constructed -- and Pro is constructed only inside `if ( Gate::is_pro() )` in
 * `Plugin::boot()`. That is what makes the free render path byte-identical to a
 * build with no `src/Pro/` directory at all, which `RendererProSeamTest`
 * (Task 8) asserts.
 *
 * Flip Pro on in development with:
 *   add_filter( 'ops404_data_tables_is_pro', '__return_true' );
 * or by defining OPS404_DATA_TABLES_FORCE_PRO === true in wp-config.php.
 *
 * @since 0.1.0
 */
final class Gate {

	public const FILTER = 'ops404_data_tables_is_pro';
	public const OPTION = 'ops404_data_tables_pro_active';

	/**
	 * Whether Pro features are active on this site.
	 */
	public static function is_pro(): bool {
		$default = (bool) get_option( self::OPTION, false );

		if ( defined( 'OPS404_DATA_TABLES_FORCE_PRO' ) && OPS404_DATA_TABLES_FORCE_PRO ) {
			$default = true;
		}

		/**
		 * Filters whether Pro features are enabled.
		 *
		 * @param bool $is_pro Whether Pro features are enabled.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::FILTER is the literal, properly-prefixed constant 'ops404_data_tables_is_pro' declared above; phpcs cannot resolve a class-constant hook name statically.
		return (bool) apply_filters( self::FILTER, $default );
	}
}
