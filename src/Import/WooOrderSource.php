<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of this site's WooCommerce orders (dt#21, P10's orders
 * half) -- the second WooCommerce adapter, riding the exact architecture
 * `WooProductSource` ships: official `wc_get_orders()` reads, nothing here
 * queries SQL directly, touches a `_`-prefixed meta key, or writes to
 * WooCommerce storage of any kind.
 *
 * ORDERS ARE CUSTOMER DATA, AND THE SOURCE SAYS SO IN ITS GATE: unlike the
 * catalog (whose published products are public knowledge), there is no
 * order a shop shows to strangers -- so `is_available()` is the section
 * gate, and `WooOrderSourceService::may_read()` demands
 * `manage_woocommerce` on EVERY read, import and refresh alike. There is
 * deliberately no public-tail default to relax into.
 *
 * SNAPSHOTS, NOT A LIVE PIPE (the products source's named semantics): a
 * table built from this source holds the orders as they were when the
 * import (or last refresh) ran; refreshing re-runs the stored query
 * through `WooOrderSourceService::refresh()`.
 *
 * REFUNDS ARE NOT ROWS (see `WooOrderQuery`'s docblock): the query pins
 * `type: shop_order`.
 *
 * COLUMNS, in the fixed plan the refresh path relies on: the order number
 * (number by construction -- WooCommerce's own monotonic order id), the
 * status word, the created date (date by construction), the total
 * (NUMBER only when TypeDetector, over the column's sampled values, says
 * number AND every sampled value really is numeric -- the products
 * source's rule, because WooCommerce hands these values back as STRINGS
 * and a total column must never rest on a 90%-confident guess), the
 * currency, the payment-method title, the billing email (EMAIL by
 * construction -- that is what the field is), and the line-item count.
 *
 * @since 3.7.0
 */
final class WooOrderSource {

	/** Bound on one query -- the reader's independent belt to the descriptor's braces. */
	public const MAX_ROWS = WooOrderQuery::MAX_ROWS;

	public function __construct() {
	}

	/**
	 * Whether WooCommerce is present and answering, through the class and
	 * function this source actually calls. A mid-life deactivation makes
	 * the section disappear and a stored table's refresh fail with a named
	 * sentence, never a "class not found" fatal.
	 */
	public function is_available(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_orders' );
	}

	/**
	 * Runs the descriptor's query and returns the complete bounded
	 * snapshot with its typed column set -- one read of the order store,
	 * the products source's single-read precedent.
	 *
	 * When WooCommerce is not active the snapshot is empty -- an honest
	 * nothing the service refuses to import.
	 *
	 * @return array{columns:ColumnSet,rows:array<int,array<int,string>>}
	 */
	public function snapshot( WooOrderQuery $query ): array {
		if ( ! $this->is_available() ) {
			return array(
				'columns' => $this->build_columns( array() ),
				'rows'    => array(),
			);
		}

		$orders = $this->query_orders( $query );

		return array(
			'columns' => $this->build_columns( $orders ),
			'rows'    => $this->build_rows( $orders ),
		);
	}

	/**
	 * The wc_get_orders() call. Newest id first: the order id is the
	 * order store's own monotonic clock, so a refresh's positional
	 * replacement is only as honest as the query's stability -- equal-date
	 * orders always order the same way.
	 *
	 * @return array<int,mixed> WC_Order objects on a real install. Typed
	 *                          mixed on purpose: WooCommerce is an OPTIONAL
	 *                          plugin, absent from this repo's analysis
	 *                          environment, so every read below rides the
	 *                          guarded-getter discipline the products
	 *                          source established.
	 */
	private function query_orders( WooOrderQuery $query ): array {
		$args = array(
			'status'  => $query->statuses(),
			'type'    => 'shop_order',
			'limit'   => min( self::MAX_ROWS, $query->limit() ),
			'orderby' => 'id',
			'order'   => 'DESC',
			'return'  => 'objects',
		);

		// @phpstan-ignore-next-line function.notFound
		$orders = wc_get_orders( $args );

		return is_array( $orders ) ? array_values( $orders ) : array();
	}

	/**
	 * The typed column set, in `column_plan()` order.
	 *
	 * @param array<int,mixed> $orders
	 */
	private function build_columns( array $orders ): ColumnSet {
		$columns = array();
		$seq     = 1;

		foreach ( $this->column_plan() as $field ) {
			$values = array();

			if ( 'sampled' === $field['kind'] ) {
				foreach ( $orders as $order ) {
					$values[] = $this->sampled_value( $order, (string) $field['getter'] );
				}
			}

			$columns[] = new ColumnDef(
				'c' . $seq,
				(string) $field['label'],
				(string) $field['type']
			);
			++$seq;
		}

		return new ColumnSet( $columns );
	}

	/**
	 * The fixed column plan, in the exact order rows are generated: the
	 * refresh path relies on this order being a pure function of the
	 * source -- rows are replaced positionally, like every other file
	 * source refresh. Public so the service can learn the plan's width
	 * without a second copy of it.
	 *
	 * The kinds: 'sampled' rides TypeDetector over real values; every
	 * other kind declares its type BY CONSTRUCTION, because the field's
	 * meaning -- an id, a date, an email, a count -- is the stronger
	 * evidence.
	 *
	 * @return array<int,array{kind:string,getter:string,label:string,type:string}>
	 */
	public function column_plan(): array {
		return array(
			array(
				'kind'   => 'const',
				'getter' => 'get_id',
				'label'  => _x( 'Order', 'purchase order', '404ops-data-tables' ),
				'type'   => ColumnType::NUMBER,
			),
			array(
				'kind'   => 'getter',
				'getter' => 'get_status',
				'label'  => __( 'Status', '404ops-data-tables' ),
				'type'   => ColumnType::TEXT,
			),
			array(
				'kind'   => 'date',
				'getter' => 'get_date_created',
				'label'  => __( 'Date', '404ops-data-tables' ),
				'type'   => ColumnType::DATE,
			),
			array(
				'kind'   => 'sampled',
				'getter' => 'get_total',
				'label'  => __( 'Total', '404ops-data-tables' ),
				'type'   => ColumnType::TEXT,
			),
			array(
				'kind'   => 'getter',
				'getter' => 'get_currency',
				'label'  => __( 'Currency', '404ops-data-tables' ),
				'type'   => ColumnType::TEXT,
			),
			array(
				'kind'   => 'getter',
				'getter' => 'get_payment_method_title',
				'label'  => __( 'Payment method', '404ops-data-tables' ),
				'type'   => ColumnType::TEXT,
			),
			array(
				'kind'   => 'email',
				'getter' => 'get_billing_email',
				'label'  => __( 'Customer email', '404ops-data-tables' ),
				'type'   => ColumnType::EMAIL,
			),
			array(
				'kind'   => 'const',
				'getter' => 'get_item_count',
				'label'  => __( 'Items', '404ops-data-tables' ),
				'type'   => ColumnType::NUMBER,
			),
		);
	}

	/**
	 * One order -> one positional row, in the plan's order. Every read is
	 * method_exists-guarded and flattened to a string by the shared
	 * scalar rules: a half-readable order must never become a corrupt
	 * table row.
	 *
	 * @param array<int,mixed> $orders
	 * @return array<int,array<int,string>>
	 */
	private function build_rows( array $orders ): array {
		$rows = array();

		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) ) {
				continue;
			}

			$row = array();
			foreach ( $this->column_plan() as $field ) {
				$row[] = $this->field_value( $order, $field['kind'], (string) $field['getter'] );
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * @param mixed  $order
	 * @return string
	 */
	private function field_value( $order, string $kind, string $getter ): string {
		if ( ! is_object( $order ) || ! method_exists( $order, $getter ) ) {
			return '';
		}

		if ( 'date' === $kind ) {
			return $this->date_value( $this->call( $order, $getter ) );
		}

		return $this->stringify( $this->call( $order, $getter ) );
	}

	/**
	 * The guarded call itself. WooCommerce is optional and unknown to the
	 * analyser; method_exists() above is the runtime proof, and this is
	 * the one line the analyser cannot vouch for.
	 *
	 * @param mixed  $order
	 * @return mixed
	 */
	private function call( $order, string $getter ) {
		return $order->{$getter}();
	}

	/**
	 * The created stamp, as `Y-m-d` in the site's timezone -- the same
	 * display decision the products source's Created column makes.
	 *
	 * @param mixed $value WC_DateTime on a real install; anything else degrades to ''.
	 */
	private function date_value( $value ): string {
		if ( is_object( $value ) && method_exists( $value, 'date_i18n' ) ) {
			$formatted = $value->date_i18n( 'Y-m-d' );

			return is_string( $formatted ) ? $formatted : '';
		}

		return '';
	}

	/**
	 * The sampled raw value for type detection -- the STRING WooCommerce
	 * hands back, undecoded, exactly what TypeDetector should see.
	 *
	 * @param mixed  $order
	 * @return string
	 */
	private function sampled_value( $order, string $getter ): string {
		if ( ! is_object( $order ) || ! method_exists( $order, $getter ) ) {
			return '';
		}

		return $this->stringify( $this->call( $order, $getter ) );
	}

	/**
	 * The shared flatten: scalars verbatim (strings trimmed of the
	 * whitespace WooCommerce sometimes pads), everything else '' -- never
	 * a PHP serialization of an array or object into a cell.
	 *
	 * @param mixed $value
	 */
	private function stringify( $value ): string {
		if ( null === $value ) {
			return '';
		}

		if ( is_scalar( $value ) ) {
			return trim( (string) $value );
		}

		return '';
	}
}
