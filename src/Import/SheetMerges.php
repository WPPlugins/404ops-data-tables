<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Table\CellSpans;

defined( 'ABSPATH' ) || exit;

/**
 * Spreadsheet merged ranges into this plugin's span model (dt#23: "anything
 * lossy left, e.g. XLSX merges"). Format-neutral: `.xlsx` `<mergeCell>`
 * (3.26.0), `.ods` `table:number-columns-spanned` / `number-rows-spanned` and
 * `.xls` BIFF 8 `MERGEDCELLS` all reach this class as the SAME layout shape
 * (`SheetLayoutReader::layout()`), and plan / fill / spans never learn which
 * format the ranges came from.
 *
 * An imported workbook used to flatten every merged range: the lead cell kept
 * its value and the rest of the range arrived blank, with no word said. The
 * span model that TablePress's `#colspan#`/`#rowspan#`/`#span#` import already
 * uses (`Table\CellSpans`, drawn by the renderer) carries the same meaning, so
 * a workbook's merges are mapped onto it with the SAME semantics:
 *
 * - a range one row tall is a COLSPAN: the lead keeps its value, the cells it
 *   covers are empty;
 * - a range one column wide is a ROWSPAN: the covered cells are FILLED with
 *   the lead's value, because it belongs to every row it covers -- merging is
 *   presentation only, so sort, filter, export and per-row search stay exact;
 * - a rectangle is a BLOCK: the lead column is filled like a rowspan, the
 *   block's other columns are empty.
 *
 * LOCATING A RANGE. A merge is written in worksheet coordinates, but the
 * reader's row stream drops blank rows, so the Nth streamed row is not
 * worksheet row N. Each reader's `layout()` lists every streamed row's
 * worksheet number and a range is located by it; a range whose rows are not
 * consecutive in the stream (a blank spacer row inside it) is refused, never
 * shifted. The numbers must rise strictly: a stream whose numbering repeats or
 * runs backwards (a crafted file, or a writer this pipeline has never seen)
 * cannot place any range exactly, so every range in it is refused.
 *
 * WHAT IS REFUSED (counted, and the importer says how many): a range in or
 * across the header row (labels are not spanned), past the table's columns,
 * taller than `CellSpans::MAX_ROWSPAN` or wider than `CellSpans::MAX_WIDTH`,
 * overlapping an earlier range, or past the bound. A refused range imports
 * exactly as before (lead keeps its value, the rest blank).
 *
 * Pure PHP, no WordPress dependency.
 *
 * @since 3.25.0
 */
final class SheetMerges {

	/** The most ranges one import keeps (well inside `CellSpans::MAX`). */
	public const MAX_KEPT = 1500;

	/**
	 * The most ranges a reader's `layout()` lists; what it cuts is counted in
	 * `dropped` (and so refused, and said). One bound for every format, so a
	 * crafted sheet cannot grow memory whichever reader it goes through.
	 */
	public const MAX_RANGES = 2000;

	public static function max_height(): int {
		return CellSpans::MAX_ROWSPAN;
	}

	public static function max_width(): int {
		return CellSpans::MAX_WIDTH;
	}

