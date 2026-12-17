<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * A VIRTUAL join (dt#29, origin dt#19 P03): a join table that stores NO
 * rows -- its result is computed from its two inputs at view time, so it is
 * never stale and never holds a copy of anything.
 *
 * THE SAME TIERING AS EVERY LIVE TABLE (DbConnector\LiveTables,
 * QueryBuilder\LiveSiteQuery): free holds the definition (`join_spec` with
 * `mode: virtual`), builds and validates it, and degrades honestly without
 * the add-on (`ManagedView::applies_stored()` answers true, so every visitor
 * surface shows the bounded unavailable state -- an empty grid would read as
 * "no rows"); SERVING is the licensed add-on's live path. Free only asks the
 * existing `LiveTables::AVAILABLE_FILTER` whether to offer the choice.
 *
 * PRIVACY IS RE-DERIVED ON EVERY READ instead of fingerprinted: rows are read
 * from the inputs AT VIEW TIME through `JoinExecution` -- hidden rows of
 * either input excluded at the stream, exactly as a materialized build does
 * -- and the definition is re-validated against the live inputs first
 * (eligibility, key and copied columns still VISIBLE, families unchanged).
 * JoinGuard answers dark when that re-validation fails. A hidden row or a
 * refreshed input therefore needs no rebuild: the next read honours it.
 *
 * BOUNDS: the right side and the result are capped lower than a stored
 * join's (MAX_RIGHT_ROWS / MAX_ROWS) because the work happens on a visitor's
 * request; every cap ABORTS (the read answers unavailable), none truncates.
 * The serving side caches each page under the inputs' live fingerprints, so
 * a cached page can never outlive a change to either input.
 *
 * Pure over a TableDef, except `available()` (one filter).
 *
 * @since 3.28.0
 */
final class VirtualJoin {

	/** Result rows a virtual join may compute per read. */
	public const MAX_ROWS = 20000;

	/** Right (lookup) rows a virtual join may index per read. */
	public const MAX_RIGHT_ROWS = 20000;

	/** Whether this table is a well-formed virtual join. */
	public static function applies( TableDef $table ): bool {
		if ( Sources::JOIN !== $table->source_type() ) {
			return false;
		}
		$spec = JoinSpec::from_array( $table->setting( JoinSpec::SETTING ) );

		return null !== $spec && $spec->is_virtual();
	}

	/**
	 * ANY trace of the virtual mode, even in a spec that no longer parses --
	 * the eligibility check's fail-closed reading (a broken virtual join is
	 * still not a table with rows to read).
	 */
	public static function applies_any( TableDef $table ): bool {
		if ( Sources::JOIN !== $table->source_type() ) {
			return false;
		}
		$raw = $table->setting( JoinSpec::SETTING );

		return is_array( $raw ) && JoinSpec::VIRTUAL === ( $raw['mode'] ?? null );
	}

	/**
	 * Whether something on this site serves live tables (free's answer is no).
	 */
	public static function available(): bool {
		return (bool) apply_filters( LiveTables::AVAILABLE_FILTER, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- LiveTables::AVAILABLE_FILTER is the literal, properly-prefixed constant 'ops404_data_tables_live_query_available'.
	}
}
