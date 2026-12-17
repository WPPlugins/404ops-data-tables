<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

use Ops404DataTables\Frontend\FilterGrammar;
use Ops404DataTables\Frontend\SavedViews;
use Ops404DataTables\Support\Settings;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TableDef;
use Ops404DataTables\Table\TemplatePlan;
use Ops404DataTables\Table\TemplatePlanner;
use Ops404DataTables\Table\TemplateReport;

defined( 'ABSPATH' ) || exit;

/**
 * The ONE place a template is written onto a table.
 *
 * `apply()` is what the "Apply template" POST runs AND what Add New's "Start
 * from a template" runs after `Importer::create_from_rows()` returns its
 * table id. There is deliberately no second path: a "create from template"
 * that had its own copy of the column and settings logic would be a second
 * grammar that drifts, and the import screen would be the last place anyone
 * looked.
 *
 * WHAT IT WRITES, IN ORDER -- mirroring `TableEditorSaveHandler::handle()`:
 * `update_columns()`, then `update_settings()`, then `bump_revision()`. It
 * writes NOTHING else: rows, the active batch, the source bindings, the
 * table's name and slug are never touched (the plan is built by
 * `Table\TemplatePlanner`, which cannot reach them), and
 * `update_settings()` re-reads publication state -- public query, formula
 * configuration, managed view, hidden rows, merged cells -- under its own
 * lock, so a template can neither erase nor forge it.
 *
 * FAILURE IS NAMED. If the columns write fails nothing has changed and the
 * outcome is `failed`. If the columns landed and the settings write then
 * failed the outcome is `partial` -- the admin is told the column half landed
 * and the display-settings half did not, never a blanket success. The
 * revision is bumped whenever ANY write landed, because a stale cache key
 * over a changed table is the only wrong answer there.
 *
 * `capability` and `nonce` are the CALLER's: this class is reached from
 * `Admin\TemplateActions` (which owns both) and `Admin\ImportScreen` (whose
 * own capability and nonce already ran). It never reads a request.
 *
 * SLICE 2: `create_table()` -- an EMPTY table from a template -- is a create
 * followed by this same `apply()`, not a second writer: the new table gets
 * the template's labels and types (and nothing else) at creation, and every
 * piece of presentation arrives through the apply the editor runs.
 *
 * @since 3.14.0
 */
final class TemplateApplier {

	/** How long the per-user apply receipt survives, in seconds. */
	public const RECEIPT_TTL = 900;

	/** The longest table name stored (the `name` column is VARCHAR(191)). */
	public const MAX_TABLE_NAME_CHARS = 191;

	private TableRepository $tables;
	private TemplateRepository $templates;
	private RowRepository $rows;

	public function __construct( TableRepository $tables, TemplateRepository $templates, ?RowRepository $rows = null ) {
		$this->tables    = $tables;
		$this->templates = $templates;
		$this->rows      = $rows ?? new RowRepository();
	}

	public function templates(): TemplateRepository {
		return $this->templates;
	}

	/**
	 * What applying $template_id to $table_id WOULD do. Read-only; the
	 * preview screen's whole data source. NULL when either does not exist.
	 */
	public function preview( int $table_id, int $template_id ): ?TemplatePlan {
		$table    = $this->tables->find( $table_id );
		$template = $this->templates->find( $template_id );

		if ( null === $table || null === $template ) {
			return null;
		}

		return TemplatePlanner::plan( $table->columns(), $table->settings(), $template, self::query_check( $table ) );
	}

