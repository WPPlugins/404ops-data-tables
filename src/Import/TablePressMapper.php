<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

use Ops404DataTables\Support\Settings;
use Ops404DataTables\Table\CellSpans;
use Ops404DataTables\Table\PageLength;

defined( 'ABSPATH' ) || exit;

/**
 * Pure translation from one `TablePressSource::load()` snapshot into the
 * shape `Import\TablePressImporter` feeds to the existing `Importer`: a plain
 * row list, a header flag, mapped settings, per-column overrides, and a list
 * of human-readable notes about what did and did not carry across.
 *
 * No WordPress I/O here (`Table\ColumnSet`'s docblock -- this class follows
 * the same rule -- describes why: pure PHP is unit-testable as a bare
 * `PHPUnit\Framework\TestCase`, and every branch below is a business
 * decision worth testing against a literal, not a database read). `__()` is
 * the one WordPress-shaped call this class makes, for translated note text;
 * unit tests stub it via Brain Monkey, matching `Table\ColumnType`'s own
 * precedent.
 *
 * WHY ROWS ARE NEVER SPLIT INTO HEADER/BODY/FOOTER HERE: TablePress stores a
 * table as one rectangular `data` array. `table_head` (default 1) says how
 * many of its LEADING rows are header rows; `table_foot` says how many
 * TRAILING rows are footer rows. This importer's `Importer::create_from_rows()`
 * already peels off exactly the FIRST row as a header when told to
 * ($first_row_is_header) and treats everything else as body, in order --
 * which is already the exact translation this class wants for `table_head`
 * of 0 or 1 (by far the common case): pass the untouched `data` array through
 * unchanged, plus that one boolean. A `table_head` greater than 1 (multiple
 * header rows -- rare, and not a feature this product has an equivalent for:
 * one column label per column, not a header row per column) or ANY
 * `table_foot` above 0 both fall out of the exact same pass-through for free
 * -- their rows are simply never peeled off, so they land in the body in
 * their original position, which is what "imported as an ordinary data row"
 * means. The only extra work this class does for either case is COUNTING
 * them, to put an honest note in front of the person running the import
 * rather than changing behaviour no one asked for.
 *
 * @since 0.1.0
 */
final class TablePressMapper {

	/** DataTables' default visitor length menu, which TablePress keeps (no "All"). */
	public const LENGTH_MENU = array( 10, 25, 50, 100 );

	/**
	 * TablePress's own magic cell values for merged cells --
	 * `classes/class-render.php`'s `$span_trigger` array, verified against
	 * their source, not guessed. A cell holding one of these carries no
	 * content of its own; the visible content lives entirely in the cell it
	 * spans FROM. The marker text itself is never kept: a merge this import
	 * preserves becomes `Table\CellSpans` metadata (with the cell filled or
	 * emptied by the rules in `scrub_cells()`), and one it cannot preserve is
	 * blanked and counted -- never shown to a visitor as literal marker text.
	 */
	private const SPAN_MARKERS = array( '#colspan#', '#rowspan#', '#span#' );

	/**
	 * @param array<string,mixed> $snapshot Shape from TablePressSource::load().
	 * @return array{
	 *     rows: array<int,array<int,string>>,
	 *     first_row_is_header: bool,
	 *     settings: array<string,mixed>,
	 *     column_overrides: array{visible: array<int,bool>, sortable_all_false: bool},
	 *     hidden_rows: list<int>,
	 *     colspans: list<array{position:int,column:int,span:int}>,
	 *     rowspans: list<array{position:int,column:int,rows:int}>,
	 *     covers: list<array{position:int,column:int,of:int}>,
	 *     blocks: list<array{position:int,column:int,rows:int,columns:int}>,
	 *     header_groups: list<array{column:int,span:int,label:string}>,
	 *     notes: string[]
	 * }
	 */
	public static function map( array $snapshot ): array {
		/** @var array<int,array<int,string>> $data */
		$data = $snapshot['data'];
		/** @var array<string,mixed> $options */
		$options = $snapshot['options'];
		/** @var array{rows:array<int,int>, columns:array<int,int>} $visibility */
		$visibility = $snapshot['visibility'];

		$table_head = isset( $options['table_head'] ) ? (int) $options['table_head'] : 1;
		$table_foot = isset( $options['table_foot'] ) ? (int) $options['table_foot'] : 0;

		$first_row_is_header = $table_head >= 1 && array() !== $data;

		$notes = array();

		if ( $table_head > 1 ) {
			$notes[] = sprintf(
				/* translators: %d: number of extra header rows. */
				__( 'This table had %d header row(s) beyond the first; only the first became column labels here, the rest were imported as ordinary data rows.', '404ops-data-tables' ),
				$table_head - 1
			);
		}

		if ( $table_foot > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of footer rows. */
				__( 'This table had %d footer row(s); they were imported as ordinary trailing data rows -- footer styling is not preserved.', '404ops-data-tables' ),
				$table_foot
			);
		}

