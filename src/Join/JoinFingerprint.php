<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Join;

use Ops404DataTables\Frontend\ManagedView;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The two fingerprints a join stores per input -- and the difference between
 * them is the difference between "out of date" and "may expose something".
 *
 * DATA. The input's id, active batch and revision. It moves when the input
 * is refreshed, edited or re-saved: the join result no longer reflects the
 * input, so it is STALE (a badge and a Rebuild -- the result still serves,
 * because it exposes nothing the input did not expose when it was built).
 *
 * PRIVACY. Everything that decides what a visitor may read of the input
 * FOR THIS JOIN: its id, source type, template flag and managed/live state;
 * its hidden-row ids; and, for each column the join uses (the key and every
 * copied column), whether it exists and whether it is visible. It moves when
 * an administrator hides a row or a column the join has already copied, when
 * the input becomes a managed or private table, or when it is replaced.
 * The result copied VALUES, so it cannot notice on its own; a moved privacy
 * fingerprint puts the join DARK (JoinGuard) until a rebuild recomputes it.
 *
 * The privacy fingerprint deliberately does NOT cover columns the join does
 * not use, the input's row values, or its display settings: none of those
 * can change what the join exposes.
 *
 * Pure PHP over a TableDef.
 *
 * @since 3.14.0
 */
final class JoinFingerprint {

	public static function data( TableDef $table ): string {
		return hash( 'sha256', 'jd1|' . $table->id() . '|' . $table->active_batch_id() . '|' . $table->revision() );
	}

	/**
	 * @param list<string> $used_keys The column keys the join reads from this table.
	 */
	public static function privacy( TableDef $table, array $used_keys ): string {
		$used = array_values( array_unique( array_map( 'strval', $used_keys ) ) );
		sort( $used );

		$columns = array();
		foreach ( $used as $key ) {
			$column          = $table->columns()->get( $key );
			$columns[ $key ] = null === $column ? 'missing' : ( $column->is_visible() ? 'visible' : 'hidden' );
		}

		// The payload is a fixed-shape list, not a map keyed by anything a
		// request chose, so two different states cannot serialize alike.
		$payload = array(
			'jp1',
			$table->id(),
			$table->source_type(),
			$table->is_template(),
			ManagedView::applies_stored( $table ),
			$table->hidden_rows()->ids(),
			$columns,
		);

		return hash( 'sha256', (string) json_encode( $payload ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure PHP by design (unit-tested with no WordPress loaded); the payload is ids, enums and booleans, which encode identically under wp_json_encode().
	}

	/**
	 * Both fingerprints for both sides of a spec, from live tables.
	 *
	 * @return array{left:array{data:string,privacy:string},right:array{data:string,privacy:string}}
	 */
	public static function inputs( JoinSpec $spec, TableDef $left, TableDef $right ): array {
		return array(
			'left'  => array(
				'data'    => self::data( $left ),
				'privacy' => self::privacy( $left, $spec->used_keys( JoinSpec::SIDE_LEFT ) ),
			),
			'right' => array(
				'data'    => self::data( $right ),
				'privacy' => self::privacy( $right, $spec->used_keys( JoinSpec::SIDE_RIGHT ) ),
			),
		);
	}
}
