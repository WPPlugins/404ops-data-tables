<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\WooOrderQuery;
use Ops404DataTables\Sync\WooOrderSourceService;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce-orders import form on the Add New screen (dt#21, P10's
 * orders half).
 *
 * Builds a table from this site's orders through `wc_get_orders()`: order
 * number, status, date, total, currency, payment method, the customer's
 * billing email, and the line-item count, as typed columns.
 *
 * THE SECTION IS ABSENT WHEN WOOCOMMERCE IS ABSENT -- honestly. The form
 * renders nothing while `WooOrderSource::is_available()` does not answer.
 *
 * THE WHOLE SECTION IS A PERMISSION, AND THE FORM SAYS SO BEFORE THE
 * IMPORT, NOT IN A CHANGELOG AFTER IT: orders are customer data, the
 * table carries billing emails in plain columns, and only a user who may
 * manage the shop's orders can import -- or refresh -- the table. There
 * is no checkbox to relax that, because there is no public tail of an
 * order to relax into.
 *
 * Same patterns as the sibling forms: POST at `load-{$page_hook}`, PRG
 * redirect, capability and nonce on every branch, and the ROUTE-FIRST
 * ordering every source form on this screen was pinned to after the CI
 * regression `WpContentSourceFormTest` documents: a POST from any ONE form
 * on this screen visits EVERY form's handler.
 *
 * @since 3.7.0
 */
final class WooOrderImportForm {

	public const NONCE = 'ops404_dt_woo_order_import';

	private WooOrderSourceService $service;

	/**
	 * dt#29: "Start from a template" (`StartFromTemplate`). Optional, so
	 * every existing one-argument construction keeps working; null offers
	 * no select and applies nothing.
	 */
	private ?StartFromTemplate $start;

	public function __construct( WooOrderSourceService $service, ?StartFromTemplate $start = null ) {
		$this->service = $service;
		$this->start   = $start;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_import_source_forms', array( $this, 'render_form' ) );
	}

	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_NEW ), array( $this, 'handle' ) );
	}

	public function handle(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		// Route FIRST, prove the nonce second -- the same ordering the
		// content form's CI regression pinned. Every source form on this
		// screen binds the SAME load- hook, so this handler is visited by
		// every form's POST: a foreign submission returns here before a
		// `woo_order_nonce` check could die on it, and this form's own
		// proof still runs before anything is read or imported.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; the woo_order_nonce proof is check_admin_referer() immediately below, before any field is read.
		if ( ! isset( $_POST['ops404_dt_woo_order_submit'] ) ) {
			return;
		}

		// A named field, for the last-wins `_wpnonce` collision across the
		// Add New screen's several forms; `php_nonce` is the precedent.
		check_admin_referer( self::NONCE, 'woo_order_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above via check_admin_referer(); WooOrderQuery::from_request() sanitizes every field it reads.
		$post = wp_unslash( $_POST );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$name = isset( $post['woo_order_name'] ) && is_string( $post['woo_order_name'] ) ? sanitize_text_field( $post['woo_order_name'] ) : '';

		try {
			$query  = WooOrderQuery::from_request( $post );
			$result = $this->service->create( $query, $name );
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );

			return;
		}

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_EDIT, null === $this->start ? ImportScreen::redirect_args_for( $result ) : $this->start->args_after_import( $result ) ) ) ) {
			exit;
		}
	}

	public function render_form(): void {
		if ( ! $this->service->source()->is_available() ) {
			return;
		}

		echo '<hr class="o4o-rule" />';
		echo '<h2>' . esc_html__( 'Or import WooCommerce orders', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Build a table from your shop\'s orders: number, status, date, total, currency, payment method, customer email, item count. The orders are imported as they are right now; "Refresh source" on the tables list re-reads them. Refunds are not rows in this version.', '404ops-data-tables' ) . '</p>';
		echo '<p class="description"><strong>' . esc_html__( 'Orders are customer data.', '404ops-data-tables' ) . '</strong> ' . esc_html__( 'The table carries billing emails in plain columns: importing or refreshing it requires someone who may manage the shop\'s orders, and the table is subject to your own privacy obligations.', '404ops-data-tables' ) . '</p>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_woo_order_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_woo_order_error'] ) ) : '';
		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ), 'csv-tables-woo-order-error' );
		}

		echo '<form method="post" data-testid="csv-tables-woo-order-form">';
		wp_nonce_field( ImportScreen::NONCE );
		wp_nonce_field( self::NONCE, 'woo_order_nonce' );

		$statuses = function_exists( 'wc_get_order_statuses' ) ? (array) wc_get_order_statuses() : array();
		echo '<p><strong>' . esc_html__( 'Statuses', '404ops-data-tables' ) . '</strong></p>';
		foreach ( $statuses as $key => $label ) {
			$checked = in_array( $key, WooOrderQuery::DEFAULT_STATUSES, true );
			printf(
				'<label style="display:inline-block;margin-right:1em"><input type="checkbox" name="woo_order_statuses[]" value="%1$s"%2$s data-testid="csv-tables-woo-order-status" /> %3$s</label>',
				esc_attr( (string) $key ),
				checked( $checked, true, false ),
				esc_html( (string) $label )
			);
		}

		echo '<p><label for="ops404-dt-woo-order-limit">' . esc_html__( 'Maximum rows', '404ops-data-tables' ) . '</label> ';
		printf(
			'<input type="number" id="ops404-dt-woo-order-limit" name="woo_order_limit" min="1" max="%1$d" value="%2$d" class="small-text" data-testid="csv-tables-woo-order-limit" /></p>',
			esc_attr( (string) WooOrderQuery::MAX_ROWS ),
			esc_attr( (string) WooOrderQuery::DEFAULT_ROWS )
		);

		echo '<p><label for="ops404-dt-woo-order-name">' . esc_html__( 'Table name (optional)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-woo-order-name" class="regular-text" name="woo_order_name" placeholder="%s" data-testid="csv-tables-woo-order-name" /></p>',
			esc_attr__( 'WooCommerce orders', '404ops-data-tables' )
		);

		if ( null !== $this->start ) {
			$this->start->render( 'ops404-dt-woo-order-template', 'csv-tables-woo-order-template' );
		}
		submit_button( esc_html__( 'Import orders', '404ops-data-tables' ), 'secondary', 'ops404_dt_woo_order_submit', false, array( 'data-testid' => 'csv-tables-woo-order-submit' ) );
		echo '</form>';
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url(
			Menu::SLUG_NEW,
			array( 'ops404_woo_order_error' => rawurlencode( $message ) )
		);

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
