<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\CustomerMetaPolicy;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\WooCustomerQuery;
use Ops404DataTables\Import\WooCustomerSource;
use Ops404DataTables\Sync\WooCustomerSourceService;

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce-customers import form on the Add New screen (dt#21,
 * P10's customers half).
 *
 * Builds a table from this site's customer accounts: id, name, email,
 * billing country, order count, total spent and registration date, as
 * typed columns.
 *
 * THE SECTION IS ABSENT WHEN WOOCOMMERCE IS ABSENT -- honestly.
 *
 * THE WHOLE SECTION IS A PERMISSION, AND THE FORM SAYS SO BEFORE THE
 * IMPORT: customers are personal data, the table carries emails in plain
 * columns, and only a user who may manage the shop can import -- or
 * refresh -- it. There is no checkbox to relax that.
 *
 * SINCE 3.20.0 (#21's customer remainders): an opt-in for GUEST buyers
 * (with its own personal-data sentence before the import), filters (roles,
 * registration range, billing country, minimum orders, minimum spend), and
 * up to `CustomerMetaPolicy::MAX_KEYS` custom-field columns picked from
 * the keys the policy admits. The allow-list editor is a SEPARATE form
 * gated on `manage_options`: it is a site setting deciding what any
 * customers table may read, so the shop's capability is not enough.
 *
 * SINCE dt#29: an opt-in for First/Last order dates on every row, and an
 * opt-in that MERGES paid guest orders into the account whose login email
 * they carry -- with its own sentence before the import saying what that
 * changes and why anyone can type an email at checkout.
 *
 * Same patterns as the sibling forms: POST at `load-{$page_hook}`, PRG
 * redirect, capability and nonce on every branch, and the ROUTE-FIRST
 * ordering every source form on this screen is pinned to (a POST from any
 * ONE form on this screen visits EVERY form's handler).
 *
 * @since 3.8.0
 */
final class WooCustomerImportForm {

	public const NONCE = 'ops404_dt_woo_customer_import';

	public const ALLOWLIST_NONCE = 'ops404_dt_woo_customer_meta_allowlist';

	private WooCustomerSourceService $service;

	/**
	 * dt#29: "Start from a template" (`StartFromTemplate`). Optional, so
	 * every existing one-argument construction keeps working; null offers
	 * no select and applies nothing.
	 */
	private ?StartFromTemplate $start;

	public function __construct( WooCustomerSourceService $service, ?StartFromTemplate $start = null ) {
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

		// Route FIRST, prove the nonce second: this handler is visited by
		// every form's POST, and a foreign submission must return before a
		// `woo_customer_nonce` check could die on it.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; the allow-list handler proves its own nonce before reading anything.
		if ( isset( $_POST['ops404_dt_woo_customer_allowlist_submit'] ) ) {
			$this->handle_allowlist();

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; the woo_customer_nonce proof is check_admin_referer() immediately below, before any field is read.
		if ( ! isset( $_POST['ops404_dt_woo_customer_submit'] ) ) {
			return;
		}

		check_admin_referer( self::NONCE, 'woo_customer_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above via check_admin_referer(); WooCustomerQuery::from_request() sanitizes every field it reads.
		$post = wp_unslash( $_POST );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$name = isset( $post['woo_customer_name'] ) && is_string( $post['woo_customer_name'] ) ? sanitize_text_field( $post['woo_customer_name'] ) : '';

		try {
			$query  = WooCustomerQuery::from_request( $post );
			$result = $this->service->create( $query, $name );
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );

			return;
		}

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_EDIT, null === $this->start ? ImportScreen::redirect_args_for( $result ) : $this->start->args_after_import( $result ) ) ) ) {
			exit;
		}
	}

	/**
	 * Saves the custom-field allow-list: a SITE setting that decides which
	 * user meta any customers table may read, so it demands
	 * `manage_options` (not merely the shop's capability) and its own
	 * nonce. Refused keys are never stored and are named back.
	 *
	 * @return array{kept:array<int,string>,refused:array<string,string>} What was kept and refused (reached only when the redirect is suppressed, as in tests).
	 */
	public function handle_allowlist(): array {
		check_admin_referer( self::ALLOWLIST_NONCE, 'woo_customer_allowlist_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only a site administrator can change which custom fields customer tables may read.', '404ops-data-tables' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above via check_admin_referer(); CustomerMetaPolicy::save_allowlist() validates every key.
		$text   = isset( $_POST['woo_customer_meta_allowlist'] ) && is_string( $_POST['woo_customer_meta_allowlist'] ) ? sanitize_textarea_field( wp_unslash( $_POST['woo_customer_meta_allowlist'] ) ) : '';
		$result = CustomerMetaPolicy::save_allowlist( $text );

		$args = array( 'ops404_woo_customer_saved' => '1' );
		if ( array() !== $result['refused'] ) {
			$args = array(
				'ops404_woo_customer_error' => rawurlencode(
					sprintf(
						/* translators: %s: comma-separated refused user-meta keys. */
						__( 'These keys were not saved -- they are named like secrets or are WordPress/WooCommerce internals: %s', '404ops-data-tables' ),
						implode( ', ', array_keys( $result['refused'] ) )
					)
				),
			);
		}

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_NEW, $args ) ) ) {
			exit;
		}

		return $result;
	}

	public function render_form(): void {
		if ( ! $this->service->source()->is_available() ) {
			return;
		}

		echo '<hr class="o4o-rule" />';
		echo '<h2>' . esc_html__( 'Or import WooCommerce customers', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Build a table from your shop\'s customer accounts: id, name, email, country, order count, total spent, registration date. The customers are imported as they are right now; "Refresh source" on the tables list re-reads them.', '404ops-data-tables' ) . '</p>';
		echo '<p class="description"><strong>' . esc_html__( 'Customers are personal data.', '404ops-data-tables' ) . '</strong> ' . esc_html__( 'The table carries emails in plain columns: importing or refreshing it requires someone who may manage the shop, and the table is subject to your own privacy obligations.', '404ops-data-tables' ) . '</p>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_woo_customer_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_woo_customer_error'] ) ) : '';
		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ), 'csv-tables-woo-customer-error' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect flag.
		if ( isset( $_GET['ops404_woo_customer_saved'] ) ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'success', esc_html__( 'The custom-field allow-list was saved.', '404ops-data-tables' ), 'csv-tables-woo-customer-saved' );
		}

		echo '<form method="post" data-testid="csv-tables-woo-customer-form">';
		wp_nonce_field( ImportScreen::NONCE );
		wp_nonce_field( self::NONCE, 'woo_customer_nonce' );

		$this->render_guest_controls();
		$this->render_history_controls();
		$this->render_filter_controls();
		$this->render_meta_controls();

		echo '<p><label for="ops404-dt-woo-customer-limit">' . esc_html__( 'Maximum rows', '404ops-data-tables' ) . '</label> ';
		printf(
			'<input type="number" id="ops404-dt-woo-customer-limit" name="woo_customer_limit" min="1" max="%1$d" value="%2$d" class="small-text" data-testid="csv-tables-woo-customer-limit" /></p>',
			esc_attr( (string) WooCustomerQuery::MAX_ROWS ),
			esc_attr( (string) WooCustomerQuery::DEFAULT_ROWS )
		);

		echo '<p><label for="ops404-dt-woo-customer-name">' . esc_html__( 'Table name (optional)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-woo-customer-name" class="regular-text" name="woo_customer_name" placeholder="%s" data-testid="csv-tables-woo-customer-name" /></p>',
			esc_attr__( 'WooCommerce customers', '404ops-data-tables' )
		);

		if ( null !== $this->start ) {
			$this->start->render( 'ops404-dt-woo-customer-template', 'csv-tables-woo-customer-template' );
		}
		submit_button( esc_html__( 'Import customers', '404ops-data-tables' ), 'secondary', 'ops404_dt_woo_customer_submit', false, array( 'data-testid' => 'csv-tables-woo-customer-submit' ) );
		echo '</form>';

		$this->render_allowlist_form();
	}

	/**
	 * The guest opt-in, with its own personal-data sentence BEFORE the
	 * import (the orders form's pattern): guests never made an account, and
	 * their billing emails become plain cells.
	 */
	private function render_guest_controls(): void {
		echo '<p><label><input type="checkbox" name="woo_customer_guests" value="1" data-testid="csv-tables-woo-customer-guests" /> ' . esc_html__( 'Include guest customers (orders with no account)', '404ops-data-tables' ) . '</label></p>';
		printf(
			'<p class="description" data-testid="csv-tables-woo-customer-guest-notice"><strong>%1$s</strong> %2$s</p>',
			esc_html__( 'Guest billing emails are personal data.', '404ops-data-tables' ),
			esc_html(
				sprintf(
					/* translators: %s: the number of most recent paid guest orders read, formatted. */
					__( 'Guests are folded by billing email from the %s most recent paid guest orders: name, email, country, order count, total spent, first and last order date, labelled "Guest" in an Account column. These people never created an account; the table is subject to your own privacy obligations. An email that belongs to an account is not a guest row.', '404ops-data-tables' ),
					number_format_i18n( WooCustomerSource::GUEST_ORDER_CAP )
				)
			)
		);
	}

	/**
	 * The two dt#29 opt-ins. Merging changes what an account row's figures
	 * MEAN, so it is off by default and says, before the import, what it
	 * matches on and what that implies.
	 */
	private function render_history_controls(): void {
		echo '<p><label><input type="checkbox" name="woo_customer_order_dates" value="1" data-testid="csv-tables-woo-customer-order-dates" /> ' . esc_html__( 'Add first and last order dates for every customer', '404ops-data-tables' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="woo_customer_merge_guests" value="1" data-testid="csv-tables-woo-customer-merge-guests" /> ' . esc_html__( 'Count guest orders toward the account with the same email', '404ops-data-tables' ) . '</label></p>';
		printf(
			'<p class="description" data-testid="csv-tables-woo-customer-merge-notice"><strong>%1$s</strong> %2$s</p>',
			esc_html__( 'Merging changes what an account\'s figures mean.', '404ops-data-tables' ),
			esc_html(
				sprintf(
					/* translators: %s: the number of most recent paid guest orders read, formatted. */
					__( 'Paid guest orders (from the %s most recent) whose billing email equals an account\'s login email are added to that account\'s orders, total spent and order dates, and a "Guest orders merged" column counts them. Anyone can type any email at a guest checkout, so a merged order is not proof that the account holder placed it; review merged figures before sharing the table. Only the login email matches, never a billing email saved on the account.', '404ops-data-tables' ),
					number_format_i18n( WooCustomerSource::GUEST_ORDER_CAP )
				)
			)
		);
	}

	private function render_filter_controls(): void {
		echo '<fieldset data-testid="csv-tables-woo-customer-filters"><legend><strong>' . esc_html__( 'Filters (optional)', '404ops-data-tables' ) . '</strong></legend>';

		$roles = WooCustomerQuery::customer_like_roles();
		if ( array() !== $roles ) {
			echo '<p>' . esc_html__( 'Roles (accounts only; staff roles are never listed):', '404ops-data-tables' ) . ' ';
			foreach ( $roles as $role => $name ) {
				printf(
					'<label style="display:inline-block;margin-right:1em"><input type="checkbox" name="woo_customer_roles[]" value="%1$s"%2$s data-testid="csv-tables-woo-customer-role" /> %3$s</label>',
					esc_attr( $role ),
					checked( in_array( $role, WooCustomerQuery::DEFAULT_ROLES, true ), true, false ),
					esc_html( $name )
				);
			}
			echo '</p>';
		}

		echo '<p><label for="ops404-dt-woo-customer-registered-from">' . esc_html__( 'Registered from', '404ops-data-tables' ) . '</label> ';
		echo '<input type="date" id="ops404-dt-woo-customer-registered-from" name="woo_customer_registered_from" data-testid="csv-tables-woo-customer-registered-from" /> ';
		echo '<label for="ops404-dt-woo-customer-registered-to">' . esc_html__( 'to', '404ops-data-tables' ) . '</label> ';
		echo '<input type="date" id="ops404-dt-woo-customer-registered-to" name="woo_customer_registered_to" data-testid="csv-tables-woo-customer-registered-to" /></p>';

		echo '<p><label for="ops404-dt-woo-customer-countries">' . esc_html__( 'Billing countries (two-letter codes, comma-separated)', '404ops-data-tables' ) . '</label> ';
		echo '<input type="text" id="ops404-dt-woo-customer-countries" name="woo_customer_countries" class="regular-text" placeholder="GB, US" data-testid="csv-tables-woo-customer-countries" /></p>';

		echo '<p><label for="ops404-dt-woo-customer-min-orders">' . esc_html__( 'Minimum orders', '404ops-data-tables' ) . '</label> ';
		printf(
			'<input type="number" id="ops404-dt-woo-customer-min-orders" name="woo_customer_min_orders" min="0" max="%d" value="0" class="small-text" data-testid="csv-tables-woo-customer-min-orders" /> ',
			esc_attr( (string) WooCustomerQuery::MAX_MIN_ORDERS )
		);
		echo '<label for="ops404-dt-woo-customer-min-spent">' . esc_html__( 'Minimum total spent', '404ops-data-tables' ) . '</label> ';
		echo '<input type="number" id="ops404-dt-woo-customer-min-spent" name="woo_customer_min_spent" min="0" step="0.01" class="small-text" data-testid="csv-tables-woo-customer-min-spent" /></p>';

		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: the most accounts one filtered read examines, formatted. */
					__( 'Roles and the registration range are applied in the user query. Country, minimum orders and minimum total spent are WooCommerce\'s own per-customer figures, checked on the %s newest matching accounts; they apply to guests too, while roles and registration dates describe accounts only.', '404ops-data-tables' ),
					number_format_i18n( WooCustomerSource::ACCOUNT_SCAN_CAP )
				)
			)
		);
		echo '</fieldset>';
	}

	/**
	 * The custom-field picker: only keys `CustomerMetaPolicy` admits
	 * (registered user meta and the admin allow-list, minus the refusals).
	 */
	private function render_meta_controls(): void {
		$keys = CustomerMetaPolicy::available_keys();

		echo '<fieldset data-testid="csv-tables-woo-customer-meta"><legend><strong>' . esc_html__( 'Custom fields as columns (optional)', '404ops-data-tables' ) . '</strong></legend>';

		if ( array() === $keys ) {
			echo '<p class="description">' . esc_html__( 'No custom user fields are available. A field must be registered user meta, or a site administrator must add it to the allow-list below. Secret-named fields and WordPress/WooCommerce internals are always refused.', '404ops-data-tables' ) . '</p>';
		} else {
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: the most custom-field columns one table may carry. */
						__( 'Pick up to %d. Each becomes a column typed from its values; guests have no custom fields.', '404ops-data-tables' ),
						CustomerMetaPolicy::MAX_KEYS
					)
				)
			);
			echo '<p>';
			foreach ( $keys as $key ) {
				printf(
					'<label style="display:inline-block;margin-right:1em"><input type="checkbox" name="woo_customer_meta_keys[]" value="%1$s" data-testid="csv-tables-woo-customer-meta-key" /> <code>%2$s</code></label>',
					esc_attr( $key ),
					esc_html( $key )
				);
			}
			echo '</p>';
		}

		echo '</fieldset>';
	}

	/**
	 * The allow-list editor -- a separate form, rendered only for a user
	 * who may manage the site's options (the save re-checks it).
	 */
	private function render_allowlist_form(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<form method="post" data-testid="csv-tables-woo-customer-allowlist-form">';
		wp_nonce_field( ImportScreen::NONCE );
		wp_nonce_field( self::ALLOWLIST_NONCE, 'woo_customer_allowlist_nonce' );
		echo '<p><label for="ops404-dt-woo-customer-meta-allowlist"><strong>' . esc_html__( 'Custom-field allow-list (site administrators)', '404ops-data-tables' ) . '</strong></label><br />';
		printf(
			'<textarea id="ops404-dt-woo-customer-meta-allowlist" name="woo_customer_meta_allowlist" rows="3" class="large-text code" data-testid="csv-tables-woo-customer-meta-allowlist">%s</textarea></p>',
			esc_textarea( implode( "\n", CustomerMetaPolicy::allowlist() ) )
		);
		echo '<p class="description">' . esc_html__( 'User-meta keys (for example ACF user fields) any customers table may read, one per line. Keys named like secrets (pass, token, key, secret, session...) and WordPress/WooCommerce internals are refused even here.', '404ops-data-tables' ) . '</p>';
		submit_button( esc_html__( 'Save allow-list', '404ops-data-tables' ), 'secondary', 'ops404_dt_woo_customer_allowlist_submit', false, array( 'data-testid' => 'csv-tables-woo-customer-allowlist-submit' ) );
		echo '</form>';
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url(
			Menu::SLUG_NEW,
			array( 'ops404_woo_customer_error' => rawurlencode( $message ) )
		);

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