		$scrubbed   = self::scrub_cells(
			$data,
			$first_row_is_header,
			array(
				'table_head'      => $table_head,
				'table_foot'      => $table_foot,
				'first_column_th' => ! empty( $options['first_column_th'] ),
				'last'            => count( $data ) - 1,
			)
		);
		$rows       = $scrubbed['rows'];
		$span_count = $scrubbed['flattened'];
		$colspans   = $scrubbed['colspans'];
		$rowspans   = $scrubbed['rowspans'];
		$covers     = $scrubbed['covers'];
		$blocks     = $scrubbed['blocks'];
		$refused    = $scrubbed['refused_blocks'];
		$html_count = $scrubbed['html_count'];

		// Merged COLUMNS (`#colspan#`) are preserved (dt#23 / P12 slice 2):
		// the lead cell keeps its value and stretches over the cells beside
		// it. What is still flattened -- and said so -- is everything that
		// crosses ROWS, or has no cell to merge into.
		if ( array() !== $colspans ) {
			$notes[] = sprintf(
				/* translators: %d: number of merged-column cells. */
				_n(
					'%d merged-column cell (colspan) was preserved: it keeps its value and stretches over the cells beside it, which are empty. Sorting, filtering and exports still treat each column separately. Re-importing re-applies TablePress\'s merges.',
					'%d merged-column cells (colspan) were preserved: each keeps its value and stretches over the cells beside it, which are empty. Sorting, filtering and exports still treat each column separately. Re-importing re-applies TablePress\'s merges.',
					count( $colspans ),
					'404ops-data-tables'
				),
				count( $colspans )
			);
		}

		// Merged ROWS (`#rowspan#`, dt#23 / P12 slice 3) are preserved too, as
		// presentation over FILLED data: each covered cell holds the lead's
		// value, so a sort, filter or page boundary that un-merges the run
		// leaves every row showing its own copy.
		if ( array() !== $rowspans ) {
			$notes[] = sprintf(
				/* translators: %d: number of merged-row cells. */
				_n(
					'%d merged-row cell (rowspan) was preserved: it is drawn merged wherever its rows sit together, and each row it covers holds a copy of its value, so sorting, filtering, searching and exports stay exact per row. Re-importing re-applies TablePress\'s merges.',
					'%d merged-row cells (rowspan) were preserved: each is drawn merged wherever its rows sit together, and each row it covers holds a copy of its value, so sorting, filtering, searching and exports stay exact per row. Re-importing re-applies TablePress\'s merges.',
					count( $rowspans ),
					'404ops-data-tables'
				),
				count( $rowspans )
			);
		}

		// Merged BLOCKS (`#span#`, dt#23 / P12 slice 4): a rowspan whose every
		// row is also a colspan. The lead column's covered cells are filled,
		// the block's other cells empty -- the two rules above, composed.
		if ( array() !== $blocks ) {
			$notes[] = sprintf(
				/* translators: %d: number of merged blocks. */
				_n(
					'%d merged block (a cell merged across rows and columns) was preserved: it is drawn as one block wherever its rows sit together; each row it covers holds a copy of its value in the block\'s first column, the block\'s other columns are empty, so sorting, filtering and exports stay exact per row. Where a sort or filter separates its rows, each row shows its own copy stretched across the block\'s columns. Re-importing re-applies TablePress\'s merges.',
					'%d merged blocks (cells merged across rows and columns) were preserved: each is drawn as one block wherever its rows sit together; each row it covers holds a copy of its value in the block\'s first column, the block\'s other columns are empty, so sorting, filtering and exports stay exact per row. Where a sort or filter separates its rows, each row shows its own copy stretched across the block\'s columns. Re-importing re-applies TablePress\'s merges.',
					count( $blocks ),
					'404ops-data-tables'
				),
				count( $blocks )
			);
		}

