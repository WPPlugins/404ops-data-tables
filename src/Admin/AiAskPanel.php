<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Ai\Authoring;
use Ops404DataTables\Ai\TableAsker;
use Ops404DataTables\Ai\VisitorAsk;
use Ops404DataTables\Ajax\AiAuthoringController;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The "Ask about this table..." panel on the data grid (dt#9 surface 3): a
 * question box, and below it the answer `TableAsker` computed -- the plan in
 * plain words ("Understood as"), then the rows, number or groups it produced.
 *
 * Mounted through the same grid-toolbar action `AiTransformPanel` uses; the
 * panel open/close machinery is `assets/js/editor.js`'s (`PANELS.ai_ask`) and
 * everything inside the panel is `assets/js/ai-authoring.js`'s. It is
 * READ-ONLY -- there is no apply button because nothing is written.
 *
 * ABSENT, HONESTLY, when it cannot work: no AI connection, or a table the
 * feature refuses by design (personal-data sources -- `TableAsker::refusal()`
 * is the one answer, asked again server-side on every call), so the button
 * never renders a dead form.
 *
 * @since 3.12.0
 */
final class AiAskPanel {

	public function register(): void {
		add_action( 'ops404_data_tables_grid_toolbar', array( $this, 'render' ) );
	}

	public function render( TableDef $table ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) || ! Authoring::available() || null !== TableAsker::refusal( $table ) ) {
			return;
		}

		echo '<button type="button" class="button" data-panel="ai_ask" aria-expanded="false" aria-controls="ops404-dt-panel-ai-ask" data-testid="csv-tables-ai-ask-button">';
		echo esc_html__( 'Ask about this table...', '404ops-data-tables' );
		echo '</button>';

		echo '<div class="ops404-dt-panel" id="ops404-dt-panel-ai-ask" hidden data-testid="csv-tables-ai-ask-panel"';
		printf(
			' data-table="%s" data-nonce="%s">',
			esc_attr( (string) $table->id() ),
			esc_attr( wp_create_nonce( AiAuthoringController::NONCE ) )
		);

		echo '<div class="ops404-dt-panel__body">';
		echo '<p class="description">' . esc_html__( 'The connector receives your question, visible column details and a sample of visible rows.', '404ops-data-tables' ) . '</p>';

		echo '<p><label for="ops404-dt-ai-ask-question">' . esc_html__( 'Your question', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-ai-ask-question" class="large-text" maxlength="%1$d" data-ai-question data-testid="csv-tables-ai-ask-question" aria-describedby="ops404-dt-ai-ask-note" placeholder="%2$s" /></p>',
			esc_attr( (string) TableAsker::MAX_QUESTION ),
			esc_attr__( 'e.g. total sales by region', '404ops-data-tables' )
		);
		echo '<p class="description" id="ops404-dt-ai-ask-note">' . esc_html__( 'The AI only works out HOW to answer; the numbers come from your table, and the panel says what it understood. Rows hidden from visitors are left out. Nothing is changed.', '404ops-data-tables' ) . '</p>';

		echo '<p><button type="button" class="button button-primary" data-ai-ask-go data-testid="csv-tables-ai-ask-go">' . esc_html__( 'Ask', '404ops-data-tables' ) . '</button></p>';

		printf(
			'<div class="o4o-notice o4o-notice--error" data-ai-status role="alert" hidden data-fallback="%s" data-testid="csv-tables-ai-ask-status"></div>',
			esc_attr__( 'The AI could not be reached. Nothing was run — check your connection and try again.', '404ops-data-tables' )
		);

		echo '<div data-ai-preview hidden data-testid="csv-tables-ai-ask-result" aria-live="polite"></div>';

		$this->render_visitor_settings( $table );

		echo '</div></div>';
	}

	/**
	 * dt#29: the visitor opt-in -- whether visitors see "Ask about this
	 * table" under this table, and how many questions a day it answers. Saved
	 * by `ai-authoring.js` (`op=visitor_ask_save`). Not offered for a table
	 * kind the public surface never serves (`VisitorAsk::offerable()`).
	 */
	private function render_visitor_settings( TableDef $table ): void {
		if ( ! VisitorAsk::offerable( $table ) ) {
			return;
		}
		$settings = VisitorAsk::settings( $table );

		echo '<fieldset class="ops404-dt-panel__visitors" data-visitor-ask data-testid="csv-tables-visitor-ask-settings">';
		echo '<legend>' . esc_html__( 'Let visitors ask', '404ops-data-tables' ) . '</legend>';
		printf(
			'<p><label><input type="checkbox" data-visitor-ask-enabled data-testid="csv-tables-visitor-ask-enabled"%1$s /> %2$s</label></p>',
			checked( $settings['enabled'], true, false ),
			esc_html__( 'Show "Ask about this table" under this table on your site', '404ops-data-tables' )
		);
		printf(
			'<p><label for="ops404-dt-visitor-ask-limit">%1$s</label> <input type="number" id="ops404-dt-visitor-ask-limit" class="small-text" min="1" max="%2$d" value="%3$d" data-visitor-ask-limit data-testid="csv-tables-visitor-ask-limit" /></p>',
			esc_html__( 'Questions per day, for this table', '404ops-data-tables' ),
			(int) VisitorAsk::MAX_DAILY,
			(int) $settings['daily_limit']
		);
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %d: questions one visitor may ask per hour. */
				__( 'Every visitor question makes a request through the site’s WordPress AI connector. Visitors see what will be sent; answers cover only the columns and rows visitors can already see; each visitor may ask at most %d questions an hour, and the site at most the daily limits.', '404ops-data-tables' ),
				VisitorAsk::VISITOR_PER_HOUR
			)
		) . '</p>';
		echo '<p><button type="button" class="button" data-visitor-ask-save data-testid="csv-tables-visitor-ask-save">' . esc_html__( 'Save visitor setting', '404ops-data-tables' ) . '</button> ';
		echo '<span data-visitor-ask-status role="status" data-testid="csv-tables-visitor-ask-status"></span></p>';
		echo '</fieldset>';
	}
}
