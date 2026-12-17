<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\CellFormat;
use Ops404DataTables\Table\CellRule;
use Ops404DataTables\Table\CellRules;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Per-column settings. Every control here has a named consumer -- see the
 * control-consumer map in this task's report. A control with no consumer does
 * not ship.
 *
 * @since 0.1.0
 */
final class ColumnsTab {

	/**
	 * $tables is part of the pinned constructor signature (task-7-brief.md's
	 * `Produces` block: `public function __construct( TableRepository $tables )`)
	 * and `TableEditorScreen::render()` constructs this class with it, but
	 * nothing in this class's current scope reads it: render() takes its
	 * TableDef straight from the caller instead. Matching this codebase's own
	 * precedent for a pinned-but-currently-unused dependency
	 * (`Admin\ImportScreen`'s own `$tables` parameter, task-6-report.md) --
	 * narrower to silence here than to fork the signature.
	 */
	// @phpstan-ignore-next-line property.onlyWritten (see the docblock above)
	private TableRepository $tables;

	public function __construct( TableRepository $tables ) {
		$this->tables = $tables;
	}

	public function render( TableDef $table ): void {
		echo '<p class="description">' . esc_html__( 'Drag a row by its handle, or use the arrows, to change the order columns appear in. The order here is the order visitors see.', '404ops-data-tables' ) . '</p>';

		// The one place a reorder is announced. Screen-reader users moving a
		// row with the arrow buttons get no visual cue at all, so without this
		// the control is operable and silent -- which is worse than absent,
		// because they cannot tell whether the press did anything.
		echo '<p class="screen-reader-text" aria-live="polite" data-testid="csv-tables-column-order-status"></p>';

		echo '<table class="widefat striped" data-testid="csv-tables-columns">';
		echo '<thead><tr>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Reorder', '404ops-data-tables' ) . '</span></th>';
		foreach ( array( __( 'Name', '404ops-data-tables' ), __( 'Type', '404ops-data-tables' ), __( 'Visible', '404ops-data-tables' ), __( 'Sortable', '404ops-data-tables' ), __( 'Filterable', '404ops-data-tables' ), __( 'Filter style', '404ops-data-tables' ), __( 'Priority', '404ops-data-tables' ), __( 'Width', '404ops-data-tables' ), __( 'Format', '404ops-data-tables' ), __( 'Rules', '404ops-data-tables' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody data-testid="csv-tables-column-rows">';

		$i = 0;
		foreach ( $table->columns() as $col ) {
			$name = 'columns[' . $i . ']';

			echo '<tr draggable="true" data-column-row data-testid="csv-tables-column-' . esc_attr( $col->key() ) . '">';
			$this->reorder_cell( $col->label() );
			echo '<td><input type="hidden" name="' . esc_attr( $name ) . '[key]" value="' . esc_attr( $col->key() ) . '" />';
			echo '<input type="text" name="' . esc_attr( $name ) . '[label]" value="' . esc_attr( $col->label() ) . '" /></td>';

			echo '<td><select name="' . esc_attr( $name ) . '[type]">';
			foreach ( ColumnType::all() as $type ) {
				printf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $type ),
					selected( $type, $col->type(), false ),
					esc_html( ColumnType::label( $type ) )
				);
			}
			echo '</select></td>';

			foreach ( array(
				'visible'    => $col->is_visible(),
				'sortable'   => $col->is_sortable(),
				'filterable' => $col->is_filterable(),
			) as $flag => $on ) {
				echo '<td><input type="checkbox" name="' . esc_attr( $name . '[' . $flag . ']' ) . '" value="1"' . checked( $on, true, false ) . ' /></td>';
			}

			echo '<td><select name="' . esc_attr( $name ) . '[filter]">';
			foreach ( array( 'auto', 'text', 'range', 'select' ) as $style ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $style ), selected( $style, $col->filter_style(), false ), esc_html( $style ) );
			}
			echo '</select></td>';

			echo '<td><select name="' . esc_attr( $name ) . '[priority]">';
			foreach ( array( 1, 2, 3 ) as $priority ) {
				printf( '<option value="%d"%s>%d</option>', absint( $priority ), selected( $priority, $col->priority(), false ), absint( $priority ) );
			}
			echo '</select></td>';

			echo '<td><input type="text" name="' . esc_attr( $name ) . '[width]" value="' . esc_attr( $col->width() ) . '" placeholder="auto" /></td>';