	/**
	 * The grammar check `TemplatePlanner` hands each remapped named query to
	 * (dt#29): the editor's OWN save sanitizers -- `FilterGrammar::
	 * sanitize_presets()` for a filter preset, `SavedViews::sanitize_for()`
	 * for a saved view, whose condition sets pass `FilterGrammar::
	 * conditions_node()`, the page route's own validation -- run against the
	 * table as the apply will LEAVE it (its planned columns: a retype or a
	 * visibility change the same apply makes is what the query must suit).
	 *
	 * ATOMIC. Those sanitizers drop an individual bad condition row and keep
	 * the rest; a template query is a named whole, so if the sanitizer kept
	 * fewer conditions, sorts or shown columns than the entry carried, the
	 * entry is refused rather than stored as a different query under the
	 * same name.
	 *
	 * @return callable(ColumnSet,string,array<string,mixed>):?array<string,mixed>
	 */
	public static function query_check( TableDef $table ): callable {
		return static function ( ColumnSet $after, string $kind, array $entry ) use ( $table ): ?array {
			$planned = self::with_columns( $table, $after );

			if ( 'saved_views' === $kind ) {
				return SavedViews::sanitize_one( $planned, $entry );
			}

			$kept = FilterGrammar::sanitize_presets( $planned, array( $entry ) );
			if ( 1 !== count( $kept ) || count( $kept[0]['conditions'] ) !== count( is_array( $entry['conditions'] ?? null ) ? $entry['conditions'] : array() ) ) {
				return null;
			}

			return $kept[0];
		};
	}

	/** $table as it would read with $columns -- the planned columns. */
	private static function with_columns( TableDef $table, ColumnSet $columns ): TableDef {
		return new TableDef(
			$table->id(),
			$table->name(),
			$table->slug(),
			$table->source_type(),
			$table->source_ref(),
			$columns,
			$table->settings(),
			$table->active_batch_id(),
			$table->row_count(),
			$table->revision(),
			$table->sync_schedule(),
			$table->sync_new_cols(),
			$table->next_sync_at(),
			$table->last_sync_at(),
			$table->last_status(),
			$table->last_error(),
			$table->next_col_seq(),
			$table->is_template(),
			$table->folder()
		);
	}

