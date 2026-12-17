<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TypeCaster;

defined( 'ABSPATH' ) || exit;

/**
 * Buffered writer for one import generation.
 *
 * A batch is INVISIBLE to the front end until
 * `TableRepository::set_active_batch()` promotes it, which is a single-column
 * UPDATE. That is how a failing sync leaves the previous data live: the
 * importer simply never reaches the promotion.
 *
 * `BATCH_CLOSED_HOOK` fires from `flush()` so `Pro\ServerSide` can build its
 * sort index for the new batch without this class knowing Pro exists.
 *
 * `written()` counts only CONFIRMED successful inserts, never buffered
 * attempts: a caller passes it straight to `set_active_batch()`'s row_count,
 * and a failed insert counted as written would promote a batch whose
 * row_count overstates what actually landed. `failed()` surfaces the rest.
 *
 * @since 0.1.0
 */
final class BatchWriter {

	public const FLUSH_EVERY = 200;

	private RowRepository $rows;
	private TypeCaster $caster;
	private ColumnSet $columns;
	private int $table_id  = 0;
	private int $batch_id  = 0;
	private int $written   = 0;
	private int $failed    = 0;
	private int $row_index = 0;

	/** @var array<int,array{data:array<string,string>,blob:string,index:int}> */
	private array $buffer = array();

	public function __construct( RowRepository $rows, TypeCaster $caster, ColumnSet $columns ) {
		$this->rows    = $rows;
		$this->caster  = $caster;
		$this->columns = $columns;
	}

	public function open( int $table_id ): int {
		$this->table_id  = $table_id;
		$this->batch_id  = $this->rows->next_batch_id( $table_id );
		$this->written   = 0;
		$this->failed    = 0;
		$this->row_index = 0;
		$this->buffer    = array();

		return $this->batch_id;
	}

	public function batch_id(): int {
		return $this->batch_id;
	}

	/**
	 * @param array<string,string> $data column key => RAW source value
	 */
	public function write( array $data ): void {
		$this->buffer[] = array(
			'data'  => $data,
			'blob'  => self::search_blob( $data, $this->columns, $this->caster ),
			'index' => $this->row_index,
		);

		++$this->row_index;

		if ( count( $this->buffer ) >= self::FLUSH_EVERY ) {
			$this->drain();
		}
	}

	public function flush(): void {
		$this->drain();

		/**
		 * Fires once a batch is fully written, before it is promoted.
		 *
		 * @param int $table_id  Table id.
		 * @param int $batch_id  The batch just written.
		 * @param int $row_count Rows written.
		 */
		do_action( 'ops404_data_tables_batch_closed', $this->table_id, $this->batch_id, $this->written );
	}

	public function written(): int {
		return $this->written;
	}

	/**
	 * Rows buffered via write() whose insert failed. Not counted in
	 * written(), which feeds set_active_batch()'s row_count -- a caller that
	 * ignores this can promote a batch whose row_count overstates what is
	 * actually in it.
	 */
	public function failed(): int {
		return $this->failed;
	}

	private function drain(): void {
		if ( array() === $this->buffer ) {
			return;
		}
		// A reservation failure leaves the complete buffer intact and reaches
		// the caller. It must never turn a temporary busy preview into skipped
		// source rows that an importer could accidentally publish.
		QueryLock::mutate(
			$this->table_id,
			function (): void {
				$this->drain_owned();
			},
			$this->batch_id
		);
	}

	private function drain_owned(): void {
		foreach ( $this->buffer as $entry ) {
			$inserted = $this->rows->insert_row( $this->table_id, $this->batch_id, $entry['index'], $entry['data'], $entry['blob'] );

			if ( 0 === $inserted ) {
				++$this->failed;
				continue;
			}

			++$this->written;
		}

		$this->buffer = array();
	}

	/**
	 * Lowercased DISPLAY text of every VISIBLE column, space-joined. Display
	 * text rather than raw, because a visitor searching "$1,234.50" is
	 * searching what they can see.
	 *
	 * @param array<string,string> $data
	 */
	public static function search_blob( array $data, ColumnSet $columns, TypeCaster $caster ): string {
		$parts = array();

		foreach ( $columns->visible() as $col ) {
			$raw = $data[ $col->key() ] ?? '';
			if ( '' === $raw ) {
				continue;
			}
			$parts[] = $caster->search_text( $col, $raw );
		}

		return implode( ' ', $parts );
	}
}
