<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\WpContentQuery;
use Ops404DataTables\Join\JoinGuard;
use Ops404DataTables\Join\JoinSpec;
use Ops404DataTables\QueryBuilder\QueryGuard;
use Ops404DataTables\QueryBuilder\SiteQueryRef;
use Ops404DataTables\QueryBuilder\SitePolicy;
use Ops404DataTables\Import\WooCustomerQuery;
use Ops404DataTables\Import\WooCustomerSource;
use Ops404DataTables\Import\WooOrderQuery;
use Ops404DataTables\Import\WooProductQuery;
use Ops404DataTables\Sheets\SheetsSourceRef;
use Ops404DataTables\Sync\AutoRefresh;
use Ops404DataTables\Sync\FileRefreshService;
use Ops404DataTables\Sync\FileSourceRef;
use Ops404DataTables\Sync\RefreshSchedules;
use Ops404DataTables\Sync\Schedules;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Sync\SyncRunner;
use Ops404DataTables\Support\Clock;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Where a table's data comes from, and how often it goes back for more.
 *
 * The schema has carried `source_type`, `source_ref`, `sync_schedule`,
 * `next_sync_at`, `last_sync_at`, `last_status` and `last_error` since the
 * first migration, and every one of them was invisible: there was no screen
 * that could set a schedule and none that showed whether a sync had ever
 * worked. This is that screen.
 *
 * IT DOES NOT OFFER WHAT IT CANNOT DO. A table imported from an uploaded CSV
 * has no file to go back to -- `wp_handle_upload()`'s copy is read once and
 * dropped -- so this tab does not show it a schedule control set to "Every
 * hour" that would silently never run. It shows what is true, and offers the
 * one thing that would change it: give the table a URL.
 *
 * @since 1.2.0
 */
final class SourceTab {

	private SyncLogRepository $log;

	public function __construct( SyncLogRepository $log ) {
		$this->log = $log;
	}

	/**
	 * The live-flavoured label for a connector source type: the snapshot
	 * label with its qualifier swapped -- a live view of the source is the
	 * same KIND of source, read at view time instead of copied.
	 */
	private static function db_live_label( string $source_type ): string {
		$labels = array(
			Sources::DB_MYSQL    => __( 'MySQL database (live)', '404ops-data-tables' ),
			Sources::DB_POSTGRES => __( 'PostgreSQL database (live)', '404ops-data-tables' ),
		);

		return $labels[ $source_type ] ?? ucfirst( $source_type );
	}

