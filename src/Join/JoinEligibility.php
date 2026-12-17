<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\FormEntries\FormEntriesImporter;
use Ops404DataTables\Frontend\ManagedView;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Which tables may be a join INPUT. An allow-by-exclusion list, deliberately
 * short and deliberately conservative: a join copies cell values into a
 * NEW table whose visibility is its own, so an input whose visibility rules
 * the copy cannot honor is refused rather than half-honored.
 *
 * REFUSED, each with a stable reason code:
 *
 *  - `woo_order`, `woo_customer`, `private_json`, `form_entries`: personal or
 *    private data with a gate of its own (a capability, a private endpoint, a
 *    form's consent) that a copied table would not carry.
 *  - `live`: a live query-through table has NO stored rows (its rows are read
 *    from the external database at view time). Any trace of the live
 *    descriptor -- even a malformed or disabled one -- refuses, because a
 *    "degraded to not live" table is ambiguous.
 *  - `managed`: a table under a separately published (managed) view -- the
 *    Pro public-table policy, `public_query` -- has a publication decision
 *    the copy would bypass. Any trace of the `public_query` key refuses.
 *  - `site_query`: a table built by the visual query builder copies rows
 *    from the site's own database under QueryBuilder\QueryGuard, whose
 *    personal-column rule a join's copy would not carry (since 3.19.0).
 *  - `template`: a template is not data.
 *  - `virtual`: a VIRTUAL join (since 3.28.0) has no stored rows -- it is
 *    computed at view time -- so it cannot be read as an input.
 *  - A MATERIALIZED join IS eligible since 3.28.0 (join-of-join).
 *    JoinValidator adds the two checks that need other tables: the chain
 *    depth (`chain_depth`, JoinGuard::MAX_CHAIN_DEPTH) and the input join's
 *    own guard (`unavailable`: a dark join is never read); JoinGuard re-asks
 *    the input's guard on every read of the outer join.
 *  - `empty`: a table that has never had rows published (no active batch).
 *
 * There is NO per-viewer read filter in this plugin today (the own-row scope
 * `edit_own_column` narrows WRITES, never reads). If a read scope is ever
 * added, this is the place its presence must refuse an input -- a join would
 * otherwise flatten one viewer's slice into rows every viewer sees.
 *
 * Pure PHP over a TableDef.
 *
 * @since 3.14.0
 */
final class JoinEligibility {

	/**
	 * The reason a table cannot be a join input, or null when it can.
	 */
	public static function refusal( TableDef $table ): ?string {
		$type = $table->source_type();

		if ( Sources::JOIN === $type && VirtualJoin::applies_any( $table ) ) {
			return 'virtual';
		}
		if ( Sources::SITE_QUERY === $type ) {
			return 'site_query';
		}
		if ( Sources::WOO_ORDER === $type ) {
			return 'woo_order';
		}
		if ( Sources::WOO_CUSTOMER === $type ) {
			return 'woo_customer';
		}
		if ( Sources::PRIVATE_JSON === $type ) {
			return 'private_json';
		}
		if ( FormEntriesImporter::SOURCE_TYPE === $type ) {
			return 'form_entries';
		}
		if ( $table->is_template() ) {
			return 'template';
		}
		if ( LiveTables::applies( $table ) || array_key_exists( LiveTables::SETTING, $table->settings() ) ) {
			return 'live';
		}
		if ( ManagedView::applies_stored( $table ) ) {
			return 'managed';
		}
		if ( $table->active_batch_id() < 1 ) {
			return 'empty';
		}

		return null;
	}
}
