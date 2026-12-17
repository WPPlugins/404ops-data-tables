<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Data\BatchWriter;
use Ops404DataTables\Data\QueryLock;
use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Support\Settings;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a row generator into a table, or into a new generation of an existing
 * table.
 *
 * `resync()` writes into a NEW batch and only then promotes it, in one
 * single-column update. Anything that throws before the promotion -- a network
 * drop mid-stream, a malformed row, a fatal in a detector -- leaves the
 * previous batch live and the front end completely unaffected. There is nothing
 * to roll back, because nothing visible ever changed.
 *
 * @since 0.1.0
 */
final class Importer {

	private const SAMPLE_ROWS = 500;

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( TableRepository $tables, RowRepository $rows ) {
		$this->tables = $tables;
		$this->rows   = $rows;
	}

	/**
	 * @param \Generator<int,string[]> $source
	 * @return array{table_id:int,report:Report}
	 */
	public function create_from_rows( \Generator $source, string $name, string $source_type, string $source_ref, bool $first_row_is_header, string $date_order = 'mdy', ?ColumnSet $mapped_columns = null ): array {
		if ( null !== $mapped_columns && ( $first_row_is_header || 0 === $mapped_columns->count() ) ) {
			throw new ImportException( esc_html__( 'Mapped imports require explicit columns and no header row.', '404ops-data-tables' ) );
		}
		$report = new Report();
		$buffer = array();

		foreach ( $source as $row ) {
			$buffer[] = $row;
			if ( count( $buffer ) > self::SAMPLE_ROWS ) {
				// Deviation from the brief (documented in task-4-report.md): breaking a
				// foreach over a Generator skips its own implicit next() call for this
				// iteration, leaving $source's cursor ON this row rather than past it.
				// replay() below would then yield this exact row a second time. Advancing
				// here keeps the cursor in lockstep with $buffer on every exit path.
				$source->next();
				break;
			}
		}

		if ( array() === $buffer && null === $mapped_columns ) {
			throw new ImportException(
				esc_html__( 'The file contained no rows.', '404ops-data-tables' )
			);
		}

		$header  = null !== $mapped_columns ? array() : ( $first_row_is_header ? array_shift( $buffer ) : self::generated_header( count( $buffer[0] ) ) );
		$columns = $mapped_columns ?? self::build_columns( $header, $buffer, 1, $date_order );

		$settings               = Settings::table_defaults();
		$settings['date_order'] = self::majority_date_order( self::date_order_votes( $header, $buffer ), $date_order );

		$table_id = $this->tables->create( $name, $source_type, $source_ref, $columns, $settings );
		$table    = $this->tables->find( $table_id );

		// Deviation from the brief (documented in task-4-report.md): TableRepository::find()
		// is declared ?TableDef, so calling ->caster() on it unguarded is a real PHPStan
		// level 8 error. Unreachable in practice immediately after our own create() -- this
		// is a fail-loud guard against a corrupt/unreachable DB state, not a real code path.
		if ( null === $table ) {
			throw new ImportException(
				esc_html__( 'The table could not be created.', '404ops-data-tables' )
			);
		}

		try {
			QueryLock::run(
				$table_id,
				function () use ( $table_id, $table, $columns, $first_row_is_header, $buffer, $source, $report, $mapped_columns ): void {
					$writer = new BatchWriter( $this->rows, $table->caster(), $columns );
					$batch  = $writer->open( $table_id );
					$line   = $first_row_is_header ? 2 : 1;

					foreach ( $this->replay( $buffer, $source ) as $row ) {
						$this->write_row( $writer, $columns, $row, $line, $report, null !== $mapped_columns );
						++$line;
					}

					$writer->flush();
					self::require_all_writes( $writer );

					// The promotion is what makes the imported rows visible: until it
					// lands the new table's active_batch_id is still 0 and it renders as
					// empty. Reporting "imported 5,000 rows" over a table that shows
					// nothing is the worst of both -- the rows ARE there, addressable by
					// batch, and one retry would promote them. Fail loudly instead.
					if ( ! $this->tables->set_active_batch( $table_id, $batch, $writer->written() ) ) {
						throw new ImportException(
							esc_html__( 'The rows were imported but could not be published to the table. Try the import again.', '404ops-data-tables' )
						);
					}
				}
			);
		} catch ( QueryException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The factory constructs only escaped translated messages and never exposes the original error text.
			throw self::reservation_failure( $error );
		}

		return array(
			'table_id' => $table_id,
			'report'   => $report,
		);
	}

