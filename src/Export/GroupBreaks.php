<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Group breaks and subtotals for the report writers (dt#29): rows grouped by
 * one column, a heading where a group starts, and -- for the numeric columns
 * that are summed -- an exact subtotal where it ends and a grand total after
 * the last row.
 *
 * CONTROL BREAKS, NOT A RE-SORT: a group is a RUN of consecutive rows that
 * share the group column's value, in the order the export delivers them.
 * The export honours the visitor's own filters and sort (and the "this page"
 * scope is exactly the rows they saw), so the writer never reorders rows: a
 * report sorted by the group column gets one group per value; one sorted by
 * something else gets a heading at every change, which is the truthful
 * picture of that order. It also keeps the writers streaming -- grouping
 * needs one row of look-behind, never the whole result.
 *
 * EXACT SUMS: subtotals add the stored decimal text (`DecimalSum`), never
 * floats. A cell in a summed column that is not a number (the typed export
 * keeps unparseable text as text) is NOT silently ignored: the subtotal
 * names how many values it could not sum, through the caller's localized
 * `skipped` format.
 *
 * The writer feeds every data row through `before()` (which returns the
 * events to draw BEFORE that row: the previous group's subtotal, the new
 * group's heading) and calls `finish()` for the last subtotal and the grand
 * total. Events are plain arrays of display text (`cells`), plus the exact
 * totals that were complete (`sums`, by column: a workbook writes those as
 * numbers), so all three writers (PDF, Word, XLSX) render the same groups
 * from the same logic.
 *
 * Pure and WordPress-free.
 *
 * @since 3.28.0
 */
final class GroupBreaks {

	public const HEADING  = 'heading';
	public const SUBTOTAL = 'subtotal';
	public const TOTAL    = 'total';

	/** The English defaults; the caller localizes them (see the constructor). */
	public const LABELS = array(
		'heading'  => '%1$s: %2$s',
		'empty'    => '(empty)',
		'subtotal' => 'Subtotal',
		'total'    => 'Total',
		'skipped'  => '%1$s (%2$d not summed)',
	);

	/** Placeholders each label format must keep; a translation missing one is ignored. */
	private const PLACEHOLDERS = array(
		'heading' => array( '%1$s', '%2$s' ),
		'skipped' => array( '%1$s', '%2$d' ),
	);

	private const MAX_LABEL_BYTES = 200;

	private int $column;

	private string $column_label;

	/** @var list<bool> Per column: summed. */
	private array $summed;

	/** @var array<string,string> */
	private array $labels = self::LABELS;

	private ?string $current = null;

	/** @var array<int,DecimalSum> */
	private array $group_sums = array();

	/** @var array<int,int> */
	private array $group_skipped = array();

	/** @var array<int,DecimalSum> */
	private array $total_sums = array();

	/** @var array<int,int> */
	private array $total_skipped = array();

	private int $groups = 0;

	/**
	 * @param int                  $column       The group column's index.
	 * @param string               $column_label Its header label (named in each heading).
	 * @param list<ColumnFormat>   $formats      One per column: which are summed.
	 * @param array<string,string> $labels       Localized formats (keys of LABELS); a
	 *                                           format missing its placeholders, or over
	 *                                           200 bytes, keeps the English default.
	 */
	public function __construct( int $column, string $column_label, array $formats, array $labels = array() ) {
		$this->column       = $column;
		$this->column_label = $column_label;
		$this->summed       = array();
		foreach ( $formats as $format ) {
			$this->summed[] = $format->summed();
		}
		foreach ( self::LABELS as $key => $default ) {
			$label = $labels[ $key ] ?? $default;
			$ok    = strlen( $label ) <= self::MAX_LABEL_BYTES;
			foreach ( self::PLACEHOLDERS[ $key ] ?? array() as $placeholder ) {
				$ok = $ok && str_contains( $label, $placeholder );
			}
			$this->labels[ $key ] = $ok ? $label : $default;
		}
	}

	/** The group column's index. */
	public function column(): int {
		return $this->column;
	}

	/** Whether any column is summed (no sums: headings only, no subtotal rows). */
	public function sums_anything(): bool {
		return in_array( true, $this->summed, true );
	}

	/** Groups started so far. */
	public function groups(): int {
		return $this->groups;
	}

	/**
	 * The events to draw before this data row (and the row is then counted
	 * into its group's sums).
	 *
	 * @param list<array{t:string,v:string|int}|null> $cells
	 * @return list<array{kind:string,text:string,cells:list<string>,sums:array<int,string>}>
	 */
	public function before( array $cells ): array {
		$key    = CellText::of( $cells[ $this->column ] ?? null );
		$events = array();
		if ( null === $this->current || $key !== $this->current ) {
			if ( null !== $this->current ) {
				$event = $this->subtotal_event();
				if ( null !== $event ) {
					$events[] = $event;
				}
			}
			$this->current       = $key;
			$this->group_sums    = array();
			$this->group_skipped = array();
			++$this->groups;
			$events[] = array(
				'kind'  => self::HEADING,
				'text'  => strtr(
					$this->labels['heading'],
					array(
						'%1$s' => $this->column_label,
						'%2$s' => '' === $key ? $this->labels['empty'] : $key,
						'%%'   => '%',
					)
				),
				'cells' => array(),
				'sums'  => array(),
			);
		}
		foreach ( $this->summed as $index => $summed ) {
			if ( ! $summed ) {
				continue;
			}
			$cell = $cells[ $index ] ?? null;
			if ( null === $cell ) {
				continue;
			}
			$this->group_sums[ $index ] ??= new DecimalSum();
			$this->total_sums[ $index ] ??= new DecimalSum();
			if ( 'num' === $cell['t'] && $this->group_sums[ $index ]->add( (string) $cell['v'] ) ) {
				$this->total_sums[ $index ]->add( (string) $cell['v'] );
				continue;
			}
			if ( '' !== CellText::of( $cell ) ) {
				$this->group_skipped[ $index ] = ( $this->group_skipped[ $index ] ?? 0 ) + 1;
				$this->total_skipped[ $index ] = ( $this->total_skipped[ $index ] ?? 0 ) + 1;
			}
		}

		return $events;
	}

	/**
	 * The events after the last row: the last group's subtotal and the grand
	 * total (none for an empty table, or when no column is summed).
	 *
	 * @return list<array{kind:string,text:string,cells:list<string>,sums:array<int,string>}>
	 */
	public function finish(): array {
		if ( null === $this->current ) {
			return array();
		}
		$events = array();
		$event  = $this->subtotal_event();
		if ( null !== $event ) {
			$events[] = $event;
			$events[] = $this->row_event( self::TOTAL, $this->labels['total'], $this->total_sums, $this->total_skipped );
		}
		$this->current = null;

		return $events;
	}

	/** @return array{kind:string,text:string,cells:list<string>,sums:array<int,string>}|null */
	private function subtotal_event(): ?array {
		if ( ! $this->sums_anything() ) {
			return null;
		}

		return $this->row_event( self::SUBTOTAL, $this->labels['subtotal'], $this->group_sums, $this->group_skipped );
	}

	/**
	 * A subtotal or total row: the label in the first column that is not
	 * summed (none when every column is), each summed column's exact total
	 * (annotated when values were skipped), the rest empty.
	 *
	 * @param array<int,DecimalSum> $sums
	 * @param array<int,int>        $skipped
	 * @return array{kind:string,text:string,cells:list<string>,sums:array<int,string>}
	 */
	private function row_event( string $kind, string $label, array $sums, array $skipped ): array {
		$cells    = array();
		$exact    = array();
		$labelled = false;
		foreach ( $this->summed as $index => $summed ) {
			if ( ! $summed ) {
				$cells[]  = $labelled ? '' : $label;
				$labelled = true;
				continue;
			}
			$total = isset( $sums[ $index ] ) ? $sums[ $index ]->total() : '0';
			if ( 0 === ( $skipped[ $index ] ?? 0 ) ) {
				$exact[ $index ] = $total;
			} else {
				$total = strtr(
					$this->labels['skipped'],
					array(
						'%1$s' => $total,
						'%2$d' => (string) $skipped[ $index ],
						'%%'   => '%',
					)
				);
			}
			$cells[] = $total;
		}

		return array(
			'kind'  => $kind,
			'text'  => $label,
			'cells' => $cells,
			'sums'  => $exact,
		);
	}
}
