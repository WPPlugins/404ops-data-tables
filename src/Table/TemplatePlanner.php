<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * Turns (a table's columns and settings, a template) into the TemplatePlan an
 * apply would write. Pure: no I/O, no WordPress, no clock -- the preview
 * screen, the apply write and the unit tests all call this one function, so
 * what the admin is shown is what gets stored.
 *
 * WHAT IT WRITES OVER, AND WHAT IT CANNOT REACH
 *
 * The plan starts from the target's own columns and settings and replaces
 * ONLY the fields a template carries (`Template::SETTING_KEYS`, plus the
 * per-column list below). Nothing else is copied, so nothing else can change:
 * not a row, not the active batch, not a source binding, not the table's name
 * or slug, not a column's KEY, LABEL, TYPE or hand-painted cell styles, and
 * not the settings the template never held (`hidden_row_ids`, `cell_spans`,
 * `public_query`, the formula configuration, editing, auto-refresh, the
 * parent/child link). The date order, saved views and filter presets are
 * reachable only through their own dt#29 rules below.
 * `TableRepository::update_settings()` additionally re-reads the publication
 * state under its own lock, so even a plan built from a stale copy cannot
 * erase it.
 *
 * PER MATCHED COLUMN
 *
 *  - Always: visible, sortable, filterable, priority, width. Flags mean the
 *    same thing on every type.
 *  - Filter style: when the types are compatible (`TemplateMapper::
 *    types_compatible()`), or the template's is `auto`. A `range` filter
 *    taken from a number column would be nonsense on a text one.
 *  - Currency: only when BOTH columns are currency columns.
 *  - Display format and conditional-format rules: only when the two types are
 *    IDENTICAL, and then through `CellFormat::from_array()` /
 *    `CellRules::from_array()` for the target's type, so the type-scoped
 *    validation the editor applies applies here too. A template with a format
 *    or rules for a column whose type differs skips that part and says so.
 *  - The type only when the template opts in (`retype_columns`, below).
 *    Retyping changes what a value MEANS (sort key, filter, sums), so it is
 *    never a side effect of an ordinary apply.
 *
 * STRUCTURE
 *
 * Column groups, subtitles, the merge column and the row-grouping column name
 * columns, so each is remapped from template ordinals to target keys through
 * the match table and then run through `Structure`'s own sanitizers against
 * the target's REAL columns. The rules, item by item:
 *
 *  - A column group is ATOMIC. If any member has no partner, or the target's
 *    column order cannot hold it (non-adjacent, overlapping an earlier group),
 *    the whole group is dropped and reported -- a group is never stored short,
 *    because a "Q1 (Jan, Feb, Mar)" header that now spans two of the three is
 *    a wrong table, not a partial one.
 *  - If the template HAD groups and none survived, the target's own groups are
 *    KEPT (a refused block must not erase what is there) and
 *    `structure_refused` is reported. If the template had none, the target's
 *    are cleared: an empty value is a value, and "apply overwrites
 *    presentation" is what the confirm step says.
 *  - Subtitles: entries whose column has no partner are dropped and reported;
 *    if the template had subtitles and none survived, the target's are kept.
 *  - Merge column / row-grouping column: a template value with no partner
 *    leaves the target's column as it was (reported); a template value of
 *    "none" clears it.
 *
 * DT#29 ADDITIONS
 *
 *  - Retyping, OPT-IN per template (`retype_columns`): a matched column whose
 *    type differs takes the template's type (reported `column_retyped`),
 *    after which it is "the same type" for the format, rules, filter and
 *    currency rules above. Off (the captured default), nothing is retyped.
 *  - The date order is its own unit: a template with '' leaves the table's
 *    order alone; one with an order sets it (reported `date_order`).
 *  - The fixed header / pinned columns and the rows-per-page switch ride the
 *    display-settings unit.
 *  - Filter presets and saved views are remapped from ordinals to the
 *    target's keys entry by entry (an entry naming an unmatched column is
 *    skipped whole), then each surviving entry is handed to $queries -- the
 *    caller's GRAMMAR check against the planned columns (the editor's own
 *    `FilterGrammar::sanitize_presets()` / `SavedViews::sanitize_for()`,
 *    supplied by `Data\TemplateApplier`, because this class loads no
 *    WordPress). Kept entries MERGE into the target's own list by name: a
 *    same-named entry is replaced, the table's other entries are kept (an
 *    admin-authored view is never erased by an apply), and an entry past the
 *    list's bound is skipped and named. With no $queries checker nothing is
 *    applied and the skip says why (`queries_unvalidated`), so the pure
 *    planner can never write an unvalidated query.
 *
 * @since 3.14.0
 */
