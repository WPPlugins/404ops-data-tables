<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\Report;
use Ops404DataTables\Import\WooOrderQuery;
use Ops404DataTables\Import\WooOrderSource;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Import orchestration for the WooCommerce-order source (dt#21, P10's
 * orders half). Creates tables from a stored `WooOrderQuery` and re-runs
 * that query on refresh; the refresh itself lives in `FileRefreshService`,
 * exactly as the products source's does.
 *
 * PERMISSION DISCIPLINE, IN ONE PLACE -- and stricter than the catalog's:
 * unlike published products, an order is NEVER public knowledge, so there
 * is no public-knowledge default to relax into. EVERY read of ANY order
 * query demands `manage_woocommerce` -- the capability WooCommerce itself
 * grants for reading the shop's orders -- from whoever runs the import AND
 * from whoever runs the refresh. A scheduled auto-refresh runs without a
 * user and so records the same honest failure a drafts-included table's
 * scheduled run does; the manual refresh by a capable admin is the path
 * that works, by design. That is the cost of the table carrying customer
 * emails, and the import form says so in plain text before the import,
 * not in a changelog after it.
 *
 * ABSENCE, HONESTLY. When WooCommerce is not active the import is REFUSED
 * with a named sentence (never a silently empty orders table) and the
 * refresh is refused before anything else runs.
 *
 * SNAPSHOT SEMANTICS (named, like every source in this namespace): create
 * and refresh both copy the orders in; nothing queries orders at render
 * time.
 *
 * @since 3.7.0
 */
final class WooOrderSourceService {

	private Importer $importer;
	private WooOrderSource $source;

	public function __construct( Importer $importer, ?WooOrderSource $source = null ) {
		$this->importer = $importer;
		$this->source   = $source ?? new WooOrderSource();
	}

	/**
	 * The underlying reader, for the screen that renders its bounds.
	 */
	public function source(): WooOrderSource {
		return $this->source;
	}

	/**
	 * Whether the CURRENT user may run an order query at all. Orders are
	 * customer data; nobody without the shop's own order capability reads
	 * them through this source.
	 */
	public static function may_read(): bool {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- manage_woocommerce is registered by WooCommerce itself when it builds its roles; core's sniff list only knows core capabilities.
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * @throws ImportException When an order query runs without the
	 *                         capability that governs reading the shop's orders.
	 */
	private static function assert_may_read(): void {
		if ( ! self::may_read() ) {
			throw new ImportException(
				esc_html__( 'Order data is customer data: only a user who may manage the shop\'s orders can import or refresh this table. Existing data was retained.', '404ops-data-tables' )
			);
		}
	}

	/**
	 * Creates the table: runs the query once, types its columns, and
	 * stores the descriptor as the table's source_ref so a refresh re-runs
	 * the SAME query.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 * @throws ImportException When the query is not permitted or the import is refused.
	 */
	public function create( WooOrderQuery $query, string $name ): array {
		if ( ! $this->source->is_available() ) {
			throw new ImportException(
				esc_html__( 'WooCommerce is not active on this site, so there are no orders to import.', '404ops-data-tables' )
			);
		}

		self::assert_may_read();

		$snapshot = $this->source->snapshot( $query );

		return $this->importer->create_from_rows(
			$this->generator( $snapshot['rows'] ),
			'' !== trim( $name ) ? $name : __( 'WooCommerce orders', '404ops-data-tables' ),
			Sources::WOO_ORDER,
			$query->to_json(),
			false,
			'ymd',
			$snapshot['columns']
		);
	}

	/**
	 * Re-runs the stored query and replaces the table's content through
	 * the import's own resync path. The query is re-applied UNCHANGED from
	 * the stored descriptor, under the same permission check the import
	 * ran; rows are keyed to the table's OWN column order (the products
	 * service's rule -- a column the admin has since reordered or renamed
	 * still receives its own values).
	 *
	 * @return Report The import's own report for the replacement batch.
	 * @throws ImportException When the descriptor is unreadable, the query
	 *                         is no longer permitted, or the stored columns no longer match the
	 *                         fixed plan (the table is untouched in every case).
	 */
	public function refresh( TableDef $table ): Report {
		// The absence guard runs BEFORE anything else: a WooCommerce
		// deactivation must fail this refresh with a named sentence, never
		// silently replace an orders table with an empty read.
		if ( ! $this->source->is_available() ) {
			throw new ImportException(
				esc_html__( 'WooCommerce is not active on this site, so this table\'s order query cannot be re-run. The table is unchanged.', '404ops-data-tables' )
			);
		}

		$query = WooOrderQuery::from_json( $table->source_ref() );
		self::assert_may_read();

		$columns = $table->columns();
		$plan    = count( $this->source->column_plan() );

		$order = array();
		foreach ( $columns->keys() as $key ) {
			$index = absint( (string) substr( $key, 1 ) ) - 1;

			if ( $index < 0 || $index >= $plan ) {
				throw new ImportException(
					esc_html__( 'This table\'s columns no longer match its stored order query, so it cannot be refreshed. Import the orders again as a new table.', '404ops-data-tables' )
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
	 * @param array<int,array<int,string>> $rows
	 * @return \Generator<int,array<int,string>>
	 */
	private function generator( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield $row;
		}
	}
}
