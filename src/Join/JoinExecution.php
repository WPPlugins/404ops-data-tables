<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): JoinException builds its own message from a fixed reason code and integer/enum context (never a cell value, a key or any request text) and is escaped at output by Join\JoinMessages consumers; the second constructor argument is a bounded context array, never output.

/**
 * One join run against live tables: prove it, index the right side, dry-run
 * the left, and hand back a row stream for the writer -- with the inputs'
 * fingerprints taken BEFORE the first row is read and re-checked AFTER the
 * last one is written.
 *
 * THE PRIVACY SEAM, IN ONE PLACE. `visible_rows()` is the only way this
 * class reads an input's rows, and it excludes the input's hidden row ids AT
 * THE STREAM (`RowRepository::stream( table, batch, hidden )` adds a
 * `NOT IN` to the query). That is BEFORE any matching: filtering the joined
 * output afterwards would let a hidden RIGHT row make a left row an inner
 * match (and its copied cells would ride out on the surviving row); dropping
 * the hidden row first makes it behave exactly like a key that is not there.
 * A left row whose match was hidden is indistinguishable, in the result and
 * in every count, from one that never had a match. Hidden COLUMNS are
 * handled one layer up (JoinValidator refuses them) and again here by the
 * layout: a column not in the layout is never read out of a row.
 *
 * TWO PASSES, ONE PROOF. The first (in `prepare()`) runs the whole join to a
 * counter: every cap, the right side's uniqueness, and the honest report are
 * decided before any table exists or any batch is written, so a refused join
 * never leaves a table behind. The second (`rows()`) streams the same join
 * into the writer. Between them the inputs could change, which is exactly
 * what `verify_unchanged()` re-reads: any difference in either fingerprint
 * (or a deleted input) aborts the build, and nothing is published.
 *
 * @since 3.14.0
 */
final class JoinExecution {

	private JoinSpec $spec;
	private TableDef $left;
	private RowRepository $rows;
	private JoinIndex $index;
	private JoinStats $stats;
	/** @var array{left:array{data:string,privacy:string},right:array{data:string,privacy:string}} */
	private array $inputs;

	/**
	 * @param array{left:array{data:string,privacy:string},right:array{data:string,privacy:string}} $inputs
	 */
	private function __construct( JoinSpec $spec, TableDef $left, RowRepository $rows, JoinIndex $index, JoinStats $stats, array $inputs ) {
		$this->spec   = $spec;
		$this->left   = $left;
		$this->rows   = $rows;
		$this->index  = $index;
		$this->stats  = $stats;
		$this->inputs = $inputs;
	}

	/**
	 * @throws JoinException Any refusal or cap; nothing has been written.
	 */
	public static function prepare( JoinSpec $spec, TableDef $left, TableDef $right, RowRepository $rows ): self {
		// Fingerprints FIRST: what is fingerprinted is what is read.
		$inputs = JoinFingerprint::inputs( $spec, $left, $right );
		$stats  = new JoinStats();
		$caps   = self::caps( $spec );

		$index = self::index_right( $spec, $right, $rows, $stats, $caps['right'] );
		$run   = new self( $spec, $left, $rows, $index, $stats, $inputs );

		// The dry run: every cap and the whole report, before anything exists.
		$dry = new JoinStats();
		foreach ( $run->stream( $run->layout( null ), $dry, $caps['rows'] ) as $unused ) {
			unset( $unused );
		}
		self::copy_left_stats( $dry, $stats );
		$stats->built_at = time();

		return $run;
	}

	/**
	 * ONE WINDOW of a join computed at read time (a VIRTUAL join, since
	 * 3.28.0): one pass over the inputs -- hidden rows excluded at the
	 * stream, exactly like a build -- keeping only rows [$offset,
	 * $offset + $count) of the result and counting the rest. Every cap
	 * still ABORTS (VirtualJoin's lower ones for a virtual spec): a page is
	 * never cut from a partial result. Values are returned positionally, in
	 * the spec's column order (`c1`..`cN`).
	 *
	 * @return array{total:int,rows:list<list<string>>}
	 * @throws JoinException Any refusal or cap.
	 */
	public static function window( JoinSpec $spec, TableDef $left, TableDef $right, RowRepository $rows, int $offset, int $count ): array {
		$stats = new JoinStats();
		$caps  = self::caps( $spec );
		$index = self::index_right( $spec, $right, $rows, $stats, $caps['right'] );
		$run   = new self( $spec, $left, $rows, $index, $stats, JoinFingerprint::inputs( $spec, $left, $right ) );

		$out      = array();
		$position = 0;
		foreach ( $run->stream( $run->layout( null ), $stats, $caps['rows'] ) as $row ) {
			if ( $position >= $offset && count( $out ) < $count ) {
				$out[] = $row;
			}
			++$position;
		}

		return array(
			'total' => $position,
			'rows'  => $out,
		);
	}

	/**
	 * The caps for this spec: a stored join's, or a virtual join's lower
	 * ones (its work happens on a visitor's request).
	 *
	 * @return array{rows:int,right:int}
	 */
	private static function caps( JoinSpec $spec ): array {
		return $spec->is_virtual()
			? array(
				'rows'  => VirtualJoin::MAX_ROWS,
				'right' => VirtualJoin::MAX_RIGHT_ROWS,
			)
			: array(
				'rows'  => JoinEngine::MAX_OUTPUT_ROWS,
				'right' => JoinEngine::MAX_RIGHT_ROWS,
			);
	}