final class TemplatePlanner {

	/**
	 * @param array<string,mixed> $settings The target's COMPLETE settings map.
	 * @param (callable(ColumnSet,string,array<string,mixed>):?array<string,mixed>)|null $queries
	 *        The grammar check for one remapped named query: (the planned
	 *        columns, `filter_presets`|`saved_views`, the entry in key space)
	 *        => the entry as the editor's sanitizer would store it, or null
	 *        when the grammar refuses it.
	 */
	public static function plan( ColumnSet $target, array $settings, Template $template, ?callable $queries = null ): TemplatePlan {
		$mapping = TemplateMapper::map( $target, $template );
		$report  = new TemplateReport();
		$retype  = true === ( $template->settings()['retype_columns'] ?? false );

		$by_key = array();
		foreach ( $mapping->matches() as $match ) {
			$by_key[ $match['key'] ] = $match['template'];
		}

		$columns = array();
		foreach ( $target as $col ) {
			$columns[] = isset( $by_key[ $col->key() ] )
				? self::apply_column( $col, $template, $by_key[ $col->key() ], $report, $retype )
				: $col;
		}

		foreach ( $mapping->unmatched_template() as $ordinal ) {
			$report->skipped( 'no_matching_column', $template->column_label( $ordinal ), $ordinal );
		}

		$after = new ColumnSet( $columns );

		$planned = self::apply_settings( $after, $settings, $template, $mapping, $report );
		$planned = self::apply_queries( $after, $planned, $template, $mapping, $report, $queries );

		return new TemplatePlan( $after, $planned, $mapping, $report );
	}

	private static function apply_column( ColumnDef $col, Template $template, int $ordinal, TemplateReport $report, bool $retype = false ): ColumnDef {
		$tpl      = $template->columns()[ $ordinal ];
		$label    = $template->column_label( $ordinal );
		$tpl_type = $template->column_type( $ordinal );
		$row      = $col->to_array();

		if ( $retype && $tpl_type !== $col->type() && ColumnType::is_valid( $tpl_type ) ) {
			$report->applied( 'column_retyped', $label, $ordinal );
			$row['type'] = $tpl_type;
			$col         = ColumnDef::from_array( $row );
			$row         = $col->to_array();
		}

		$same = $tpl_type === $col->type();

		$row['visible']    = ! empty( $tpl['visible'] );
		$row['sortable']   = ! empty( $tpl['sortable'] );
		$row['filterable'] = ! empty( $tpl['filterable'] );
		$row['priority']   = (int) ( $tpl['priority'] ?? 1 );
		$row['width']      = (string) ( $tpl['width'] ?? '' );

		$tpl_filter = (string) ( $tpl['filter'] ?? 'auto' );
		if ( 'auto' === $tpl_filter || TemplateMapper::types_compatible( $tpl_type, $col->type() ) ) {
			$row['filter'] = $tpl_filter;
		} else {
			$report->skipped( 'filter_type_mismatch', $label, $ordinal );
		}

		if ( ColumnType::CURRENCY === $tpl_type && ColumnType::CURRENCY === $col->type() ) {
			$row['currency'] = (string) ( $tpl['currency'] ?? 'USD' );
		}

		$tpl_format = is_array( $tpl['format'] ?? null ) ? $tpl['format'] : array();
		$tpl_rules  = is_array( $tpl['rules'] ?? null ) ? $tpl['rules'] : array();

		if ( $same ) {
			$format = CellFormat::from_array( $tpl_format, $col->type() )->to_array();
			unset( $row['format'] );
			if ( array() !== $format ) {
				$row['format'] = $format;
			}

			$rules = CellRules::from_array( $tpl_rules, $col->type(), (string) $row['currency'] )->to_array();
			unset( $row['rules'] );
			if ( array() !== $rules ) {
				$row['rules'] = $rules;
			}
		} else {
			if ( array() !== $tpl_format ) {
				$report->skipped( 'format_type_mismatch', $label, $ordinal );
			}
			if ( array() !== $tpl_rules ) {
				$report->skipped( 'rules_type_mismatch', $label, $ordinal );
			}
		}

		$report->applied( 'column', $label, $ordinal );

		return ColumnDef::from_array( $row );
	}

