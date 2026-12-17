<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\WooProductQuery;
use Ops404DataTables\Sync\WooProductSourceService;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce-products import form on the Add New screen (dt#21, P10).
 *
 * Builds a table from this site's product catalog through
 * `wc_get_products()`: name, SKU, the three prices, stock, categories,
 * tags, a bounded short description and the created date, as typed columns.
 *
 * THE SECTION IS ABSENT WHEN WOOCOMMERCE IS ABSENT -- honestly. The form
 * renders nothing while `WooProductSource::is_available()` does not answer,
 * the same rule the PHP-array form applies to an empty registration list:
 * never a locked stub, never a control that can only fail.
 *
 * THE STATUS CHOICE IS A PERMISSION CHOICE, AND THE FORM SAYS SO. The
 * default imports what the shop publishes to everyone; including
 * unpublished products imports drafts, pending and private products, which
 * only a user who may edit the shop's products may read -- the service
 * enforces that on every import and again on every refresh.
 *
 * Same patterns as the sibling forms: POST at `load-{$page_hook}`, PRG
 * redirect, capability and nonce on every branch, and the ROUTE-FIRST
 * ordering every source form on this screen was pinned to after the CI
 * regression `WpContentSourceFormTest` documents: a POST from any ONE form
 * on this screen visits EVERY form's handler.
 *
 * @since 3.3.0
 */
final class WooProductImportForm {

	public const NONCE = 'ops404_dt_woo_product_import';

	private WooProductSourceService $service;

	/**
	 * dt#29: "Start from a template" (`StartFromTemplate`). Optional, so
	 * every existing one-argument construction keeps working; null offers
	 * no select and applies nothing.
	 */
	private ?StartFromTemplate $start;

	public function __construct( WooProductSourceService $service, ?StartFromTemplate $start = null ) {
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
		// `woo_product_nonce` check could die on it, and this form's own
		// proof still runs before anything is read or imported.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; the woo_product_nonce proof is check_admin_referer() immediately below, before any field is read.
		if ( ! isset( $_POST['ops404_dt_woo_product_submit'] ) ) {
			return;
		}

		// A named field, for the last-wins `_wpnonce` collision across the
		// Add New screen's several forms; `php_nonce` is the precedent.
		check_admin_referer( self::NONCE, 'woo_product_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above via check_admin_referer(); WooProductQuery::from_request() sanitizes every field it reads.
		$post = wp_unslash( $_POST );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$name = isset( $post['woo_product_name'] ) && is_string( $post['woo_product_name'] ) ? sanitize_text_field( $post['woo_product_name'] ) : '';

		try {
			$query  = WooProductQuery::from_request( $post );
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
		echo '<h2>' . esc_html__( 'Or import WooCommerce products', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Build a table from your product catalog: name, SKU, prices, stock, categories and tags. The catalog is imported as it is right now; "Refresh source" on the tables list re-reads it. Product variations are not rows in this version -- each product imports once.', '404ops-data-tables' ) . '</p>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_woo_product_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_woo_product_error'] ) ) : '';
		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ), 'csv-tables-woo-error' );
		}

		echo '<form method="post" data-testid="csv-tables-woo-form">';
		wp_nonce_field( ImportScreen::NONCE );
		wp_nonce_field( self::NONCE, 'woo_product_nonce' );

		echo '<p><label for="ops404-dt-woo-status"><input type="checkbox" id="ops404-dt-woo-status" name="woo_product_include_drafts" value="1" data-testid="csv-tables-woo-status" /> ';
		echo esc_html__( 'Include unpublished products (drafts, pending, private)', '404ops-data-tables' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'Unpublished products are not public. Importing them is only possible for someone who may edit the shop\'s products, and the table can only be refreshed by such a user. Leave this off to import exactly what the shop publishes.', '404ops-data-tables' ) . '</p>';

		echo '<p><label for="ops404-dt-woo-description">' . esc_html__( 'Short description length (words)', '404ops-data-tables' ) . '</label> ';
		printf(
			'<input type="number" id="ops404-dt-woo-description" name="woo_product_description_words" min="%1$d" max="%2$d" value="%3$d" class="small-text" data-testid="csv-tables-woo-description" /></p>',
			esc_attr( (string) WooProductQuery::MIN_DESCRIPTION ),
			esc_attr( (string) WooProductQuery::MAX_DESCRIPTION ),
			esc_attr( (string) WooProductQuery::DEFAULT_DESCRIPTION )
		);

		echo '<p><label for="ops404-dt-woo-limit">' . esc_html__( 'Maximum rows', '404ops-data-tables' ) . '</label> ';
		printf(
			'<input type="number" id="ops404-dt-woo-limit" name="woo_product_limit" min="1" max="%1$d" value="%2$d" class="small-text" data-testid="csv-tables-woo-limit" /></p>',
			esc_attr( (string) WooProductQuery::MAX_ROWS ),
			esc_attr( (string) WooProductQuery::DEFAULT_ROWS )
		);

		echo '<p><label for="ops404-dt-woo-name">' . esc_html__( 'Table name (optional)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-woo-name" class="regular-text" name="woo_product_name" placeholder="%s" data-testid="csv-tables-woo-name" /></p>',
			esc_attr__( 'WooCommerce products', '404ops-data-tables' )
		);

		if ( null !== $this->start ) {
			$this->start->render( 'ops404-dt-woo-template', 'csv-tables-woo-template' );
		}
		submit_button( esc_html__( 'Import products', '404ops-data-tables' ), 'secondary', 'ops404_dt_woo_product_submit', false, array( 'data-testid' => 'csv-tables-woo-submit' ) );
		echo '</form>';
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url(
			Menu::SLUG_NEW,
			array( 'ops404_woo_product_error' => rawurlencode( $message ) )
		);

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