	/**
	 * @param array{rows:list<int>,merges:list<array{0:int,1:int,2:int,3:int}>,dropped?:int} $layout `SheetLayoutReader::layout()`.
	 * @param bool                                                                          $header Whether the first streamed row is the header.
	 * @param int                                                                           $columns The table's column count.
	 * @return array{merges:list<array{row:int,col:int,h:int,w:int}>,refused:int,streamed:int,header:list<array{col:int,w:int}>}
	 */
	public static function plan( array $layout, bool $header, int $columns ): array {
		$index   = array_flip( $layout['rows'] );
		$merges  = array();
		$refused = (int) ( $layout['dropped'] ?? 0 );
		$taken   = array();
		// dt#29 (origin #23 P12): a range wholly INSIDE the header row is a
		// spanning label over those columns -- kept as a column group (the
		// Display tab's own concept), never a body merge.
		$heads = array();

		// Locating by number is exact only when every number names ONE
		// streamed row and the stream runs in sheet order.
		$previous = 0;
		foreach ( $layout['rows'] as $number ) {
			if ( $number <= $previous ) {
				return array(
					'merges'   => array(),
					'refused'  => $refused + count( $layout['merges'] ),
					'streamed' => count( $layout['rows'] ),
					'header'   => array(),
				);
			}
			$previous = $number;
		}

		foreach ( $layout['merges'] as $range ) {
			list( $first_row, $first_col, $last_row, $last_col ) = $range;
			$height = $last_row - $first_row + 1;
			$width  = $last_col - $first_col + 1;
			$row    = $index[ $first_row ] ?? null;

			if ( $header && 0 === $row && 1 === $height && $width >= 2 && $width <= CellSpans::MAX_WIDTH && $last_col < $columns && count( $heads ) < self::MAX_KEPT ) {
				$heads[] = array(
					'col' => $first_col,
					'w'   => $width,
				);
				continue;
			}

			if ( null === $row || ( $header && 0 === $row ) || $last_col >= $columns || $height > CellSpans::MAX_ROWSPAN || $width > CellSpans::MAX_WIDTH || count( $merges ) >= self::MAX_KEPT ) {
				++$refused;
				continue;
			}

			// Every row of the range must be the next streamed row.
			$contiguous = true;
			for ( $k = 1; $k < $height; $k++ ) {
				if ( ( $layout['rows'][ $row + $k ] ?? null ) !== $first_row + $k ) {
					$contiguous = false;
					break;
				}
			}

			$overlaps = false;
			for ( $r = $row; $contiguous && $r < $row + $height && ! $overlaps; $r++ ) {
				for ( $c = $first_col; $c <= $last_col; $c++ ) {
					if ( isset( $taken[ $r . ':' . $c ] ) ) {
						$overlaps = true;
						break;
					}
				}
			}

			if ( ! $contiguous || $overlaps ) {
				++$refused;
				continue;
			}

			for ( $r = $row; $r < $row + $height; $r++ ) {
				for ( $c = $first_col; $c <= $last_col; $c++ ) {
					$taken[ $r . ':' . $c ] = true;
				}
			}

			$merges[] = array(
				'row' => $row,
				'col' => $first_col,
				'h'   => $height,
				'w'   => $width,
			);
		}

		return array(
			'merges'   => $merges,
			'refused'  => $refused,
			'streamed' => count( $layout['rows'] ),
			'header'   => $heads,
		);
	}

	/**
	 * Header-row merges as column groups (dt#29): each range's lead label
	 * over the columns it spans, in the shape `Table\Structure::
	 * sanitize_groups()` validates (which drops overlaps, past-the-bound
	 * groups and anything that does not resolve). The label is the lead
	 * header cell's text -- the column label the import gave that column.
	 *
	 * @param list<array{col:int,w:int}> $heads `plan()['header']`.
	 * @param array<int,string>          $keys  The table's column keys.
	 * @param array<int,string>          $labels The table's column labels, same order.
	 * @return list<array{label:string,columns:array<string,string>}>
	 */
	public static function header_groups( array $heads, array $keys, array $labels ): array {
		$out = array();
		foreach ( $heads as $head ) {
			$columns = array();
			for ( $c = $head['col']; $c < $head['col'] + $head['w']; $c++ ) {
				if ( isset( $keys[ $c ] ) ) {
					$columns[ $keys[ $c ] ] = '1';
				}
			}
			$out[] = array(
				'label'   => (string) ( $labels[ $head['col'] ] ?? '' ),
				'columns' => $columns,
			);
		}

		return $out;
	}