	public function render( TableDef $table ): void {
		if ( Sources::JOIN === $table->source_type() ) {
			$this->render_join( $table );
			return;
		}
		if ( Sources::PRIVATE_JSON === $table->source_type() ) {
			echo '<p>' . esc_html__( 'Manage this connection in the Private API tab. It requires Pro; its data never falls back to a public source.', '404ops-data-tables' ) . '</p>';
			$this->status( $table );
			$this->history( $table );
			return;
		}
		if ( in_array( $table->source_type(), array( Sources::JSON, Sources::JSON_URL ), true ) ) {
			// The JSON Source tab is ONE standalone form (pinned by
			// JsonImportControllerTest and ControlAuditTest): the schedule
			// fields for a refreshable JSON FILE source render INSIDE it,
			// next to the sync schedule select, and ride the JSON form's own
			// save path (JsonImportController::process()).
			JsonSourceForm::render( $table );
			$this->status( $table );
			$this->history( $table );
			return;
		}
		if ( Sources::SITE_QUERY === $table->source_type() ) {
			$this->render_site_query( $table );
			return;
		}
		if ( Sources::WP_CONTENT === $table->source_type() ) {
			// A content snapshot has a real re-readable source (its stored
			// query), but NO schedule and no "Sync now" this slice:
			// `SyncRunner::syncable_source_types()` does not list it, so
			// drawing schedule controls would offer a choice that answers
			// "not syncable" every time -- the dead control this screen
			// refuses to draw. What is true is stated: the query re-runs
			// from the tables list, and it reads the CURRENT content.
			$query_note = '';
			$query      = null;
			try {
				$query      = WpContentQuery::from_json( $table->source_ref() );
				$query_note = sprintf(
					/* translators: 1: comma-separated post type names, 2: whether only published content is included. */
					__( 'A snapshot of this site\'s %1$s content (%2$s), as it was when the import or the last refresh ran.', '404ops-data-tables' ),
					implode( ', ', $query->post_types() ),
					$query->include_unpublished() ? __( 'including unpublished', '404ops-data-tables' ) : __( 'published only', '404ops-data-tables' )
				);
			} catch ( ImportException $error ) {
				$query_note = __( 'A snapshot of this site\'s content, as it was when the import or the last refresh ran.', '404ops-data-tables' );
			}

			echo '<table class="form-table" data-testid="csv-tables-source">';
			echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
			echo '<p><strong>' . esc_html( Sources::labels()[ Sources::WP_CONTENT ] ?? ucfirst( Sources::WP_CONTENT ) ) . '</strong></p>';
			echo '<p class="description">' . esc_html( $query_note ) . '</p>';
			if ( null !== $query && $query->include_unpublished() ) {
				echo '<p class="description">' . esc_html__( 'This table includes unpublished content. Refreshing it needs a user who may edit posts; the refresh re-applies this same filter and never widens what it reads.', '404ops-data-tables' ) . '</p>';
			}
			echo '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Refresh by hand', '404ops-data-tables' ) . '</th><td>';
			echo '<p class="description">' . esc_html__( '"Refresh source" on the tables list re-runs the saved query against the content as it stands NOW and replaces this table\'s rows.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			$this->auto_refresh_row( $table );
			echo '</table>';
			$this->status( $table );
			$this->history( $table );
			return;
		}
		if ( Sources::WOO_PRODUCT === $table->source_type() ) {
			// A product snapshot has a real re-readable source (its stored
			// query), and the same schedule vocabulary every other
			// refreshable source carries -- the WP-content branch's shape,
			// one catalog later.
			$query_note = '';
			$query      = null;
			try {
				$query      = WooProductQuery::from_json( $table->source_ref() );
				$query_note = sprintf(
					/* translators: 1: whether only published products are included. */
					__( 'A snapshot of this site\'s WooCommerce catalog (%1$s), as it was when the import or the last refresh ran. Each product imports once; variations are not rows.', '404ops-data-tables' ),
					$query->include_drafts() ? __( 'including unpublished', '404ops-data-tables' ) : __( 'published only', '404ops-data-tables' )
				);
			} catch ( ImportException $error ) {
				$query_note = __( 'A snapshot of this site\'s WooCommerce catalog, as it was when the import or the last refresh ran.', '404ops-data-tables' );
			}

			echo '<table class="form-table" data-testid="csv-tables-source">';
			echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
			echo '<p><strong>' . esc_html( Sources::labels()[ Sources::WOO_PRODUCT ] ?? ucfirst( Sources::WOO_PRODUCT ) ) . '</strong></p>';
			echo '<p class="description">' . esc_html( $query_note ) . '</p>';
			if ( null !== $query && $query->include_drafts() ) {
				echo '<p class="description">' . esc_html__( 'This table includes unpublished products. Refreshing it needs a user who may edit the shop\'s products; the refresh re-applies this same filter and never widens what it reads.', '404ops-data-tables' ) . '</p>';
			}
			echo '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Refresh by hand', '404ops-data-tables' ) . '</th><td>';
			echo '<p class="description">' . esc_html__( '"Refresh source" on the tables list re-runs the saved product query against the catalog as it stands NOW and replaces this table\'s rows.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			$this->auto_refresh_row( $table );
			echo '</table>';
			$this->status( $table );
			$this->history( $table );
			return;
		}
		if ( Sources::WOO_ORDER === $table->source_type() ) {
			// An order snapshot has a real re-readable source (its stored
			// query), the same schedule vocabulary every other refreshable
			// source carries -- and the strongest refresh gate of any
			// source: order data is customer data, so every refresh needs
			// a user who may manage the shop's orders. The service is the
			// one place that answers; this note only says the same thing
			// in the screen's own words.
			$status_note = '';
			try {
				$status_note = sprintf(
					/* translators: %s: comma-separated order status keys. */
					__( 'A snapshot of this site\'s WooCommerce orders (%s), as they were when the import or the last refresh ran. Refunds are not rows.', '404ops-data-tables' ),
					implode( ', ', WooOrderQuery::from_json( $table->source_ref() )->statuses() )
				);
			} catch ( ImportException $order_error ) {
				$status_note = __( 'A snapshot of this site\'s WooCommerce orders, as they were when the import or the last refresh ran.', '404ops-data-tables' );
			}

			echo '<table class="form-table" data-testid="csv-tables-source">';
			echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
			echo '<p><strong>' . esc_html( Sources::labels()[ Sources::WOO_ORDER ] ?? ucfirst( Sources::WOO_ORDER ) ) . '</strong></p>';
			echo '<p class="description">' . esc_html( $status_note ) . '</p>';
			echo '<p class="description">' . esc_html__( 'Order data is customer data: refreshing needs a user who may manage the shop\'s orders, and the query re-applies unchanged -- it never widens what it reads.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Refresh by hand', '404ops-data-tables' ) . '</th><td>';
			echo '<p class="description">' . esc_html__( '"Refresh source" on the tables list re-runs the saved order query against the orders as they stand NOW and replaces this table\'s rows.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			$this->auto_refresh_row( $table );
			echo '</table>';
			$this->status( $table );
			$this->history( $table );
			return;
		}
		if ( Sources::WOO_CUSTOMER === $table->source_type() ) {
			// A customer snapshot: a real re-readable source (its stored
			// query), the shared schedule vocabulary, and the orders
			// source's strict refresh gate -- customer data is personal
			// data, so every refresh needs a user who may manage the shop.
			$customer_note = __( 'A snapshot of this site\'s WooCommerce customer accounts, as they were when the import or the last refresh ran. Guest checkouts are not rows.', '404ops-data-tables' );
			try {
				$customer_query = WooCustomerQuery::from_json( $table->source_ref() );
				if ( $customer_query->guests() ) {
					$customer_note = sprintf(
						/* translators: %s: the number of most recent paid guest orders read, formatted. */
						__( 'A snapshot of this site\'s WooCommerce customer accounts and guest buyers (folded by billing email from the %s most recent paid guest orders), as they were when the import or the last refresh ran.', '404ops-data-tables' ),
						number_format_i18n( WooCustomerSource::GUEST_ORDER_CAP )
					);
				}
				if ( array() !== $customer_query->meta_keys() ) {
					$customer_note .= ' ' . sprintf(
						/* translators: %s: comma-separated user-meta keys. */
						__( 'Custom-field columns: %s. Each must still be registered or allow-listed when the table is refreshed.', '404ops-data-tables' ),
						implode( ', ', $customer_query->meta_keys() )
					);
				}
			} catch ( ImportException $customer_error ) {
				$customer_note = __( 'This table\'s stored customer query could not be read, so it cannot be refreshed.', '404ops-data-tables' );
			}

			echo '<table class="form-table" data-testid="csv-tables-source">';
			echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
			echo '<p><strong>' . esc_html( Sources::labels()[ Sources::WOO_CUSTOMER ] ?? ucfirst( Sources::WOO_CUSTOMER ) ) . '</strong></p>';
			echo '<p class="description">' . esc_html( $customer_note ) . '</p>';
			echo '<p class="description">' . esc_html__( 'Customer data is personal data: refreshing needs a user who may manage the shop, and the query re-applies unchanged -- it never widens what it reads.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Refresh by hand', '404ops-data-tables' ) . '</th><td>';
			echo '<p class="description">' . esc_html__( '"Refresh source" on the tables list re-runs the saved customer query against the customers as they stand NOW and replaces this table\'s rows.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			$this->auto_refresh_row( $table );
			echo '</table>';
			$this->status( $table );
			$this->history( $table );
			return;
		}
		if ( Sources::SHEETS === $table->source_type() ) {
			// A Google Sheets snapshot has a real re-readable source (its
			// stored descriptor), but NO schedule and no "Sync now":
			// `SyncRunner::syncable_source_types()` does not list it, so
			// drawing schedule controls would offer a choice that answers
			// "not syncable" every time -- the dead control this screen
			// refuses to draw. What is true is stated: the sheet re-reads
			// from the tables list, through the credentials stored NOW.
			$ref = null;

			try {
				$ref = SheetsSourceRef::from_json( $table->source_ref() );
			} catch ( ImportException $error ) {
				$ref = null;
			}

			echo '<table class="form-table" data-testid="csv-tables-source">';
			echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
			echo '<p><strong>' . esc_html( Sources::labels()[ Sources::SHEETS ] ?? ucfirst( Sources::SHEETS ) ) . '</strong></p>';

			if ( null !== $ref ) {
				$range_text = '' === $ref->range() ? __( 'first tab', '404ops-data-tables' ) : $ref->range();
				echo '<p class="description">' . sprintf(
					/* translators: 1: the spreadsheet ID. 2: the tab or range name. */
					esc_html__( 'A snapshot of the Google Spreadsheet with ID %1$s (%2$s), as it was when the import or the last refresh ran. The sheet is only ever read, never written.', '404ops-data-tables' ),
					'<code>' . esc_html( $ref->spreadsheet_id() ) . '</code>',
					esc_html( $range_text )
				) . '</p>';
			} else {
				echo '<p class="description">' . esc_html__( 'A snapshot of a Google Spreadsheet. Its source reference is unreadable, so it cannot be refreshed; import the sheet again as a new table.', '404ops-data-tables' ) . '</p>';
			}

			echo '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Refresh by hand', '404ops-data-tables' ) . '</th><td>';
			echo '<p class="description">' . esc_html__( '"Refresh source" on the tables list re-reads the saved spreadsheet through the service account stored NOW on the Google Sheets screen and replaces this table\'s rows.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			$this->auto_refresh_row( $table );
			echo '</table>';
			$this->status( $table );
			$this->history( $table );
			return;
		}

		if ( Sources::is_db( $table->source_type() ) && LiveTables::applies( $table ) ) {
			// A LIVE table stores no rows at all: there is nothing to
			// refresh, re-snapshot or schedule -- the data IS the source's
			// current data, read at view time. The tab states that instead
			// of drawing any control that could only answer "not syncable".
			echo '<table class="form-table" data-testid="csv-tables-source">';
			echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
			echo '<p><strong>' . esc_html( self::db_live_label( $table->source_type() ) ) . '</strong></p>';
			echo '<p class="description">' . sprintf(
				/* translators: 1: the connection:table source reference. */
				esc_html__( 'This table reads its rows from the source table %1$s every time it is viewed. Nothing is copied or stored here, so there is no snapshot to refresh -- the data IS current. The source is only ever read, never written.', '404ops-data-tables' ),
				'<code>' . esc_html( $table->source_ref() ) . '</code>'
			) . '</p>';
			echo '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Sync automatically', '404ops-data-tables' ) . '</th><td>';
			echo '<p class="description">' . esc_html__( 'A live table is always current by definition; it never needs refreshing, so no schedule or refresh is offered.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			echo '</table>';
			$this->status( $table );
			$this->history( $table );
			return;
		}
		if ( Sources::is_db( $table->source_type() ) ) {
			// A snapshot has a real re-readable source, but NO schedule and
			// no "Sync now": `SyncRunner::syncable_source_types()` does not
			// list connector types, so rendering the schedule controls would
			// offer a choice that answers "not syncable" every time --
			// exactly the dead control this screen refuses to draw. What is
			// true instead is stated: re-snapshot by hand, from the
			// connector screen.
			echo '<table class="form-table" data-testid="csv-tables-source">';
			echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
			echo '<p><strong>' . esc_html( Sources::labels()[ $table->source_type() ] ?? ucfirst( $table->source_type() ) ) . '</strong></p>';
			echo '<p class="description">' . sprintf(
				/* translators: 1: the connection:table source reference. */
				esc_html__( 'A snapshot of the source table %1$s, taken when the import (or the last re-snapshot) ran. Re-snapshot it from the Database connections screen; the source is only ever read, never written.', '404ops-data-tables' ),
				'<code>' . esc_html( $table->source_ref() ) . '</code>'
			) . '</p>';
			echo '</td></tr>';
			echo '<tr><th scope="row">' . esc_html__( 'Sync automatically', '404ops-data-tables' ) . '</th><td>';
			echo '<p class="description">' . esc_html__( 'Database snapshots are refreshed by hand, from the Database connections screen. Refreshing them on a schedule is not offered in this version.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			echo '</table>';
			$this->status( $table );
			$this->history( $table );
			return;
		}
		echo '<table class="form-table" data-testid="csv-tables-source">';

		$this->source_rows( $table );
		$this->schedule_row( $table );

		// The refresh schedule rides ONLY where a refresh exists to schedule
		// -- the same `refreshable_source_types()` gate the tables list draws
		// its "Refresh source" link behind. A source that cannot refresh by
		// hand cannot auto-refresh, so `manual`, `url` and `tablepress`
		// tables (this branch's other residents) get no control rather than
		// one that could only ever be refused at save time.
		if ( in_array( $table->source_type(), FileRefreshService::refreshable_source_types(), true ) ) {
			$this->auto_refresh_row( $table );
		}

		echo '</table>';

		$this->status( $table );
		$this->history( $table );
	}

	/**
	 * A JOIN table's Source tab: what it was built from, its condition, and
	 * the last build's counts -- read-only. There is deliberately no URL
	 * field and no schedule: a join's source is its two input tables, changed
	 * only by building a new join, and rebuilt by hand from the tables list.
	 */
	private function render_join( TableDef $table ): void {
		$tables = new TableRepository();
		$spec   = JoinSpec::from_array( $table->setting( JoinSpec::SETTING ) );

		echo '<table class="form-table" data-testid="csv-tables-source">';
		echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
		echo '<p><strong>' . esc_html( Sources::labels()[ Sources::JOIN ] ?? ucfirst( Sources::JOIN ) ) . '</strong></p>';

		if ( null === $spec ) {
			echo '<p class="description">' . esc_html( JoinBuilderScreen::state_label( JoinGuard::STATE_BROKEN ) ) . '</p>';
			echo '</td></tr></table>';
			return;
		}

		$left  = $tables->find( $spec->left_id() );
		$right = $tables->find( $spec->right_id() );
		echo '<p class="description">' . sprintf(
			/* translators: 1: left table name, 2: right table name, 3: join type (inner, left, right or full). */
			esc_html__( 'Rows of "%1$s" matched to rows of "%2$s" by key equality (%3$s join).', '404ops-data-tables' ),
			esc_html( null === $left ? __( '(deleted table)', '404ops-data-tables' ) : $left->name() ),
			esc_html( null === $right ? __( '(deleted table)', '404ops-data-tables' ) : $right->name() ),
			esc_html( $spec->type() )
		) . '</p>';
		echo '<p class="description" data-testid="csv-tables-join-state">' . esc_html(
			JoinBuilderScreen::state_label(
				JoinGuard::state(
					$table,
					static function ( int $id ) use ( $tables ): ?TableDef {
						return $tables->find( $id );
					}
				)
			)
		) . '</p>';
		if ( $spec->is_virtual() ) {
			echo '<p class="description" data-testid="csv-tables-join-virtual">' . esc_html__( 'Virtual join: no rows are stored. The result is computed from the two source tables each time a visitor views it (this needs the 404ops Data Tables Pro add-on; without it visitors see "temporarily unavailable"), so it is never out of date and rows hidden in a source table are never shown.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';
			echo '</table>';
			return;
		}
		$stats = $spec->stats();
		echo '<p class="description">' . sprintf(
			/* translators: 1: rows in the result, 2: left rows with no match, 3: left rows skipped for a blank key. */
			esc_html__( 'Last build: %1$s rows; %2$s left rows had no match; %3$s left rows had a blank key.', '404ops-data-tables' ),
			esc_html( number_format_i18n( $stats->out_rows ) ),
			esc_html( number_format_i18n( $stats->unmatched_left ) ),
			esc_html( number_format_i18n( $stats->blank_left ) )
		) . '</p>';
		echo '<p class="description">' . esc_html__( 'This table is read-only. Change the source tables, then use "Rebuild join" on the All Tables screen. Row ids are new after a rebuild, so hidden rows and per-cell styles set on this table do not carry over.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';
		echo '</table>';
	}

	/**
	 * A site query's Source tab (dt#19 P03 query builder slice): which of
	 * the site's tables it reads, its visitor state (QueryGuard) and the way
	 * back into the builder. No URL field -- `save_source()` refuses to
	 * re-point a site query -- but the same by-hand refresh and auto-refresh
	 * vocabulary as the other retained sources: the definition IS the
	 * source, and every refresh re-validates it.
	 */
	private function render_site_query( TableDef $table ): void {
		$ref = SiteQueryRef::from_json( $table->source_ref() );

		echo '<table class="form-table" data-testid="csv-tables-source">';
		echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
		echo '<p><strong>' . esc_html( Sources::labels()[ Sources::SITE_QUERY ] ?? ucfirst( Sources::SITE_QUERY ) ) . '</strong></p>';
		if ( null !== $ref ) {
			$names = array();
			foreach ( $ref->definition()->tables() as $read ) {
				$names[] = $read['name'];
			}
			echo '<p class="description">' . sprintf(
				/* translators: 1: comma-separated table names, 2: number of columns, 3: the row limit. */
				esc_html__( 'A read-only query over this site\'s tables %1$s: %2$d columns, at most %3$d rows, as they were when it was built or last refreshed.', '404ops-data-tables' ),
				esc_html( implode( ', ', $names ) ),
				(int) count( $ref->definition()->columns() ),
				(int) $ref->definition()->limit()
			) . '</p>';
		}
		if ( null !== $ref && null !== $ref->live_ttl() ) {
			echo '<p class="description" data-testid="csv-tables-site-query-live">' . esc_html(
				sprintf(
					/* translators: %d: minutes. */
					_n( 'Served live: visitors see the query run at view time, each page cached for %d minute (this needs the 404ops Data Tables Pro add-on; without it visitors see "temporarily unavailable"). The rows on the data grid are the administrator\'s snapshot from the last refresh.', 'Served live: visitors see the query run at view time, each page cached for %d minutes (this needs the 404ops Data Tables Pro add-on; without it visitors see "temporarily unavailable"). The rows on the data grid are the administrator\'s snapshot from the last refresh.', (int) ( $ref->live_ttl() / 60 ), '404ops-data-tables' ),
					(int) ( $ref->live_ttl() / 60 )
				)
			) . '</p>';
		}
		echo '<p class="description" data-testid="csv-tables-site-query-state">' . esc_html( QueryBuilderScreen::state_label( QueryGuard::state( $table, SitePolicy::current() ) ) ) . '</p>';
		if ( null !== $ref ) {
			echo '<p><a class="button" data-testid="csv-tables-site-query-open" href="' . esc_url( Menu::page_url( Menu::SLUG_QUERY_BUILDER, array( 'table' => $table->id() ) ) ) . '">' . esc_html__( 'Open in the query builder', '404ops-data-tables' ) . '</a></p>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Refresh by hand', '404ops-data-tables' ) . '</th><td>';
		echo '<p class="description">' . esc_html__( '"Refresh source" on the tables list re-runs the saved query against the database as it stands NOW, re-checking every table and column against the privacy rules, and replaces this table\'s rows. Local row edits are not accepted, because the next refresh would replace them.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';
		$this->auto_refresh_row( $table );
		echo '</table>';
		$this->status( $table );
		$this->history( $table );
	}

	private function source_rows( TableDef $table ): void {
		$type = $table->source_type();

		echo '<tr><th scope="row">' . esc_html__( 'Source', '404ops-data-tables' ) . '</th><td>';
		echo '<p><strong>' . esc_html( Sources::labels()[ $type ] ?? ucfirst( $type ) ) . '</strong></p>';

		if ( Sources::TABLEPRESS === $type ) {
			echo '<p class="description">' . sprintf(
				/* translators: %s: the TablePress table id. */
				esc_html__( 'Mirrored from TablePress table %s on this site. Syncing re-reads it; nothing in TablePress is ever changed.', '404ops-data-tables' ),
				'<code>' . esc_html( $table->source_ref() ) . '</code>'
			) . '</p>';
			echo '</td></tr>';

			return;
		}

		if ( Sources::URL === $type ) {
			printf(
				'<input type="url" class="large-text code" name="source_url" value="%s" data-testid="csv-tables-source-url" />',
				esc_attr( $table->source_ref() )
			);
			echo '<p class="description">' . esc_html__( 'A public link to a CSV file. For a Google Sheet, use File → Share → Publish to web and pick the CSV format — the ordinary sharing link returns a web page, not data.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';

			return;
		}

		if ( Sources::PHP_ARRAY === $type ) {
			echo '<p class="description">' . sprintf(
				/* translators: %s: the registration key of the PHP array source. */
				esc_html__( 'Built from the developer-registered PHP source %s. Refreshing it from the tables list re-reads that registration; if the code stops registering it, the refresh says so and changes nothing.', '404ops-data-tables' ),
				'<code>' . esc_html( $table->source_ref() ) . '</code>'
			) . '</p>';
			echo '</td></tr>';

			return;
		}

		// CSV, XLSX, XLS, ODS, XML. Since dt#18 a table imported WITH
		// retention keeps its source file privately and can be refreshed from
		// the tables list; older tables (and typed-in manual rows) do not,
		// and saying so plainly beats a disabled control the admin has to
		// work out the reason for.
		$retained = null;
		if ( in_array( $type, array( Sources::CSV, Sources::XLSX, Sources::XLS, Sources::ODS, Sources::XML ), true ) && FileSourceRef::is_ref_json( $table->source_ref() ) ) {
			try {
				$retained = FileSourceRef::from_json( $table->source_ref() );
			} catch ( ImportException $error ) {
				$retained = null;
			}
		}

		if ( null !== $retained ) {
			echo '<p class="description">' . sprintf(
				/* translators: %s: the retained source file's original name. */
				esc_html__( 'A private copy of %1$s is kept with this table. "Refresh source" on the tables list re-reads that copy — the table keeps its id, its shortcode and every setting.', '404ops-data-tables' ),
				'<code>' . esc_html( $retained->name() ) . '</code>'
			) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'This table was built from a file upload or typed in by hand, so there is nothing to re-fetch. Paste a CSV link below to put it on a schedule instead — the table keeps its id, its shortcode and every setting.', '404ops-data-tables' ) . '</p>';
		}

		printf(
			'<input type="url" class="large-text code" name="source_url" value="" placeholder="%s" data-testid="csv-tables-source-url" />',
			esc_attr__( 'https://example.com/prices.csv', '404ops-data-tables' )
		);
		echo '</td></tr>';
	}

	private function schedule_row( TableDef $table ): void {
		$available = Schedules::available();

		// Manual-only means no add-on, so there is no timer on this site and
		// no choice to offer. A one-option <select> would be a control that
		// cannot do anything, which this codebase deliberately avoids -- see
		// `TableEditorScreen`'s note that a Pro tab "genuinely does not exist
		// rather than rendering a locked stub". What replaces it is a plain
		// statement of what IS true here: syncing works, by hand, now.
		if ( array( Schedules::MANUAL ) === $available ) {
			echo '<tr><th scope="row">' . esc_html__( 'Sync automatically', '404ops-data-tables' ) . '</th><td>';
			echo '<p class="description">' . esc_html__( 'This table refreshes when you click Sync now on the tables list — as often as you like, at no cost. Refreshing it on a schedule, every hour or once a day without you being there, is what the Pro add-on adds.', '404ops-data-tables' ) . '</p>';
			echo '</td></tr>';

			$this->new_columns_row( $table );

			return;
		}

		echo '<tr><th scope="row"><label for="ops404-dt-sync-schedule">' . esc_html__( 'Sync automatically', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="ops404-dt-sync-schedule" name="sync_schedule" data-testid="csv-tables-sync-schedule">';
		foreach ( Schedules::labels() as $value => $label ) {
			if ( ! in_array( $value, $available, true ) ) {
				continue;
			}

			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $table->sync_schedule(), false ), esc_html( $label ) );
		}
		echo '</select>';

		// The honest caveat. WP-Cron on a site with no system cron fires on
		// page views, so "every hour" means "the first visit after an hour".
		// An admin who is told this up front reads a late sync as normal;
		// one who is not files it as a bug.
		echo '<p class="description">' . esc_html__( 'WordPress runs scheduled jobs when someone visits your site, so a sync can land a little after its hour on a quiet site.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		$this->new_columns_row( $table );
	}

	/**
	 * Shown on BOTH tiers: it governs what a manual "Sync now" does to a
	 * table whose source has gained a column, which is a question the free
	 * tier can absolutely reach.
	 */
	private function new_columns_row( TableDef $table ): void {
		echo '<tr><th scope="row">' . esc_html__( 'On sync, new columns are', '404ops-data-tables' ) . '</th><td>';
		echo '<select name="sync_new_cols" data-testid="csv-tables-sync-new-cols">';
		printf( '<option value="add"%s>%s</option>', selected( 'add', $table->sync_new_cols(), false ), esc_html__( 'Added to the table', '404ops-data-tables' ) );
		printf( '<option value="ignore"%s>%s</option>', selected( 'ignore', $table->sync_new_cols(), false ), esc_html__( 'Ignored', '404ops-data-tables' ) );
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'A column removed at the source is never dropped here — your Columns settings and any Pro highlight rules survive a sync.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Last run, as a status the admin can act on.
	 *
	 * `last_error` is shown IN FULL rather than summarised. Every message
	 * `SyncRunner` records is written to be the whole answer -- "the source
	 * answered 404", "it returned a web page rather than data" -- and
	 * truncating them to "Sync failed" would send the admin to a log file
	 * they may not be able to read.
	 */
	private function status( TableDef $table ): void {
		$last = $table->last_sync_at();

		echo '<h2>' . esc_html__( 'Last sync', '404ops-data-tables' ) . '</h2>';

		if ( null === $last || '' === $last ) {
			echo '<p data-testid="csv-tables-sync-status">' . esc_html__( 'This table has never been synced.', '404ops-data-tables' ) . '</p>';

			// The auto-refresh ledger has its own history, which a table
			// never synced may still have -- refresh and sync share the
			// table row but not their books.
			$this->auto_refresh_status( $table );

			return;
		}

		$status = $table->last_status();
		$chip   = SyncLogRepository::STATUS_OK === $status ? 'o4o-chip-green' : ( SyncLogRepository::STATUS_FAILED === $status ? 'o4o-chip-red' : 'o4o-chip-grey' );

		printf(
			'<p data-testid="csv-tables-sync-status"><span class="o4o-chip %s">%s</span> %s</p>',
			esc_attr( $chip ),
			esc_html( SyncLogRepository::status_label( $status ) ),
			esc_html( self::human_time( $last ) )
		);

		if ( '' !== $table->last_error() ) {
			echo '<div class="o4o-notice o4o-notice--error"><p>' . esc_html( $table->last_error() ) . '</p></div>';
		}

		$next = $table->next_sync_at();

		if ( null !== $next && '' !== $next && Schedules::MANUAL !== $table->sync_schedule() ) {
			echo '<p class="description">' . sprintf(
				/* translators: %s: a date and time. */
				esc_html__( 'Next run: %s', '404ops-data-tables' ),
				esc_html( self::human_time( $next ) )
			) . '</p>';
		}

		$this->auto_refresh_status( $table );
	}

	/**
	 * The auto-refresh ledger's own line, distinct from the shared
	 * last-sync block above: WHEN the schedule last ran, what happened, and
	 * (on a failure) the reason in full. A manual "Refresh source" and a
	 * scheduled one write the same shared columns -- the table's one truth
	 * about its last data replacement -- but the schedule's own record stays
	 * separate, so "I refreshed it myself at 3pm" can never be mistaken for
	 * "the nightly run worked".
	 *
	 * Renders whenever there is something to say: a stored run (success,
	 * failure, or the guard having stopped the schedule) or a live schedule
	 * that has not run yet. An off table with no history says nothing,
	 * because there is nothing to say.
	 */
	private function auto_refresh_status( TableDef $table ): void {
		$schedule = (string) $table->setting( AutoRefresh::KEY_SCHEDULE );
		// A LIVE schedule, not merely a member of the vocabulary: off is a
		// real stored value (the guard writes it back), and off with no
		// history is the one state with nothing to say.
		$scheduled = RefreshSchedules::is_valid( $schedule ) && RefreshSchedules::OFF !== $schedule;
		$last      = $table->setting( AutoRefresh::KEY_LAST_AT );
		$has_run   = is_string( $last ) && '' !== $last;

		if ( ! $scheduled && ! $has_run ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Last auto-refresh', '404ops-data-tables' ) . '</h2>';

		if ( ! $has_run ) {
			echo '<p data-testid="csv-tables-auto-refresh-status">' . esc_html__( 'This schedule has not run yet.', '404ops-data-tables' ) . '</p>';
		} else {
			$outcome = $table->setting( AutoRefresh::KEY_OUTCOME );
			$outcome = is_string( $outcome ) ? $outcome : '';
			$chip    = AutoRefresh::OUTCOME_OK === $outcome ? 'o4o-chip-green' : 'o4o-chip-red';

			printf(
				'<p data-testid="csv-tables-auto-refresh-status"><span class="o4o-chip %1$s">%2$s</span> %3$s</p>',
				esc_attr( $chip ),
				esc_html( self::outcome_label( $outcome ) ),
				esc_html( self::human_time( $last ) )
			);
		}

		$error = $table->setting( AutoRefresh::KEY_ERROR );

		if ( is_string( $error ) && '' !== $error ) {
			echo '<div class="o4o-notice o4o-notice--error"><p>' . esc_html( $error ) . '</p></div>';
		}

		$next = $table->setting( AutoRefresh::KEY_NEXT_AT );

		if ( $scheduled && is_string( $next ) && '' !== $next ) {
			echo '<p class="description">' . sprintf(
				/* translators: %s: a date and time. */
				esc_html__( 'Next automatic refresh: %s', '404ops-data-tables' ),
				esc_html( self::human_time( $next ) )
			) . '</p>';
		}
	}

	/** @return array<string,string> */
	private static function outcome_labels(): array {
		return array(
			AutoRefresh::OUTCOME_OK      => __( 'Refreshed', '404ops-data-tables' ),
			AutoRefresh::OUTCOME_FAILED  => __( 'Failed', '404ops-data-tables' ),
			AutoRefresh::OUTCOME_STOPPED => __( 'Stopped trying', '404ops-data-tables' ),
		);
	}

	private static function outcome_label( string $outcome ): string {
		$labels = self::outcome_labels();

		return $labels[ $outcome ] ?? __( 'Failed', '404ops-data-tables' );
	}

	/**
	 * The per-table schedule control: the auto-refresh select plus the
	 * optional max-attempts guard, one row, plain POST -- no JavaScript
	 * anywhere in it. Rendered ONLY behind the same
	 * `refreshable_source_types()` gate the manual "Refresh source" link is
	 * drawn behind, so the screen never offers a schedule for a source it
	 * has no way to re-read.
	 */
	private function auto_refresh_row( TableDef $table ): void {
		echo '<tr><th scope="row"><label for="ops404-dt-auto-refresh">' . esc_html__( 'Refresh automatically', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="ops404-dt-auto-refresh" name="auto_refresh" data-testid="csv-tables-auto-refresh">';
		$current = (string) $table->setting( AutoRefresh::KEY_SCHEDULE );
		foreach ( RefreshSchedules::labels() as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $current, false ), esc_html( $label ) );
		}
		echo '</select>';

		$stored_max = $table->setting( AutoRefresh::KEY_MAX_ATTEMPTS );
		$stored_max = max( 0, min( AutoRefresh::MAX_ATTEMPTS_CAP, is_numeric( $stored_max ) ? (int) $stored_max : 0 ) );
		$max_cap    = (int) AutoRefresh::MAX_ATTEMPTS_CAP;

		printf(
			'<p><label for="ops404-dt-auto-refresh-max">%1$s</label> <input type="number" id="ops404-dt-auto-refresh-max" name="auto_refresh_max_attempts" class="small-text" min="0" max="%2$d" step="1" value="%3$d" data-testid="csv-tables-auto-refresh-max" /></p>',
			esc_html__( 'Stop trying after this many failed attempts in a row (0 means never stop):', '404ops-data-tables' ),
			(int) $max_cap,
			(int) $stored_max
		);

		// The honest caveat, the same one the sync schedule carries:
		// WP-Cron on a site with no system cron fires on page views.
		echo '<p class="description">' . esc_html__( 'WordPress runs scheduled jobs when someone visits your site, so a scheduled refresh can land a little after its hour on a quiet site. A failed refresh never changes the table; the reason appears under Last auto-refresh below.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';
	}

	private function history( TableDef $table ): void {
		$runs = $this->log->recent( $table->id(), 10 );

		if ( array() === $runs ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Recent syncs', '404ops-data-tables' ) . '</h2>';
		echo '<table class="widefat striped o4o-table" data-testid="csv-tables-sync-history"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'When', '404ops-data-tables' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Result', '404ops-data-tables' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Rows', '404ops-data-tables' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Detail', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $runs as $run ) {
			$status = (string) ( $run['status'] ?? '' );
			// An empty status on a row that has a `started_at` and no
			// `finished_at` is the shape a run killed mid-flight leaves --
			// a PHP timeout, a fatal, a killed worker. It is worth naming,
			// because "it stopped and never came back" is a different
			// problem from "the source rejected us".
			$label = SyncLogRepository::status_label( $status );

			printf(
				'<tr><td>%s</td><td>%s</td><td class="o4o-num">%s</td><td>%s</td></tr>',
				esc_html( self::human_time( (string) ( $run['started_at'] ?? '' ) ) ),
				esc_html( $label ),
				esc_html( number_format_i18n( (int) ( $run['rows_out'] ?? 0 ) ) ),
				esc_html( (string) ( $run['message'] ?? '' ) )
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * A stored MySQL datetime, in the site's own timezone and format.
	 *
	 * Stored values are UTC (`Clock::now_mysql()`); rendering them raw would
	 * show an admin in Sydney a "last synced" time ten hours off, which reads
	 * as a broken sync rather than a timezone.
	 */
	private static function human_time( string $mysql ): string {
		if ( '' === $mysql ) {
			return '—';
		}

		// wp_date() answers false when it cannot build a timezone -- a site
		// with a corrupt timezone_string, which is rare and not this
		// function's problem to fix. Falling back to the stored UTC value
		// beats rendering an empty cell where a timestamp belongs.
		$formatted = wp_date(
			get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
			Clock::from_mysql( $mysql )->getTimestamp()
		);

		return false === $formatted ? $mysql : $formatted;
	}
}