	/**
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private static function apply_settings( ColumnSet $after, array $settings, Template $template, TemplateMapping $mapping, TemplateReport $report ): array {
		$tpl = $template->settings();

		foreach ( array( 'preset', 'accent', 'page_size', 'responsive', 'global_search', 'fuzzy_search', 'filter_builder', 'exports', 'footer', PageLength::SETTING, FixedLayout::SETTING ) as $key ) {
			$settings[ $key ] = $tpl[ $key ];
		}
		// The visitor's size list rides with the switch (dt#29).
		$settings[ PageLength::SIZES_SETTING ] = $tpl['page_length_sizes'];
		$report->applied( 'settings' );

		if ( is_string( $tpl['date_order'] ?? null ) && '' !== $tpl['date_order'] ) {
			$settings['date_order'] = $tpl['date_order'];
			$report->applied( 'date_order', $tpl['date_order'] );
		}

		/** @var list<array{label:string,columns:list<int>}> $tpl_groups */
		$tpl_groups = is_array( $tpl['column_groups'] ) ? $tpl['column_groups'] : array();
		$kept_raw   = array();
		$kept       = array();

		foreach ( $tpl_groups as $group ) {
			$keys    = array();
			$missing = false;
			foreach ( $group['columns'] as $ordinal ) {
				$key = $mapping->key_for( $ordinal );
				if ( null === $key ) {
					$missing = true;
					break;
				}
				$keys[ $key ] = '1';
			}

			if ( $missing ) {
				$report->skipped( 'group_member_unmatched', $group['label'] );
				continue;
			}

			$candidate = array(
				'label'   => $group['label'],
				'columns' => $keys,
			);
			$trial     = Structure::sanitize_groups( array_merge( $kept_raw, array( $candidate ) ), $after );

			// Sequential and first-wins, exactly like the one-shot sanitizer:
			// a candidate is kept iff it grew the accepted list.
			if ( count( $trial ) > count( $kept_raw ) ) {
				$kept_raw[] = $candidate;
				$kept       = $trial;
				$report->applied( 'group', $group['label'] );
			} else {
				$report->skipped( 'group_refused', $group['label'] );
			}
		}

		if ( array() !== $tpl_groups && array() === $kept ) {
			$report->skipped( 'structure_refused' );
		} else {
			$settings['column_groups'] = $kept;
		}

		/** @var array<int|string,string> $tpl_sub */
		$tpl_sub = is_array( $tpl['subheader'] ) ? $tpl['subheader'] : array();
		$sub     = array();
		foreach ( $tpl_sub as $ordinal => $text ) {
			$key = $mapping->key_for( (int) $ordinal );
			if ( null === $key ) {
				$report->skipped( 'subheader_unmatched', $template->column_label( (int) $ordinal ), (int) $ordinal );
				continue;
			}
			$sub[ $key ] = $text;
		}
		$sub = Structure::sanitize_subheader( $sub, $after );
		if ( array() === $tpl_sub || array() !== $sub ) {
			$settings['subheader'] = $sub;
			if ( array() !== $sub ) {
				$report->applied( 'subheader' );
			}
		}

		$settings['merge_rows'] = self::apply_column_setting( $tpl['merge_rows'], (string) ( $settings['merge_rows'] ?? '' ), 'merge_rows', 'merge_unmatched', $after, $template, $mapping, $report );
		$settings['group_by']   = self::apply_column_setting( $tpl['group_by'], (string) ( $settings['group_by'] ?? '' ), 'group_by', 'group_by_unmatched', $after, $template, $mapping, $report );