	/**
	 * Streams the rows with the span rules applied to their VALUES: a covered
	 * cell in a rowspan's / block's lead column takes the lead's value; the
	 * other cells a merge covers are emptied (a workbook hides what sits under
	 * a merge, and so does the renderer).
	 *
	 * @param \Generator<int,string[]>                           $rows   The reader's row stream.
	 * @param list<array{row:int,col:int,h:int,w:int}>           $merges `plan()['merges']`.
	 * @return \Generator<int,string[]>
	 */
	public static function fill( \Generator $rows, array $merges ): \Generator {
		$starts = array();
		foreach ( $merges as $merge ) {
			$starts[ $merge['row'] ][] = $merge;
		}

		$open = array(); // Column => array( value, last row index ), for rows below a lead.
		$mute = array(); // Column => last row index: cells to empty.
		$idx  = 0;

		foreach ( $rows as $row ) {
			$row = array_values( $row );

			foreach ( $open as $col => $state ) {
				if ( $idx > $state[1] ) {
					unset( $open[ $col ] );
					continue;
				}
				$row         = self::pad( $row, $col );
				$row[ $col ] = $state[0];
			}
			foreach ( $mute as $col => $last ) {
				if ( $idx > $last ) {
					unset( $mute[ $col ] );
					continue;
				}
				$row         = self::pad( $row, $col );
				$row[ $col ] = '';
			}

			foreach ( $starts[ $idx ] ?? array() as $merge ) {
				$last = $idx + $merge['h'] - 1;
				if ( $merge['h'] > 1 ) {
					$open[ $merge['col'] ] = array( (string) ( $row[ $merge['col'] ] ?? '' ), $last );
				}
				for ( $c = $merge['col'] + 1; $c < $merge['col'] + $merge['w']; $c++ ) {
					$row        = self::pad( $row, $c );
					$row[ $c ]  = '';
					$mute[ $c ] = max( $mute[ $c ] ?? 0, $last );
				}
			}

			yield $row;
			++$idx;
		}
	}

	/**
	 * The stored span entries, keyed by the written rows' ids. A merge whose
	 * rows were not ALL written (a per-row import error skipped one) is
	 * dropped whole.
	 *
	 * @param list<array{row:int,col:int,h:int,w:int}> $merges
	 * @param array<int,int>                           $ids     Data position => row id.
	 * @param array<int,string>                        $keys    Column index => column key.
	 * @return array<int,array<string,int|array{r?:int,of?:int,c?:int}>>
	 */
	public static function spans( array $merges, bool $header, array $ids, array $keys ): array {
		$spans  = array();
		$offset = $header ? 1 : 0;

		foreach ( $merges as $merge ) {
			$position = $merge['row'] - $offset;
			$key      = $keys[ $merge['col'] ] ?? null;
			$lead     = $ids[ $position ] ?? null;
			if ( null === $key || null === $lead ) {
				continue;
			}

			if ( 1 === $merge['h'] ) {
				$spans[ $lead ][ $key ] = $merge['w'];
				continue;
			}

			$below = array();
			for ( $k = 1; $k < $merge['h']; $k++ ) {
				if ( ! isset( $ids[ $position + $k ] ) ) {
					continue 2;
				}
				$below[] = $ids[ $position + $k ];
			}

			$tail                   = $merge['w'] > 1 ? array( 'c' => $merge['w'] ) : array();
			$spans[ $lead ][ $key ] = array( 'r' => $merge['h'] ) + $tail;
			foreach ( $below as $row_id ) {
				$spans[ $row_id ][ $key ] = array( 'of' => $lead ) + $tail;
			}
		}

		return $spans;
	}

	/**
	 * @param string[] $row
	 * @return string[]
	 */
	private static function pad( array $row, int $col ): array {
		$missing = $col + 1 - count( $row );
		if ( $missing > 0 ) {
			$row = array_merge( $row, array_fill( 0, $missing, '' ) );
		}

		return $row;
	}
}
