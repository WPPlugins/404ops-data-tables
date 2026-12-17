<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Support\Nonce;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The tables list screen: this plugin's top-level page.
 *
 * Listens on the shared `ops404_data_tables_render_screen` action every
 * `Menu` render callback fires and only paints for its own slug -- the same
 * dispatch pattern every other T6 screen uses, so `Menu::render_list()` stays
 * a thin, screen-agnostic dispatcher.
 *
 * @since 0.1.0
 */
final class TablesListScreen {

	private TableRepository $tables;

	public function __construct( TableRepository $tables ) {
		$this->tables = $tables;
	}

	public function register(): void {
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG !== $slug ) {
			return;
		}

		$this->render();
	}

	/**
	 * The table id whose deletion the current request is asking to confirm,
	 * or 0 for an ordinary list view.
	 *
	 * The security-critical half of the confirmation screen, kept out of
	 * `render()` so it can be proven without dispatching an admin request.
	 * Three things all have to hold, and the LAST one is the one that is easy
	 * to get wrong: the action must be `confirm_delete`, a table must be
	 * named, and the nonce must verify against
	 * `Support\Nonce::row_action( 'confirm_delete', $id )` -- which is
	 * ID-SCOPED. A page-wide nonce would let a confirmation link legitimately
	 * obtained for table A name table B in its query string and have the
	 * screen offer up B's delete button instead, which is the same
	 * one-parameter replay `Support\Nonce`'s own docblock exists to prevent
	 * and `TableActions` already defends against server-side.
	 *
	 * This screen only READS, so a failed check falls through to the ordinary
	 * list rather than dying: an expired nonce on a confirmation page should
	 * put the user back on the list, not in front of a wp_die().
	 */
	public static function confirm_delete_request(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce for this request is verified three lines down, via Support\Nonce::verify_row_action(); phpcs cannot see across that call.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
		$id = isset( $_GET['table'] ) ? absint( wp_unslash( $_GET['table'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- this IS the nonce; it is verified on the next statement.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

		if ( 'confirm_delete' !== $action || 0 === $id ) {
			return 0;
		}

		return Nonce::verify_row_action( 'confirm_delete', $id, $nonce ) ? $id : 0;
	}

	/**
	 * The irreversible-confirmation surface, and the only place in this
	 * plugin that uses it.
	 *
	 * `.o4o-danger` is the design language's inverted panel, reserved for
	 * exactly this: a confirmation that cannot be taken back. Deleting a table
	 * drops its rows, its search index, its edit history, its usage counters
	 * and its snapshots (`Data\TableRepository::delete()`), and nothing in
	 * this plugin is a trash can. Inversion is spent once, which is why the
	 * grid's own "delete selected rows" panel takes the alarm rail on white
	 * instead -- see `Admin\DataGridTab::panels()`.
	 *
	 * The row count is stated rather than implied. "Delete this table?" in a
	 * browser dialog -- what this replaced -- named neither the table nor what
	 * was inside it, so the one fact that decides the answer was the one fact
	 * missing.
	 */
	private function render_delete_confirmation( TableDef $table ): void {
		echo '<div class="o4o-danger" data-testid="csv-tables-delete-confirm">';

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Delete this table?', '404ops-data-tables' ),
			$table->name()
		);

		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: number of rows, already formatted for the site's locale. */
				_n(
					'This permanently deletes %s row, along with the table\'s columns, display settings, and edit history. It cannot be undone.',
					'This permanently deletes %s rows, along with the table\'s columns, display settings, and edit history. It cannot be undone.',
					$table->row_count(),
					'404ops-data-tables'
				),
				number_format_i18n( $table->row_count() )
			)
		) . '</p>';

		echo '<p class="o4o-muted">' . esc_html__( 'Any post still embedding this table will stop showing it.', '404ops-data-tables' ) . '</p>';

		echo '<p class="o4o-actions">';
		echo '<a class="o4o-btn o4o-btn--danger" href="' . esc_url( Nonce::url( Menu::page_url( Menu::SLUG ), 'delete', $table->id() ) ) . '" data-testid="csv-tables-delete-go">'
			. esc_html__( 'Delete permanently', '404ops-data-tables' ) . '</a> ';
		echo '<a class="o4o-btn" href="' . esc_url( Menu::page_url( Menu::SLUG ) ) . '" data-testid="csv-tables-delete-cancel">'
			. esc_html__( 'Cancel', '404ops-data-tables' ) . '</a>';
		echo '</p>';

		echo '</div>';
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$confirm_id = self::confirm_delete_request();
		$confirming = 0 === $confirm_id ? null : $this->tables->find( $confirm_id );

		$list_table = new TablesListTable( $this->tables );
		$list_table->prepare_items();

		echo '<div class="wrap o4o-wrap">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Data Tables', '404ops-data-tables' ),
			__( 'Every table you have imported or built, in one place.', '404ops-data-tables' )
		);

		// The only way to reach "Add New" from the sidebar is gone: this page
		// is now a submenu of the shared "404ops" parent, and WordPress draws
		// only two menu levels -- see Menu::page_nav()'s docblock. The
		// page-title-action link below is kept as well; it is this screen's
		// primary call to action, and the end-to-end test pins it.
		Menu::page_nav( Menu::SLUG );

		// `TableActions` redirects back here with `ops404_notice=deleted` or
		// `=duplicated` after every row action. Nothing read that arg, so
		// deleting a table and duplicating one both landed the user on a list
		// that had silently changed under them with no confirmation of which
		// action had run -- or whether either had. See Admin\Notices.
		Notices::render();

		// dt#18 (P02): `TableActions::handle_refresh()` carries a failed
		// refresh's REASON back the same way ImportScreen carries import
		// failures -- the `ops404_error` channel with an exception's own
		// translated sentence ("the stored copy changed since it was
		// imported"), which a closed code map cannot enumerate. Same render
		// contract as ImportScreen: sanitize, then escape.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG-redirect message, not a state-changing request.
		$error = isset( $_GET['ops404_error'] ) ? sanitize_text_field( wp_unslash( $_GET['ops404_error'] ) ) : '';

		if ( '' !== $error ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( $error ) );
		}

		// Both of these belong here, and in this order: the notice reports what
		// the LAST action did, the block below asks about the NEXT one. They
		// are not alternatives -- deleting one table and then being asked to
		// confirm deleting another shows both at once.
		if ( null !== $confirming ) {
			$this->render_delete_confirmation( $confirming );
		}

		echo '<p><a href="' . esc_url( Menu::page_url( Menu::SLUG_NEW ) ) . '" class="page-title-action" data-testid="csv-tables-add-new">' . esc_html__( 'Add New', '404ops-data-tables' ) . '</a></p>';

		echo '<form method="get" data-testid="csv-tables-list-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Menu::SLUG ) . '" />';
		$list_table->search_box( esc_html__( 'Search tables', '404ops-data-tables' ), '404ops-dt-search' );
		$list_table->display();
		echo '</form>';
		echo '</div>';
	}
}
