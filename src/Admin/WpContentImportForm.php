<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\WpContentQuery;
use Ops404DataTables\Sync\WpContentSourceService;

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress-content import form on the Add New screen (dt#21, P10).
 *
 * Builds a table from this site's own posts, pages and public custom post
 * types: title, date, author, a bounded excerpt, plus the custom fields the
 * importing admin names here. When ACF is active its single-value fields
 * appear as selectable columns below the custom-field input; when it is
 * absent the section does not render at all -- an honest absence, the same
 * rule the PHP-array form applies to an empty registration list.
 *
 * THE STATUS CHOICE IS A PERMISSION CHOICE, AND THE FORM SAYS SO. The
 * default imports what the site publishes to everyone; including
 * unpublished content imports drafts, pending and private posts, which only
 * a user who may edit posts may read -- the service enforces that on every
 * import and again on every refresh.
 *
 * Same patterns as the sibling forms: POST at `load-{$page_hook}`, PRG
 * redirect, capability and nonce on every branch.
 *
 * @since 2.8.0
 */
final class WpContentImportForm {

	public const NONCE = 'ops404_dt_wp_content_import';

	private WpContentSourceService $service;

	/**
	 * dt#29: "Start from a template" (`StartFromTemplate`). Optional, so
	 * every existing one-argument construction keeps working; null offers
	 * no select and applies nothing.
	 */
	private ?StartFromTemplate $start;

	public function __construct( WpContentSourceService $service, ?StartFromTemplate $start = null ) {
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
		// foreign submission returns here before a `wp_content_nonce` check
		// could die on it, and this form's own proof still runs before
		// anything is read or imported.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing only; the wp_content_nonce proof is check_admin_referer() immediately below, before any field is read.
		if ( ! isset( $_POST['ops404_dt_wp_content_submit'] ) ) {
			return;
		}

		// A named field, for the last-wins `_wpnonce` collision across the
		// Add New screen's several forms; `php_nonce` is the precedent.
		check_admin_referer( self::NONCE, 'wp_content_nonce' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above via check_admin_referer(); WpContentQuery::from_request() sanitizes every field it reads.
		$post = wp_unslash( $_POST );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$name = isset( $post['wp_content_name'] ) && is_string( $post['wp_content_name'] ) ? sanitize_text_field( $post['wp_content_name'] ) : '';

		try {
			$query  = WpContentQuery::from_request( $post );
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
		$types = $this->service->source()->public_post_types();

		if ( array() === $types ) {
			return;
		}

		$acf_fields = $this->service->offered_acf_fields( array_keys( $types ) );

		echo '<hr class="o4o-rule" />';
		echo '<h2>' . esc_html__( 'Or import this site\'s content', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Build a table from posts, pages or custom post types: title, date, author, a short excerpt, and the custom fields you name. The content is imported as it is right now; "Refresh source" on the tables list re-reads it.', '404ops-data-tables' ) . '</p>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_wp_content_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_wp_content_error'] ) ) : '';
		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ), 'csv-tables-wpcontent-error' );
		}

		echo '<form method="post" data-testid="csv-tables-wpcontent-form">';
		wp_nonce_field( ImportScreen::NONCE );
		wp_nonce_field( self::NONCE, 'wp_content_nonce' );

		echo '<p><strong>' . esc_html__( 'Content types', '404ops-data-tables' ) . '</strong></p>';
		echo '<fieldset data-testid="csv-tables-wpcontent-types">';
		foreach ( $types as $name => $label ) {
			$default = in_array( $name, array( 'post', 'page' ), true );
			printf(
				'<label for="ops404-dt-wpcontent-type-%1$s" style="display:block;margin:0 0 4px;"><input type="checkbox" id="ops404-dt-wpcontent-type-%1$s" name="wp_content_post_types[]" value="%1$s"%2$s /> %3$s <code>%1$s</code></label>',
				esc_attr( (string) $name ),
				checked( $default, true, false ),
				esc_html( $label )
			);
		}
		echo '</fieldset>';

		echo '<p><label for="ops404-dt-wpcontent-status"><input type="checkbox" id="ops404-dt-wpcontent-status" name="wp_content_include_unpublished" value="1" data-testid="csv-tables-wpcontent-status" /> ';
		echo esc_html__( 'Include unpublished content (drafts, pending, private, scheduled)', '404ops-data-tables' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'Unpublished posts are not public. Importing them is only possible for someone who may edit posts, and the table can only be refreshed by such a user. Leave this off to import exactly what the site publishes.', '404ops-data-tables' ) . '</p>';

		echo '<p><label for="ops404-dt-wpcontent-meta">' . esc_html__( 'Custom fields to include (comma-separated keys)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-wpcontent-meta" class="regular-text" name="wp_content_meta_keys" placeholder="%s" data-testid="csv-tables-wpcontent-meta" /></p>',
			esc_attr__( 'e.g. rating, price, location', '404ops-data-tables' )
		);
		echo '<p class="description">' . esc_html__( 'Each key becomes a column, filled with the value stored on each post. Values are imported exactly as stored; keys with no value on a post stay blank.', '404ops-data-tables' ) . '</p>';

		if ( array() !== $acf_fields ) {
			echo '<p><strong>' . esc_html__( 'Advanced Custom Fields', '404ops-data-tables' ) . '</strong></p>';
			echo '<p class="description">' . esc_html__( 'Single-value fields from your field groups. Repeaters and galleries import blank.', '404ops-data-tables' ) . '</p>';
			echo '<fieldset data-testid="csv-tables-wpcontent-acf">';
			foreach ( $acf_fields as $field ) {
				printf(
					'<label for="ops404-dt-wpcontent-acf-%1$s" style="display:block;margin:0 0 4px;"><input type="checkbox" id="ops404-dt-wpcontent-acf-%1$s" name="wp_content_acf_fields[]" value="%2$s" /> %3$s <code>%2$s</code> — %4$s</label>',
					esc_attr( $field['name'] ),
					esc_attr( $field['name'] ),
					esc_html( $field['label'] ),
					esc_html( $field['post_type'] )
				);
			}
			echo '</fieldset>';
		}

		echo '<p><label for="ops404-dt-wpcontent-excerpt">' . esc_html__( 'Excerpt length (words)', '404ops-data-tables' ) . '</label> ';
		printf(
			'<input type="number" id="ops404-dt-wpcontent-excerpt" name="wp_content_excerpt_words" min="%1$d" max="%2$d" value="%3$d" class="small-text" data-testid="csv-tables-wpcontent-excerpt" /></p>',
			esc_attr( (string) WpContentQuery::MIN_EXCERPT ),
			esc_attr( (string) WpContentQuery::MAX_EXCERPT ),
			esc_attr( (string) WpContentQuery::DEFAULT_EXCERPT )
		);

		echo '<p><label for="ops404-dt-wpcontent-limit">' . esc_html__( 'Maximum rows', '404ops-data-tables' ) . '</label> ';
		printf(
			'<input type="number" id="ops404-dt-wpcontent-limit" name="wp_content_limit" min="1" max="%1$d" value="%2$d" class="small-text" data-testid="csv-tables-wpcontent-limit" /></p>',
			esc_attr( (string) WpContentQuery::MAX_ROWS ),
			esc_attr( (string) WpContentQuery::DEFAULT_ROWS )
		);

		echo '<p><label for="ops404-dt-wpcontent-name">' . esc_html__( 'Table name (optional)', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-wpcontent-name" class="regular-text" name="wp_content_name" placeholder="%s" data-testid="csv-tables-wpcontent-name" /></p>',
			esc_attr__( 'WordPress content', '404ops-data-tables' )
		);

		if ( null !== $this->start ) {
			$this->start->render( 'ops404-dt-wpcontent-template', 'csv-tables-wpcontent-template' );
		}
		submit_button( esc_html__( 'Import content', '404ops-data-tables' ), 'secondary', 'ops404_dt_wp_content_submit', false, array( 'data-testid' => 'csv-tables-wpcontent-submit' ) );
		echo '</form>';
	}

	private function redirect_error( string $message ): void {
		$url = Menu::page_url(
			Menu::SLUG_NEW,
			array( 'ops404_wp_content_error' => rawurlencode( $message ) )
		);

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}
}
