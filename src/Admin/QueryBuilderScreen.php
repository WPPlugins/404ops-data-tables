<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\QueryBuilder\LiveSiteQuery;
use Ops404DataTables\QueryBuilder\QueryGuard;
use Ops404DataTables\QueryBuilder\SiteQueryRef;
use Ops404DataTables\QueryBuilder\SitePolicy;
use Ops404DataTables\Rest\TablesController;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * "Query builder" (dt#19 P03, second slice): the point-and-click SELECT
 * builder over THIS SITE'S OWN DATABASE -- wpDataTables' query-builder gap.
 *
 * This screen renders the builder's MOUNT POINT and nothing that acts on its
 * own: `assets/js/query-builder.js` draws the table/column/join/filter/sort
 * controls from `GET /query-builder/schema` and sends a STRUCTURED definition
 * to the preview/create/save routes (`Rest\QueryBuilderController`). The
 * client never composes SQL; the server validates the definition against the
 * live schema and the allow-list and compiles it (`QueryBuilder\Compiler`).
 *
 * THE ROUND TRIP. With `?table={id}` of a site-query table, the stored
 * definition is embedded (as inert JSON in a data attribute) so the builder
 * reopens exactly what was saved, and offers "Save to this table" beside
 * "Create a new table". Any other id is ignored with a notice -- a forged id
 * reveals nothing.
 *
 * Capability `Menu::CAPABILITY` to render; every route re-checks it.
 *
 * @since 3.19.0
 */
final class QueryBuilderScreen {

	private TableRepository $tables;

	public function __construct( TableRepository $tables ) {
		$this->tables = $tables;
	}

	public function register(): void {
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_QUERY_BUILDER === $slug ) {
			$this->render();
		}
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-query-builder-screen">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Query builder', '404ops-data-tables' ),
			__( 'Build a read-only query over this site\'s own database by choosing tables, columns, joins, filters and sorting. Preview it, then save the result as a table that you can refresh later. No SQL is typed or sent: the server checks every choice against the database and the privacy rules below, then writes the query itself.', '404ops-data-tables' )
		);
		Menu::page_nav( Menu::SLUG_QUERY_BUILDER );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only navigation state: which saved query to reopen.
		$id    = isset( $_GET['table'] ) ? absint( wp_unslash( $_GET['table'] ) ) : 0;
		$table = $id > 0 ? $this->tables->find( $id ) : null;
		$saved = null;
		if ( $id > 0 ) {
			$saved = null === $table ? null : $this->saved( $table );
			if ( null === $saved ) {
				\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'warning', esc_html__( 'That table was not built with the query builder, or its saved query is unreadable. Start a new query below.', '404ops-data-tables' ) );
				$table = null;
			}
		}

		echo '<div class="o4dt-join-note" data-testid="csv-tables-query-builder-privacy">';
		echo '<p>' . esc_html__( 'Privacy: only this site\'s own tables can be queried. This plugin\'s storage, the options table and tables named for sessions, tokens or keys are never listed. Columns that hold secrets (passwords, keys, tokens) are locked and can never be read, filtered, sorted or joined on.', '404ops-data-tables' ) . '</p>';
		echo '<p>' . esc_html__( 'Columns that hold personal data (emails, IP addresses, phone numbers, addresses, names) are marked. They are imported hidden, and the table stays unavailable to visitors for as long as one of them is visible.', '404ops-data-tables' ) . '</p>';
		echo '</div>';

		if ( null !== $table && null !== $saved ) {
			$state = QueryGuard::state( $table, SitePolicy::current() );
			echo '<p data-testid="csv-tables-query-builder-editing">' . sprintf(
				/* translators: %s: table name. */
				esc_html__( 'Editing the saved query of "%s". Saving replaces that table\'s rows; it keeps its column labels, types and visibility, so the query must return the same number of columns.', '404ops-data-tables' ),
				esc_html( $table->name() )
			) . '</p>';
			if ( QueryGuard::STATE_OK !== $state ) {
				\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'warning', esc_html( self::state_label( $state ) ) );
			}
		}

		printf(
			'<div class="o4dt-qb" data-testid="csv-tables-query-builder" data-schema-url="%1$s" data-preview-url="%2$s" data-create-url="%3$s" data-save-url="%4$s" data-nonce="%5$s" data-table-id="%6$d" data-table-name="%7$s" data-definition="%8$s" data-live="%9$d"></div>',
			esc_url( rest_url( TablesController::NAMESPACE_V1 . '/query-builder/schema' ) ),
			esc_url( rest_url( TablesController::NAMESPACE_V1 . '/query-builder/preview' ) ),
			esc_url( rest_url( TablesController::NAMESPACE_V1 . '/query-builder/tables' ) ),
			esc_url( null === $table ? '' : rest_url( TablesController::NAMESPACE_V1 . '/query-builder/tables/' . $table->id() ) ),
			esc_attr( wp_create_nonce( 'wp_rest' ) ),
			null === $table ? 0 : (int) $table->id(),
			esc_attr( null === $table ? '' : $table->name() ),
			esc_attr( null === $saved ? '' : (string) wp_json_encode( $saved ) ),
			null === $table ? 0 : (int) LiveSiteQuery::ttl( $table )
		);
		echo '<noscript><p>' . esc_html__( 'The query builder needs JavaScript.', '404ops-data-tables' ) . '</p></noscript>';
		echo '</div>';
	}

	/**
	 * A site-query table's stored definition, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	private function saved( TableDef $table ): ?array {
		if ( Sources::SITE_QUERY !== $table->source_type() ) {
			return null;
		}
		$ref = SiteQueryRef::from_json( $table->source_ref() );

		return null === $ref ? null : $ref->definition()->to_array();
	}

	/**
	 * The guard's state, as a sentence for the Source tab, the tables list
	 * and this screen.
	 */
	public static function state_label( string $state ): string {
		switch ( $state ) {
			case QueryGuard::STATE_PERSONAL:
				return __( 'Unavailable to visitors: a column that holds personal data is visible. Hide it on the Columns tab, or remove it from the query.', '404ops-data-tables' );
			case QueryGuard::STATE_POLICY:
				return __( 'Unavailable to visitors: the privacy rules for a table or column this query reads have changed since it was built. Refresh the table to re-check it under the current rules.', '404ops-data-tables' );
			case QueryGuard::STATE_BROKEN:
				return __( 'Unavailable to visitors: the saved query is missing or unreadable.', '404ops-data-tables' );
			default:
				return __( 'Available: no personal data is visible and the privacy rules are unchanged since it was built.', '404ops-data-tables' );
		}
	}
}
