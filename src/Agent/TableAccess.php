<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Agent;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Ai\TableAsker;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\Edit\EditPolicy;
use Ops404DataTables\Frontend\ManagedView;
use Ops404DataTables\Join\JoinGuard;
use Ops404DataTables\Join\VirtualJoin;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\TableDef;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * WHO MAY SEE AND CHANGE WHAT, for an AI agent acting through Agent Gate --
 * the one place the agent tools ask, so a read and a write can never
 * disagree about a table.
 *
 * AUTHORITY is the ACTING USER'S, never elevated (Agent Gate runs every
 * handler and `prepare` with the acting user as WordPress's current user,
 * and these checks name the user id explicitly anyway). It is this plugin's
 * own capability model, two levels:
 *
 *  - FULL: the user holds `Admin\Menu::CAPABILITY` -- the capability every
 *    table screen, the admin grid and the authenticated REST surface gate
 *    on (the plugin's "editor capability"). Any table.
 *  - EDITOR: a per-table front-end editor (`Edit\EditPolicy::is_editor()`:
 *    editing enabled on the table, a role in its `edit_roles`, the
 *    front-end edit capability). Only that table, and only when it is not a
 *    PRIVATE table (`ManagedView::applies_stored()`: a private-API mirror, a
 *    separately managed view, a live query-through table) -- the same tables
 *    the public edit surface refuses with `edit_unavailable`. A private
 *    table needs the editor capability.
 *
 * Nobody else is told a table exists: a table the user may not see answers
 * the same 404 as a table that does not exist.
 *
 * WHAT AN AGENT SEES of a table it may read is the VISITOR PROJECTION,
 * whoever the acting user is -- an administrator's agent included, because
 * what the agent reads leaves the site (it is sent to a model):
 *
 *  - VISIBLE COLUMNS ONLY (`columns()`). A hidden column is never returned,
 *    never filterable, never sortable, never described, never writable --
 *    and a hidden column's key answers exactly like an unknown key.
 *  - NO HIDDEN ROW (`TableDef::hidden_rows()`), anywhere: not listed, not
 *    counted (row counts are visible rows), not matched by a filter, not
 *    described, not editable.
 *  - NO DARK TABLE: a join whose inputs' privacy moved, or a site query with
 *    a visible personal column or a stale privacy fingerprint
 *    (`Join\JoinGuard::is_dark()`, which delegates to
 *    `QueryBuilder\QueryGuard`) -- the visitor surfaces' own fail-closed
 *    guard. A personal column in a site query is imported hidden, so the
 *    visible-columns rule already keeps it out of every healthy one.
 *  - NO PERSONAL-BY-CONSTRUCTION SOURCE: WooCommerce orders and customers,
 *    form entries and private-API mirrors (`Ai\TableAsker::refusal()`, the
 *    plugin's existing rule for what never travels to an AI provider). Their
 *    names and columns may be listed; their rows and statistics never.
 *  - NO LIVE TABLE: a live query-through table has no stored rows; the
 *    serving add-on reads it at view time.
 *
 * WHAT AN AGENT MAY WRITE is a subset of what it may read: writable columns
 * are visible columns (a preview quotes the old value, and a dry run hands
 * the preview to the agent), minus the ownership column (handing a row to a
 * visitor is a human's admin-grid act), and for EDITOR authority also
 * limited to the table's own `edit_columns`.
 *
 * @since 3.23.0
 */
final class TableAccess {

	public const FULL   = 'full';
	public const EDITOR = 'editor';

	/**
	 * The acting user's authority over $table, or null for none.
	 *
	 * @return string|null FULL, EDITOR or null.
	 */
	public static function authority( TableDef $table, int $user_id ): ?string {
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( user_can( $user_id, Menu::CAPABILITY ) ) {
			return self::FULL;
		}
		if ( ManagedView::applies_stored( $table ) ) {
			return null;
		}
		$identity = array(
			'kind'  => 'user',
			'value' => (string) $user_id,
		);

		return EditPolicy::is_editor( $table, $identity ) ? self::EDITOR : null;
	}

	/**
	 * The table, when the user may see it at all; the uniform 404 otherwise.
	 *
	 * @return TableDef|WP_Error
	 */
	public static function find( TableRepository $tables, int $table_id, int $user_id ) {
		$table = $table_id > 0 ? $tables->find( $table_id ) : null;
		if ( null === $table || null === self::authority( $table, $user_id ) ) {
			return new WP_Error( 'table_not_found', __( 'No table you may use has that id.', '404ops-data-tables' ), array( 'status' => 404 ) );
		}

		return $table;
	}

	/**
	 * Why this table's rows can never be served to an agent, or null when
	 * they can. A closed reason code plus a sentence.
	 *
	 * @return array{code:string,message:string}|null
	 */
	public static function rows_refusal( TableDef $table ): ?array {
		if ( LiveTables::applies( $table ) || VirtualJoin::applies( $table ) ) {
			return array(
				'code'    => 'live_table',
				'message' => __( 'This table is read live from an external database when it is shown; it has no stored rows an agent can read or change.', '404ops-data-tables' ),
			);
		}
		if ( null !== TableAsker::refusal( $table ) ) {
			return array(
				'code'    => 'personal_source',
				'message' => __( 'This table holds personal or private data by design (orders, customers, form entries or a private API), so its rows are never sent to an AI agent.', '404ops-data-tables' ),
			);
		}
		if ( JoinGuard::is_dark( $table ) ) {
			return array(
				'code'    => 'unavailable',
				'message' => __( 'This table is temporarily unavailable: it copies data whose privacy settings changed since it was built. An administrator must rebuild or refresh it.', '404ops-data-tables' ),
			);
		}

		return null;
	}

	/**
	 * The rows refusal as a WP_Error (403), or null.
	 */
	public static function rows_error( TableDef $table ): ?WP_Error {
		$refusal = self::rows_refusal( $table );

		return null === $refusal ? null : new WP_Error( $refusal['code'], $refusal['message'], array( 'status' => 403 ) );
	}

	/**
	 * The columns an agent may see, keyed by column key, in stored order:
	 * visible columns only.
	 *
	 * @return array<string,ColumnDef>
	 */
	public static function columns( TableDef $table ): array {
		$out = array();
		foreach ( $table->columns()->visible() as $column ) {
			$out[ $column->key() ] = $column;
		}

		return $out;
	}

	/**
	 * The columns an agent may write under $authority, keyed by column key.
	 *
	 * @param string $authority FULL or EDITOR.
	 * @return array<string,ColumnDef>
	 */
	public static function writable( TableDef $table, string $authority ): array {
		$visible = self::columns( $table );
		unset( $visible[ EditPolicy::ownership_column_key( $table ) ] );

		if ( self::FULL === $authority ) {
			return $visible;
		}

		return array_intersect_key( $visible, EditPolicy::writable_columns( $table ) );
	}
}
