<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Ai\Authoring;
use Ops404DataTables\Ai\RecipeBook;
use Ops404DataTables\Ai\TableAsker;
use Ops404DataTables\Ajax\AiAuthoringController;
use Ops404DataTables\Table\CleaningRecipes;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * dt#9 surface 2's UI: the "Transform with AI..." panel, attached in the
 * data grid's toolbar through the `ops404_data_tables_grid_toolbar` action
 * that seam exists for -- `DataGridTab` never learns the AI exists.
 *
 * With no AI connection this class renders NOTHING: the toolbar is shared
 * chrome for every admin of every table, and an always-present button that
 * answers "configure AI first" on click would tax the majority who never
 * configure AI for one click of discoverability. The import screen's panel
 * is where honest absence is stated in full (it is the feature's front
 * door); the grid simply does not offer what it cannot do.
 *
 * The panel rides `editor.js`'s own open/close machinery: it is registered
 * in that file's PANELS map, so only one panel is ever open and
 * `[data-panel-close]` dismisses it, exactly like the built-in three.
 * `assets/js/ai-authoring.js` owns only what happens inside it.
 *
 * Only TEXT columns are offered in the column picker, matching the
 * server-side check in `Ai\ColumnTransformer` -- the picker is a courtesy
 * rendering of the same closed rule, not the rule itself.
 *
 * SAVED CLEANING RECIPES (dt#9, since 3.27.0) live in the same panel: after
 * a preview, "Save as recipe" stores the previewed column + instruction
 * under a name; the recipes list offers Run (the same propose step, landing
 * in this panel's own preview and apply), Edit (in place, dt#29) and
 * Delete, and shows a recipe
 * whose column was removed or retyped as broken, with the reason. After a
 * refresh adds or changes rows, the toolbar says how many recipes are
 * waiting for review -- nothing is ever re-applied by itself. The list is
 * rendered by `ai-authoring.js` from `data-recipes` (built server-side by
 * `Ai\RecipeBook::view()`), so a save, run or delete re-renders it from the
 * server's answer without a reload. None of these fields carry a name=
 * attribute: the panel sits inside the editor's form, and a recipe must
 * never ride "Save changes".
 *
 * @since 3.4.0
 */
final class AiTransformPanel {

	public function register(): void {
		add_action( 'ops404_data_tables_grid_toolbar', array( $this, 'render' ) );
	}

	/**
	 * @param TableDef $table The table being edited (passed by the action).
	 */
	public function render( TableDef $table ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) || ! Authoring::available() ) {
			return;
		}

		// DataMirror guard, in UI form: GridController refuses every write
		// op on a private-API mirror, so the button never even appears.
		if ( \Ops404DataTables\Sync\Sources::PRIVATE_JSON === $table->source_type() ) {
			return;
		}

		$text_columns = array();
		foreach ( $table->columns() as $column ) {
			if ( ColumnType::TEXT === $column->type() ) {
				$text_columns[] = array(
					'key'   => $column->key(),
					'label' => $column->label(),
				);
			}
		}

		if ( array() === $text_columns ) {
			return;
		}

		echo '<button type="button" class="button" data-panel="ai_transform" aria-expanded="false" aria-controls="ops404-dt-panel-ai-transform" data-testid="csv-tables-ai-transform-button">';
		echo esc_html__( 'Transform with AI...', '404ops-data-tables' );
		echo '</button>';

		// A refresh added or changed rows since these recipes last ran. Said,
		// never acted on: the admin runs each one and reviews its preview.
		$pending = RecipeBook::pending_count( $table );
		if ( $pending > 0 ) {
			echo ' <span class="description" data-testid="csv-tables-ai-recipes-pending">' . esc_html(
				sprintf(
					/* translators: %d: number of saved AI cleaning recipes waiting for review. */
					_n( '%d recipe to review after refresh.', '%d recipes to review after refresh.', $pending, '404ops-data-tables' ),
					$pending
				)
			) . '</span>';
		}

		$refusal = TableAsker::refusal( $table );

		// Rendered INSIDE the toolbar div (that is where the seam fires);
		// `.ops404-dt-panel` is a block, so it flows under the toolbar's
		// buttons exactly like its siblings rendered after the toolbar.
		echo '<div class="ops404-dt-panel" id="ops404-dt-panel-ai-transform" hidden data-testid="csv-tables-ai-transform-panel"';
		printf(
			' data-table="%s" data-nonce="%s" data-columns="%s" data-recipes="%s">',
			esc_attr( (string) $table->id() ),
			esc_attr( wp_create_nonce( AiAuthoringController::NONCE ) ),
			esc_attr( (string) wp_json_encode( $text_columns ) ),
			esc_attr( (string) wp_json_encode( null === $refusal ? RecipeBook::view( $table ) : array() ) )
		);

		echo '<div class="ops404-dt-panel__body">';

		echo '<p><label for="ops404-dt-ai-transform-column">' . esc_html__( 'Column', '404ops-data-tables' ) . '</label><br />';
		echo '<select id="ops404-dt-ai-transform-column" data-ai-column data-testid="csv-tables-ai-transform-column">';
		foreach ( $text_columns as $column ) {
			printf(
				'<option value="%s">%s</option>',
				esc_attr( $column['key'] ),
				esc_html( $column['label'] )
			);
		}
		echo '</select></p>';

		echo '<p><label for="ops404-dt-ai-transform-instruction">' . esc_html__( 'What should change?', '404ops-data-tables' ) . '</label><br />';
		echo '<input type="text" id="ops404-dt-ai-transform-instruction" class="regular-text" data-ai-instruction data-testid="csv-tables-ai-transform-instruction" aria-describedby="ops404-dt-ai-transform-note" placeholder="' . esc_attr__( 'e.g. split into first and last name', '404ops-data-tables' ) . '" /></p>';
		echo '<p class="description" id="ops404-dt-ai-transform-note">' . esc_html__( 'The connector receives your instructions, the selected column name and its values in each batch, including rows hidden from visitors. Review the proposed values before applying them.', '404ops-data-tables' ) . '</p>';

		echo '<p><button type="button" class="button" data-ai-transform-preview data-testid="csv-tables-ai-transform-preview">' . esc_html__( 'Preview transform', '404ops-data-tables' ) . '</button></p>';

		printf(
			'<div class="o4o-notice o4o-notice--error" data-ai-status role="alert" hidden data-fallback="%s" data-testid="csv-tables-ai-transform-status"></div>',
			esc_attr__( 'The AI could not be reached. Nothing was proposed — check your connection and try again.', '404ops-data-tables' )
		);

		echo '<div data-ai-preview hidden data-testid="csv-tables-ai-transform-result" aria-live="polite"></div>';

		echo '<p data-ai-actions hidden data-testid="csv-tables-ai-transform-actions">';
		echo '<button type="button" class="button button-primary" data-ai-transform-apply data-testid="csv-tables-ai-transform-apply">' . esc_html__( 'Apply transform', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-panel-close="1" data-testid="csv-tables-ai-transform-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</button></p>';

		self::render_recipes( $refusal );

		echo '</div></div>';
	}

	/**
	 * The save-as-recipe strip (revealed by `ai-authoring.js` after a
	 * successful preview) and the recipes list's container. A table whose
	 * data never goes to a provider gets the refusal sentence instead.
	 */
	private static function render_recipes( ?string $refusal ): void {
		echo '<div class="ops404-dt-ai-recipes" data-testid="csv-tables-ai-recipes-section">';
		echo '<h4 id="ops404-dt-ai-recipes-heading">' . esc_html__( 'Saved recipes', '404ops-data-tables' ) . '</h4>';

		if ( null !== $refusal ) {
			echo '<p class="description" data-testid="csv-tables-ai-recipes-refused">' . esc_html( $refusal ) . '</p>';
			echo '</div>';

			return;
		}

		echo '<div data-ai-recipe-save hidden data-testid="csv-tables-ai-recipe-save">';
		echo '<p><label for="ops404-dt-ai-recipe-name">' . esc_html__( 'Save this transform as a recipe', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<input type="text" id="ops404-dt-ai-recipe-name" class="regular-text" maxlength="%1$d" data-ai-recipe-name data-testid="csv-tables-ai-recipe-name" placeholder="%2$s" /> ',
			esc_attr( (string) CleaningRecipes::MAX_NAME ),
			esc_attr__( 'e.g. Tidy phone numbers', '404ops-data-tables' )
		);
		echo '<button type="button" class="button" data-ai-recipe-save-go data-testid="csv-tables-ai-recipe-save-go">' . esc_html__( 'Save as recipe', '404ops-data-tables' ) . '</button></p>';
		echo '</div>';

		echo '<p class="description">' . esc_html__( 'A recipe remembers a column and an instruction so you can preview the same clean-up again, for example after the source is refreshed. Running a recipe always shows a new preview first; nothing is applied until you click Apply.', '404ops-data-tables' ) . '</p>';
		echo '<div data-ai-recipes aria-labelledby="ops404-dt-ai-recipes-heading" data-testid="csv-tables-ai-recipes"></div>';
		echo '</div>';
	}
}
