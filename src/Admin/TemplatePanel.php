<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TemplateApplier;
use Ops404DataTables\Data\TemplateRepository;
use Ops404DataTables\Support\Nonce;
use Ops404DataTables\Table\Template;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The template controls that live on OTHER screens: the editor's "Save as
 * template" / "Apply a template..." block and one-shot apply receipt, and Add
 * New's "Start from a template" select.
 *
 * Kept out of `TableEditorScreen` for the same reason `TemplateActions` is
 * kept out of `TableEditorSaveHandler`: the editor's own form is the save
 * form, and a second form nested inside it is invalid HTML that browsers
 * resolve by silently dropping the inner one. So `render_actions()` runs AFTER
 * the editor's `</form>`, and its form posts to `Menu::SLUG_TEMPLATES`, where
 * `TemplateActions` -- not the editor's handler, whose nonce check would
 * refuse it -- answers.
 *
 * HONEST ABSENCE. With no template saved there is nothing to apply, so the
 * "Apply a template..." link and Add New's select do not render at all --
 * a link to a screen that can only say "none yet", or a select whose one
 * option is "No template", is a control with no consumer.
 *
 * @since 3.14.0
 */
final class TemplatePanel {

	private TemplateRepository $templates;

	public function __construct( TemplateRepository $templates ) {
		$this->templates = $templates;
	}

	/**
	 * The editor's "Templates" block: name field + Save, and the link into
	 * the apply preview.
	 */
	public function render_actions( TableDef $table ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="o4o-card" data-testid="csv-tables-template-panel">';
		echo '<p class="o4o-card__title">' . esc_html__( 'Templates', '404ops-data-tables' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'A template keeps this table\'s look and structure — style, search, page size and the rows-per-page switch, exports, footer, fixed header and pinned columns, column groups, the date order, filter sets, saved views and each column\'s visibility, sorting, filter, width and format — and nothing else. It never contains your rows, your column names as data, the source, or what is hidden from visitors.', '404ops-data-tables' ) . '</p>';

		echo '<form method="post" action="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" data-testid="csv-tables-template-save-form">';
		wp_nonce_field( Nonce::row_action( 'template_save', $table->id() ) );
		echo '<input type="hidden" name="' . esc_attr( TemplateActions::FIELD ) . '" value="save" />';
		echo '<input type="hidden" name="table" value="' . esc_attr( (string) $table->id() ) . '" />';
		echo '<p><label for="ops404-dt-template-name">' . esc_html__( 'Template name', '404ops-data-tables' ) . '</label><br />';
		echo '<input type="text" id="ops404-dt-template-name" name="template_name" class="regular-text" maxlength="' . esc_attr( (string) Template::MAX_NAME_CHARS ) . '" required data-testid="csv-tables-template-name" /> ';
		submit_button( esc_html__( 'Save as template', '404ops-data-tables' ), 'secondary', 'ops404_dt_template_save', false, array( 'data-testid' => 'csv-tables-template-save' ) );
		echo '</p></form>';

		if ( $this->templates->catalog()->count() > 0 ) {
			echo '<p><a href="' . esc_url(
				Menu::page_url(
					Menu::SLUG_TEMPLATES,
					array(
						'view'  => 'apply',
						'table' => $table->id(),
					)
				)
			) . '" data-testid="csv-tables-template-apply-link">' . esc_html__( 'Apply a template…', '404ops-data-tables' ) . '</a></p>';
		}

		echo '</div>';
	}

	/**
	 * The one-shot receipt after an apply: which parts were SKIPPED and why.
	 * The headline counts are the notice's (`Notices`); this panel is the
	 * reasons, read from a per-user transient that is cleared as it is read,
	 * so a reload does not show a stale receipt. Renders only on the apply
	 * notices, and nothing at all when nothing was skipped.
	 */
	public function render_receipt( TableDef $table ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this plugin's own PRG outcome code; looked up in a fixed list, never echoed.
		$code = isset( $_GET[ Notices::ARG ] ) ? sanitize_key( wp_unslash( $_GET[ Notices::ARG ] ) ) : '';

		if ( ! in_array( $code, array( 'template_applied', 'template_apply_partial', 'template_table_created' ), true ) || ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$skipped = TemplateApplier::take_receipt( $table->id() );

		if ( array() === $skipped ) {
			return;
		}

		$html = '<p>' . esc_html__( 'Not applied:', '404ops-data-tables' ) . '</p><ul>';
		foreach ( $skipped as $entry ) {
			$html .= '<li>' . esc_html( ( '' === $entry['subject'] ? '' : $entry['subject'] . ': ' ) . TemplatesScreen::reason_text( $entry['code'] ) ) . '</li>';
		}
		$html .= '</ul>';

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', $html, 'csv-tables-template-receipt' );
	}

	/**
	 * Add New's optional "Start from a template" select, or nothing while no
	 * template exists. `$field_id` keeps the two forms' ids (and so their
	 * labels) distinct on the one screen.
	 */
	public function render_start_from( string $field_id, string $testid ): void {
		$templates = $this->templates->all();

		if ( array() === $templates ) {
			return;
		}

		echo '<p><label for="' . esc_attr( $field_id ) . '">' . esc_html__( 'Start from a template (optional)', '404ops-data-tables' ) . '</label><br />';
		echo '<select id="' . esc_attr( $field_id ) . '" name="ops404_dt_template" data-testid="' . esc_attr( $testid ) . '">';
		echo '<option value="0">' . esc_html__( 'No template', '404ops-data-tables' ) . '</option>';
		foreach ( $templates as $template ) {
			echo '<option value="' . esc_attr( (string) $template->id() ) . '">' . esc_html( $template->name() ) . '</option>';
		}
		echo '</select></p>';
		echo '<p class="description">' . esc_html__( 'Applies a saved look and structure to the imported table by matching column names. Column names that match are styled; the rest are left as imported.', '404ops-data-tables' ) . '</p>';
	}
}