		return $settings;
	}

	/**
	 * The two named-query lists (see the class docblock): remap, grammar-
	 * check through $queries, merge by name, bound.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private static function apply_queries( ColumnSet $after, array $settings, Template $template, TemplateMapping $mapping, TemplateReport $report, ?callable $queries ): array {
		$tpl = $template->settings();

		foreach ( array(
			'filter_presets' => array( 'preset', Template::MAX_PRESETS ),
			'saved_views'    => array( 'view', Template::MAX_VIEWS ),
		) as $key => $meta ) {
			list( $unit, $bound ) = $meta;
			$entries              = is_array( $tpl[ $key ] ?? null ) ? $tpl[ $key ] : array();
			if ( array() === $entries ) {
				continue;
			}

			$list = array();
			foreach ( is_array( $settings[ $key ] ?? null ) ? $settings[ $key ] : array() as $own ) {
				if ( is_array( $own ) && is_string( $own['name'] ?? null ) ) {
					$list[] = $own;
				}
			}

			foreach ( $entries as $entry ) {
				$name = (string) $entry['name'];
				if ( null === $queries ) {
					$report->skipped( 'queries_unvalidated', $name );
					continue;
				}

				$remapped = self::remap_query( $entry, $mapping );
				if ( null === $remapped ) {
					$report->skipped( $unit . '_unmatched', $name );
					continue;
				}

				$kept = $queries( $after, $key, $remapped );
				if ( null === $kept ) {
					$report->skipped( $unit . '_refused', $name );
					continue;
				}

				$fold    = mb_strtolower( $name );
				$replace = null;
				foreach ( $list as $index => $own ) {
					if ( mb_strtolower( (string) $own['name'] ) === $fold ) {
						$replace = $index;
						break;
					}
				}

				if ( null !== $replace ) {
					$list[ $replace ] = $kept;
				} elseif ( count( $list ) >= $bound ) {
					$report->skipped( $unit . '_limit', $name );
					continue;
				} else {
					$list[] = $kept;
				}
				$report->applied( $unit, $name );
			}

			$settings[ $key ] = array_values( $list );
		}

		return $settings;
	}

	/**
	 * One stored query with its ordinals turned into the target's keys, or
	 * NULL when any column it names has no partner (the entry is atomic).
	 *
	 * @param array<string,mixed> $entry
	 * @return array<string,mixed>|null
	 */
	private static function remap_query( array $entry, TemplateMapping $mapping ): ?array {
		$out = $entry;

		foreach ( array( 'conditions', 'sorts' ) as $list ) {
			if ( ! isset( $entry[ $list ] ) || ! is_array( $entry[ $list ] ) ) {
				continue;
			}
			$out[ $list ] = array();
			foreach ( $entry[ $list ] as $row ) {
				$key = $mapping->key_for( (int) $row['column'] );
				if ( null === $key ) {
					return null;
				}
				$row['column']  = $key;
				$out[ $list ][] = $row;
			}
		}

		if ( isset( $entry['columns'] ) && is_array( $entry['columns'] ) ) {
			$out['columns'] = array();
			foreach ( $entry['columns'] as $ordinal ) {
				$key = $mapping->key_for( (int) $ordinal );
				if ( null === $key ) {
					return null;
				}
				$out['columns'][] = $key;
			}
		}

		return $out;
	}

	/**
	 * One single-column structure setting: cleared when the template says
	 * "none", remapped when it names a column with a partner, and LEFT AS IT
	 * WAS (reported) when it names a column with none.
	 *
	 * @param mixed $ordinal The template's stored ordinal, or null.
	 */
	private static function apply_column_setting( $ordinal, string $current, string $applied_code, string $skipped_code, ColumnSet $after, Template $template, TemplateMapping $mapping, TemplateReport $report ): string {
		if ( ! is_int( $ordinal ) ) {
			return '';
		}

		$key = $mapping->key_for( $ordinal );
		if ( null === $key || null === $after->get( $key ) ) {
			$report->skipped( $skipped_code, $template->column_label( $ordinal ), $ordinal );

			return $current;
		}

		$report->applied( $applied_code, $template->column_label( $ordinal ), $ordinal );

		return $key;
	}
}
