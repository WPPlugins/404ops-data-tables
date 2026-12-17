<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Export\TableExporter;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Join\JoinException;
use Ops404DataTables\Join\JoinMessages;
use Ops404DataTables\Join\JoinRefresher;
use Ops404DataTables\Support\Nonce;
use Ops404DataTables\Sync\FileRefreshService;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Sync\SyncRunner;
use Ops404DataTables\Table\Folder;

defined( 'ABSPATH' ) || exit;

/**
 * Row actions for the tables list: delete, duplicate, export.
 *
 * EVERY branch runs at `load-{$page_hook}`, never inside a render callback.
 * By render time `admin-header.php` has emitted HTML, so `wp_safe_redirect()`
 * silently fails on any host with output_buffering=Off and the export dumps CSV
 * bytes into the middle of the admin page. This estate has been bitten by that
 * three separate times, which is why `bin/http-gate.sh` asserts the real 302
 * and the real Content-Disposition on a real logged-in request rather than
 * trusting a smoke test.
 *
 * Nonces are ID-SCOPED (`Support\Nonce::row_action()`). Capability AND nonce,
 * in that order, on every branch.
 *
 * A `sync` action is NOT wired here: `Source\SyncRunner` does not exist until
 * Task 12, which is the task that extends this whitelist and this
 * constructor (see task-12-brief.md Step 10). Inventing that dependency now
 * would mean constructing a class that has no implementation yet.
 *
 * @since 0.1.0
 */
final class TableActions {

	private TableRepository $tables;
	private TableExporter $exporter;
	private ?SyncRunner $runner;
	private ?FileRefreshService $refresher;
	private ?JoinRefresher $joins;

	public function __construct( TableRepository $tables, TableExporter $exporter, ?SyncRunner $runner = null, ?FileRefreshService $refresher = null, ?JoinRefresher $joins = null ) {
		$this->tables   = $tables;
		$this->exporter = $exporter;
		// Optional so every existing caller and test keeps working unchanged.
		// A null runner means "Sync now" is simply not offered, which is the
		// correct behaviour on a screen that could not run one anyway.
		$this->runner = $runner;
		// Same optional pattern for dt#18's "Refresh source" action: offered
		// only when the service was wired in, and only for tables whose
		// retained source actually exists (TablesListTable checks
		// FileRefreshService::can_refresh() before rendering the link).
		$this->refresher = $refresher;
		// And for the table-join "Rebuild join" action (dt#19 P03 join slice):
		// offered only for `join` tables, and only when the refresher is wired.
		$this->joins = $joins;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
	}

	/**
	 * Attaches to the list screen's load hook. Runs at admin_menu:11 so
	 * Menu::add_menus() (priority 10) has already created the page.
	 *
	 * The hook was `'toplevel_page_' . Menu::SLUG`, a hardcoded literal that
	 * was correct for exactly as long as `add_menu_page()` registered this
	 * page: core resolves a top-level page's hook from
	 * `$admin_page_hooks[$slug]`, which that function sets to `'toplevel'`
	 * for the slug it was just called with. Moving the page under the shared
	 * "404ops" parent makes it an ordinary submenu, so core resolves its hook
	 * from the PARENT instead and the literal stops matching. Nothing would
	 * have announced that: `load-{a hook nobody fires}` is silent, and delete,
	 * duplicate and both exports would simply have stopped working while every
	 * page still returned HTTP 200 -- the same shape as the `ImportScreen`
	 * defect `Menu::hook_for()`'s docblock records.
	 *
	 * `Menu::shared_parent_hook()` derives the suffix from the shared parent
	 * slug. Like the old literal and unlike `Menu::hook_for()`, it needs no
	 * state, so this does not depend on `add_menus()` having run first.
	 *
	 * Getting it wrong would bind `load-` (a hook nothing dispatches) and leave
	 * delete, duplicate and both exports dead on a page that still answers
	 * HTTP 200 -- the silent shape this docblock already warns about two
	 * paragraphs up.
	 */
	public function attach(): void {
		add_action( 'load-' . Menu::shared_parent_hook( Menu::SLUG ), array( $this, 'handle' ) );
	}

