<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\CustomerMetaPolicy;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\Report;
use Ops404DataTables\Import\WooCustomerQuery;
use Ops404DataTables\Import\WooCustomerSource;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Import orchestration for the WooCommerce-customer source (dt#21, P10's
 * customers half). Creates tables from a stored `WooCustomerQuery` and
 * re-runs that query on refresh; the refresh dispatch lives in
 * `FileRefreshService`, exactly as the orders source's does.
 *
 * PERMISSION DISCIPLINE, IN ONE PLACE, and the orders source's own rule:
 * a customer list is personal data (names, emails, spend) with no public
 * tail, so EVERY read demands `manage_woocommerce` -- from whoever runs the
 * import AND from whoever runs the refresh. A scheduled auto-refresh runs
 * without a user and records the honest failure; the manual refresh by a
 * capable admin is the path that works, by design, and the import form
 * says so before the import.
 *
 * ABSENCE, HONESTLY: with WooCommerce inactive the import is REFUSED with
 * a named sentence and the refresh is refused before anything else runs --
 * never a silently empty customers table.
 *
 * SITE-STATE CHECKS, AFTER THE GATE: guests need the order query, and
 * every user-meta column must still be admitted by `CustomerMetaPolicy`
 * (registered or allow-listed) -- at import AND at every refresh.
 *
 * SNAPSHOT SEMANTICS: create and refresh copy the customers in; nothing
 * queries customers at render time.
 *
 * @since 3.8.0
 */
final class WooCustomerSourceService {

	private Importer $importer;
	private WooCustomerSource $source;

	public function __construct( Importer $importer, ?WooCustomerSource $source = null ) {
		$this->importer = $importer;
		$this->source   = $source ?? new WooCustomerSource();
	}

	public function source(): WooCustomerSource {
		return $this->source;
	}

	/**
	 * Whether the CURRENT user may run a customer query at all.
	 */
	public static function may_read(): bool {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- manage_woocommerce is registered by WooCommerce itself when it builds its roles; core's sniff list only knows core capabilities.
		return current_user_can( 'manage_woocommerce' );
	}

	/**
	 * @throws ImportException When a customer query runs without the shop's own management capability.
	 */
	private static function assert_may_read(): void {
		if ( ! self::may_read() ) {
			throw new ImportException(
				esc_html__( 'Customer data is personal data: only a user who may manage the shop can import or refresh this table. Existing data was retained.', '404ops-data-tables' )
			);
		}
	}

	/**
	 * Creates the table from one query run and stores the descriptor as
	 * its source_ref so a refresh re-runs the SAME query.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 * @throws ImportException When WooCommerce is absent, the read is not permitted, or the import is refused.
	 */
	public function create( WooCustomerQuery $query, string $name ): array {
		if ( ! $this->source->is_available() ) {
			throw new ImportException(
				esc_html__( 'WooCommerce is not active on this site, so there are no customers to import.', '404ops-data-tables' )
			);
		}

		self::assert_may_read();
		$this->assert_query_readable( $query );

		$snapshot = $this->source->snapshot( $query );

		$result = $this->importer->create_from_rows(
			$this->generator( $snapshot['rows'] ),
			'' !== trim( $name ) ? $name : __( 'WooCommerce customers', '404ops-data-tables' ),
			Sources::WOO_CUSTOMER,
			$query->to_json(),
			false,
			'ymd',
			$snapshot['columns']
		);

		self::note_guest_cap( $result['report'], $snapshot['guest_capped'] );

		return $result;
	}

	/**
	 * The parts of a query that depend on SITE state, checked at import AND
	 * at every refresh (after the capability gate): guests need the order
	 * query, and every meta key must still be admitted by
	 * `CustomerMetaPolicy` -- a key an admin has since removed from the
	 * allow-list (or a plugin stopped registering) refuses the read with the
	 * table untouched, never a silently blanked column.
	 *
	 * @throws ImportException When guests cannot be read or a meta key is no longer admitted.
	 */
	private function assert_query_readable( WooCustomerQuery $query ): void {
		if ( $query->guests() && ! $this->source->guests_available() ) {
			throw new ImportException(
				esc_html__( 'Guest customers are read from WooCommerce orders, and the order query is not available on this site. Existing data was retained.', '404ops-data-tables' )
			);
		}

		// The dt#29 order-backed columns: never a silently blank date or an
		// unmerged figure when the order query is missing.
		if ( ( $query->order_dates() || $query->merge_guests() ) && ! $this->source->guests_available() ) {
			throw new ImportException(
				esc_html__( 'Order dates and merged guest orders are read from WooCommerce orders, and the order query is not available on this site. Existing data was retained.', '404ops-data-tables' )
			);
		}

		foreach ( $query->meta_keys() as $key ) {
			if ( ! CustomerMetaPolicy::is_permitted( $key ) ) {
				throw new ImportException(
					sprintf(
						/* translators: %s: a user-meta key. */
						esc_html__( 'The custom field "%s" is neither registered user meta nor on this site\'s custom-field allow-list, so it cannot be read. Existing data was retained.', '404ops-data-tables' ),
						esc_html( $key )
					)
				);
			}
		}
	}

	/**
	 * Says so on the report when the guest scan filled its cap: older guest
	 * orders were not seen, so a guest's figures cover the scanned orders.
	 */
	private static function note_guest_cap( Report $report, bool $capped ): void {
		if ( $capped ) {
			$report->add_note(
				sprintf(
					/* translators: %d: the number of most recent paid guest orders read. */
					__( 'Guest customers were folded from the %d most recent paid guest orders; older guest orders were not read.', '404ops-data-tables' ),
					WooCustomerSource::GUEST_ORDER_CAP
				)
			);
		}
	}

	/**
	 * Re-runs the stored query and replaces the table's content through the
	 * import's own resync path, keyed to the table's OWN column order (a
	 * column the admin has since reordered or renamed still receives its
	 * own values).
	 *
	 * @return Report The import's own report for the replacement batch.
	 * @throws ImportException When WooCommerce is absent, the descriptor is unreadable, the read is no
	 *                         longer permitted, or the stored columns no longer match the fixed plan
	 *                         (the table is untouched in every case).
	 */
	public function refresh( TableDef $table ): Report {
		if ( ! $this->source->is_available() ) {
			throw new ImportException(
				esc_html__( 'WooCommerce is not active on this site, so this table\'s customer query cannot be re-run. The table is unchanged.', '404ops-data-tables' )
			);
		}

		$query = WooCustomerQuery::from_json( $table->source_ref() );
		self::assert_may_read();
		$this->assert_query_readable( $query );

		$columns = $table->columns();
		$plan    = count( $this->source->column_plan( $query ) );

		$order = array();
		foreach ( $columns->keys() as $key ) {
			$index = absint( (string) substr( $key, 1 ) ) - 1;

			if ( $index < 0 || $index >= $plan ) {
				throw new ImportException(
					esc_html__( 'This table\'s columns no longer match its stored customer query, so it cannot be refreshed. Import the customers again as a new table.', '404ops-data-tables' )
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

		$report = $this->importer->resync( $table, $this->generator( $rows ), false, $columns );
		self::note_guest_cap( $report, $snapshot['guest_capped'] );

		return $report;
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
