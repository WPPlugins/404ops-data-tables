<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): JoinException builds its own message from a fixed reason code and integer/enum context (never a cell value, a key or any request text) and is escaped at output by Join\JoinMessages consumers; the second constructor argument is a bounded context array, never output.

/**
 * Creates a join table: a NEW, ordinary table (source `join`) whose rows are
 * the materialized result of joining two existing tables by key equality.
 *
 * It rides the standard write path -- `Importer::create_from_rows()` with a
 * mapped ColumnSet, exactly as the database snapshot importer does -- so the
 * result is stored like any table and server mode, saved views, facets,
 * exports, charts, managed views and formulas all work on it unchanged. This
 * class adds no reader and no query path; see docs/table-joins.md for what a
 * join deliberately is not.
 *
 * THE ORDER OF OPERATIONS IS THE SAFETY ARGUMENT:
 *  1. Validate the request against the LIVE tables (JoinValidator).
 *  2. Fingerprint both inputs, index the right side, dry-run the left
 *     (JoinExecution::prepare()): every refusal and cap is decided here,
 *     before a table exists.
 *  3. Create the table and write the rows (a VIRTUAL join, since 3.28.0,
 *     writes none: after the dry run and the re-check of step 4 it creates
 *     the table with its columns and its spec in one insert, and its rows
 *     are computed at view time -- see VirtualJoin). Until step 5 the new table has no
 *     valid `join_spec`, and a join table without one is DARK
 *     (JoinGuard: `broken`), so a half-built join can never be served.
 *  4. Re-read both inputs and prove neither moved since step 2 (a deleted
 *     input, a row hidden mid-build, a refresh: all abort).
 *  5. Only then write the spec with the input fingerprints from step 2. A
 *     failure at 3-5 deletes the table it created: an aborted build leaves
 *     nothing behind.
 *
 * @since 3.14.0
 */
final class JoinBuilder {

	private TableRepository $tables;
	private RowRepository $rows;
	private Importer $importer;

	public function __construct( TableRepository $tables, RowRepository $rows, Importer $importer ) {
		$this->tables   = $tables;
		$this->rows     = $rows;
		$this->importer = $importer;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @param array<mixed> $request See JoinValidator::from_request().
	 * @return array{table_id:int,stats:JoinStats}
	 * @throws JoinException Every refusal or failure; no table remains.
	 */
	public function create( array $request, string $name ): array {
		$find     = $this->finder();
		$resolved = JoinValidator::from_request( $request, $find );
		$spec     = $resolved['spec'];
		$left     = $resolved['left'];
		$right    = $resolved['right'];

		if ( $spec->is_virtual() && ! VirtualJoin::available() ) {
			// Asked at write time, never trusted from the form that offered it.
			throw new JoinException( JoinException::VIRTUAL_UNAVAILABLE );
		}

		$execution = JoinExecution::prepare( $spec, $left, $right, $this->rows );
		$columns   = JoinValidator::result_columns( $spec, $left, $right );
		$ref       = 'join:' . wp_generate_uuid4();
		$order     = self::date_order( $left );

		if ( $spec->is_virtual() ) {
			return $this->create_virtual( $execution, $spec, $columns, self::table_name( $name, $left, $right ), $ref, $order, $find );
		}

		try {
			$created = $this->importer->create_from_rows( $execution->rows( $columns ), self::table_name( $name, $left, $right ), Sources::JOIN, $ref, false, $order, $columns );
		} catch ( \Throwable $error ) {
			$this->discard_unpublished( $ref );
			throw self::as_join_exception( $error );
		}

		$table_id = $created['table_id'];
		try {
			$execution->verify_unchanged( $find );
			$final = $spec->with_inputs( $execution->inputs() )->with_stats( $execution->stats() );
			if ( ! $this->tables->update_join_spec( $table_id, $final ) ) {
				throw new JoinException( JoinException::SAVE_FAILED );
			}
		} catch ( \Throwable $error ) {
			$this->tables->delete( $table_id );
			throw self::as_join_exception( $error );
		}

		return array(
			'table_id' => $table_id,
			'stats'    => $execution->stats(),
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A VIRTUAL join: the dry run decided every refusal and cap; the inputs
	 * are re-proved unchanged; then ONE insert creates the table with its
	 * columns and its complete spec -- there is no row batch to write and
	 * no half-built state to clean up.
	 *
	 * @param callable(int):?TableDef $find
	 * @return array{table_id:int,stats:JoinStats}
	 * @throws JoinException INPUT_CHANGED or SAVE_FAILED.
	 */
	private function create_virtual( JoinExecution $execution, JoinSpec $spec, \Ops404DataTables\Table\ColumnSet $columns, string $name, string $ref, string $order, callable $find ): array {
		$execution->verify_unchanged( $find );
		$final    = $spec->with_inputs( $execution->inputs() )->with_stats( $execution->stats() );
		$table_id = $this->tables->create(
			$name,
			Sources::JOIN,
			$ref,
			$columns,
			array(
				'date_order'      => $order,
				JoinSpec::SETTING => $final->to_array(),
			)
		);
		if ( $table_id < 1 ) {
			throw new JoinException( JoinException::SAVE_FAILED );
		}

		return array(
			'table_id' => $table_id,
			'stats'    => $execution->stats(),
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * @return callable(int):?TableDef
	 */
	private function finder(): callable {
		return function ( int $id ): ?TableDef {
			return $this->tables->find( $id );
		};
	}

	private static function table_name( string $name, TableDef $left, TableDef $right ): string {
		$name = trim( $name );
		if ( '' !== $name ) {
			return mb_substr( $name, 0, 191, 'UTF-8' );
		}

		return mb_substr( sprintf( '%s + %s', $left->name(), $right->name() ), 0, 191, 'UTF-8' );
	}

	private static function date_order( TableDef $table ): string {
		$order = $table->setting( 'date_order' );

		return is_string( $order ) && in_array( $order, array( 'mdy', 'dmy', 'ymd' ), true ) ? $order : 'mdy';
	}

	/**
	 * A create that failed BEFORE promotion leaves a table row with no batch
	 * (create_from_rows() makes the row first). Ours is found by its unique
	 * source token and removed -- never a table that has rows.
	 */
	private function discard_unpublished( string $ref ): void {
		$stray = $this->tables->find_by_source( Sources::JOIN, $ref );
		if ( null !== $stray && $stray->active_batch_id() < 1 ) {
			$this->tables->delete( $stray->id() );
		}
	}

	/**
	 * @throws \Throwable Anything that is not an import or join failure is re-thrown as it is.
	 */
	public static function as_join_exception( \Throwable $error ): JoinException {
		if ( $error instanceof JoinException ) {
			return $error;
		}
		if ( $error instanceof ImportException ) {
			return new JoinException( JoinException::IMPORT_FAILED, array( 'message' => $error->getMessage() ) );
		}

		throw $error;
	}
}
