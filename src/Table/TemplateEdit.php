<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * IN-PLACE TEMPLATE EDITING (dt#29, origin dt#17 P01): the templates
 * screen's `view=edit` form turned into the NEXT template, without going back
 * through a table.
 *
 * ONE NORMALIZER, NOT A SECOND GRAMMAR. This class only assembles a raw
 * template array from (the current template, the submitted form) and hands
 * it to `Template::from_array()` -- the read every stored option, every
 * import and every capture already runs. So an edit can only ever produce a
 * template the editor could have captured: widths are plain lengths, formats
 * and rules are type-scoped (a column retyped here keeps only the format and
 * rules its new type can express), structure is validated by `Structure`'s
 * own sanitizers in ordinal space, and named queries keep their shape rules.
 *
 * WHAT THE FORM CAN CHANGE
 *
 *  - the name, every display setting the template carries (style, accent,
 *    page size and the visitor rows-per-page switch, responsive mode,
 *    search, fuzzy search, filter builder, exports, footer, the fixed header
 *    and pinned columns, the date order -- including "leave each table's
 *    own" -- and the opt-in column retyping);
 *  - per column: label (the match key), type, currency, visibility,
 *    sorting, filtering, filter style, priority, width and subtitle, or
 *    REMOVE the column; and one ADDED column (label + type) per save;
 *  - per column group: its label, or remove the group;
 *  - the merge column and the row-grouping column;
 *  - per filter preset / saved view: remove it. Their conditions are
 *    authored where they can be checked -- on a table's Display tab -- and
 *    travel into a template by "Save as template"; a template has no column
 *    TYPES of a real table to check an operator against until it is applied.
 *
 * REMOVING A COLUMN SHIFTS ORDINALS, so every structure reference is remapped
 * through an old->new ordinal map. The atomic rules match the apply's: a
 * group that loses a member is dropped whole (a "Q1" header over two of its
 * three months is a wrong table), a named query that names a removed column
 * is dropped whole (it would be a different query under the same name), a
 * subtitle on a removed column goes with it, and a merge/grouping column
 * that was removed becomes "none".
 *
 * Checkboxes are explicit: an unchecked box is absent from a form POST, so an
 * absent flag is FALSE here (never "keep the old value"), exactly as the
 * Display tab's own save reads them.
 *
 * Pure PHP, no WordPress -- unit tested as a bare TestCase.
 *
 * @since 3.28.0
 */
final class TemplateEdit {

	/**
	 * @param array<mixed> $raw The unslashed `tpl` POST subtree.
	 * @return array{status:string,template:?Template} status is `ok`,
	 *         `name_empty`, `no_columns` or `too_large`.
	 */
	public static function apply( Template $current, array $raw ): array {
		$old_columns = $current->columns();
		$old_set     = $current->settings();
		$posted      = is_array( $raw['columns'] ?? null ) ? $raw['columns'] : array();

		$columns   = array();
		$map       = array();
		$subtitles = array();
		foreach ( $old_columns as $ordinal => $column ) {
			$in = is_array( $posted[ $ordinal ] ?? null ) ? $posted[ $ordinal ] : null;
			if ( null !== $in && ! empty( $in['remove'] ) ) {
				continue;
			}
			$map[ $ordinal ] = count( $columns );

			if ( null === $in ) {
				$columns[] = $column;
				$sub       = $old_set['subheader'][ $ordinal ] ?? '';
			} else {
				$columns[] = self::edited_column( $column, $in );
				$sub       = $in['subtitle'] ?? '';
			}
			if ( is_string( $sub ) && '' !== trim( $sub ) ) {
				$subtitles[ $map[ $ordinal ] ] = $sub;
			}
		}

		$add = is_array( $raw['add'] ?? null ) ? $raw['add'] : array();
		if ( is_string( $add['label'] ?? null ) && '' !== trim( $add['label'] ) ) {
			$type      = is_string( $add['type'] ?? null ) && ColumnType::is_valid( $add['type'] ) ? $add['type'] : ColumnType::TEXT;
			$columns[] = array(
				'label'  => $add['label'],
				'type'   => $type,
				'filter' => 'auto',
			);
		}

		if ( array() === $columns ) {
			return self::answer( 'no_columns' );
		}

		$settings = self::edited_settings( is_array( $raw['settings'] ?? null ) ? $raw['settings'] : array(), $map );

		$settings['subheader']      = $subtitles;
		$settings['column_groups']  = self::edited_groups( $old_set, is_array( $raw['groups'] ?? null ) ? $raw['groups'] : array(), $map );
		$settings['filter_presets'] = self::kept_queries( $old_set['filter_presets'] ?? array(), is_array( $raw['presets'] ?? null ) ? $raw['presets'] : array(), $map );
		$settings['saved_views']    = self::kept_queries( $old_set['saved_views'] ?? array(), is_array( $raw['views'] ?? null ) ? $raw['views'] : array(), $map );

		$name = is_string( $raw['name'] ?? null ) ? $raw['name'] : $current->name();

		$named = Template::from_array(
			array(
				'name'    => $name,
				'columns' => array( array( 'label' => 'x' ) ),
			),
			false
		);
		if ( null === $named ) {
			return self::answer( 'name_empty' );
		}

		$next = Template::from_array(
			array(
				'id'         => $current->id(),
				'name'       => $name,
				'created_at' => $current->created_at(),
				'columns'    => $columns,
				'settings'   => $settings,
			),
			false
		);

		if ( null === $next ) {
			// Past the column bound or the byte bound: a refusal, never a truncation.
			return self::answer( 'too_large' );
		}

		return array(
			'status'   => 'ok',
			'template' => $next->with_id( $current->id() ),
		);
	}

	/**
	 * One column with the form's fields laid over it. Format and rules are
	 * NOT on the form; they are carried and re-scoped to the (possibly new)
	 * type by `Template::from_array()`.
	 *
	 * @param array<string,mixed> $column
	 * @param array<mixed>        $in
	 * @return array<string,mixed>
	 */
	private static function edited_column( array $column, array $in ): array {
		foreach ( array( 'label', 'type', 'currency', 'filter', 'width' ) as $field ) {
			if ( is_string( $in[ $field ] ?? null ) ) {
				$column[ $field ] = $in[ $field ];
			}
		}
		if ( isset( $in['priority'] ) && is_numeric( $in['priority'] ) ) {
			$column['priority'] = max( 1, min( 9, (int) $in['priority'] ) );
		}
		foreach ( array( 'visible', 'sortable', 'filterable' ) as $flag ) {
			$column[ $flag ] = ! empty( $in[ $flag ] );
		}

		return $column;
	}

	/**
	 * The edit form's size list: a short comma-separated text ("10, 25, 0"),
	 * every number read as a digit run and then re-normalized by
	 * {@see PageLength::sizes()} (0 = every row), so nothing but a bounded list
	 * of whole sizes ever reaches the template.
	 *
	 * @param mixed $raw The posted text.
	 * @return list<int>
	 */
	private static function sizes_from_text( $raw ): array {
		if ( ! is_string( $raw ) || false === preg_match_all( '/\d+/', substr( $raw, 0, 120 ), $found ) ) {
			return array();
		}
		return PageLength::sizes( $found[0] );
	}

	/**
	 * The display settings, read EXPLICITLY from the form (an unchecked box
	 * is false). Each value is a raw candidate; `Template::from_array()`
	 * decides what survives.
	 *
	 * @param array<mixed>  $in
	 * @param array<int,int> $map Old ordinal => new ordinal.
	 * @return array<string,mixed>
	 */
	private static function edited_settings( array $in, array $map ): array {
		$exports = is_array( $in['exports'] ?? null ) ? $in['exports'] : array();
		$footer  = is_array( $in['footer'] ?? null ) ? $in['footer'] : array();
		$fixed   = is_array( $in['fixed_layout'] ?? null ) ? $in['fixed_layout'] : array();

		return array(
			'preset'              => $in['preset'] ?? null,
			'accent'              => $in['accent'] ?? null,
			'page_size'           => $in['page_size'] ?? null,
			'page_length_choices' => ! empty( $in['page_length_choices'] ),
			'page_length_sizes'   => self::sizes_from_text( $in['page_length_sizes'] ?? '' ),
			'responsive'          => $in['responsive'] ?? null,
			'global_search'       => ! empty( $in['global_search'] ),
			'fuzzy_search'        => ! empty( $in['fuzzy_search'] ),
			'filter_builder'      => ! empty( $in['filter_builder'] ),
			'exports'             => array(
				'csv'   => ! empty( $exports['csv'] ),
				'copy'  => ! empty( $exports['copy'] ),
				'print' => ! empty( $exports['print'] ),
			),
			'footer'              => array(
				'label' => is_string( $footer['label'] ?? null ) ? $footer['label'] : '',
				'sums'  => ! empty( $footer['sums'] ),
			),
			'fixed_layout'        => array(
				'header'      => ! empty( $fixed['header'] ),
				'cols'        => $fixed['cols'] ?? 0,
				'max_height'  => $fixed['max_height'] ?? null,
				'page_header' => ! empty( $fixed['page_header'] ),
				'page_offset' => $fixed['page_offset'] ?? 0,
				'end_cols'    => $fixed['end_cols'] ?? 0,
				'footer'      => ! empty( $fixed['footer'] ),
			),
			'date_order'          => is_string( $in['date_order'] ?? null ) ? $in['date_order'] : '',
			'retype_columns'      => ! empty( $in['retype_columns'] ),
			'merge_rows'          => self::mapped_ordinal( $in['merge_rows'] ?? '', $map ),
			'group_by'            => self::mapped_ordinal( $in['group_by'] ?? '', $map ),
		);
	}

	/**
	 * A posted ordinal ('' = none) through the old->new map; a removed or
	 * unknown column is none.
	 *
	 * @param mixed          $value
	 * @param array<int,int> $map
	 */
	private static function mapped_ordinal( $value, array $map ): ?int {
		if ( ! is_numeric( $value ) ) {
			return null;
		}

		return $map[ (int) $value ] ?? null;
	}

	/**
	 * @param array<string,mixed> $old_set
	 * @param array<mixed>        $posted
	 * @param array<int,int>      $map
	 * @return list<array{label:mixed,columns:list<int>}>
	 */
	private static function edited_groups( array $old_set, array $posted, array $map ): array {
		$out = array();
		foreach ( is_array( $old_set['column_groups'] ?? null ) ? $old_set['column_groups'] : array() as $index => $group ) {
			$in = is_array( $posted[ $index ] ?? null ) ? $posted[ $index ] : array();
			if ( ! empty( $in['remove'] ) || ! is_array( $group['columns'] ?? null ) ) {
				continue;
			}
			$members = array();
			foreach ( $group['columns'] as $ordinal ) {
				if ( ! isset( $map[ $ordinal ] ) ) {
					continue 2;
				}
				$members[] = $map[ $ordinal ];
			}
			$out[] = array(
				'label'   => is_string( $in['label'] ?? null ) ? $in['label'] : ( $group['label'] ?? '' ),
				'columns' => $members,
			);
		}

		return $out;
	}

	/**
	 * The stored named queries minus those the form removed, remapped; an
	 * entry naming a removed column is dropped whole.
	 *
	 * @param mixed          $stored
	 * @param array<mixed>   $posted
	 * @param array<int,int> $map
	 * @return list<array<string,mixed>>
	 */
	private static function kept_queries( $stored, array $posted, array $map ): array {
		$out = array();
		foreach ( is_array( $stored ) ? $stored : array() as $index => $entry ) {
			$in = is_array( $posted[ $index ] ?? null ) ? $posted[ $index ] : array();
			if ( ! empty( $in['remove'] ) || ! is_array( $entry ) ) {
				continue;
			}
			foreach ( array( 'conditions', 'sorts' ) as $list ) {
				if ( ! is_array( $entry[ $list ] ?? null ) ) {
					continue;
				}
				foreach ( $entry[ $list ] as $i => $row ) {
					if ( ! is_array( $row ) || ! isset( $map[ $row['column'] ?? -1 ] ) ) {
						continue 3;
					}
					$entry[ $list ][ $i ]['column'] = $map[ $row['column'] ];
				}
			}
			if ( is_array( $entry['columns'] ?? null ) ) {
				foreach ( $entry['columns'] as $i => $ordinal ) {
					if ( ! isset( $map[ $ordinal ] ) ) {
						continue 2;
					}
					$entry['columns'][ $i ] = $map[ $ordinal ];
				}
			}
			$out[] = $entry;
		}

		return $out;
	}

	/**
	 * @return array{status:string,template:?Template}
	 */
	private static function answer( string $status ): array {
		return array(
			'status'   => $status,
			'template' => null,
		);
	}
}
