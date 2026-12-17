<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the table's ROW-IDENTITY STATE across a refresh (dt#29, origin
 * #23 P12): the hidden-row set, the merged-cell map and the per-cell style
 * overrides are all keyed by row ID, and a resync mints new row ids -- so
 * without this they point at rows that no longer exist after every refresh
 * (hidden rows silently become visible, merges and styles silently vanish).
 *
 * The carry is BY SOURCE-SIDE IDENTITY: the table's key column
 * (`SourceOverlay::key_column()`), whose value names the same row in the old
 * batch and the new one. A merge or source-declared state never rides on a
 * positional guess here: positions are honest only when the SOURCE declares
 * them itself (a workbook's merged ranges, TablePress's markers) and those
 * are re-derived from the source, not carried (`Import\DeclaredRowState`).
 *
 * MERGES ARE RE-APPLIED ONLY WHERE THEY STILL HOLD. A merge hides the cells
 * it covers, so carrying one onto rows whose covered cells now hold data
 * would hide source data. A carried merge is kept only when every row it
 * covers came across AND its cells still conform to the span model (a
 * colspan's covered cells empty; a rowspan's covered lead-column cells equal
 * to the lead's value, the block's other columns empty). Anything else is
 * DROPPED AND COUNTED -- the refresh report names how many merges could not
 * be re-applied, never pretends.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @since 3.28.0
 */
final class RowStateCarry {

	/**
	 * The hidden set, re-keyed. A row whose key is gone from the source is
	 * gone from the table: there is nothing left to hide.
	 *
	 * @param array<int,string> $old_keys Old row id => its key value.
	 * @param array<string,int> $new_ids  Key value => new row id.
	 * @return array{ids:list<int>,carried:int,gone:int}
	 */
	public static function hidden( HiddenRows $old, array $old_keys, array $new_ids ): array {
		$ids  = array();
		$gone = 0;
		foreach ( $old->ids() as $old_id ) {
			$new = self::map( $old_id, $old_keys, $new_ids );
			if ( null === $new ) {
				++$gone;
				continue;
			}
			$ids[] = $new;
		}

		return array(
			'ids'     => $ids,
			'carried' => count( $ids ),
			'gone'    => $gone,
		);
	}

	/**
	 * One column's style overrides, re-keyed; rows that left drop out.
	 *
	 * @param array<int,string> $old_keys
	 * @param array<string,int> $new_ids
	 */
	public static function styles( CellStyles $old, array $old_keys, array $new_ids ): CellStyles {
		$next = array();
		foreach ( $old->to_array() as $old_id => $style ) {
			$new = self::map( (int) $old_id, $old_keys, $new_ids );
			if ( null !== $new ) {
				$next[ $new ] = $style;
			}
		}

		return CellStyles::from_array( $next );
	}

	/**
	 * The merged-cell map, re-keyed merge by merge.
	 *
	 * @param array<int,string>                   $old_keys Old row id => key value.
	 * @param array<string,int>                   $new_ids  Key value => new row id.
	 * @param array<int,array<string,string>>     $new_data New row id => its landed cells (at least every row a carried merge touches).
	 * @param array<int,string>                   $order    The table's full column order.
	 * @return array{spans:array<int,array<string,int|array{r?:int,of?:int,c?:int}>>,kept:int,dropped:int}
	 */
	public static function spans( CellSpans $old, array $old_keys, array $new_ids, array $new_data, array $order ): array {
		$map = $old->to_array();

		// Group every entry by the merge it belongs to: a lead (int or `r`)
		// owns itself; a covered cell (`of`) belongs to its lead's merge.
		$merges = array();
		foreach ( $map as $row_id => $columns ) {
			foreach ( $columns as $col => $entry ) {
				$lead                           = is_array( $entry ) && isset( $entry['of'] ) ? (int) $entry['of'] : (int) $row_id;
				$merges[ $lead . '|' . $col ][] = array(
					'row'   => (int) $row_id,
					'col'   => (string) $col,
					'entry' => $entry,
				);
			}
		}

		$at      = array_flip( $order );
		$spans   = array();
		$kept    = 0;
		$dropped = 0;

		foreach ( $merges as $id => $parts ) {
			list( $lead_id, $col ) = explode( '|', (string) $id, 2 );
			$lead_entry            = $map[ (int) $lead_id ][ $col ] ?? null;

			// A covered cell whose lead is not in the map (an orphan) is
			// inert today and stays out: nothing to re-apply.
			if ( null === $lead_entry || ( is_array( $lead_entry ) && isset( $lead_entry['of'] ) ) || ! isset( $at[ $col ] ) ) {
				++$dropped;
				continue;
			}

			$new_lead = self::map( (int) $lead_id, $old_keys, $new_ids );
			$width    = CellSpans::columns_of( $lead_entry );
			$covered  = array_slice( $order, $at[ $col ] + 1, $width - 1 );
			$ok       = null !== $new_lead && isset( $new_data[ $new_lead ] ) && count( $covered ) === $width - 1;
			$rows     = array();

			if ( $ok ) {
				$lead_data = $new_data[ $new_lead ];
				$ok        = self::empty_cells( $lead_data, $covered );
				foreach ( $parts as $part ) {
					if ( ! $ok || $part['row'] === (int) $lead_id ) {
						continue;
					}
					$new_row = self::map( $part['row'], $old_keys, $new_ids );
					if ( null === $new_row || ! isset( $new_data[ $new_row ] ) || $new_row === $new_lead ) {
						$ok = false;
						break;
					}
					$cells = $new_data[ $new_row ];
					// A rowspan's covered cell is FILLED with the lead's value;
					// a block's other columns are empty in every row.
					$ok     = ( $cells[ $col ] ?? '' ) === ( $lead_data[ $col ] ?? '' ) && self::empty_cells( $cells, $covered );
					$rows[] = array( $new_row, $part['entry'] );
				}
			}

			if ( ! $ok || null === $new_lead ) {
				++$dropped;
				continue;
			}

			$spans[ $new_lead ][ $col ] = $lead_entry;
			foreach ( $rows as $row ) {
				$entry      = $row[1];
				$entry_next = array( 'of' => $new_lead );
				if ( is_array( $entry ) && isset( $entry['c'] ) ) {
					$entry_next['c'] = (int) $entry['c'];
				}
				$spans[ $row[0] ][ $col ] = $entry_next;
			}
			++$kept;
		}

		ksort( $spans );

		return array(
			'spans'   => $spans,
			'kept'    => $kept,
			'dropped' => $dropped,
		);
	}

	/**
	 * @param array<string,string> $cells
	 * @param list<string>         $keys
	 */
	private static function empty_cells( array $cells, array $keys ): bool {
		foreach ( $keys as $key ) {
			if ( '' !== ( $cells[ $key ] ?? '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<int,string> $old_keys
	 * @param array<string,int> $new_ids
	 */
	private static function map( int $old_id, array $old_keys, array $new_ids ): ?int {
		if ( ! isset( $old_keys[ $old_id ] ) ) {
			return null;
		}

		return $new_ids[ $old_keys[ $old_id ] ] ?? null;
	}
}
