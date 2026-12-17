<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\PhpArraySource;
use Ops404DataTables\Sync\PhpArraySourceService;

defined( 'ABSPATH' ) || exit;

/**
 * The registered PHP-array import form on the Add New screen (dt#18, P02).
 *
 * Renders one <select> of the sources currently registered under
 * `ops404_data_tables_php_sources` (see `Import\PhpArraySource`'s docblock
 * for the registration contract and its capability note -- it is a
 * developer seam, and the form says so on screen). With no registrations the
 * form does not render at all: a control that can only ever fail is exactly
 * what this codebase does not ship.
 *
 * Same patterns as the sibling forms: POST at `load-{$page_hook}`, PRG
 * redirect, capability and nonce on every branch.
 *
 * @since 2.6.0
 */
final class PhpArrayImportForm {

	public const NONCE = 'ops404_dt_php_array_import';

	private PhpArraySourceService $service;

	/**
	 * dt#29: "Start from a template" (`StartFromTemplate`). Optional, so
	 * every existing one-argument construction keeps working; null offers
	 * no select and applies nothing.
	 */
	private ?StartFromTemplate $start;

	public function __construct( PhpArraySourceService $service, ?StartFromTemplate $start = null ) {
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

		// Route FIRST, prove the nonce second -- the same ordering the XML
		// form documents. Every source form on this screen binds the SAME
		// load- hook, so this handler is visited by every form's POST: a
		// foreign submission returns here before a `php_nonce` check could
		// die on it, and this form's own proof still runs before anything is
		// read or imported.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; the php_nonce proof is check_admin_referer() immediately below, before any field is read.
		if ( ! isset( $_POST['ops404_dt_php_array_key'] ) ) {
			return;
		}

		// A named field, for the same last-wins `_wpnonce` collision the XML
		// form documents above; `json_nonce` is the precedent.
		check_admin_referer( self::NONCE, 'php_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above via check_admin_referer(); sanitize_key constrains the value to the registration catalogue's own keys.
		$key = sanitize_key( wp_unslash( $_POST['ops404_dt_php_array_key'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$name = isset( $_POST['ops404_dt_php_array_name'] ) ? sanitize_text_field( wp_unslash( $_POST['ops404_dt_php_array_name'] ) ) : '';

		try {
			$result = $this->service->create( $key, $name );
		} catch ( ImportException $e ) {
			$this->redirect_error( $e->getMessage() );

			return;
		}

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_EDIT, null === $this->start ? ImportScreen::redirect_args_for( $result ) : $this->start->args_after_import( $result ) ) ) ) {
			exit;
		}
	}

	public function render_form(): void {
		$sources = PhpArraySource::registered();

		if ( array() === $sources ) {
			return;
		}

		echo '<hr class="o4o-rule" />';
		echo '<h2>' . esc_html__( 'Or import a registered PHP array', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Data sources registered in code by a developer (theme or plugin). Refreshing re-reads the live registration, so the table follows the code until its columns change.', '404ops-data-tables' ) . '</p>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_php_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_php_error'] ) ) : '';
		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ), 'csv-tables-php-error' );
		}

		echo '<form method="post" data-testid="csv-tables-php-form">';
		// Two fields, for the same reason the XML form documents above:
		// ImportScreen::handle()'s unconditional default-named check runs
		// first on this shared hook, then this form's own named proof.
		wp_nonce_field( ImportScreen::NONCE );
		wp_nonce_field( self::NONCE, 'php_nonce' );

		echo '<p><label for="ops404-dt-php-array-key">' . esc_html__( 'Registered source', '404ops-data-tables' ) . '</label><br />';
		echo '<select id="ops404-dt-php-array-key" name="ops404_dt_php_array_key" data-testid="csv-tables-php-key">';
		foreach ( $sources as $key => $source ) {
			printf(
				'<option value="%s">%s</option>',
				esc_attr( $key ),
				esc_html( $source['label'] . ' (' . $key . ')' )
			);
		}
		echo '</select></p>';

		echo '<p><label for="ops404-dt-php-array-name">' . esc_html__( 'Table name (optional)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-php-array-name" class="regular-text" name="ops404_dt_php_array_name" placeholder="%s" data-testid="csv-tables-php-name" /></p>',
			esc_attr__( 'Taken from the registration if you leave this blank', '404ops-data-tables' )
		);

		if ( null !== $this->start ) {
			$this->start->render( 'ops404-dt-php-template', 'csv-tables-php-template' );
		}
		submit_button( esc_html__( 'Import PHP source', '404ops-data-tables' ), 'secondary', 'ops404_dt_php_array_submit', false, array( 'data-testid' => 'csv-tables-php-submit' ) );
		echo '</form>';
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url(
			Menu::SLUG_NEW,
			array( 'ops404_php_error' => rawurlencode( $message ) )
		);

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
