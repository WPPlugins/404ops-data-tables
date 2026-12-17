<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Ai\Authoring;
use Ops404DataTables\Ai\RuleAuthor;
use Ops404DataTables\Ai\TableAsker;
use Ops404DataTables\Ajax\AiAuthoringController;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The "Highlight with AI..." panel on the data grid (dt#9 surface 4): describe
 * conditional formatting in plain language, preview the proposed rules with
 * the number of cells each would paint, then apply.
 *
 * Mounted through the grid-toolbar action beside the transform and ask
 * panels; panel open/close is `assets/js/editor.js`'s (`PANELS.ai_rules`) and
 * everything inside is `assets/js/ai-authoring.js`'s. Absent, honestly, when
 * it cannot work: no AI connection, no plugin capability, or a table
 * `TableAsker::refusal()` keeps away from providers.
 *
 * @since 3.13.0
 */
final class AiRulesPanel {

	public function register(): void {
		add_action( 'ops404_data_tables_grid_toolbar', array( $this, 'render' ) );
	}

	public function render( TableDef $table ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) || ! Authoring::available() || null !== TableAsker::refusal( $table ) ) {
			return;
		}

		echo '<button type="button" class="button" data-panel="ai_rules" aria-expanded="false" aria-controls="ops404-dt-panel-ai-rules" data-testid="csv-tables-ai-rules-button">';
		echo esc_html__( 'Highlight with AI...', '404ops-data-tables' );
		echo '</button>';

		echo '<div class="ops404-dt-panel" id="ops404-dt-panel-ai-rules" hidden data-testid="csv-tables-ai-rules-panel"';
		printf(
			' data-table="%s" data-nonce="%s">',
			esc_attr( (string) $table->id() ),
			esc_attr( wp_create_nonce( AiAuthoringController::NONCE ) )
		);

		echo '<div class="ops404-dt-panel__body">';

		echo '<p><label for="ops404-dt-ai-rules-instruction">' . esc_html__( 'What should be highlighted?', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-ai-rules-instruction" class="large-text" maxlength="%1$d" data-ai-instruction data-testid="csv-tables-ai-rules-instruction" aria-describedby="ops404-dt-ai-rules-note" placeholder="%2$s" /></p>',
			esc_attr( (string) RuleAuthor::MAX_INSTRUCTION ),
			esc_attr__( 'e.g. sales under 10 in red, over 100 in green', '404ops-data-tables' )
		);
		echo '<p class="description" id="ops404-dt-ai-rules-note">' . esc_html__( 'The AI proposes ordinary highlight rules -- new ones, or changes to and removals of the rules a column already has ("make the red rule amber"). You see every rule, what changed and how many cells each would paint before anything is saved. The connector receives your request, visible column details, existing rules and a sample of visible values.', '404ops-data-tables' ) . '</p>';

		echo '<p><button type="button" class="button" data-ai-rules-preview data-testid="csv-tables-ai-rules-preview">' . esc_html__( 'Preview rules', '404ops-data-tables' ) . '</button></p>';

		printf(
			'<div class="o4o-notice o4o-notice--error" data-ai-status role="alert" hidden data-fallback="%s" data-testid="csv-tables-ai-rules-status"></div>',
			esc_attr__( 'The AI could not be reached. Nothing was proposed — check your connection and try again.', '404ops-data-tables' )
		);

		echo '<div data-ai-preview hidden data-testid="csv-tables-ai-rules-result" aria-live="polite"></div>';

		echo '<p data-ai-actions hidden data-testid="csv-tables-ai-rules-actions">';
		echo '<button type="button" class="button button-primary" data-ai-rules-apply data-testid="csv-tables-ai-rules-apply">' . esc_html__( 'Add these rules', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-panel-close="1" data-testid="csv-tables-ai-rules-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</button></p>';

		echo '</div></div>';
	}
}
