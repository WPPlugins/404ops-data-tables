<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * A spreadsheet reader whose merged ranges can be preserved (dt#23): the
 * `.xlsx`, `.ods` and `.xls` readers. `FileSourceService` plans, fills and
 * stores the merges of any of them through `SheetMerges` without knowing
 * which format it holds -- the seam that keeps the three formats on ONE
 * pipeline instead of three forks of it.
 *
 * THE LAYOUT CONTRACT, identical for every implementation:
 *
 * - `rows` lists the sheet row NUMBER (1-based, in the format's own sheet
 *   coordinates) of every row `rows()` yields, in yield order, and nothing
 *   else -- one entry per yielded row, so a merge can be located in the
 *   stream exactly even though blank rows are never streamed.
 * - `merges` are `array( first_row, first_col, last_row, last_col )`: rows
 *   1-based sheet numbers on the same scale, columns zero-based. A range that
 *   is not a well-formed, forward, multi-cell range is never listed.
 * - `dropped` counts ranges the reader saw but did not list (the
 *   `SheetMerges::MAX_RANGES` bound, or a span the reader could not read);
 *   the planner counts them as refused, so the report says so.
 *
 * A layout that cannot be read at all throws ImportException; the caller
 * then keeps no merges and says so, and the rows import exactly as before.
 *
 * @since 3.27.0
 */
interface SheetLayoutReader {

	/**
	 * @return \Generator<int,string[]>
	 * @throws ImportException When the file cannot be read.
	 */
	public function rows( string $path, int $sheet_index = 0 ): \Generator;

	/**
	 * @return array{rows:list<int>,merges:list<array{0:int,1:int,2:int,3:int}>,dropped:int}
	 * @throws ImportException When the layout cannot be read.
	 */
	public function layout( string $path, int $sheet_index = 0 ): array;
}
