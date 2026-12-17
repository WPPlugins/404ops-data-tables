<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Ai\VisitorAsk;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The visitor "Ask about this table" form under a rendered table (dt#29),
 * appended through the Renderer's `AFTER_TABLE_FILTER`.
 *
 * ABSENT, HONESTLY, whenever the public endpoint would refuse: the per-table
 * opt-in off, no AI connection, a table `Ai\VisitorAsk::unavailable()`
 * closes -- the page then renders byte-identical to a site without the
 * feature. Never in wp-admin (an admin has the grid's own Ask panel).
 *
 * The markup carries no nonce and nothing per-visitor (the page is
 * cacheable): `assets/js/visitor-ask.js` fetches a fresh form token from
 * `VisitorAskController` when the visitor first asks, and builds every
 * answer with textContent. The disclosure is visible before the question
 * box, not behind a link.
 */
final class VisitorAskWidget {

	/** Filter the Renderer applies after a rendered table: `( string $html, TableDef $table )`. */
	public const AFTER_TABLE_FILTER = 'ops404_data_tables_after_table';

	public const SCRIPT = 'csv-tables-visitor-ask';

	private static int $mounts = 0;

	public function register(): void {
		add_filter( self::AFTER_TABLE_FILTER, array( $this, 'render' ), 10, 2 );
	}

	/**
	 * @param mixed $html What earlier listeners appended.
	 */
	public function render( $html, TableDef $table ): string {
		$html = is_string( $html ) ? $html : '';
		if ( is_admin() || null !== VisitorAsk::unavailable( $table ) ) {
			return $html;
		}

		wp_enqueue_script( self::SCRIPT, plugins_url( 'assets/js/visitor-ask.js', OPS404_DATA_TABLES_FILE ), array(), OPS404_DATA_TABLES_VERSION, true );
		wp_enqueue_style( self::SCRIPT, plugins_url( 'assets/css/visitor-ask.css', OPS404_DATA_TABLES_FILE ), array(), OPS404_DATA_TABLES_VERSION );

		$field   = 'o4dt-ask-' . $table->id() . '-' . ( ++self::$mounts );
		$strings = array(
			'understood' => __( 'Understood as:', '404ops-data-tables' ),
			'noRows'     => __( 'No rows match.', '404ops-data-tables' ),
			/* translators: 1: rows shown, 2: rows that match. Replaced literally by the script. */
			'showing'    => __( 'Showing %1$s of %2$s matching rows.', '404ops-data-tables' ),
			'noValues'   => __( 'no values', '404ops-data-tables' ),
			'busy'       => __( 'Working out the answer...', '404ops-data-tables' ),
			'failed'     => __( 'The question could not be answered right now. Please try again later.', '404ops-data-tables' ),
		);

		$out  = '<div class="o4dt-ask" data-o4dt-ask data-testid="csv-tables-visitor-ask"';
		$out .= ' data-endpoint="' . esc_url( VisitorAskController::url( $table->id() ) ) . '"';
		$out .= ' data-strings="' . esc_attr( (string) wp_json_encode( $strings ) ) . '">';
		$out .= '<details><summary>' . esc_html__( 'Ask about this table', '404ops-data-tables' ) . '</summary>';
		$out .= '<p class="o4dt-ask__disclosure" data-testid="csv-tables-visitor-ask-disclosure">' . esc_html( VisitorAsk::disclosure() ) . '</p>';
		$out .= '<form class="o4dt-ask__form" data-o4dt-ask-form novalidate>';
		$out .= '<label for="' . esc_attr( $field ) . '">' . esc_html__( 'Your question', '404ops-data-tables' ) . '</label> ';
		$out .= '<input type="text" id="' . esc_attr( $field ) . '" maxlength="' . esc_attr( (string) VisitorAsk::MAX_QUESTION ) . '" autocomplete="off" data-o4dt-ask-question data-testid="csv-tables-visitor-ask-question" /> ';
		$out .= '<button type="submit" data-testid="csv-tables-visitor-ask-go">' . esc_html__( 'Ask', '404ops-data-tables' ) . '</button>';
		$out .= '</form>';
		$out .= '<div class="o4dt-ask__result" aria-live="polite" data-o4dt-ask-result data-testid="csv-tables-visitor-ask-result"></div>';
		$out .= '</details></div>';

		return $html . $out;
	}
}