			$this->format_cell( $name, $col );
			$this->rules_cell( $name, $col );
			echo '</tr>';
			++$i;
		}

		echo '</tbody></table>';
	}

	/**
	 * The per-column display-format controls (dt#17 / P01), one <td> of
	 * small selects. Only the options THIS column's type can express are
	 * rendered -- a text column never shows a decimal count -- and every
	 * select's values come from Table\CellFormat's curated enums, never
	 * free text. The empty option is always "type default", which is what
	 * an untouched column stores, so leaving these alone changes nothing.
	 *
	 * The alignment option's auto label names what the type actually does
	 * (right for the numeric family, left otherwise) -- "defaulting by
	 * type" as a fact the admin can see, while the markup itself only
	 * changes once an explicit choice is stored.
	 *
	 * @param string    $name The columns[N] form prefix for this row.
	 */
	private function format_cell( string $name, ColumnDef $col ): void {
		$base   = $name . '[format]';
		$format = $col->format();

		echo '<td class="ops404-dt-format">';
		echo '<span class="screen-reader-text">' . esc_html__( 'Display format', '404ops-data-tables' ) . '</span>';

		// A <label> would triple the cell's height; each select carries its
		// own aria-label naming the option, which is what a screen reader
		// needs inside a grid of per-column rows.
		if ( in_array( $col->type(), array( ColumnType::NUMBER, ColumnType::CURRENCY ), true ) ) {
			echo '<select name="' . esc_attr( $base ) . '[decimals]" aria-label="' . esc_attr__( 'Decimal places', '404ops-data-tables' ) . '">';
			foreach ( CellFormat::DECIMALS as $value ) {
				$label = '' === $value ? __( 'Decimals: type default', '404ops-data-tables' ) : sprintf(
					/* translators: %s: number of decimal places. */
					__( 'Decimals: %s', '404ops-data-tables' ),
					$value
				);
				$current = null === $format->decimals() ? '' : (string) $format->decimals();
				printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $current, false ), esc_html( $label ) );
			}
			echo '</select> ';

			echo '<select name="' . esc_attr( $base ) . '[thousands]" aria-label="' . esc_attr__( 'Thousands separator', '404ops-data-tables' ) . '">';
			foreach (
				array(
					''      => __( 'Grouping: auto', '404ops-data-tables' ),
					'comma' => __( 'Grouping: 1,234.56', '404ops-data-tables' ),
					'dot'   => __( 'Grouping: 1.234,56', '404ops-data-tables' ),
					'none'  => __( 'Grouping: none', '404ops-data-tables' ),
				) as $value => $label
			) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $format->thousands(), false ), esc_html( $label ) );
			}
			echo '</select> ';
		}

		// The star rating belongs to plain numbers only (CellFormat::scoped()
		// drops it from every other type, currency included).
		if ( ColumnType::NUMBER === $col->type() ) {
			echo '<select name="' . esc_attr( $base ) . '[rating]" aria-label="' . esc_attr__( 'Rating display', '404ops-data-tables' ) . '">';
			foreach (
				array(
					''        => __( 'Rating: off (show the number)', '404ops-data-tables' ),
					'stars5'  => __( 'Rating: stars out of 5', '404ops-data-tables' ),
					'stars10' => __( 'Rating: stars out of 10', '404ops-data-tables' ),
				) as $value => $label
			) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $format->rating(), false ), esc_html( $label ) );
			}
			echo '</select> ';
		}

		if ( ColumnType::DATE === $col->type() ) {
			echo '<select name="' . esc_attr( $base ) . '[date]" aria-label="' . esc_attr__( 'Date display format', '404ops-data-tables' ) . '">';
			foreach (
				array(
					''    => __( 'Dates: site default', '404ops-data-tables' ),
					'iso' => __( 'Dates: 2026-03-04', '404ops-data-tables' ),
					'dot' => __( 'Dates: 04.03.2026', '404ops-data-tables' ),
					'us'  => __( 'Dates: 03/04/2026', '404ops-data-tables' ),
				) as $value => $label
			) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $format->date(), false ), esc_html( $label ) );
			}
			echo '</select> ';
		}

		if ( ColumnType::TEXT === $col->type() ) {
			echo '<select name="' . esc_attr( $base ) . '[transform]" aria-label="' . esc_attr__( 'Text transform', '404ops-data-tables' ) . '">';
			foreach (
				array(
					''      => __( 'Case: as typed', '404ops-data-tables' ),
					'upper' => __( 'Case: UPPERCASE', '404ops-data-tables' ),
					'title' => __( 'Case: Titlecase', '404ops-data-tables' ),
				) as $value => $label
			) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $format->transform(), false ), esc_html( $label ) );
			}
			echo '</select> ';
		}

		$auto_align = CellFormat::default_align( $col->type() );
		echo '<select name="' . esc_attr( $base ) . '[align]" aria-label="' . esc_attr__( 'Column alignment', '404ops-data-tables' ) . '">';
		foreach (
			array(
				''       => 'right' === $auto_align ? __( 'Align: auto (right)', '404ops-data-tables' ) : __( 'Align: auto (left)', '404ops-data-tables' ),
				'left'   => __( 'Align: left', '404ops-data-tables' ),
				'center' => __( 'Align: center', '404ops-data-tables' ),
				'right'  => __( 'Align: right', '404ops-data-tables' ),
			) as $value => $label
		) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $format->align(), false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '</td>';
	}

	/**
	 * The per-column conditional-formatting rules (P01): the stored rules as
	 * bounded editor rows, plus ONE blank "add" row, so a rule can be added
	 * (and a saved rule deleted via its remove checkbox) with no JavaScript
	 * at all -- the saved-filter-sets editor's convention, applied per
	 * column. Every select's values come from Table\CellRule's curated
	 * menus (the operator menu is this column TYPE FAMILY's menu, the style
	 * select the four-preset palette), never free text; a blank operator
	 * row and a row whose remove checkbox is ticked are both dropped at
	 * save by CellRules::sanitize_for(), so "leave it alone" changes
	 * nothing.
	 *
	 * @param string $name The columns[N] form prefix for this row.
	 */
	private function rules_cell( string $name, ColumnDef $col ): void {
		$base  = $name . '[rules]';
		$rules = $col->rules()->all();

		echo '<td class="ops404-dt-rules">';
		echo '<span class="screen-reader-text">' . esc_html__( 'Conditional formatting rules', '404ops-data-tables' ) . '</span>';

		// Stored rules first, in stored order (the order first-match-wins
		// reads them in), each bounded to the editor's own limits.
		$blocks = array();
		foreach ( array_slice( $rules, 0, CellRules::MAX_RULES ) as $index => $rule ) {
			$blocks[] = array( (string) $index, $rule->operator(), $rule->value(), $rule->style(), $rule->is_bold() );
		}
		if ( count( $blocks ) < CellRules::MAX_RULES ) {
			$blocks[] = array( 'new', '', '', '', false );
		}

		foreach ( $blocks as $block ) {
			list( $key, $operator, $value, $style, $bold ) = $block;
			$is_new                                        = 'new' === $key;

			echo '<p class="ops404-dt-rule" data-testid="csv-tables-column-rule">';
			printf( '<select name="%s[%s][operator]" aria-label="%s">', esc_attr( $base ), esc_attr( $key ), esc_attr__( 'Rule condition', '404ops-data-tables' ) );
			if ( $is_new ) {
				// The blank row's leading option: a submission that leaves it
				// selected stores no rule at all.
				printf( '<option value=""%s>%s</option>', selected( '', $operator, false ), esc_html__( 'Rule: none', '404ops-data-tables' ) );
			}
			foreach ( CellRule::operators_for( $col->type() ) as $menu_op ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $menu_op ), selected( $menu_op, $operator, false ), esc_html( self::rule_operator_label( $menu_op ) ) );
			}
			echo '</select> ';

			printf(
				'<input type="text" name="%1$s[%2$s][value]" value="%3$s" maxlength="%4$d" aria-label="%5$s" placeholder="%6$s" /> ',
				esc_attr( $base ),
				esc_attr( $key ),
				esc_attr( $value ),
				absint( CellRule::MAX_VALUE_CHARS ),
				esc_attr__( 'Rule value', '404ops-data-tables' ),
				esc_attr__( 'Leave blank to drop this rule', '404ops-data-tables' )
			);

			printf( '<select name="%s[%s][style]" aria-label="%s">', esc_attr( $base ), esc_attr( $key ), esc_attr__( 'Rule style', '404ops-data-tables' ) );
			foreach ( CellRule::STYLES as $preset ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $preset ), selected( $preset, $style, false ), esc_html( self::rule_style_label( $preset ) ) );
			}
			echo '</select> ';

			printf(
				'<label><input type="checkbox" name="%s[%s][bold]" value="1"%s /> %s</label> ',
				esc_attr( $base ),
				esc_attr( $key ),
				checked( $bold, true, false ),
				esc_html__( 'Bold', '404ops-data-tables' )
			);

			if ( ! $is_new ) {
				printf(
					'<label><input type="checkbox" name="%s[%s][remove]" value="1" /> %s</label>',
					esc_attr( $base ),
					esc_attr( $key ),
					esc_html__( 'Remove', '404ops-data-tables' )
				);
			}
			echo '</p>';
		}

		echo '</td>';
	}

	/**
	 * The rule operator's label. The vocabulary is deliberately plainer than
	 * the filter builder's wire names: an admin writing a rule reads words,
	 * not the wire grammar the visitor-facing panel shares.
	 */
	private static function rule_operator_label( string $op ): string {
		$labels = array(
			CellRule::EQUALS       => __( 'equals', '404ops-data-tables' ),
			CellRule::NOT_EQUALS   => __( 'does not equal', '404ops-data-tables' ),
			CellRule::CONTAINS     => __( 'contains', '404ops-data-tables' ),
			CellRule::GREATER_THAN => __( 'greater than', '404ops-data-tables' ),
			CellRule::LESS_THAN    => __( 'less than', '404ops-data-tables' ),
			CellRule::IS_EMPTY     => __( 'is empty', '404ops-data-tables' ),
			CellRule::IS_NOT_EMPTY => __( 'is not empty', '404ops-data-tables' ),
		);

		return $labels[ $op ] ?? $op;
	}

	/**
	 * The style palette's labels: the four named presets and the colours
	 * they paint, so an admin knows what "good" means before saving.
	 */
	private static function rule_style_label( string $style ): string {
		$labels = array(
			'good'      => __( 'Good (green)', '404ops-data-tables' ),
			'warn'      => __( 'Warn (amber)', '404ops-data-tables' ),
			'bad'       => __( 'Bad (red)', '404ops-data-tables' ),
			'highlight' => __( 'Highlight (yellow)', '404ops-data-tables' ),
		);

		return $labels[ $style ] ?? $style;
	}

	/**
	 * The reorder handle, and the two buttons that are the REAL control.
	 *
	 * Drag is the enhancement, not the mechanism. A drag-only reorder cannot
	 * be operated from a keyboard at all, and this table is the one screen
	 * that decides what every visitor sees -- so the arrows ship as the
	 * primary affordance and the drag handle sits beside them for people who
	 * prefer a mouse. Both end up doing the same thing: moving the `<tr>`.
	 *
	 * THAT IS THE WHOLE FEATURE. `TableEditorSaveHandler::columns_from_post()`
	 * iterates `$_POST['columns']` with `foreach`, and a form submits its
	 * fields in DOM order, so the order of the rows IS the stored order. No
	 * index renumbering, no new save path, nothing to keep in step -- which is
	 * also why the arrows do not need to touch the `name="columns[N]"`
	 * indices, and must not: rewriting them on every move would be a second
	 * source of truth for the same fact.
	 *
	 * `type="button"`, explicitly. A bare `<button>` inside a form defaults to
	 * `type="submit"`, so moving a column would save the whole editor and
	 * reload the page.
	 */
	private function reorder_cell( string $label ): void {
		echo '<td class="ops404-dt-reorder">';

		printf(
			'<span class="ops404-dt-drag" aria-hidden="true" title="%s">⠿</span>',
			esc_attr__( 'Drag to reorder', '404ops-data-tables' )
		);

		printf(
			'<button type="button" class="button-link ops404-dt-move" data-move="up" data-testid="csv-tables-column-up"><span class="screen-reader-text">%s</span><span aria-hidden="true">↑</span></button>',
			esc_html(
				sprintf(
					/* translators: %s: column name. */
					__( 'Move %s earlier', '404ops-data-tables' ),
					$label
				)
			)
		);

		printf(
			'<button type="button" class="button-link ops404-dt-move" data-move="down" data-testid="csv-tables-column-down"><span class="screen-reader-text">%s</span><span aria-hidden="true">↓</span></button>',
			esc_html(
				sprintf(
					/* translators: %s: column name. */
					__( 'Move %s later', '404ops-data-tables' ),
					$label
				)
			)
		);

		echo '</td>';
	}
}
