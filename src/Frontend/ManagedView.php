<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\Join\JoinGuard;
use Ops404DataTables\Join\VirtualJoin;
use Ops404DataTables\QueryBuilder\LiveSiteQuery;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

/** The Free safety boundary for views whose publication is separately managed. */
final class ManagedView {
	public const SETTING = 'public_query';

	/**
	 * Whether visitors must be refused this table's stored rows: it is under a
	 * managed view (published or not), a private or live source, OR it is a
	 * table join whose inputs' privacy has moved since it was built
	 * (Join\JoinGuard -- the join copied values, so it must go dark rather
	 * than keep serving what an input has since hidden).
	 *
	 * THE ONE CHOKE POINT for visitor reads: every public surface asks this.
	 * A new join dependency belongs in JoinGuard, not in a caller. Since
	 * 3.19.0 JoinGuard also answers for the query builder's site-query
	 * tables (QueryBuilder\QueryGuard: a moved privacy fingerprint or a
	 * visible personal column puts one dark).
	 */
	public static function applies( TableDef $table ): bool {
		return self::applies_stored( $table ) || JoinGuard::is_dark( $table );
	}

	/**
	 * The STORED half of applies(): what the table's own settings and source
	 * type say, with no live look at any other table. The join layer's
	 * fingerprints and eligibility read this (never applies()), so a join
	 * input's own managed state cannot recurse into the join guard.
	 */
	public static function applies_stored( TableDef $table ): bool {
		if ( Sources::PRIVATE_JSON === $table->source_type() || array_key_exists( self::SETTING, $table->settings() ) ) {
			return true;
		}

		// A LIVE query-through table (dt#19 P03's live slice) is separately
		// managed too: its rows are read from the external source at view
		// time by the serving side, never through the local row store --
		// which this free render path has no business touching for such a
		// table (there are no stored rows to fall back to, and rendering an
		// empty grid would read as "zero rows", the partial-data look this
		// boundary exists to prevent). Without the serving add-on the filter
		// below answers null and the caller shows the unavailable state.
		// Since 3.28.0 the same holds for a LIVE site query (its query runs
		// at view time; its stored rows are the administrator's snapshot,
		// never a visitor's fallback) and a VIRTUAL join (computed at view
		// time; it has no stored rows at all).
		return LiveTables::applies( $table ) || LiveSiteQuery::applies( $table ) || VirtualJoin::applies( $table );
	}

	/**
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	public static function unpublished_copy( array $settings ): array {
		$settings['public_server_paging'] = false;
		if ( array_key_exists( self::SETTING, $settings ) ) {
			$settings[ self::SETTING ] = array(
				'enabled' => false,
				'columns' => array(),
				'version' => '',
			);
		}
		return $settings;
	}

	public static function unavailable(): string {
		return '<p class="o4dt-unavailable">' . esc_html__( 'This table is temporarily unavailable.', '404ops-data-tables' ) . '</p>';
	}
}
