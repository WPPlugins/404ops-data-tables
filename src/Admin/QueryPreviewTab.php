<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Rest\TablesController;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/** A bounded, read-only preview beside the existing spreadsheet editor. */
final class QueryPreviewTab {

	public function register(): void {
		add_filter( 'ops404_data_tables_editor_tabs', array( $this, 'add_tab' ) );
	}

	/**
	 * @param array<string,array{label:string,callback:mixed,pro:bool}> $tabs Existing tabs.
	 * @return array<string,array{label:string,callback:mixed,pro:bool}>
	 */
	public function add_tab( array $tabs ): array {
		$tabs['query'] = array(
			'label'    => __( 'Query preview', '404ops-data-tables' ),
			'callback' => array( $this, 'render' ),
			'pro'      => false,
		);
		return $tabs;
	}

	public function render( TableDef $table ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}
		printf(
			'<section class="ops404-query" data-testid="csv-tables-query" data-query-url="%s" data-index-url="%s" data-nonce="%s" aria-label="%s">',
			esc_url( rest_url( TablesController::NAMESPACE_V1 . '/tables/' . $table->id() . '/query' ) ),
			esc_url( rest_url( TablesController::NAMESPACE_V1 . '/tables/' . $table->id() . '/query-index' ) ),
			esc_attr( wp_create_nonce( 'wp_rest' ) ),
			esc_attr__( 'Query preview', '404ops-data-tables' )
		);
		echo '<h2>' . esc_html__( 'Explore the complete table', '404ops-data-tables' ) . '</h2>';
		echo '<p>' . esc_html__( 'Filter and sort all your rows while loading one page at a time. This administrator preview does not change your published tables.', '404ops-data-tables' ) . '</p>';
		echo '<p data-query-status role="status" aria-live="polite">' . esc_html__( 'Checking table…', '404ops-data-tables' ) . '</p>';
		echo '<p data-query-error role="alert" hidden></p>';
		echo '<p><button type="button" class="button" data-query-prepare disabled>' . esc_html__( 'Prepare table', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-query-pause hidden>' . esc_html__( 'Pause preparation', '404ops-data-tables' ) . '</button></p>';
		echo '<fieldset data-query-controls disabled><legend class="screen-reader-text">' . esc_html__( 'Filter and sort', '404ops-data-tables' ) . '</legend>';
		echo '<p>' . esc_html__( 'Rows must match every filter. Text filters use an exact value or a prefix; numeric, currency, date and time columns also support ranges.', '404ops-data-tables' ) . '</p>';
		echo '<div data-query-filters></div><p><button type="button" class="button" data-query-add>' . esc_html__( 'Add filter', '404ops-data-tables' ) . '</button></p>';
		echo '<div class="ops404-query-toolbar">';
		self::select( 'sort', __( 'Sort by', '404ops-data-tables' ), array( '' => __( 'Original row order', '404ops-data-tables' ) ) );
		self::select(
			'direction',
			__( 'Order', '404ops-data-tables' ),
			array(
				'asc'  => __( 'Ascending', '404ops-data-tables' ),
				'desc' => __( 'Descending', '404ops-data-tables' ),
			)
		);
		self::select(
			'size',
			__( 'Rows per page', '404ops-data-tables' ),
			array(
				'25'  => '25',
				'50'  => '50',
				'100' => '100',
			)
		);
		echo '<button type="button" class="button button-primary" data-query-apply>' . esc_html__( 'Apply filters', '404ops-data-tables' ) . '</button> ';
		echo '<button type="button" class="button" data-query-clear>' . esc_html__( 'Clear filters', '404ops-data-tables' ) . '</button></div></fieldset>';
		echo '<div class="ops404-query-results" data-query-results tabindex="0" role="region" aria-label="' . esc_attr__( 'Query results', '404ops-data-tables' ) . '"></div>';
		echo '<nav class="ops404-query-pager" aria-label="' . esc_attr__( 'Result pages', '404ops-data-tables' ) . '">';
		echo '<button type="button" class="button" data-query-previous disabled>' . esc_html__( 'Previous', '404ops-data-tables' ) . '</button> ';
		echo '<span data-query-page></span> <button type="button" class="button" data-query-next disabled>' . esc_html__( 'Next', '404ops-data-tables' ) . '</button></nav>';
		echo '<noscript><p>' . esc_html__( 'Enable JavaScript to prepare and query this table. The Data tab remains available for editing.', '404ops-data-tables' ) . '</p></noscript></section>';
	}

	/** @param array<int|string,string> $options Labelled options. */
	private static function select( string $name, string $label, array $options ): void {
		echo '<label>' . esc_html( $label ) . ' <select data-query-' . esc_attr( $name ) . '>';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '">' . esc_html( $text ) . '</option>';
		}
		echo '</select></label> ';
	}
}
