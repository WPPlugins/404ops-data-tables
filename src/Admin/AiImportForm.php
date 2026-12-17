<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Ai\Authoring;
use Ops404DataTables\Ajax\AiAuthoringController;

defined( 'ABSPATH' ) || exit;

/**
 * AI consent and proposal controls on Add New Table.
 */
final class AiImportForm {

	private const CONSENT_ACTION = 'ops404_dt_save_ai_consent';
	private const CONSENT_NONCE_FIELD = 'ops404_dt_ai_consent_nonce';

	public function register(): void {
		add_action( 'ops404_data_tables_import_source_forms', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::CONSENT_ACTION, array( $this, 'save_consent' ) );
	}

	public function save_consent(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::CONSENT_ACTION, self::CONSENT_NONCE_FIELD );
		$enabled = isset( $_POST['enable_ai'] ) && is_string( $_POST['enable_ai'] )
			? sanitize_text_field( wp_unslash( $_POST['enable_ai'] ) )
			: '';
		if ( '1' === $enabled && Authoring::supported() ) {
			update_option( Authoring::CONSENT_OPTION, '1', false );
		} elseif ( '0' === $enabled ) {
			delete_option( Authoring::CONSENT_OPTION );
		}

		wp_safe_redirect( Menu::page_url( Menu::SLUG_NEW ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<hr class="o4o-rule" />';
		echo '<h2 id="ops404-dt-ai-import-heading">' . esc_html__( 'Or paste anything', '404ops-data-tables' ) . '</h2>';

		if ( ! Authoring::supported() ) {
			echo '<div class="o4o-notice o4o-notice--info" data-testid="csv-tables-ai-import-unavailable"><p>' . esc_html__( 'AI features require the WordPress AI Client in WordPress 7.0 or later. Other imports are available on this site.', '404ops-data-tables' ) . '</p></div>';
			return;
		}

		$this->render_consent();

		if ( ! Authoring::available() ) {
			echo '<div class="o4o-notice o4o-notice--info" data-testid="csv-tables-ai-import-unavailable"><p>' . esc_html__( 'To use AI-assisted import, enable AI for Data Tables and configure a connector that supports text generation.', '404ops-data-tables' ) . '</p></div>';
			return;
		}

		echo '<p class="description">' . esc_html__( 'Paste unstructured table text — CSV, TSV, or a table copied off a web page. The AI proposes columns and rows; you review the proposal before anything is created.', '404ops-data-tables' ) . '</p>';

		echo '<div class="ops404-dt-ai-import" data-ai-import data-testid="csv-tables-ai-import" data-nonce="' . esc_attr( wp_create_nonce( AiAuthoringController::NONCE ) ) . '">';

		echo '<p><label for="ops404-dt-ai-paste">' . esc_html__( 'Pasted data', '404ops-data-tables' ) . '</label><br />';
		echo '<textarea id="ops404-dt-ai-paste" class="large-text code" rows="8" data-ai-paste data-testid="csv-tables-ai-paste" aria-describedby="ops404-dt-ai-paste-note"></textarea></p>';
		echo '<p class="description" id="ops404-dt-ai-paste-note">' . esc_html__( 'The connector receives your pasted text and instructions for proposing a table. Nothing is created until you accept a proposal.', '404ops-data-tables' ) . '</p>';

		echo '<p><label for="ops404-dt-ai-name">' . esc_html__( 'Table name (optional)', '404ops-data-tables' ) . '</label><br />';
		echo '<input type="text" id="ops404-dt-ai-name" class="regular-text" data-ai-name data-testid="csv-tables-ai-name" /></p>';

		echo '<p><button type="button" class="button" data-ai-propose data-testid="csv-tables-ai-propose">' . esc_html__( 'Propose a table with AI', '404ops-data-tables' ) . '</button></p>';

		printf(
			'<div class="o4o-notice o4o-notice--error" data-ai-status role="alert" hidden data-fallback="%s" data-testid="csv-tables-ai-import-status"></div>',
			esc_attr__( 'The AI could not be reached. Nothing was proposed — check your connection and try again.', '404ops-data-tables' )
		);

		echo '<div data-ai-preview hidden data-testid="csv-tables-ai-preview" aria-live="polite"></div>';

		echo '<p data-ai-actions hidden data-testid="csv-tables-ai-actions">';
		echo '<button type="button" class="button button-primary" data-ai-accept data-testid="csv-tables-ai-accept">' . esc_html__( 'Create this table', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-ai-discard data-testid="csv-tables-ai-discard">' . esc_html__( 'Discard proposal', '404ops-data-tables' ) . '</button></p>';

		echo '</div>';
	}

	private function render_consent(): void {
		$link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'options-connectors.php' ) ),
			esc_html__( 'Settings → Connectors', '404ops-data-tables' )
		);
		echo '<p class="description">' . wp_kses_post(
			sprintf(
				/* translators: %s: link to WordPress connector settings. */
				__( 'AI features use the provider configured in %s. When someone requests AI help, the connector receives their instructions and the table data needed for that feature. Review the provider’s terms and privacy policy before enabling it. Visitor questions resume only for tables where you previously enabled them.', '404ops-data-tables' ),
				$link
			)
		) . '</p>';

		$enabled = Authoring::enabled();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::CONSENT_ACTION, self::CONSENT_NONCE_FIELD );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::CONSENT_ACTION ) . '" />';
		echo '<input type="hidden" name="enable_ai" value="' . esc_attr( $enabled ? '0' : '1' ) . '" />';
		submit_button(
			$enabled ? __( 'Disable AI for Data Tables', '404ops-data-tables' ) : __( 'Enable AI for Data Tables', '404ops-data-tables' ),
			'secondary',
			'submit',
			false
		);
		echo '</form>';
	}
}