	public function handle(): void {
		if ( TablesListTable::BULK_MOVE === self::bulk_action() ) {
			$this->handle_folder_move();

			return;
		}

		// Each read below is verified against Support\Nonce::verify_row_action()
		// a few lines down, which itself calls wp_verify_nonce() -- but that call
		// lives in a different class, so phpcs's NonceVerification sniff (a
		// textual, same-file check) cannot see it and flags every access here.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below via Support\Nonce::verify_row_action(), which wraps wp_verify_nonce().
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below via Support\Nonce::verify_row_action(), which wraps wp_verify_nonce().
		$table = isset( $_REQUEST['table'] ) ? absint( wp_unslash( $_REQUEST['table'] ) ) : 0;

		if ( '' === $action || 0 === $table ) {
			return;
		}

		if ( ! in_array( $action, array( 'delete', 'duplicate', 'export', 'sync', 'refresh', 'rebuild_join' ), true ) ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified on the next line via Support\Nonce::verify_row_action(), which wraps wp_verify_nonce().
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';

		if ( ! Nonce::verify_row_action( $action, $table, $nonce ) ) {
			return;
		}

		if ( 'delete' === $action ) {
			$this->handle_delete( $table );

			return;
		}

		if ( 'duplicate' === $action ) {
			$this->handle_duplicate( $table );

			return;
		}

		if ( 'sync' === $action ) {
			$this->handle_sync( $table );

			return;
		}

		if ( 'refresh' === $action ) {
			$this->handle_refresh( $table );

			return;
		}

		if ( 'rebuild_join' === $action ) {
			$this->handle_rebuild_join( $table );

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce for this same request was already verified above via Support\Nonce::verify_row_action(); $format only selects the export file type.
		$format = isset( $_REQUEST['format'] ) ? sanitize_key( wp_unslash( $_REQUEST['format'] ) ) : 'csv';
		$this->handle_export( $table, $format );
	}

	public function handle_delete( int $id ): void {
		// "Table deleted." used to be unconditional. On a failed delete the
		// admin was told it was gone and then looked at a list that still
		// contained it -- which reads as a caching bug and invites a second
		// and third attempt at something that is not going to work.
		$deleted = $this->tables->delete( $id );

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- this is NOT Symfony's redirect(). It is this class's own private helper, which builds an admin URL from a fixed page slug plus the query args passed here; the destination is never caller- or user-supplied. The rule matches on method name alone.
		$this->redirect( array( Notices::ARG => $deleted ? 'deleted' : 'delete_failed' ) );
	}

	public function handle_duplicate( int $id ): void {
		$source = $this->tables->find( $id );

		if ( null === $source ) {
			return;
		}

		$new_id = $this->tables->duplicate(
			$id,
			sprintf(
				/* translators: %s: original table name. */
				__( '%s (copy)', '404ops-data-tables' ),
				$source->name()
			)
		);

		// A failed duplicate answers 0, which is not a table id. Redirecting
		// to `table=0` under a "Table duplicated." notice landed the admin on
		// an editor for a table that does not exist, having been told the
		// copy was made.
		if ( 0 === $new_id ) {
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
			$this->redirect( array( Notices::ARG => 'duplicate_failed' ) );

			return;
		}

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
		$this->redirect(
			array(
				Notices::ARG => 'duplicated',
				'table'      => $new_id,
			)
		);
	}

	/**
	 * Runs one table's sync NOW, through exactly the path cron uses.
	 *
	 * Deliberately the same `SyncRunner::run()` the scheduled job calls, not
	 * a simplified version of it: a "Sync now" that behaves differently from
	 * the nightly run is how a feature passes every hands-on test and fails
	 * every night. It writes the same status, the same log row and the same
	 * `next_sync_at`, so clicking it also RESETS the clock -- which is what an
	 * admin means by "I have just synced it".
	 */
	public function handle_sync( int $id ): void {
		$table = $this->tables->find( $id );

		if ( null === $table || null === $this->runner ) {
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
			$this->redirect( array( Notices::ARG => 'sync_failed' ) );

			return;
		}

		$result = $this->runner->run( $table );

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
		$this->redirect(
			array(
				Notices::ARG => SyncLogRepository::STATUS_OK === $result['status'] ? 'synced' : 'sync_failed',
				'table'      => $id,
			)
		);
	}

	public function handle_export( int $id, string $format ): void {
		$this->exporter->stream( $id, $format );
		exit;
	}

	/**
	 * dt#18 (P02): re-reads a RETAINED source file and replaces the table's
	 * content through the same chunked replace path the import uses.
	 *
	 * Deliberately NOT `SyncRunner::run()`: a refresh is a manual re-read of
	 * a stored copy, not a network sync -- it never moves a schedule and
	 * never fires from cron in this slice. On failure the exception message
	 * travels back the same way `ImportScreen` carries import failures (the
	 * `ops404_error` channel the list screen now renders); the table itself
	 * is guaranteed untouched by `Importer::resync()`.
	 */
	public function handle_refresh( int $id ): void {
		$table = $this->tables->find( $id );

		if ( null === $table || null === $this->refresher || ! FileRefreshService::can_refresh( $table ) ) {
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
			$this->redirect(
				array(
					Notices::ARG => 'refresh_failed',
					'table'      => $id,
				)
			);

			return;
		}

		try {
			$outcome = $this->refresher->refresh( $table );
		} catch ( ImportException $e ) {
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
			$this->redirect(
				array(
					Notices::ARG   => 'refresh_failed',
					'table'        => $id,
					'ops404_error' => rawurlencode( $e->getMessage() ),
				)
			);

			return;
		}

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
		$this->redirect(
			array(
				Notices::ARG      => 'refreshed',
				'table'           => $id,
				'refresh_rows'    => $outcome['rows'],
				'refresh_added'   => $outcome['added'],
				'refresh_removed' => $outcome['removed'],
				'refresh_changed' => $outcome['changed'],
				'refresh_diffed'  => $outcome['diffed'] ? '1' : '0',
			)
		);
	}

	/**
	 * "Rebuild join" (dt#19 P03 join slice): re-derives a JOIN table from its
	 * two input tables through `Join\JoinRefresher` -- the same ownership,
	 * new-batch-then-promote path every refresh uses, so a failure of any
	 * kind leaves the previous result exactly as it was. Manual only.
	 */
	public function handle_rebuild_join( int $id ): void {
		$table = $this->tables->find( $id );

		if ( null === $table || null === $this->joins || Sources::JOIN !== $table->source_type() ) {
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
			$this->redirect( array( Notices::ARG => 'join_rebuild_failed' ) );

			return;
		}

		try {
			$this->joins->rebuild( $table );
		} catch ( JoinException $e ) {
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
			$this->redirect(
				array(
					Notices::ARG   => 'join_rebuild_failed',
					'ops404_error' => rawurlencode( JoinMessages::text( $e ) ),
				)
			);

			return;
		}

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete() above; destination is never caller- or user-supplied.
		$this->redirect( array( Notices::ARG => 'join_rebuilt' ) );
	}

	/**
	 * The list's bulk action, the way `WP_List_Table::current_action()`
	 * resolves it: the top selector, else the bottom one (`action2`). Read
	 * here rather than through a list-table instance because this runs at
	 * `load-*`, before the screen builds one.
	 */
	private static function bulk_action(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only SELECTS the branch; handle_folder_move() checks capability and the bulk nonce before reading anything else.
		// The list's Filter button submits the same form: core ignores the
		// bulk selectors then, and so does this.
		if ( ! empty( $_REQUEST['filter_action'] ) ) {
			return '';
		}
		foreach ( array( 'action', 'action2' ) as $field ) {
			$value = isset( $_REQUEST[ $field ] ) && is_string( $_REQUEST[ $field ] ) ? sanitize_key( wp_unslash( $_REQUEST[ $field ] ) ) : '';
			if ( '' !== $value && '-1' !== $value ) {
				return $value;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return '';
	}

	/**
	 * "Move to folder" (dt#21): puts every checked table into the typed
	 * folder ('' = Unfiled). Capability, then the list's own `bulk-tables`
	 * nonce (minted by `WP_List_Table::display_tablenav()`), then the label
	 * rules in `Table\Folder`. Every refusal is named on the list: an
	 * over-long label, a new folder past the site's bound, or nothing
	 * checked. Returns to the same folder view and search.
	 */
	public function handle_folder_move(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		$nonce = isset( $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( false === wp_verify_nonce( $nonce, 'bulk-tables' ) ) {
			wp_die( esc_html__( 'This form has expired. Reload the tables list and try again.', '404ops-data-tables' ), 403 );
		}

		// Back to the view the admin was on. Both values are re-read through
		// the same parsers the list uses, never echoed raw, and encoded:
		// add_query_arg() does not encode values, and a label or search
		// with `&` or `#` in it would otherwise cut the URL short.
		$back   = array();
		$filter = TablesListTable::current_folder();
		if ( null !== $filter ) {
			$back[ TablesListTable::FOLDER_ARG ] = rawurlencode( Folder::filter_value( $filter ) );
		}
		$search = isset( $_REQUEST['s'] ) && is_string( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		if ( '' !== $search ) {
			$back['s'] = rawurlencode( $search );
		}

		$raw_ids = isset( $_REQUEST[ TablesListTable::IDS_FIELD ] ) && is_array( $_REQUEST[ TablesListTable::IDS_FIELD ] ) ? array_map( 'absint', wp_unslash( $_REQUEST[ TablesListTable::IDS_FIELD ] ) ) : array();
		$ids     = array_values( array_unique( array_filter( $raw_ids ) ) );
		// A page shows twenty rows; more than the repository's own read
		// bound is not a request this screen can make.
		if ( array() === $ids || count( $ids ) > TableRepository::MAX_LIMIT ) {
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete(); destination is never caller- or user-supplied.
			$this->redirect( $back + array( Notices::ARG => 'folder_move_none' ) );

			return;
		}

		$typed  = isset( $_REQUEST[ TablesListTable::MOVE_FIELD ] ) && is_string( $_REQUEST[ TablesListTable::MOVE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ TablesListTable::MOVE_FIELD ] ) ) : '';
		$folder = Folder::normalize( $typed );
		if ( null === $folder ) {
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete(); destination is never caller- or user-supplied.
			$this->redirect( $back + array( Notices::ARG => 'folder_move_invalid' ) );

			return;
		}
		if ( ! Folder::admits( $folder, array_map( 'strval', array_keys( $this->tables->folder_counts() ) ) ) ) {
			// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete(); destination is never caller- or user-supplied.
			$this->redirect( $back + array( Notices::ARG => 'folder_move_limit' ) );

			return;
		}

		$outcome = $this->tables->move_to_folder( $ids, $folder );

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- same private helper as handle_delete(); destination is never caller- or user-supplied.
		$this->redirect(
			$back + array(
				Notices::ARG   => 'folder_moved',
				'moved'        => $outcome['moved'],
				'moved_failed' => $outcome['failed'],
			)
		);
	}

	/**
	 * Deviation from task-6-brief.md's reference body (documented in
	 * task-6-report.md): the pinned body called `wp_safe_redirect(...); exit;`
	 * unconditionally. `wp_safe_redirect()`'s own docblock documents exactly
	 * this conditional form as the way to make a redirect-then-exit path
	 * testable via the `wp_redirect` filter -- and it has to be, because an
	 * unconditional `exit` right after a real `header()` call cannot be
	 * exercised by calling handle() directly in-process without either
	 * killing the whole PHPUnit run or relying on an incidental warning to
	 * abort first. Behaviourally identical on a real request: wp_redirect()
	 * only ever returns false when a filter vetoes it or the location is
	 * empty, neither of which happens outside a test.
	 *
	 * @param array<string,string|int> $args
	 */
	private function redirect( array $args ): void {
		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG, $args ) ) ) {
			exit;
		}
	}
}
