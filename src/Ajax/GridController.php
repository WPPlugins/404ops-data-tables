<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Ajax;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\BatchWriter;
use Ops404DataTables\Edit\SourceGate;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\CellRule;
use Ops404DataTables\Table\CellStyle;
use Ops404DataTables\Table\CellStyles;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The manual table builder's AJAX endpoint: add/delete rows, add columns, edit
 * cells inline, find-and-replace.
 *
 * Registered on `wp_ajax_` ONLY -- there is no nopriv variant and there never
 * will be. Nonce first, capability second, on every branch (the order
 * `global-constraints.md` pins for AJAX handlers specifically; the admin
 * load-hook handlers elsewhere in this plugin check capability first, which
 * is that category's own established, reviewed convention -- see
 * `TableEditorSaveHandler`).
 *
 * Every mutating branch bumps the table's revision, because an AI approval
 * token binds to `TableDef::fingerprint()` and a manual edit between propose
 * and approve must invalidate it.
 *
 * @since 0.1.0
 */
final class GridController {

	public const ACTION = 'ops404_dt_grid_save';
	public const NONCE  = 'ops404_dt_grid';

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( TableRepository $tables, RowRepository $rows ) {
		$this->tables = $tables;
		$this->rows   = $rows;
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ), 10 );
	}

	public function handle(): void {
		check_ajax_referer( self::NONCE );

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You do not have permission to edit this table.', '404ops-data-tables' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer() ran above.
		$table_id = isset( $_POST['table'] ) ? absint( wp_unslash( $_POST['table'] ) ) : 0;
		$table    = $this->tables->find( $table_id );

		if ( null === $table ) {
			wp_send_json_error( array( 'message' => esc_html__( 'That table no longer exists.', '404ops-data-tables' ) ), 404 );
		}

		// THE edited-imported-row contract (P02), asked through the one gate
		// the public write surface asks: a table whose source this plugin
		// re-reads refuses local row edits, naming the replacement -- since
		// dt#18's scheduled auto-refresh, that replacement can fire on an
		// hourly cron, and a silently discarded edit is a trap, not a
		// feature.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';

		// dt#29 overlay mode: CELL-level ops (values, and the row-keyed
		// styles and visibility a refresh carries by key) ask the cell gate,
		// which also admits a re-readable table keeping local edits over its
		// source; ROW-level ops (add/delete rows, add columns) keep asking
		// the row gate.
		if ( in_array( $op, array( 'set_cells', 'find_replace', 'set_cell_styles', 'set_row_visibility', 'set_cell_spans' ), true ) ) {
			$source_gate = SourceGate::check_cells( $table );
		} else {
			$source_gate = SourceGate::check( $table );
		}

		if ( is_wp_error( $source_gate ) ) {
			wp_send_json_error( array( 'message' => esc_html( $source_gate->get_error_message() ) ), 403 );
		}

		// Every op now answers whether its writes actually landed, and this
		// response says so. It used to send success unconditionally, which the
		// browser takes at face value: `editor.js` reloads the page on
		// success and does nothing whatsoever on failure. So a dropped write
		// looked EXACTLY like a successful one -- the grid reloaded, the
		// change was not in it, and nothing anywhere said why. A cell edit was
		// worse still: it is fire-and-forget, so the new text stayed visible
		// in the contenteditable cell until the next page load quietly
		// replaced it with the old value.
		switch ( $op ) {
			case 'add_row':
				$written = $this->add_row( $table );
				break;
			case 'add_column':
				$written = $this->add_column( $table );
				break;
			case 'delete_rows':
				$written = $this->delete_rows( $table );
				break;
			case 'set_cells':
				$written = $this->set_cells( $table );
				break;
			case 'set_cell_styles':
				$written = $this->set_cell_styles( $table );
				break;
			case 'set_row_visibility':
				$written = $this->set_row_visibility( $table );
				break;
			case 'find_replace':
				$written = $this->find_replace( $table );
				break;
			case 'set_cell_spans':
				$written = $this->set_cell_spans( $table );
				break;
			default:
				wp_send_json_error( array( 'message' => esc_html__( 'Unknown operation.', '404ops-data-tables' ) ), 400 );
		}

		if ( ! $written ) {
			// 500, not 200-with-a-flag: this is a server-side write that did
			// not happen, and the status code is what makes it visible in a
			// browser console and to anyone watching error rates.
			wp_send_json_error(
				array( 'message' => esc_html__( 'That change could not be saved. The table is unchanged — reload the page and try again.', '404ops-data-tables' ) ),
				500
			);
		}

		$revision = $this->tables->bump_revision( $table->id() );

		wp_send_json_success(
			array(
				'revision'  => $revision,
				'row_count' => $this->rows->count( $table->id(), $table->active_batch_id() ),
			)
		);
	}

	public function add_row( TableDef $table ): bool {
		$data = array();
		foreach ( $table->columns()->keys() as $key ) {
			$data[ $key ] = '';
		}

		// next_row_index(), NOT count(): row_index carries no UNIQUE
		// constraint, and a prior delete makes COUNT(*) fall below
		// MAX(row_index) -- a COUNT-based "next" index collides with a
		// surviving row instead of appending past it. See
		// RowRepository::next_row_index()'s docblock and task-7-report.md's
		// Finding 3. count() below is still correct where it is used: that
		// call is bookkeeping the table's total row COUNT, a different
		// question from "what index does the new row get."
		if ( 0 === $this->rows->insert_row(
			$table->id(),
			$table->active_batch_id(),
			$this->rows->next_row_index( $table->id(), $table->active_batch_id() ),
			$data,
			''
		) ) {
			return false;
		}

		// The row IS added at this point; this call only rewrites the cached
		// row_count. Failing it is worth reporting -- a count that disagrees
		// with the rows underneath it is what makes paging skip a row -- but
		// the caller's "the table is unchanged" wording would be wrong, so
		// the count is recomputed from the rows on every read anyway.
		return $this->tables->set_active_batch(
			$table->id(),
			$table->active_batch_id(),
			$this->rows->count( $table->id(), $table->active_batch_id() )
		);
	}

	public function add_column( TableDef $table ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		$label = '' === $label ? __( 'New column', '404ops-data-tables' ) : $label;

		$key = $this->tables->next_column_key( $table->id() );

		// An empty key means the sequence did not advance, so the next key is
		// unknown. Adding a column under a GUESSED key is how an existing
		// column gets silently replaced -- `ColumnSet::with()` is keyed, so a
		// collision overwrites the definition while every row keeps the old
		// column's values under it. Refusing is the only safe answer; see
		// TableRepository::next_column_key().
		if ( '' === $key ) {
			return false;
		}

		$columns = $table->columns()->with( new ColumnDef( $key, $label ) );

		return $this->tables->update_columns( $table->id(), $columns );
	}

	public function delete_rows( TableDef $table ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$ids = isset( $_POST['rows'] ) && is_array( $_POST['rows'] ) ? array_map( 'absint', wp_unslash( $_POST['rows'] ) ) : array();

		// Nothing asked for is not a failure -- the JS only sends this op with
		// a non-empty selection, so an empty list is a no-op, not an error to
		// put in front of the user.
		if ( array() === $ids ) {
			return true;
		}

		// A row id in this request is not necessarily OWNED by $table --
		// RowRepository::delete_rows() has no table_id predicate of its own
		// (it trusts its caller), so this is the one place that scoping is
		// enforced. Same defense as set_cells() below, against the same
		// threat: a crafted request declaring table=A with a row id that
		// actually belongs to table B must not delete B's row. by_ids()'s own
		// docblock names this exact defense as anticipated; see
		// task-7-report.md's Finding 2.
		$owned_ids = array();
		foreach ( $this->rows->by_ids( $ids ) as $row ) {
			if ( $row['table_id'] === $table->id() ) {
				$owned_ids[] = $row['id'];
			}
		}

		if ( array() === $owned_ids ) {
			return true;
		}

		// delete_rows() answers how many rows went. Fewer than were asked for
		// means some are still there, and the grid is about to reload showing
		// exactly the rows the user just told it to remove.
		if ( count( $owned_ids ) !== $this->rows->delete_rows( $owned_ids ) ) {
			return false;
		}

		// The per-cell style overrides (P01 per-cell slice) of the rows just
		// deleted are pruned with them -- best-effort, and BEFORE the report:
		// a failed prune must not read as "the delete failed" (the rows ARE
		// gone), and an orphaned entry paints nothing anyway. Skipping the
		// write entirely when no column carries any override keeps the
		// ordinary delete path at exactly one settings write no matter what.
		$this->prune_styles( $table, $owned_ids );

		// The hidden-row set (dt#23 / P12) is pruned the same way and for
		// the same reason: a deleted row's id must not linger as a stored
		// fact about a row that no longer exists (and would waste a slot of
		// the bounded set). Best-effort, like the style prune.
		$hidden = $table->hidden_rows();
		if ( ! $hidden->is_empty() ) {
			$this->tables->update_hidden_rows( $table->id(), $hidden->without_rows( $owned_ids ) );
		}

		// And the merged-column entries (dt#23 / P12 slice 2), likewise.
		$spans = $table->cell_spans();
		if ( ! $spans->is_empty() ) {
			$this->tables->update_cell_spans( $table->id(), $spans->without_rows( $owned_ids ) );
		}

		return $this->tables->set_active_batch(
			$table->id(),
			$table->active_batch_id(),
			$this->rows->count( $table->id(), $table->active_batch_id() )
		);
	}

	/**
	 * Drops $row_ids from every column's per-cell style map (P01 per-cell
	 * slice), best-effort: the delete itself has landed either way.
	 *
	 * @param list<int> $row_ids The row ids just deleted, all owned by $table.
	 */
	private function prune_styles( TableDef $table, array $row_ids ): void {
		$columns = $table->columns();
		$changed = false;
		$next    = array();

		foreach ( $columns as $col ) {
			if ( $col->styles()->is_empty() ) {
				continue;
			}

			$pruned = $col->styles()->without_rows( $row_ids );
			if ( $pruned->count() === $col->styles()->count() ) {
				continue;
			}

			$next[]  = $col->with_styles( $pruned );
			$changed = true;
		}

		if ( ! $changed ) {
			return;
		}

		foreach ( $next as $col ) {
			$columns = $columns->with( $col );
		}

		$this->tables->update_columns( $table->id(), $columns );
	}

	/**
	 * Hides or shows rows for VISITORS (dt#23 / P12): `rows[]` are row ids,
	 * `hidden` is 1 to hide and 0 to show. The rows stay in the table, in
	 * this grid and in the admin export -- hiding is a publication decision,
	 * not deletion (`Table\HiddenRows` carries the full contract).
	 *
	 * This op is the authoring boundary for the set, alongside the TablePress
	 * importer: it lives behind the grid's nonce + capability gate, has no
	 * nopriv variant, and no other request path writes the set (the editor
	 * form's ordinary settings save cannot -- `TableRepository` preserves the
	 * stored value across it).
	 *
	 * Scoping defenses, the same as set_cells(): a row id that does not exist
	 * or belongs to another table is SKIPPED, never stored. The bound is
	 * `HiddenRows::MAX`: a request that would pass it REFUSES the whole op
	 * (the grid's visible failure), never truncates, so an admin is never
	 * told a row is hidden when it is not. Re-applying the state a row
	 * already has is a no-op success.
	 */
	public function set_row_visibility( TableDef $table ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$ids = isset( $_POST['rows'] ) && is_array( $_POST['rows'] ) ? array_map( 'absint', wp_unslash( $_POST['rows'] ) ) : array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$hide = isset( $_POST['hidden'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['hidden'] ) );

		$owned = array();
		foreach ( $this->rows->by_ids( array_values( array_filter( $ids ) ) ) as $row ) {
			if ( $row['table_id'] === $table->id() && $row['batch_id'] === $table->active_batch_id() ) {
				$owned[] = $row['id'];
			}
		}

		if ( array() === $owned ) {
			return true;
		}

		$current = $table->hidden_rows();
		$next    = $hide ? $current->with_hidden( $owned ) : $current->with_visible( $owned );

		if ( null === $next ) {
			return false;
		}

		if ( $next->ids() === $current->ids() ) {
			return true;
		}

		return $this->tables->update_hidden_rows( $table->id(), $next );
	}

	public function set_cells( TableDef $table ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified. wp_unslash() here only unslashes the raw array; every leaf value read out of it below is individually sanitized (absint()/sanitize_key()/sanitize_textarea_field()), which phpcs cannot see past this one line.
		$cells = isset( $_POST['cells'] ) && is_array( $_POST['cells'] ) ? wp_unslash( $_POST['cells'] ) : array();

		$columns = $table->columns();
		$caster  = $table->caster();

		// dt#29 overlay mode: every value edit goes through the overlay, so
		// the next refresh re-applies it (or holds it for review) instead of
		// discarding it. Scoping (row owned by this table's live batch,
		// column owned) is re-checked inside the overlay's own lock.
		if ( SourceGate::overlay_mode( $table ) ) {
			$edits = array();
			foreach ( $cells as $cell ) {
				if ( ! is_array( $cell ) ) {
					continue;
				}
				$edits[] = array(
					'row'   => isset( $cell['row'] ) ? absint( $cell['row'] ) : 0,
					'col'   => isset( $cell['col'] ) ? sanitize_key( (string) $cell['col'] ) : '',
					'value' => isset( $cell['value'] ) ? sanitize_textarea_field( (string) $cell['value'] ) : '',
				);
			}

			return $this->overlay_write( $table, $edits );
		}

		// Cells the request named that this table does not own are SKIPPED,
		// not failed. Both `continue`s below are deliberate scoping defenses
		// against a crafted request (see delete_rows()), and answering false
		// would turn a rejected forgery into an error message shown to the
		// legitimate admin whose own edits all landed.
		$stored = true;

		foreach ( $cells as $cell ) {
			if ( ! is_array( $cell ) ) {
				continue;
			}

			$row_id = isset( $cell['row'] ) ? absint( $cell['row'] ) : 0;
			$col    = isset( $cell['col'] ) ? sanitize_key( (string) $cell['col'] ) : '';
			$value  = isset( $cell['value'] ) ? sanitize_textarea_field( (string) $cell['value'] ) : '';

			// A column key the table does not own is never written.
			if ( 0 === $row_id || null === $columns->get( $col ) ) {
				continue;
			}

			$row = $this->rows->find( $row_id );

			if ( null === $row || $row['table_id'] !== $table->id() ) {
				continue;
			}

			$data         = $row['data'];
			$data[ $col ] = $value;

			$stored = $this->rows->update_cell( $row_id, $col, $value, BatchWriter::search_blob( $data, $columns, $caster ) ) && $stored;
		}

		return $stored;
	}

	/**
	 * The per-cell style override write (P01 per-cell slice): the ADMIN's
	 * authoring act for hand-painted cells -- palette presets and bold on
	 * named (row, column) cells, never values, never free colours.
	 *
	 * This op IS the admin-only boundary for the feature: it lives on the
	 * grid's `wp_ajax_` endpoint behind the same nonce + capability gate as
	 * every other op, there is no nopriv variant, and NO other route in the
	 * plugin writes a `styles` map -- the public editing surface parses its
	 * body strictly (`cells` only, whitelisted column keys, row DATA only)
	 * and the editor's own form save carries the stored maps through
	 * verbatim. A visitor has no seam to author a style through, which is
	 * the pinned boundary the integration tier tests.
	 *
	 * Scoping defenses, the same ones set_cells() applies and for the same
	 * reason (a crafted request declaring table=A while naming table B's
	 * row): a row that does not exist or belongs to another table is
	 * SKIPPED, a column key the table does not own is skipped, and an
	 * off-palette style name is skipped -- never stored, so it can never
	 * reach the render seam. Clearing a cell that has no style, or
	 * re-applying the style a cell already has, changes nothing and skips
	 * the config write entirely.
	 *
	 * THE BOUND IS TABLE-WIDE AND ATOMIC: the whole op refuses (500, the
	 * grid's visible failure) when the resulting total across ALL columns
	 * would pass `CellStyles::MAX_PER_TABLE` -- the only write site that
	 * can grow the total is this one, and it is the only place that can
	 * see every column's map at once. Nothing stores on a refusal, so a
	 * bound check can never leave a half-applied batch behind.
	 */
	public function set_cell_styles( TableDef $table ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified. wp_unslash() here only unslashes the raw array; every leaf value read out of it below is individually sanitized (absint()/sanitize_key()/bool cast), which phpcs cannot see past this one line.
		$cells = isset( $_POST['cells'] ) && is_array( $_POST['cells'] ) ? wp_unslash( $_POST['cells'] ) : array();

		$columns = $table->columns();
		$updates = array();
		$changed = false;

		foreach ( $cells as $cell ) {
			if ( ! is_array( $cell ) ) {
				continue;
			}

			$row_id  = isset( $cell['row'] ) ? absint( $cell['row'] ) : 0;
			$col_key = isset( $cell['col'] ) ? sanitize_key( (string) $cell['col'] ) : '';
			$style   = isset( $cell['style'] ) ? sanitize_key( (string) $cell['style'] ) : '';
			$bold    = ! empty( $cell['bold'] );

			// A column key the table does not own is never written.
			if ( 0 === $row_id || null === $columns->get( $col_key ) ) {
				continue;
			}

			// Off-palette names are skipped, never stored nor guessed at.
			if ( '' !== $style && ! in_array( $style, CellRule::STYLES, true ) ) {
				continue;
			}

			$row = $this->rows->find( $row_id );

			if ( null === $row || $row['table_id'] !== $table->id() ) {
				continue;
			}

			// CellStyle::sanitize() answers the override worth storing, or
			// null for the clearing path (no preset, no bold = paint
			// nothing = no entry may exist).
			$override = CellStyle::sanitize( $style, $bold );
			$current  = $columns->get( $col_key )->styles()->get( $row_id );

			if ( self::same_override( $current, $override ) ) {
				continue;
			}

			if ( ! isset( $updates[ $col_key ] ) ) {
				$updates[ $col_key ] = $columns->get( $col_key )->styles();
			}

			$updates[ $col_key ] = $updates[ $col_key ]->with( $row_id, $override );
			$changed             = true;
		}

		// A write that would change nothing is a no-op success, not an
		// error to wave at an admin whose request is already satisfied.
		if ( ! $changed ) {
			return true;
		}

		// The bound check runs on the RAW maps -- the `$updates` entries and
		// the stored maps they will replace -- BEFORE any ColumnDef is
		// built: `with_styles()` round-trips its map through the
		// constructor, whose read cap would silently truncate an
		// over-the-bound map to exactly the bound, and the bound's promise
		// is that it REFUSES, never truncates. Counting the maps
		// themselves is the same total the store would end up with.
		$total = 0;
		foreach ( $columns as $col ) {
			$total += isset( $updates[ $col->key() ] )
				? $updates[ $col->key() ]->count()
				: $col->styles()->count();
		}

		if ( $total > CellStyles::MAX_PER_TABLE ) {
			return false;
		}

		$next = $columns;
		foreach ( $updates as $col_key => $map ) {
			$col = $columns->get( $col_key );

			// Unreachable: $updates' keys are column keys this table owns
			// (checked on the way in). The guard is phpstan's, not logic's.
			if ( null === $col ) {
				continue;
			}

			$next = $next->with( $col->with_styles( $map ) );
		}

		return $this->tables->update_columns( $table->id(), $next );
	}

	/**
	 * Whether two override maps entries are the same override (style AND
	 * bold): the no-op detector that keeps a repeated click from rewriting
	 * the whole config for nothing.
	 *
	 * @param \Ops404DataTables\Table\CellStyle|null $current  The stored override, if any.
	 * @param \Ops404DataTables\Table\CellStyle|null $override The requested override, null = clear.
	 */
	private static function same_override( ?\Ops404DataTables\Table\CellStyle $current, ?\Ops404DataTables\Table\CellStyle $override ): bool {
		if ( null === $current || null === $override ) {
			return null === $current && null === $override;
		}

		return $current->style() === $override->style() && $current->is_bold() === $override->is_bold();
	}

	public function find_replace( TableDef $table ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$find = isset( $_POST['find'] ) ? sanitize_textarea_field( wp_unslash( $_POST['find'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$replace = isset( $_POST['replace'] ) ? sanitize_textarea_field( wp_unslash( $_POST['replace'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$scope = isset( $_POST['column'] ) ? sanitize_key( wp_unslash( $_POST['column'] ) ) : '';

		// Nothing to find is a no-op the JS already guards against, not a
		// failure worth an error notice.
		if ( '' === $find ) {
			return true;
		}

		$columns = $table->columns();
		$caster  = $table->caster();
		$keys    = '' === $scope ? $columns->keys() : array( $scope );
		$stored  = true;

		// dt#29 overlay mode: the replacements are local edits like any
		// other -- recorded in the overlay, all or nothing. The key column
		// is identity and is never rewritten by a find-and-replace.
		if ( SourceGate::overlay_mode( $table ) ) {
			$key_col = \Ops404DataTables\Table\SourceOverlay::from_array( $table->setting( \Ops404DataTables\Table\SourceOverlay::SETTING ) )->key_column();
			$edits   = array();
			foreach ( $this->rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
				foreach ( $keys as $key ) {
					if ( $key === $key_col || null === $columns->get( $key ) || ! isset( $row['data'][ $key ] ) ) {
						continue;
					}
					$next = str_replace( $find, $replace, $row['data'][ $key ] );
					if ( $next !== $row['data'][ $key ] ) {
						$edits[] = array(
							'row'   => (int) $row['id'],
							'col'   => $key,
							'value' => $next,
						);
					}
				}
			}

			return $this->overlay_write( $table, $edits );
		}

		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
			$data    = $row['data'];
			$changed = false;

			foreach ( $keys as $key ) {
				if ( null === $columns->get( $key ) || ! isset( $data[ $key ] ) ) {
					continue;
				}

				$next = str_replace( $find, $replace, $data[ $key ] );

				if ( $next !== $data[ $key ] ) {
					$data[ $key ] = $next;
					$changed      = true;
				}
			}

			if ( $changed ) {
				$blob = BatchWriter::search_blob( $data, $columns, $caster );
				foreach ( $keys as $key ) {
					if ( isset( $data[ $key ] ) ) {
						// Not an early return. A find-and-replace runs over
						// the whole table, and stopping at the first failed
						// row would leave the replacement half-applied with
						// no record of where it stopped. Carry on and report
						// at the end -- a partial result the user is TOLD
						// about is recoverable by running it again.
						$stored = $this->rows->update_cell( $row['id'], $key, $data[ $key ], $blob ) && $stored;
					}
				}
			}
		}

		return $stored;
	}

	/**
	 * Writes value edits through the overlay (dt#29). A NAMED refusal (the
	 * key column, a blank key, the overlay's bound) answers 403 with its own
	 * sentence here -- the generic "could not be saved" is for writes that
	 * failed, not ones that were refused.
	 *
	 * @param list<array{row:int,col:string,value:string}> $edits
	 */
	private function overlay_write( TableDef $table, array $edits ): bool {
		$result = ( new \Ops404DataTables\Edit\OverlayEdits( $this->tables, $this->rows ) )->write( $table, $edits );
		if ( true === $result ) {
			return true;
		}
		if ( 'overlay_failed' === $result->get_error_code() ) {
			return false;
		}

		wp_send_json_error( array( 'message' => esc_html( $result->get_error_message() ) ), 403 );
	}

	/**
	 * Merge or unmerge a rectangular range of cells (dt#29, origin #17 P01 /
	 * #23 P12): the admin's authoring act for the merged-cell map that the
	 * importers alone used to write. `mode` is `merge` or `unmerge`; `rows[]`
	 * are the selected row ids; for a merge, `from`/`to` name the first and
	 * last column (any order) and the selected rows must be CONSECUTIVE in
	 * the table's order.
	 *
	 * The merge is the importers' own shape (`CellSpans::with_merge()`) and
	 * obeys their rules -- bounds, no overlap with an existing merge -- and
	 * the span model's data rule: a merged row cell's value belongs to every
	 * row it covers (the lead column below the lead is FILLED with the lead's
	 * value) and a merged column cell's covered cells are EMPTY. When cells
	 * in the range do not already conform, the merge makes them conform in
	 * the same request -- but only with `discard=1` when that would replace
	 * or clear a non-empty value (the grid asks first; nothing is ever
	 * cleared unasked), and only through the same write path a value edit
	 * takes (the overlay, in overlay mode). Unmerging changes no value.
	 *
	 * Gate: the cell gate (`SourceGate::check_cells()`), asked by handle(),
	 * like every other cell-level op.
	 */
	public function set_cell_spans( TableDef $table ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$ids = isset( $_POST['rows'] ) && is_array( $_POST['rows'] ) ? array_map( 'absint', wp_unslash( $_POST['rows'] ) ) : array();

		$owned = array();
		foreach ( $this->rows->by_ids( array_values( array_filter( $ids ) ) ) as $row ) {
			if ( $row['table_id'] === $table->id() && $row['batch_id'] === $table->active_batch_id() ) {
				$owned[ $row['id'] ] = $row;
			}
		}

		if ( array() === $owned ) {
			return true;
		}

		$spans = $table->cell_spans();

		if ( 'unmerge' === $mode ) {
			$next = $spans->without_merges_touching( array_keys( $owned ) );

			return $next === $spans || $this->tables->update_cell_spans( $table->id(), $next );
		}

		if ( 'merge' !== $mode ) {
			return false;
		}

		$order = $table->columns()->keys();
		$at    = array_flip( $order );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$from_key = isset( $_POST['from'] ) ? sanitize_key( wp_unslash( $_POST['from'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$to_key = isset( $_POST['to'] ) ? sanitize_key( wp_unslash( $_POST['to'] ) ) : $from_key;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified.
		$discard = isset( $_POST['discard'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['discard'] ) );

		if ( ! isset( $at[ $from_key ], $at[ $to_key ] ) ) {
			self::refuse( __( 'Pick the first and last column of the range to merge.', '404ops-data-tables' ) );
		}
		$from = min( $at[ $from_key ], $at[ $to_key ] );
		$to   = max( $at[ $from_key ], $at[ $to_key ] );

		// The selected rows, in the table's order, must be a consecutive run:
		// a merge over rows with an unselected row between them would claim
		// cells nobody picked.
		$run     = array();
		$started = false;
		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
			$id = (int) $row['id'];
			if ( isset( $owned[ $id ] ) ) {
				$started = true;
				$run[]   = $id;
				continue;
			}
			if ( $started && count( $run ) < count( $owned ) ) {
				self::refuse( __( 'The selected rows must sit next to each other in the table: merge one block at a time.', '404ops-data-tables' ) );
			}
			if ( count( $run ) === count( $owned ) ) {
				break;
			}
		}

		$next = $spans->with_merge( $run, $from, $to, $order );
		if ( ! $next instanceof \Ops404DataTables\Table\CellSpans ) {
			$messages = array(
				\Ops404DataTables\Table\CellSpans::MERGE_SINGLE  => __( 'A merge needs at least two cells: select more rows or a wider column range.', '404ops-data-tables' ),
				\Ops404DataTables\Table\CellSpans::MERGE_OVERLAP => __( 'That range overlaps a merge that already exists. Unmerge it first.', '404ops-data-tables' ),
				\Ops404DataTables\Table\CellSpans::MERGE_FULL    => __( 'This table already holds as many merged cells as it can keep.', '404ops-data-tables' ),
			);
			self::refuse(
				$messages[ $next ] ?? sprintf(
					/* translators: 1: widest merge in columns, 2: tallest merge in rows. */
					__( 'A merge can be at most %1$d columns wide and %2$d rows tall.', '404ops-data-tables' ),
					\Ops404DataTables\Table\CellSpans::MAX_WIDTH,
					\Ops404DataTables\Table\CellSpans::MAX_ROWSPAN
				)
			);
		}

		// The span model's data rule: lead column below the lead = the lead's
		// value; every other covered cell empty.
		$lead_key   = $order[ $from ];
		$lead_value = (string) ( $owned[ $run[0] ]['data'][ $lead_key ] ?? '' );
		$changes    = array();
		$lost       = 0;
		foreach ( $run as $index => $row_id ) {
			$data = $owned[ $row_id ]['data'];
			for ( $col = $from; $col <= $to; $col++ ) {
				$key = $order[ $col ];
				if ( 0 === $index && $col === $from ) {
					continue;
				}
				$want = $col === $from ? $lead_value : '';
				$have = (string) ( $data[ $key ] ?? '' );
				if ( $have === $want ) {
					continue;
				}
				if ( '' !== $have ) {
					++$lost;
				}
				$changes[] = array(
					'row'   => $row_id,
					'col'   => $key,
					'value' => $want,
				);
			}
		}

		if ( $lost > 0 && ! $discard ) {
			wp_send_json_error(
				array(
					'message' => esc_html(
						sprintf(
							/* translators: %d: number of cells whose values the merge would replace or clear. */
							_n( 'Merging would replace or clear the value in %d cell under the merge.', 'Merging would replace or clear the values in %d cells under the merge.', $lost, '404ops-data-tables' ),
							$lost
						)
					),
					'confirm' => $lost,
				),
				409
			);
		}

		if ( array() !== $changes ) {
			if ( SourceGate::overlay_mode( $table ) ) {
				if ( ! $this->overlay_write( $table, $changes ) ) {
					return false;
				}
			} else {
				$columns = $table->columns();
				$caster  = $table->caster();
				foreach ( $changes as $change ) {
					$data                    = $owned[ $change['row'] ]['data'];
					$data[ $change['col'] ]  = $change['value'];
					$owned[ $change['row'] ] = array( 'data' => $data ) + $owned[ $change['row'] ];
					if ( ! $this->rows->update_cell( $change['row'], $change['col'], $change['value'], BatchWriter::search_blob( $data, $columns, $caster ) ) ) {
						return false;
					}
				}
			}
		}

		return $this->tables->update_cell_spans( $table->id(), $next );
	}

	/**
	 * A named refusal: 400 with its own sentence.
	 *
	 * @return never
	 */
	private static function refuse( string $message ): void {
		wp_send_json_error( array( 'message' => esc_html( $message ) ), 400 );
	}
}
