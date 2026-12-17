<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Table\CellSpans;

defined( 'ABSPATH' ) || exit;

/**
 * Decides, row by row, where a merged-row (`rowspan`) cell may really be
 * drawn (dt#23 / P12 slice 3). Pure: it sees only row ids in RENDERED order
 * and the table's `CellSpans`, and answers per row which cells to stretch
 * and which to leave out.
 *
 * THE ONE RULE: a covered cell is left out of its row only when the row
 * directly above it, in the order actually being rendered, is its lead or a
 * cell already covered by the same lead in the same column. Everything else
 * -- a sort, a filter, a page boundary, a hidden row between them, a detail
 * drawer -- breaks the run, and each row simply draws its own cell, which
 * holds the lead's value because the importer FILLED it (see `CellSpans`).
 * So a merge can never be drawn against the natural order, and a broken merge
 * never shows a blank where a value belongs.
 *
 * A merged BLOCK (dt#23 / P12 slice 4) is the same run with a width: its
 * lead and every covered cell in its lead column carry the block's `c`, and
 * the row's own colspan layout (`Renderer::span_layout()`) stretches each of
 * them. A covered cell continues a run only when its width EQUALS the lead's
 * -- a rowspan may only cover slots its lead's colspan really spans, so a
 * mismatched map can never draw overlapping cells; it un-merges instead.
 *
 * The lead's final `rowspan` is only known once the run has ended, so the
 * lead cell is emitted with a unique token and `resolve()` patches the
 * finished markup: the run's length where it is 2 or more, nothing otherwise.
 *
 * @since 3.11.0
 */
final class RowspanTracker {

	private const TOKEN = 'o4dt-rs-';

	private CellSpans $spans;

	private int $index = -1;

	/** @var array<string,array{lead:int,last:int,count:int,token:string,width:int}> Open runs by column key. */
	private array $chains = array();

	/** @var array<string,int> Final run length by token. */
	private array $counts = array();

	public function __construct( CellSpans $spans ) {
		$this->spans = $spans;
	}

	/** Whether the table has any rowspan entries at all (else this pass is skipped). */
	public function active(): bool {
		return $this->spans->has_rowspans();
	}

	/**
	 * Advances to the next rendered row.
	 *
	 * @return array{lead:array<string,string>,omit:array<string,true>} `lead`: column key => the token the lead cell carries as its rowspan; `omit`: the column keys this row draws no cell for.
	 */
	public function next( int $row_id ): array {
		++$this->index;

		$lead    = array();
		$omit    = array();
		$entries = $this->spans->for_row( $row_id );

		foreach ( $entries as $col => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			if ( isset( $entry['of'] ) ) {
				$chain = $this->chains[ $col ] ?? null;

				if ( null !== $chain && $chain['lead'] === $entry['of'] && $chain['last'] === $this->index - 1 && CellSpans::columns_of( $entry ) === $chain['width'] ) {
					$this->chains[ $col ]['last']    = $this->index;
					$this->chains[ $col ]['count']   = $chain['count'] + 1;
					$this->counts[ $chain['token'] ] = $chain['count'] + 1;
					$omit[ $col ]                    = true;
				}
				continue;
			}

			if ( isset( $entry['r'] ) ) {
				$token                  = self::TOKEN . $row_id . '-' . $col;
				$this->chains[ $col ]   = array(
					'lead'  => $row_id,
					'last'  => $this->index,
					'count' => 1,
					'token' => $token,
					'width' => CellSpans::columns_of( $entry ),
				);
				$this->counts[ $token ] = 1;
				$lead[ $col ]           = $token;
			}
		}

		return array(
			'lead' => $lead,
			'omit' => $omit,
		);
	}

	/**
	 * Ends every open run after the row just produced -- called when that row
	 * carried a detail drawer, whose own `<tr>` a rowspan must never cross.
	 */
	public function end_runs(): void {
		$this->chains = array();
	}

	/**
	 * Patches finished markup: each lead's token becomes its run length, or
	 * disappears (with its attribute) for a run of one.
	 *
	 * @param string $html Markup produced from this tracker's rows.
	 */
	public function resolve( string $html ): string {
		if ( array() === $this->counts ) {
			return $html;
		}

		// ONE pass over the markup, however many leads it holds.
		$patched = preg_replace_callback(
			'/ rowspan="(' . self::TOKEN . '[^"]+)"/',
			function ( array $found ): string {
				$count = $this->counts[ $found[1] ] ?? 1;

				return $count > 1 ? ' rowspan="' . $count . '"' : '';
			},
			$html
		);

		return is_string( $patched ) ? $patched : $html;
	}
}
