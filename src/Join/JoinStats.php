<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

defined( 'ABSPATH' ) || exit;

/**
 * What one build read and wrote -- counts only, never a value.
 *
 * `blank_*` counts rows whose key cell was empty; `unusable_*` counts rows
 * whose key cell was non-empty but not a usable key of the join's family
 * (a text longer than the bound, an unparseable number). Both are "skipped"
 * for matching. `unmatched_left` counts left rows whose key was usable but
 * found no right row -- which includes a right row that is HIDDEN from
 * visitors (the join never sees it), so the number is deliberately not
 * broken down further: a report must not let an administrator distinguish
 * "no such key" from "hidden key" for the visitors' benefit either.
 *
 * @since 3.14.0
 */
final class JoinStats {

	public int $left_rows      = 0;
	public int $right_rows     = 0;
	public int $out_rows       = 0;
	public int $unmatched_left = 0;
	public int $blank_left     = 0;
	public int $unusable_left  = 0;
	public int $blank_right    = 0;
	public int $unusable_right = 0;
	public int $dropped_left   = 0;
	/** Since 3.28.0: right rows a right/full join returned without a left match. */
	public int $unmatched_right = 0;
	public int $built_at        = 0;

	/** @return array<string,int> */
	public function to_array(): array {
		return array(
			'left_rows'       => $this->left_rows,
			'right_rows'      => $this->right_rows,
			'out_rows'        => $this->out_rows,
			'unmatched_left'  => $this->unmatched_left,
			'blank_left'      => $this->blank_left,
			'unusable_left'   => $this->unusable_left,
			'blank_right'     => $this->blank_right,
			'unusable_right'  => $this->unusable_right,
			'dropped_left'    => $this->dropped_left,
			'unmatched_right' => $this->unmatched_right,
			'built_at'        => $this->built_at,
		);
	}

	/**
	 * Type-defensive: anything that is not a non-negative int is 0.
	 *
	 * @param mixed $raw
	 */
	public static function from_array( $raw ): self {
		$stats = new self();
		if ( ! is_array( $raw ) ) {
			return $stats;
		}

		foreach ( array_keys( $stats->to_array() ) as $field ) {
			if ( isset( $raw[ $field ] ) && is_int( $raw[ $field ] ) && $raw[ $field ] >= 0 ) {
				$stats->{$field} = $raw[ $field ];
			}
		}

		return $stats;
	}
}