		if ( $refused > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of merged blocks that were not imported as merges. */
				__( '%d merged block(s) (#span#) were not imported as merges because they are not a clean rectangle: a row or column of the block is missing a merge marker, a marker merges into the block from outside it, it overlaps another merge, or it is past the size limits. TablePress itself draws such a block with cells pushed out of line. Each block\'s top-left cell keeps its value; the cells it would have covered were imported blank. Fix the merge in TablePress and re-import to keep it.', '404ops-data-tables' ),
				$refused
			);
		}

		// dt#29 (origin #23 P12): `#colspan#` chains in the HEADER row are a
		// spanning label over those columns -- kept as column groups (applied
		// on the first import, like every display setting), no longer
		// flattened. TablePress's own rule holds: no column merge into the
		// second column under `first_column_th`.
		$header_groups = $first_row_is_header ? self::header_groups( array_values( (array) $data[0] ), ! empty( $options['first_column_th'] ) ) : array();
		foreach ( $header_groups as $group ) {
			$span_count -= $group['span'] - 1;
		}
		if ( array() !== $header_groups ) {
			$notes[] = sprintf(
				/* translators: %d: number of merged header cells. */
				_n( '%d merged header cell became a column group: its label spans the columns it covered (Display tab, Column groups).', '%d merged header cells became column groups: each label spans the columns it covered (Display tab, Column groups).', count( $header_groups ), '404ops-data-tables' ),
				count( $header_groups )
			);
		}

		if ( $span_count > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of merged cells. */
				__( '%d cell(s) used TablePress merged-cell markup this plugin does not preserve (a #span# outside any merged block, a merge in the header row, a merge with no cell to merge into, a merge TablePress itself ignores at that position, or a merge past the size limits); those cells were imported blank.', '404ops-data-tables' ),
				$span_count
			);
		}

		if ( $html_count > 0 ) {
			$notes[] = sprintf(
				/* translators: %d: number of cells containing HTML markup. */
				__( '%d cell(s) appear to contain HTML markup. Cells here are always displayed as plain text, so that markup will show up as literal text rather than being rendered.', '404ops-data-tables' ),
				$html_count
			);
		}

		// Hidden rows are PRESERVED (dt#23 / P12), no longer flattened to
		// visible: the mapper answers WHICH body rows are hidden, by position,
		// and the importer turns positions into row ids once the rows exist
		// (see `Table\HiddenRows`).
		$hidden_rows = self::hidden_row_positions( $visibility['rows'], $first_row_is_header, count( $data ) );

		if ( array() !== $hidden_rows ) {
			$notes[] = sprintf(
				/* translators: %d: number of hidden rows. */
				_n(
					'%d row was hidden in TablePress. It is kept here as a row hidden from visitors: it stays in the table, the admin grid and the admin export, and no visitor-facing view, search, export or detail page shows it. Re-importing re-applies TablePress\'s hidden rows.',
					'%d rows were hidden in TablePress. They are kept here as rows hidden from visitors: they stay in the table, the admin grid and the admin export, and no visitor-facing view, search, export or detail page shows them. Re-importing re-applies TablePress\'s hidden rows.',
					count( $hidden_rows ),
					'404ops-data-tables'
				),
				count( $hidden_rows )
			);
		}

		$mapped_settings    = self::map_settings( $options );
		$settings           = $mapped_settings['settings'];
		$sortable_all_false = $mapped_settings['sortable_all_false'];
		$notes              = array_merge( $notes, $mapped_settings['notes'] );

		$column_visible = array();
		foreach ( $visibility['columns'] as $index => $flag ) {
			if ( 0 === (int) $flag ) {
				$column_visible[ (int) $index ] = false;
			}
		}

		return array(
			'rows'                => $rows,
			'first_row_is_header' => $first_row_is_header,
			'settings'            => $settings,
			'column_overrides'    => array(
				'visible'            => $column_visible,
				'sortable_all_false' => $sortable_all_false,
			),
			'hidden_rows'         => $hidden_rows,
			'colspans'            => $colspans,
			'rowspans'            => $rowspans,
			'covers'              => $covers,
			'blocks'              => $blocks,
			'header_groups'       => $header_groups,
			'notes'               => $notes,
		);
	}

	/**
	 * The header row's `#colspan#` chains: each real cell followed by one or
	 * more `#colspan#` markers is a group of that many columns, labelled
	 * with the cell's text.
	 *
	 * @param array<int,mixed> $head The raw header row.
	 * @return list<array{column:int,span:int,label:string}>
	 */
	private static function header_groups( array $head, bool $first_column_th ): array {
		$kept    = array();
		$current = null;
		foreach ( $head as $column => $cell ) {
			$cell = is_scalar( $cell ) ? (string) $cell : '';
			if ( '#colspan#' === $cell && null !== $current && ! ( $first_column_th && 1 === $column ) ) {
				++$current['span'];
				continue;
			}
			if ( null !== $current && $current['span'] >= 2 ) {
				$kept[] = $current;
			}
			$current = in_array( $cell, array( '#colspan#', '#rowspan#', '#span#' ), true ) ? null : array(
				'column' => (int) $column,
				'span'   => 1,
				'label'  => $cell,
			);
		}
		if ( null !== $current && $current['span'] >= 2 ) {
			$kept[] = $current;
		}

		return $kept;
	}

	/**
	 * Replaces every exact-match span marker cell and reports which of them
	 * CARRIED A MEANING this import preserves.
	 *
	 * First, every marker is held to the positions TablePress ITSELF accepts
	 * (`allowed()`): a marker TablePress's own renderer would print as an
	 * empty cell is flattened here too, and counted.
	 *
	 * Then merged BLOCKS are found (`find_blocks()`) -- they need lookahead
	 * down and right, so they are resolved before the walk. Then rows are
	 * walked top to bottom, cells left to right, so a marker always finds its
	 * neighbours already resolved:
	 *
	 *  - a cell a preserved block claims: the lead keeps its value, the cells
	 *    below it in the lead's column are FILLED with it (rowspan
	 *    semantics), every other cell of the block is empty (colspan
	 *    semantics); a marker of a REFUSED block is blank.
	 *  - `#colspan#` merges into the cell to its LEFT (a chain extends the same
	 *    lead). In a body row with a real cell to its left it is a preserved
	 *    merged-column span, reported by body position and column index; the
	 *    covered cells stay empty.
	 *  - `#rowspan#` merges into the cell ABOVE. When that cell is a plain lead
	 *    (or already covered by one) in the SAME column, it is a preserved
	 *    merged-row span: the covered cell is FILLED with the lead's value --
	 *    a merged row cell's value belongs to every row it covers -- and both
	 *    the lead (`rowspans`) and each covered cell (`covers`, naming its
	 *    lead's body position) are reported.
	 *
	 * Everything else a marker can mean is flattened (blank) and counted: a
	 * `#span#` outside any block, any marker in the header row (labels cannot
	 * span), a marker whose neighbour is itself a marker or a colspan lead, a
	 * span wider than `CellSpans::MAX_WIDTH` or taller than
	 * `CellSpans::MAX_ROWSPAN`, and anything past the per-table entry bound
	 * `CellSpans::MAX`. Refused blocks are counted apart, as blocks.
	 *
	 * Also counts, in the same pass, cells that look like they hold HTML.
	 *
	 * @param array<int,array<int,string>> $data
	 * @param array{table_head:int,table_foot:int,first_column_th:bool,last:int} $bounds TablePress's own position rules' inputs.
	 * @return array{rows: array<int,array<int,string>>, flattened: int, colspans: list<array{position:int,column:int,span:int}>, rowspans: list<array{position:int,column:int,rows:int}>, covers: list<array{position:int,column:int,of:int}>, blocks: list<array{position:int,column:int,rows:int,columns:int}>, refused_blocks: int, html_count: int}
	 */
	private static function scrub_cells( array $data, bool $first_row_is_header, array $bounds ): array {
		$flattened  = 0;
		$html_count = 0;
		$colspans   = array();
		$out        = array();
		$start      = $first_row_is_header ? 1 : 0;
		$grid       = array_map( 'array_values', array_values( $data ) );

		$found   = self::find_blocks( $grid, $start, $bounds );
		$claimed = $found['claimed'];
		$entries = $found['entries'];

		/** @var array<int,array<int,int>> $owner Row => column => owning lead's row, for plain and rowspan-covered body cells (the lead's column is the cell's own). */
		$owner = array();
		/** @var array<int,array<int,int>> $wide Row => column => colspan of a merged-column lead. */
		$wide = array();
		/** @var array<string,int> $tall "row:column" => rows a lead covers so far. */
		$tall = array();
		/** @var list<array{position:int,column:int,of:int}> $covers */
		$covers = array();

		foreach ( $grid as $index => $row ) {
			$scrubbed = array();
			$in_body  = $index >= $start;
			$lead     = null;
			$leads    = array();

			foreach ( $row as $column => $cell ) {
				$role = $claimed[ $index ][ $column ] ?? null;

				if ( null !== $role ) {
					// A block's cell. None of them is a neighbour a later
					// `#colspan#`/`#rowspan#` may merge into: a block is closed.
					$lead = null;

					if ( 'lead' === $role[0] ) {
						if ( 1 === preg_match( '/<[a-zA-Z][^>]*>/', $cell ) ) {
							++$html_count;
						}
						$scrubbed[] = $cell;
					} elseif ( 'fill' === $role[0] ) {
						// FILLED with the lead's value, like any rowspan cover.
						$scrubbed[] = $out[ $role[1] ][ $column ] ?? '';
					} else {
						$scrubbed[] = '';
					}
					continue;
				}

				if ( in_array( $cell, self::SPAN_MARKERS, true ) ) {
					if ( $in_body && self::allowed( $cell, $index, $column, $bounds ) ) {
						if ( '#colspan#' === $cell && null !== $lead && $leads[ $lead ] < CellSpans::MAX_WIDTH ) {
							$scrubbed[] = '';
							++$leads[ $lead ];
							continue;
						}

						if ( '#rowspan#' === $cell && $index - 1 >= $start ) {
							$above = $owner[ $index - 1 ][ $column ] ?? null;
							$key   = null === $above ? '' : $above . ':' . $column;
							$first = '' !== $key && ! isset( $tall[ $key ] );
							$need  = $first ? 2 : 1;

							if ( null !== $above
								&& 1 === ( $wide[ $above ][ $column ] ?? 1 )
								&& ( $tall[ $key ] ?? 1 ) < CellSpans::MAX_ROWSPAN
								&& $entries + $need <= CellSpans::MAX ) {
								$entries                   += $need;
								$tall[ $key ]               = ( $tall[ $key ] ?? 1 ) + 1;
								$owner[ $index ][ $column ] = $above;
								$covers[]                   = array(
									'position' => $index - $start,
									'column'   => $column,
									'of'       => $above - $start,
								);
								// FILLED with the lead's value, not left empty.
								$scrubbed[] = $out[ $above ][ $column ] ?? '';
								// The filled cell is not a colspan lead's left neighbour.
								$lead = null;
								continue;
							}
						}
					}

					$scrubbed[] = '';
					++$flattened;
					// A flattened marker is a cell with nothing to merge into,
					// so a colspan right after it has no lead either.
					$lead = null;
					continue;
				}

				if ( 1 === preg_match( '/<[a-zA-Z][^>]*>/', $cell ) ) {
					++$html_count;
				}

				$scrubbed[]       = $cell;
				$lead             = $column;
				$leads[ $column ] = 1;

				if ( $in_body ) {
					$owner[ $index ][ $column ] = $index;
				}
			}

			if ( $in_body ) {
				foreach ( $leads as $column => $span ) {
					if ( $span < 2 ) {
						continue;
					}

					if ( $entries >= CellSpans::MAX ) {
						// Past the bound: reported as flattened, never pretended merged.
						$flattened += $span - 1;
						continue;
					}

					++$entries;
					$wide[ $index ][ $column ] = $span;
					$colspans[]                = array(
						'position' => $index - $start,
						'column'   => $column,
						'span'     => $span,
					);
				}
			}

			$out[] = $scrubbed;
		}

		$rowspans = array();
		foreach ( $tall as $key => $rows ) {
			[ $lead_row, $lead_column ] = array_map( 'intval', explode( ':', $key ) );
			$rowspans[]                 = array(
				'position' => $lead_row - $start,
				'column'   => $lead_column,
				'rows'     => $rows,
			);
		}

		$blocks = array();
		foreach ( $found['blocks'] as $block ) {
			$blocks[] = array(
				'position' => $block['row'] - $start,
				'column'   => $block['column'],
				'rows'     => $block['rows'],
				'columns'  => $block['columns'],
			);
		}

		return array(
			'rows'           => $out,
			'flattened'      => $flattened,
			'colspans'       => $colspans,
			'rowspans'       => $rowspans,
			'covers'         => $covers,
			'blocks'         => $blocks,
			'refused_blocks' => $found['refused'],
			'html_count'     => $html_count,
		);
	}

	/**
	 * Finds TablePress's merged BLOCKS (dt#23 / P12 slice 4) in the body.
	 *
	 * WHAT TABLEPRESS MEANS BY A BLOCK -- `classes/class-render.php`,
	 * `_render_row()`, read from the wordpress.org source (3.4): cells render
	 * bottom-up and right-to-left against two counters, `rowspan[column]`
	 * (bumped by `#rowspan#`) and `colspan[row]` (bumped by `#colspan#`);
	 * `#span#` bumps NEITHER, it is simply skipped; and the next real cell
	 * takes both counters. So a block of W columns by H rows is exactly:
	 *
	 *     Lead       #colspan#  #colspan#
	 *     #rowspan#  #span#     #span#
	 *
	 * -- the width is the `#colspan#` chain right of the lead, the height the
	 * `#rowspan#` chain below it, and every other cell of that rectangle is
	 * `#span#`. TablePress renders it as ONE cell with `colspan="W"
	 * rowspan="H"` holding the lead's content.
	 *
	 * WHAT IS REFUSED (flattened, counted, named in a note -- never clamped):
	 * a rectangle that is not exactly that shape. TablePress validates
	 * nothing, so for a ragged block (a `#span#` missing, a real cell inside,
	 * a `#colspan#` right of a lower row or a `#rowspan#` under a lower
	 * column that its counters silently absorb) or an overlapping one it
	 * prints a stretched lead AND the cells the lead claims to cover: the row
	 * overflows and the columns fall out of line. There is no well-defined
	 * meaning to preserve, so a refused block keeps only its lead's value;
	 * its markers are blank. A block past `CellSpans::MAX_WIDTH`,
	 * `CellSpans::MAX_ROWSPAN` or the entry bound is refused whole too:
	 * clamping would leave the rest of the rectangle as a second, unrelated
	 * shape.
	 *
	 * Markers TablePress itself ignores at their position (`allowed()`) never
	 * start or extend a block, so a block against the header, the footer or a
	 * first-column header is cut exactly where TablePress cuts it.
	 *
	 * @param list<list<string>> $grid
	 * @param array{table_head:int,table_foot:int,first_column_th:bool,last:int} $bounds
	 * @return array{blocks:list<array{row:int,column:int,rows:int,columns:int}>, claimed:array<int,array<int,array{0:string,1:int}>>, refused:int, entries:int}
	 */
	private static function find_blocks( array $grid, int $start, array $bounds ): array {
		$blocks  = array();
		$claimed = array();
		$refused = 0;
		$entries = 0;
		$marker  = static fn ( int $row, int $column ): ?string => $grid[ $row ][ $column ] ?? null;

		foreach ( $grid as $row => $cells ) {
			if ( $row < $start ) {
				continue;
			}

			foreach ( $cells as $column => $cell ) {
				if ( isset( $claimed[ $row ][ $column ] ) || in_array( $cell, self::SPAN_MARKERS, true ) ) {
					continue;
				}

				// A block's lead: a real cell with `#colspan#` to its right,
				// `#rowspan#` below and `#span#` diagonally -- each where
				// TablePress honours it.
				if ( '#colspan#' !== $marker( $row, $column + 1 ) || ! self::allowed( '#colspan#', $row, $column + 1, $bounds )
					|| '#rowspan#' !== $marker( $row + 1, $column ) || ! self::allowed( '#rowspan#', $row + 1, $column, $bounds )
					|| '#span#' !== $marker( $row + 1, $column + 1 ) ) {
					continue;
				}

				$width = 2;
				while ( '#colspan#' === $marker( $row, $column + $width ) && self::allowed( '#colspan#', $row, $column + $width, $bounds ) ) {
					++$width;
				}
				$height = 2;
				while ( '#rowspan#' === $marker( $row + $height, $column ) && self::allowed( '#rowspan#', $row + $height, $column, $bounds ) ) {
					++$height;
				}

				$clean = $width <= CellSpans::MAX_WIDTH && $height <= CellSpans::MAX_ROWSPAN && $entries + $height <= CellSpans::MAX;

				for ( $r = $row; $clean && $r < $row + $height; ++$r ) {
					for ( $c = $column; $c < $column + $width; ++$c ) {
						if ( $r === $row && $c === $column ) {
							continue;
						}
						$expect = $r === $row ? '#colspan#' : ( $c === $column ? '#rowspan#' : '#span#' );
						// Overlap: a cell another block already claimed.
						if ( isset( $claimed[ $r ][ $c ] ) || $expect !== $marker( $r, $c ) || ! self::allowed( $expect, $r, $c, $bounds ) ) {
							$clean = false;
							break 2;
						}
					}
				}

				// Ragged edges: a marker TablePress's counters would silently
				// absorb into this block -- a `#colspan#` right of a lower row,
				// a `#rowspan#` under a column other than the lead's.
				for ( $r = $row + 1; $clean && $r < $row + $height; ++$r ) {
					if ( '#colspan#' === $marker( $r, $column + $width ) ) {
						$clean = false;
					}
				}
				for ( $c = $column + 1; $clean && $c < $column + $width; ++$c ) {
					if ( '#rowspan#' === $marker( $row + $height, $c ) && self::allowed( '#rowspan#', $row + $height, $c, $bounds ) ) {
						$clean = false;
					}
				}

				if ( ! $clean ) {
					++$refused;
					for ( $r = $row; $r < $row + $height; ++$r ) {
						for ( $c = $column; $c < $column + $width; ++$c ) {
							if ( ! isset( $claimed[ $r ][ $c ] ) && in_array( $marker( $r, $c ), self::SPAN_MARKERS, true ) ) {
								$claimed[ $r ][ $c ] = array( 'refused', $row );
							}
						}
					}
					continue;
				}

				$entries += $height;
				for ( $r = $row; $r < $row + $height; ++$r ) {
					for ( $c = $column; $c < $column + $width; ++$c ) {
						$claimed[ $r ][ $c ] = array( $r === $row && $c === $column ? 'lead' : ( $c === $column ? 'fill' : 'cover' ), $row );
					}
				}
				$blocks[] = array(
					'row'     => $row,
					'column'  => $column,
					'rows'    => $height,
					'columns' => $width,
				);
			}
		}

		return array(
			'blocks'  => $blocks,
			'claimed' => $claimed,
			'refused' => $refused,
			'entries' => $entries,
		);
	}

	/**
	 * Whether TablePress's own renderer honours $marker at this position --
	 * `_render_row()`'s guards, verbatim: no row merge in the first row, into
	 * the first body row (the row after `table_head` rows, which would reach
	 * into the header) or out of the first footer row; no column merge in the
	 * first column, nor into the second when `first_column_th` makes the first
	 * a row header. `#span#` needs both. A marker it refuses prints as an
	 * empty cell there, so it is flattened here.
	 *
	 * @param array{table_head:int,table_foot:int,first_column_th:bool,last:int} $bounds
	 */
	private static function allowed( string $marker, int $row, int $column, array $bounds ): bool {
		$down   = 0 !== $row && $bounds['table_head'] !== $row && $bounds['last'] - $bounds['table_foot'] + 1 !== $row;
		$across = 0 !== $column && ! ( 1 === $column && $bounds['first_column_th'] );

		if ( '#rowspan#' === $marker ) {
			return $down;
		}

		if ( '#colspan#' === $marker ) {
			return $across;
		}

		return $down && $across;
	}

	/**
	 * @param array<int,int> $row_visibility Parallel to `data`'s rows, one
	 *                                        entry per row (header rows
	 *                                        included, matching TablePress's
	 *                                        own indexing).
	 * @return list<int> Hidden BODY-row positions, ascending.
	 */
	private static function hidden_row_positions( array $row_visibility, bool $first_row_is_header, int $row_count ): array {
		$start     = $first_row_is_header ? 1 : 0;
		$positions = array();

		for ( $i = $start; $i < $row_count; $i++ ) {
			if ( isset( $row_visibility[ $i ] ) && 0 === (int) $row_visibility[ $i ] ) {
				// Positions are BODY positions: the header row (when there is
				// one) becomes column labels and is not a stored row, so the
				// first body row is 0 whichever way TablePress indexed it.
				$positions[] = $i - $start;
			}
		}

		return $positions;
	}

	/**
	 * Translates TablePress's DataTables-related options into this plugin's
	 * table settings. `use_datatables` (default true) gates every
	 * sub-option in TablePress itself -- when it is off, TablePress renders a
	 * completely static table and ignores sort/filter/paginate entirely, so
	 * this only reads them when it is on, matching that behaviour.
	 *
	 * @param array<string,mixed> $options
	 * @return array{settings: array<string,mixed>, sortable_all_false: bool, notes: string[]}
	 */
	private static function map_settings( array $options ): array {
		$settings = Settings::table_defaults();
		$notes    = array();

		$use_datatables     = ! array_key_exists( 'use_datatables', $options ) || (bool) $options['use_datatables'];
		$sortable_all_false = false;

		if ( ! $use_datatables ) {
			$settings['global_search'] = false;
			$settings['page_size']     = 0;
			$sortable_all_false        = true;
			$notes[]                   = __( 'TablePress\'s "Use DataTables" was off for this table. There is no single equivalent switch here, so sorting, search, and pagination were all turned off to approximate a plain static table.', '404ops-data-tables' );
		} else {
			if ( array_key_exists( 'datatables_filter', $options ) ) {
				$settings['global_search'] = (bool) $options['datatables_filter'];
			}

			if ( array_key_exists( 'datatables_sort', $options ) && ! $options['datatables_sort'] ) {
				$sortable_all_false = true;
			}

			if ( array_key_exists( 'datatables_paginate', $options ) && ! $options['datatables_paginate'] ) {
				$settings['page_size'] = 0;
			} elseif ( array_key_exists( 'datatables_paginate_entries', $options ) ) {
				$entries               = (int) $options['datatables_paginate_entries'];
				$settings['page_size'] = $entries > 0 ? $entries : 25;
			}

			// The visitor length menu (dt#29). TablePress draws it when
			// pagination and `datatables_lengthchange` (default on) are both
			// on, over DataTables' 10/25/50/100 with the table's own entries
			// count added and sorted in (TablePress_Frontend_Controller) --
			// exactly the menu PageLength::choices() derives, no "All".
			$paginates = ! array_key_exists( 'datatables_paginate', $options ) || (bool) $options['datatables_paginate'];
			if ( $paginates && ( ! array_key_exists( 'datatables_lengthchange', $options ) || (bool) $options['datatables_lengthchange'] ) ) {
				$settings[ PageLength::SETTING ]       = true;
				$settings[ PageLength::SIZES_SETTING ] = PageLength::sizes( self::LENGTH_MENU );
			}

			if ( ! empty( $options['datatables_scrollx'] ) ) {
				$settings['responsive'] = 'scroll';
			}
		}

		return array(
			'settings'           => $settings,
			'sortable_all_false' => $sortable_all_false,
			'notes'              => $notes,
		);
	}

	/**
	 * The fixed list of TablePress table options this importer deliberately
	 * does not translate, with a one-line reason each. Static -- it does not
	 * depend on any one table's own option values -- and shown once,
	 * alongside the per-table notes `map()` returns, rather than repeated
	 * for every table in a preview.
	 *
	 * @return array<string,string>
	 */
	public static function always_unmapped(): array {
		return array(
			'print_name / print_name_position'   => __( 'Not rendered here at all. The table name is only emitted as a screen-reader-only caption, never shown visibly near the table.', '404ops-data-tables' ),
			'print_description / print_description_position' => __( 'Not rendered here at all; the table description is not shown to visitors.', '404ops-data-tables' ),
			'extra_css_classes'                  => __( 'There is no per-table custom CSS class field here.', '404ops-data-tables' ),
			'alternating_row_colors / row_hover' => __( 'Styling here is chosen from a small set of presets rather than individual toggles, so these are not translated automatically.', '404ops-data-tables' ),
			'datatables_info'                    => __( 'There is no "Showing X of Y entries" toggle here.', '404ops-data-tables' ),
			'datatables_custom_commands'         => __( 'Deliberately never imported or executed -- it is arbitrary JavaScript, and running foreign JavaScript from an import is a security decision this importer will not make silently.', '404ops-data-tables' ),
			'column_widths'                      => __( 'Not actually stored on a TablePress table -- it is only an optional, per-shortcode-embed override -- so there is nothing on the table itself to migrate.', '404ops-data-tables' ),
		);
	}
}