	/**
	 * Replaces a table's dataset with a fresh read of its source.
	 *
	 * `$extended_columns` (P11 added-fields refresh) lets a source adapter
	 * publish a SUPERSET of the live columns: the replacement batch is
	 * written against, and promoted with, the extended set, so the table
	 * grows columns without a re-import. The caller owns proving the
	 * extension honest -- a strict append of genuinely new source fields --
	 * and this method still refuses to publish anything else: inside
	 * ownership the extended set must carry the LIVE columns as an exact
	 * prefix (same keys, labels, types), or the refresh takes the same
	 * lost-race exit a mapped import gets, existing data retained. A
	 * positional resync against silently different columns would paste
	 * values under the wrong headers; the prefix check is what keeps the
	 * extension safe when the table changed between the caller's diff and
	 * this write.
	 *
	 * `$declared` (dt#29) is row-identity state the SOURCE declares by
	 * position -- a workbook's merged ranges, TablePress's merges and hidden
	 * rows -- re-derived against the new batch and published WITH it (see
	 * `SourcePipeline`). Every other source rule (transformations, the
	 * key-based overlay, carried hidden rows/merges/styles) is read from the
	 * table itself inside the ownership window.
	 *
	 * @param \Generator<int,string[]> $source
	 */
	public function resync( TableDef $table, \Generator $source, bool $first_row_is_header, ?ColumnSet $mapped_columns = null, ?\Closure $before_publish = null, ?ColumnSet $extended_columns = null, ?DeclaredRowState $declared = null ): Report {
		if ( null !== $mapped_columns && $first_row_is_header ) {
			throw new ImportException( esc_html__( 'Mapped imports cannot contain a header row.', '404ops-data-tables' ) );
		}
		if ( null !== $extended_columns && ( null !== $mapped_columns || $first_row_is_header ) ) {
			throw new ImportException( esc_html__( 'A column-extended refresh must be a plain source resync.', '404ops-data-tables' ) );
		}
		$lock = new RefreshLock( $table->id() );
		try {
			// One ownership interval covers headers, every buffered write,
			// promotion and purge. A preview can delay the entire refresh but
			// cannot take ownership between chunks and discard source rows.
			return QueryLock::run(
				$table->id(),
				function () use ( $table, $source, $first_row_is_header, $lock, $mapped_columns, $before_publish, $extended_columns, $declared ): Report {
					$current = $this->tables->find( $table->id(), null !== $mapped_columns );
					if ( null === $current || $current->source_type() !== $table->source_type() || $current->source_ref() !== $table->source_ref() ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped; the second argument is an internal integer outcome code.
						throw new ImportException( esc_html__( 'The table or its source changed before this refresh started. Reload the table and try again.', '404ops-data-tables' ), null !== $mapped_columns ? ImportException::REFRESH_LOST : 0 );
					}
					if ( null !== $mapped_columns && ( $current->columns()->fingerprint() !== $mapped_columns->fingerprint() || $current->fingerprint() !== $table->fingerprint() || $current->active_batch_id() !== $table->active_batch_id() || $current->settings() !== $table->settings() || ! self::same_mapped_sync_state( $current, $table ) ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped; the second argument is an internal integer outcome code.
						throw new ImportException( esc_html__( 'The table changed while JSON was being prepared. Reload and retry; existing data was retained.', '404ops-data-tables' ), ImportException::REFRESH_LOST );
					}
					return $this->resync_owned( $current, $source, $first_row_is_header, $lock, null !== $mapped_columns, $before_publish, $extended_columns, $declared );
				}
			);
		} catch ( QueryException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The factory constructs only escaped translated messages and never exposes the original error text.
			throw self::reservation_failure( $error );
		} finally {
			$lock->release();
		}
	}

	/** JSON must not overwrite a schedule/status changed by a reentrant import hook. */
	private static function same_mapped_sync_state( TableDef $current, TableDef $expected ): bool {
		return $current->sync_schedule() === $expected->sync_schedule() && $current->sync_new_cols() === $expected->sync_new_cols()
			&& $current->next_sync_at() === $expected->next_sync_at() && $current->last_sync_at() === $expected->last_sync_at()
			&& $current->last_status() === $expected->last_status() && $current->last_error() === $expected->last_error();
	}

	private static function reservation_failure( QueryException $error ): ImportException {
		if ( 'query_busy' === $error->error_code() ) {
			return new ImportException( esc_html__( 'This table is being queried or updated. No replacement was published. Wait a moment and retry the import.', '404ops-data-tables' ), ImportException::REFRESH_BUSY );
		}
		return new ImportException( esc_html__( 'The import lost its database reservation, so publication could not be confirmed. Reload and check the table before retrying.', '404ops-data-tables' ), ImportException::REFRESH_LOST );
	}

	/**
	 * @param \Generator<int,string[]> $source
	 */
	private function resync_owned( TableDef $table, \Generator $source, bool $first_row_is_header, RefreshLock $lock, bool $strict_rows = false, ?\Closure $before_publish = null, ?ColumnSet $extended_columns = null, ?DeclaredRowState $declared = null ): Report {
		$report   = new Report();
		$columns  = null !== $extended_columns ? $this->require_live_prefix( $table, $extended_columns ) : $table->columns();
		$line     = 1;
		$pipeline = SourcePipeline::for_table( $table, $declared );
		$shape    = null === $pipeline ? null : \Closure::fromCallable( array( $pipeline, 'shape' ) );

		$writer = new BatchWriter( $this->rows, $table->caster(), $columns );
		$batch  = $writer->open( $table->id() );

		$header_seen = false;

		foreach ( $source as $row ) {
			if ( $first_row_is_header && ! $header_seen ) {
				$header_seen = true;
				$columns     = $this->reconcile_columns( $table, $row, $report );
				$writer      = new BatchWriter( $this->rows, $table->caster(), $columns );
				$batch       = $writer->open( $table->id() );
				++$line;
				continue;
			}

			$this->write_row( $writer, $columns, $row, $line, $report, $strict_rows, $shape );
			++$line;
		}

		$writer->flush();
		self::require_all_writes( $writer );
		$lock->assert_owned();

		// dt#29: row-keyed state recomputed against the written batch, and
		// published below in the promotion's own write.
		$settled = null === $pipeline ? array(
			'settings' => array(),
			'columns'  => null,
		) : $pipeline->settle( $this->rows, $batch, $columns, $report );
		if ( $strict_rows ) {
			$current = $this->tables->find( $table->id(), true );
			if ( null === $current || $current->source_type() !== $table->source_type() || $current->source_ref() !== $table->source_ref() || $current->fingerprint() !== $table->fingerprint() || $current->active_batch_id() !== $table->active_batch_id() || $current->settings() !== $table->settings() || ! self::same_mapped_sync_state( $current, $table ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped; the second argument is an internal integer outcome code.
				throw new ImportException( esc_html__( 'The JSON source or table changed before publication. Existing data was retained.', '404ops-data-tables' ), ImportException::REFRESH_LOST );
			}
		}

		// A trusted source adapter revalidates its external authority inside ownership.
		if ( null !== $before_publish ) {
			$before_publish();
		}

		// PROMOTION -- the last thing that happens, and the only thing the
		// front end can see.
		//
		// The purge below deletes the batch that WAS live, and it is safe only
		// because the promotion above moved the table off it. `purge_batch()`
		// cannot check that for itself: it is told which batch is active, and
		// it is told the new one. So a failed promotion previously deleted the
		// rows the table was still pointing at -- taking a working table on
		// live pages down to empty, with the fresh rows sitting right there
		// under a batch id nothing reads. The old batch stays until the swap
		// is real; a superseded batch left behind is only wasted rows, and the
		// next successful resync purges it.
		if ( ! $this->tables->set_active_batch( $table->id(), $batch, $writer->written(), $settled['columns'] ?? $columns, $settled['settings'] ) ) {
			throw new ImportException( esc_html__( 'The rows were re-imported but could not be published. The table still shows its previous data.', '404ops-data-tables' ) );
		}

		$this->rows->purge_batch( $table->id(), $table->active_batch_id(), $batch );

		return $report;
	}

	/**
	 * The ownership-time proof behind `$extended_columns` (see resync()):
	 * the proposed set must carry the LIVE columns as an exact key/label/
	 * type prefix, and must actually add columns. Anything else takes the
	 * mapped refresh's lost-race exit -- the caller's diff is stale, and a
	 * positional rewrite against different columns would corrupt the table.
	 *
	 * @return ColumnSet The validated extended set, for the batch write.
	 */
	private static function require_live_prefix( TableDef $table, ColumnSet $extended_columns ): ColumnSet {
		$live       = $table->columns();
		$live_count = $live->count();

		if ( $extended_columns->count() <= $live_count ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped; the second argument is an internal integer outcome code.
			throw new ImportException( esc_html__( 'The table changed while its refresh was prepared. Reload and retry; existing data was retained.', '404ops-data-tables' ), ImportException::REFRESH_LOST );
		}

		$prefix = array();
		$i      = 0;
		foreach ( $extended_columns as $column ) {
			if ( $i++ >= $live_count ) {
				break;
			}
			$prefix[] = $column;
		}

		if ( ( new ColumnSet( $prefix ) )->fingerprint() !== $live->fingerprint() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped; the second argument is an internal integer outcome code.
			throw new ImportException( esc_html__( 'The table changed while its refresh was prepared. Reload and retry; existing data was retained.', '404ops-data-tables' ), ImportException::REFRESH_LOST );
		}

		return $extended_columns;
	}

	/**
	 * `BatchWriter::written()` (never `failed()`) is what `set_active_batch()`
	 * promotes, precisely so a batch's row_count cannot overstate what
	 * actually landed -- see that method's own docblock. But nobody was
	 * ASKING `failed()` anything: a row that failed its `$wpdb->insert()`
	 * (a deadlock, a truncated connection, a transient DB error) simply
	 * vanished from the imported table, and the batch was promoted anyway,
	 * with zero trace in the `Report` both admin screens build their outcome
	 * message from. `Report`'s own docblock calls an undisclosed cap "how a
	 * user concludes their import was clean when 4,000 rows failed" -- this
	 * was that same failure mode, just from a write error instead of a cap.
	 */
	private static function require_all_writes( BatchWriter $writer ): void {
		if ( $writer->failed() > 0 ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %d: number of source rows that could not be saved. */
						__( '%d row(s) could not be saved. The imported batch was not published; existing data was retained.', '404ops-data-tables' ),
						$writer->failed()
					)
				)
			);
		}
	}

	/**
	 * @param string[]            $header
	 * @param array<int,string[]> $sample_rows
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $date_order is pinned by task-4-brief.md's Produces signature but genuinely unused HERE: build_columns() only emits ColumnDefs, which carry no date_order field. The wiring gap task-4-report.md flagged (2026-07-31 follow-up #2) is now closed, but not through this parameter -- create_from_rows() re-derives the per-column date_order via TypeDetector::detect() itself (see date_order_votes()/majority_date_order() below), because this method's pinned return type has no channel to report a detected order back to its caller without widening a frozen Produces signature.
	public static function build_columns( array $header, array $sample_rows, int $start_seq, string $date_order ): ColumnSet {
		$columns = array();
		$seq     = $start_seq;

		foreach ( $header as $index => $label ) {
			$values = array();
			foreach ( $sample_rows as $row ) {
				$values[] = isset( $row[ $index ] ) ? (string) $row[ $index ] : '';
			}

			$detected  = TypeDetector::detect( $values );
			$col_label = '' === trim( (string) $label ) ? sprintf( 'Column %d', $index + 1 ) : (string) $label;
			$columns[] = new ColumnDef(
				'c' . $seq,
				$col_label,
				$detected['type'],
				$detected['currency']
			);
			++$seq;
		}

		return new ColumnSet( $columns );
	}

	/**
	 * @param string[]      $row
	 * @param \Closure|null $shape dt#29: the refresh's source pipeline
	 *   (`SourcePipeline::shape()`), applied to the keyed cells before the write.
	 */
	private function write_row( BatchWriter $writer, ColumnSet $columns, array $row, int $line, Report $report, bool $strict = false, ?\Closure $shape = null ): void {
		$keys  = $columns->keys();
		$width = count( $keys );
		if ( $strict && count( $row ) !== $width ) {
			throw new ImportException( esc_html__( 'A mapped row no longer matches the table columns. Existing data was retained.', '404ops-data-tables' ) );
		}

		if ( count( $row ) < $width ) {
			$report->add_error(
				$line,
				sprintf(
					/* translators: 1: expected column count, 2: actual column count. */
					esc_html__( 'Row had %2$d values but the table has %1$d columns; missing values were left blank.', '404ops-data-tables' ),
					$width,
					count( $row )
				)
			);
		} elseif ( count( $row ) > $width ) {
			$report->add_error(
				$line,
				sprintf(
					/* translators: 1: expected column count, 2: actual column count. */
					esc_html__( 'Row had %2$d values but the table has %1$d columns; the extra values were dropped.', '404ops-data-tables' ),
					$width,
					count( $row )
				)
			);
		}

		$data = array();
		foreach ( $keys as $index => $key ) {
			$data[ $key ] = isset( $row[ $index ] ) ? (string) $row[ $index ] : '';
		}

		if ( null !== $shape ) {
			$data = $shape( $data );
		}

		$writer->write( $data );
		$report->bump_rows();
	}

	/**
	 * Honours the table's `sync_new_cols` setting, and NOTES whichever branch
	 * it took -- an ignored column that nobody is told about is indistinguishable
	 * from a bug.
	 *
	 * @param string[] $header
	 */
	private function reconcile_columns( TableDef $table, array $header, Report $report ): ColumnSet {
		$columns = $table->columns();
		$known   = $columns->count();

		if ( count( $header ) <= $known ) {
			return $columns;
		}

		$extra = array_slice( $header, $known );

		if ( 'ignore' === $table->sync_new_cols() ) {
			$report->add_note(
				sprintf(
					/* translators: %s: comma-separated column names. */
					esc_html__( 'The source gained new columns (%s). They were ignored because this table\'s "On sync, new columns are" setting is set to Ignored.', '404ops-data-tables' ),
					implode( ', ', $extra )
				)
			);

			return $columns;
		}

		$added = array();

		foreach ( $extra as $label ) {
			$key = $this->tables->next_column_key( $table->id() );

			// An empty key means the sequence did not advance, so the next
			// free key is unknown. `ColumnSet::with()` is KEYED: filing a new
			// column under a guessed key that an existing column already owns
			// replaces that column's definition while every row keeps the old
			// column's values under it. Abort this replacement if any key
			// cannot be reserved; the old columns and active batch stay live.
			if ( '' === $key ) {
				throw new ImportException( esc_html__( 'The source gained new columns, but their identifiers could not be reserved. The refresh was not published; retry the sync.', '404ops-data-tables' ) );
			}

			$added[] = (string) $label;
			$columns = $columns->with( new ColumnDef( $key, (string) $label ) );
		}

		if ( array() === $added ) {
			return $columns;
		}

		// Stage definitions only. set_active_batch() publishes these alongside
		// the complete batch in one checked UPDATE after all writes succeed.
		$report->add_note(
			sprintf(
				/* translators: %s: comma-separated column names. */
				esc_html__( 'The source gained new columns (%s); they are included when this refresh is published.', '404ops-data-tables' ),
				// $added, not $extra: the loop above can stop early, and
				// naming a column that was not actually added is how an admin
				// concludes the feature is broken when it told the truth.
				implode( ', ', $added )
			)
		);

		return $columns;
	}

	/**
	 * Yields the buffered sample rows first, then the remainder of the stream,
	 * so a file larger than the sample is never read twice.
	 *
	 * @param array<int,string[]>      $buffer
	 * @param \Generator<int,string[]> $rest
	 * @return \Generator<int,string[]>
	 */
	private function replay( array $buffer, \Generator $rest ): \Generator {
		foreach ( $buffer as $row ) {
			yield $row;
		}

		while ( $rest->valid() ) {
			yield $rest->current();
			$rest->next();
		}
	}

	/**
	 * @return string[]
	 */
	private static function generated_header( int $width ): array {
		$header = array();
		for ( $i = 1; $i <= $width; $i++ ) {
			$header[] = sprintf( 'Column %d', $i );
		}

		return $header;
	}

	/**
	 * The `date_order` TypeDetector::detect() computed for each column whose
	 * detected type is 'date' -- the raw votes majority_date_order() tallies.
	 *
	 * Recomputes detection independently of build_columns(): that method's
	 * Produces signature is pinned to `(...): ColumnSet`, and ColumnDef
	 * carries no date_order field, so nothing survives that call to report a
	 * detected order back here. TypeDetector::detect() is a pure function of
	 * a column's values, so re-running it over the same $header/$sample_rows
	 * is deterministic and cannot drift from what build_columns() itself saw
	 * -- this is a second PASS over a bounded (<=SAMPLE_ROWS-row) sample, not
	 * a second source of truth.
	 *
	 * @param string[]            $header
	 * @param array<int,string[]> $sample_rows
	 * @return string[]
	 */
	private static function date_order_votes( array $header, array $sample_rows ): array {
		$votes = array();

		foreach ( array_keys( $header ) as $index ) {
			$values = array();
			foreach ( $sample_rows as $row ) {
				$values[] = isset( $row[ $index ] ) ? (string) $row[ $index ] : '';
			}

			$detected = TypeDetector::detect( $values );

			if ( ColumnType::DATE === $detected['type'] ) {
				$votes[] = $detected['date_order'];
			}
		}

		return $votes;
	}

	/**
	 * Majority wins. A tie -- including the zero-votes case, a tie among no
	 * candidates at all -- falls back to the caller's own $fallback: nothing
	 * in a split or silent vote justifies preferring one order over another.
	 *
	 * @param string[] $votes
	 */
	private static function majority_date_order( array $votes, string $fallback ): string {
		if ( array() === $votes ) {
			return $fallback;
		}

		$counts = array_count_values( $votes );
		arsort( $counts );

		$leader   = (string) array_key_first( $counts );
		$leader_n = $counts[ $leader ];

		$contenders = array_filter(
			$counts,
			static function ( int $n ) use ( $leader_n ): bool {
				return $n === $leader_n;
			}
		);

		return 1 === count( $contenders ) ? $leader : $fallback;
	}
}
