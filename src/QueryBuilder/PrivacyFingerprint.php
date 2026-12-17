<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * The join slice's fingerprint approach (Join\JoinFingerprint), applied to a
 * site query: WHAT THE POLICY SAID about everything the definition reads,
 * hashed at build time and re-derived at every visitor read.
 *
 * The payload is, for every table (joined or read by a subquery --
 * `Definition::table_names()`): its name and the policy's verdict on it;
 * and for every (table, column) the definition references anywhere
 * (`Definition::referenced()`): the column's class -- plain, personal or
 * secret. It moves when a site owner's filter removes a table from the
 * allow-list, escalates a column to personal or secret, or when a plugin
 * update classifies a used column differently. A table whose stored
 * fingerprint no longer matches is DARK (QueryGuard) until it is refreshed
 * -- and the refresh re-validates the definition under the CURRENT policy,
 * so a column that became secret refuses the refresh outright.
 *
 * It deliberately does NOT cover the rows, the schema's types, or anything
 * the table's own Columns tab controls: those cannot change what the policy
 * permits. The visibility of personal columns is checked LIVE by QueryGuard
 * instead, because it is the table's own setting, not a policy fact.
 *
 * Pure PHP.
 *
 * @since 3.19.0
 */
final class PrivacyFingerprint {

	public static function compute( Definition $definition, SchemaPolicy $policy ): string {
		$tables = array();
		foreach ( $definition->table_names() as $name ) {
			$tables[] = array( $name, $policy->table_refusal( $name ) ?? 'allowed' );
		}

		$columns = array();
		foreach ( $definition->referenced() as $ref ) {
			$columns[] = array( $ref[0], $ref[1], $policy->column_class( $ref[0], $ref[1] ) );
		}

		// A fixed-shape list, so two different states cannot serialize alike.
		return hash( 'sha256', (string) json_encode( array( 'qp1', $tables, $columns ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure PHP by design; identifiers and enums only.
	}
}
