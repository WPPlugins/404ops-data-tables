<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\Report;
use Ops404DataTables\Import\WooProductQuery;
use Ops404DataTables\Import\WooProductSource;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Import orchestration for the WooCommerce-product source (dt#21, P10).
 * Creates tables from a stored `WooProductQuery` and re-runs that query on
 * refresh; the refresh itself lives in `FileRefreshService`, exactly as the
 * WordPress-content source's does.
 *
 * PERMISSION DISCIPLINE, IN ONE PLACE -- the WordPress-content source's
 * rule with the catalog's own capability. Reading published products needs
 * no capability at all -- it is what the shop publishes to everyone.
 * Reading UNPUBLISHED products is a permission: `assert_may_read()` demands
 * `edit_products` -- the capability WooCommerce itself grants for editing
 * the catalog -- from whoever runs an extended query, at import time AND at
 * every refresh. The stored descriptor therefore cannot smuggle draft
 * products past a user who may not see them, and a refresh refuses rather
 * than silently downgrading the stored filter or silently elevating the
 * reader. (A scheduled auto-refresh runs without a user, so a
 * drafts-included table's scheduled run records the same honest failure a
 * drafts-included content table's does; the manual refresh by a capable
 * admin is the path that works, by design.)
 *
 * ABSENCE, HONESTLY. When WooCommerce is not active the import is REFUSED
 * with a named sentence (never a silently empty catalog table) and the
 * refresh is refused before anything else runs -- a deactivation must fail
 * loudly, never quietly empty a table whose source it takes away. The
 * import form renders nothing, so the section is absent rather than a
 * locked stub.
 *
 * SNAPSHOT SEMANTICS (named, like every source in this namespace): create
 * and refresh both copy the catalog in; nothing queries products at render
 * time.
 *
 * @since 3.3.0
 */
final class WooProductSourceService {

	private Importer $importer;
	private WooProductSource $source;

	public function __construct( Importer $importer, ?WooProductSource $source = null ) {
		$this->importer = $importer;
		$this->source   = $source ?? new WooProductSource();
	}

	/**
	 * The underlying reader, for the screens that render its catalogue
	 * (availability, bounds).
	 */
	public function source(): WooProductSource {
		return $this->source;
	}

	/**
	 * Whether the CURRENT user may run this query at all. Published-only
	 * queries are public knowledge; extended queries are not.
	 */
	public static function may_read( WooProductQuery $query ): bool {
		if ( ! $query->include_drafts() ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- edit_products is registered by WooCommerce itself when it builds its roles; core's sniff list only knows core capabilities.
		return current_user_can( 'edit_products' );
	}

	/**
	 * @throws ImportException When an extended query runs without the
	 *                         capability that governs reading unpublished products.
	 */
	private static function assert_may_read( WooProductQuery $query ): void {
		if ( ! self::may_read( $query ) ) {
			throw new ImportException(
				esc_html__( 'This table\'s query includes unpublished products, which only users who may edit the shop\'s products can read or refresh. Existing data was retained.', '404ops-data-tables' )
			);
		}
	}

	/**
	 * Creates the table: runs the query once, types its columns, and stores
	 * the descriptor as the table's source_ref so a refresh re-runs the SAME
	 * query.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 * @throws ImportException When the query is not permitted or the import is refused.
	 */
	public function create( WooProductQuery $query, string $name ): array {
		if ( ! $this->source->is_available() ) {
			throw new ImportException(
				esc_html__( 'WooCommerce is not active on this site, so there is no product catalog to import.', '404ops-data-tables' )
			);
		}

		self::assert_may_read( $query );

		$snapshot = $this->source->snapshot( $query );

		return $this->importer->create_from_rows(
			$this->generator( $snapshot['rows'] ),
			'' !== trim( $name ) ? $name : __( 'WooCommerce products', '404ops-data-tables' ),
			Sources::WOO_PRODUCT,
			$query->to_json(),
			false,
			'ymd',
			$snapshot['columns']
		);
	}

	/**
	 * Re-runs the stored query and replaces the table's content through the
	 * import's own resync path -- the same mapped replace the
	 * WordPress-content source's refresh uses. The query is re-applied
	 * UNCHANGED from the stored descriptor, under the same status filter and
	 * the same permission check the import ran: refresh re-reads the CURRENT
	 * catalog, never elevates what the query may see, and never downgrades
	 * the filter to pretend a narrower one was stored.
	 *
	 * Rows are keyed to the table's OWN column order, not the descriptor's:
	 * the `c1..cN` keys were minted in the fixed column order at import, so
	 * a column the admin has since reordered or renamed still receives its
	 * own values -- the stored column definitions are never a reason to
	 * refuse a refresh of a catalog that only grew.
	 *
	 * @return Report The import's own report for the replacement batch.
	 * @throws ImportException When the descriptor is unreadable, the query is
	 *                         no longer permitted, or the stored columns no longer match the
	 *                         fixed plan (the table is untouched in every case).
	 */
	public function refresh( TableDef $table ): Report {
		// The absence guard runs BEFORE anything else: a WooCommerce
		// deactivation must fail this refresh with a named sentence, never
		// silently replace a catalog table with the empty result its absent
		// source would otherwise produce.
		if ( ! $this->source->is_available() ) {
			throw new ImportException(
				esc_html__( 'WooCommerce is not active on this site, so this table\'s catalog query cannot be re-run. The table is unchanged.', '404ops-data-tables' )
			);
		}

		$query = WooProductQuery::from_json( $table->source_ref() );
		self::assert_may_read( $query );

		$columns = $table->columns();
		$plan    = $this->plan_count();

		$order = array();
		foreach ( $columns->keys() as $key ) {
			$index = absint( (string) substr( $key, 1 ) ) - 1;

			if ( $index < 0 || $index >= $plan ) {
				throw new ImportException(
					esc_html__( 'This table\'s columns no longer match its stored product query, so it cannot be refreshed. Import the products again as a new table.', '404ops-data-tables' )
				);
			}

			$order[] = $index;
		}

		$snapshot = $this->source->snapshot( $query );

		$rows = array();
		foreach ( $snapshot['rows'] as $snapshot_row ) {
			$row = array();
			foreach ( $order as $index ) {
				$row[] = $snapshot_row[ $index ] ?? '';
			}
			$rows[] = $row;
		}

		return $this->importer->resync( $table, $this->generator( $rows ), false, $columns );
	}

	/**
	 * The fixed plan's width, read off the reader's own plan -- one
	 * definition, so a column added to the plan in a later release widens
	 * both together.
	 */
	private function plan_count(): int {
		return count( $this->source->column_plan() );
	}

	/**
	 * @param array<int,array<int,string>> $rows
	 * @return \Generator<int,array<int,string>>
	 */
	private function generator( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield $row;
		}
	}
}