	/**
	 * @return array{status:string,report:?TemplateReport} status is one of
	 *         `applied`, `partial`, `failed`, `missing`. `report` is null only
	 *         for `missing`.
	 */
	public function apply( int $table_id, int $template_id ): array {
		$plan = $this->preview( $table_id, $template_id );

		if ( null === $plan ) {
			return array(
				'status' => 'missing',
				'report' => null,
			);
		}

		if ( ! $this->tables->update_columns( $table_id, $plan->columns() ) ) {
			return array(
				'status' => 'failed',
				'report' => $plan->report(),
			);
		}

		$settings_stored = $this->tables->update_settings( $table_id, $plan->settings() );

		if ( 0 === $this->tables->bump_revision( $table_id ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a stale cache key has no admin surface of its own; the apply itself succeeded and is reported as such.
			error_log( sprintf( '404ops Data Tables: template applied to table %d but its revision could not be bumped; cached output may be stale.', $table_id ) );
		}

		$this->remember_receipt( $table_id, $plan->report() );

		return array(
			'status' => $settings_stored ? 'applied' : 'partial',
			'report' => $plan->report(),
		);
	}

	/**
	 * Creates an EMPTY table from template $template_id (slice 2).
	 *
	 * THE SHAPE. One column per template column, in the template's order,
	 * carrying the template's label, type and currency and NOTHING else;
	 * keys are minted `c1`...`cN` exactly as an import mints them, so
	 * `TableRepository::create()` records `next_col_seq = N + 1` and the next
	 * column added in the editor gets `c{N+1}`. Zero rows, but a real (empty)
	 * batch is made active -- the same promotion an import ends with -- so
	 * the table is an ordinary manual table the Data tab can add rows to,
	 * not a table in the "never imported" state some readers treat as
	 * absent.
	 *
	 * THE LOOK arrives through `apply()`, the editor's own write: labels and
	 * types are identical by construction, so every column matches itself by
	 * name and position alike, and the report still says what (if anything)
	 * was skipped.
	 *
	 * ALL OR NOTHING. A template that vanished, a create or promotion the
	 * database refused, or an apply that wrote nothing each DELETE the fresh
	 * table again -- it holds no rows, so there is nothing to lose -- and the
	 * answer is `failed` (or `missing`) with `table_id` 0. If that clean-up
	 * delete itself fails, the table's id is returned so the admin is sent to
	 * a table that exists rather than told nothing was made. A `partial`
	 * apply (the columns landed, the display settings did not) keeps the
	 * table and says so, exactly as an apply on an existing table does.
	 *
	 * @return array{status:string,table_id:int,report:?TemplateReport} status
	 *         is one of `created`, `partial`, `failed`, `missing`.
	 */
	public function create_table( int $template_id, string $name ): array {
		$template = $this->templates->find( $template_id );

		if ( null === $template ) {
			return array(
				'status'   => 'missing',
				'table_id' => 0,
				'report'   => null,
			);
		}

		$name = trim( $name );
		$name = mb_substr( '' === $name ? $template->name() : $name, 0, self::MAX_TABLE_NAME_CHARS );

		$defs = array();
		foreach ( $template->columns() as $index => $column ) {
			$defs[] = new ColumnDef(
				'c' . ( $index + 1 ),
				is_string( $column['label'] ?? null ) ? $column['label'] : '',
				is_string( $column['type'] ?? null ) ? $column['type'] : 'text',
				is_string( $column['currency'] ?? null ) ? $column['currency'] : 'USD'
			);
		}

		$table_id = $this->tables->create( $name, Sources::MANUAL, '', new ColumnSet( $defs ), Settings::table_defaults() );

		if ( $table_id < 1 ) {
			return array(
				'status'   => 'failed',
				'table_id' => 0,
				'report'   => null,
			);
		}

		if ( ! $this->tables->set_active_batch( $table_id, $this->rows->next_batch_id( $table_id ), 0 ) ) {
			return $this->undo_create( $table_id, 'failed', null );
		}

		$outcome = $this->apply( $table_id, $template_id );

		if ( 'applied' === $outcome['status'] || 'partial' === $outcome['status'] ) {
			return array(
				'status'   => 'applied' === $outcome['status'] ? 'created' : 'partial',
				'table_id' => $table_id,
				'report'   => $outcome['report'],
			);
		}

		return $this->undo_create( $table_id, 'missing' === $outcome['status'] ? 'missing' : 'failed', $outcome['report'] );
	}

	/**
	 * @return array{status:string,table_id:int,report:?TemplateReport}
	 */
	private function undo_create( int $table_id, string $status, ?TemplateReport $report ): array {
		return array(
			'status'   => $status,
			'table_id' => $this->tables->delete( $table_id ) ? 0 : $table_id,
			'report'   => $report,
		);
	}

	/**
	 * Keeps the skip reasons for the editor's one-shot receipt panel. The
	 * redirect carries only two integers (a closed notice, never text); the
	 * reasons -- which name columns -- ride a short-lived transient keyed by
	 * user AND table, so one admin's receipt is never shown to another.
	 */
	private function remember_receipt( int $table_id, TemplateReport $report ): void {
		set_transient( self::receipt_key( $table_id ), $report->skipped_entries(), self::RECEIPT_TTL );
	}

	/**
	 * Reads AND clears the receipt for the current user and $table_id.
	 *
	 * @return list<array{status:string,code:string,subject:string,ordinal:int}>
	 */
	public static function take_receipt( int $table_id ): array {
		$key   = self::receipt_key( $table_id );
		$saved = get_transient( $key );
		delete_transient( $key );

		$out = array();
		if ( is_array( $saved ) ) {
			foreach ( $saved as $entry ) {
				if ( is_array( $entry ) && isset( $entry['code'] ) && is_string( $entry['code'] ) ) {
					$out[] = array(
						'status'  => TemplateReport::SKIPPED,
						'code'    => $entry['code'],
						'subject' => isset( $entry['subject'] ) && is_string( $entry['subject'] ) ? $entry['subject'] : '',
						'ordinal' => isset( $entry['ordinal'] ) && is_int( $entry['ordinal'] ) ? $entry['ordinal'] : -1,
					);
				}
			}
		}

		return $out;
	}

	private static function receipt_key( int $table_id ): string {
		return 'ops404_data_tables_tplr_' . get_current_user_id() . '_' . $table_id;
	}
}