	/**
	 * The right side's index: its key columns, the right columns the spec
	 * copies, unique unless the spec says `many`, keeping unkeyed rows for
	 * a right/full join.
	 */
	private static function index_right( JoinSpec $spec, TableDef $right, RowRepository $rows, JoinStats $stats, int $max_right ): JoinIndex {
		$right_copy = array();
		foreach ( $spec->columns() as $column ) {
			if ( JoinSpec::SIDE_RIGHT === $column['side'] ) {
				$right_copy[] = $column['key'];
			}
		}

		return JoinEngine::build_index(
			self::visible_rows( $rows, $right ),
			$spec->keys( JoinSpec::SIDE_RIGHT ),
			$spec->families(),
			$right_copy,
			$stats,
			JoinSpec::MANY !== $spec->cardinality(),
			in_array( $spec->type(), array( JoinSpec::RIGHT, JoinSpec::FULL ), true ),
			$max_right
		);
	}

	/**
	 * @param list<array{side:string,src:string|int,out:string}> $layout
	 * @return \Generator<int,list<string>>
	 */
	private function stream( array $layout, JoinStats $stats, int $max_rows ): \Generator {
		yield from JoinEngine::stream( self::visible_rows( $this->rows, $this->left ), $this->index, $this->spec->keys( JoinSpec::SIDE_LEFT ), $this->spec->families(), $this->spec->type(), $layout, $stats, $max_rows );
	}

	private static function copy_left_stats( JoinStats $from, JoinStats $to ): void {
		$to->left_rows       = $from->left_rows;
		$to->out_rows        = $from->out_rows;
		$to->unmatched_left  = $from->unmatched_left;
		$to->blank_left      = $from->blank_left;
		$to->unusable_left   = $from->unusable_left;
		$to->dropped_left    = $from->dropped_left;
		$to->unmatched_right = $from->unmatched_right;
	}

	/**
	 * The ONLY read of an input's rows: every row a visitor may see, and
	 * never a row hidden from visitors.
	 *
	 * @return \Generator<int,array{id:int,row_index:int,edit_revision:int,data:array<string,string>}>
	 */
	private static function visible_rows( RowRepository $rows, TableDef $table ): \Generator {
		return $rows->stream( $table->id(), $table->active_batch_id(), $table->hidden_rows()->ids() );
	}

	public function stats(): JoinStats {
		return $this->stats;
	}

	/** @return array{left:array{data:string,privacy:string},right:array{data:string,privacy:string}} */
	public function inputs(): array {
		return $this->inputs;
	}

	/**
	 * The second pass: positional output rows in the ORDER OF $columns (the
	 * table's live column order, so a table whose columns an administrator
	 * re-ordered still receives each value under its own column).
	 *
	 * @return \Generator<int,list<string>>
	 * @throws JoinException COLUMNS_CHANGED when $columns is not exactly this spec's result columns.
	 */
	public function rows( ColumnSet $columns ): \Generator {
		$layout = $this->layout( $columns );
		$stats  = new JoinStats();

		yield from $this->stream( $layout, $stats, self::caps( $this->spec )['rows'] );

		// The rows just written are what the report says.
		self::copy_left_stats( $stats, $this->stats );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * Re-reads both inputs and proves neither has moved since prepare().
	 *
	 * @param callable(int):?TableDef $find
	 * @throws JoinException INPUT_CHANGED.
	 */
	public function verify_unchanged( callable $find ): void {
		$left  = $find( $this->spec->left_id() );
		$right = $find( $this->spec->right_id() );
		if ( null === $left || null === $right ) {
			throw new JoinException( JoinException::INPUT_CHANGED, array( 'side' => null === $left ? JoinSpec::SIDE_LEFT : JoinSpec::SIDE_RIGHT ) );
		}

		$now = JoinFingerprint::inputs( $this->spec, $left, $right );
		foreach ( array( JoinSpec::SIDE_LEFT, JoinSpec::SIDE_RIGHT ) as $side ) {
			if ( $now[ $side ] !== $this->inputs[ $side ] ) {
				throw new JoinException( JoinException::INPUT_CHANGED, array( 'side' => $side ) );
			}
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @return list<array{side:string,src:string|int,out:string}>
	 * @throws JoinException COLUMNS_CHANGED
	 */
	private function layout( ?ColumnSet $columns ): array {
		$by_out = array();
		$slot   = 0;
		foreach ( $this->spec->columns() as $position => $column ) {
			$out = JoinSpec::output_key( $position );
			if ( JoinSpec::SIDE_LEFT === $column['side'] ) {
				$by_out[ $out ] = array(
					'side' => 'L',
					'src'  => $column['key'],
					'out'  => $out,
				);
				continue;
			}
			$by_out[ $out ] = array(
				'side' => 'R',
				'src'  => $slot++,
				'out'  => $out,
			);
		}

		if ( null === $columns ) {
			return array_values( $by_out );
		}

		$layout = array();
		foreach ( $columns->keys() as $key ) {
			if ( ! isset( $by_out[ $key ] ) ) {
				throw new JoinException( JoinException::COLUMNS_CHANGED );
			}
			$layout[] = $by_out[ $key ];
			unset( $by_out[ $key ] );
		}
		if ( array() !== $by_out ) {
			throw new JoinException( JoinException::COLUMNS_CHANGED );
		}

		return $layout;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
