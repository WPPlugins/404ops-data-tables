<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * PERSONAL DATA NEVER REACHES A VISITOR THROUGH A SITE QUERY -- the join
 * slice's fail-closed guard (Join\JoinGuard), applied to the query builder's
 * tables.
 *
 * A site-query table (source `site_query`) copied rows out of the site's own
 * database. `is_dark()` answers true -- the table is served like an
 * unpublished managed view, the bounded "temporarily unavailable" state, on
 * every visitor surface -- when:
 *
 *  - BROKEN: its stored definition is missing, malformed or unparseable;
 *  - POLICY: the privacy fingerprint it was built under no longer matches the
 *    CURRENT policy's answer for what it reads (PrivacyFingerprint): a table
 *    left the allow-list, a used column was escalated to personal or secret.
 *    A refresh re-validates under the current policy and re-stamps it;
 *  - PERSONAL: any output column the policy classifies personal is VISIBLE
 *    in the table. The builder imports personal columns hidden; an
 *    administrator who shows one on the Columns tab keeps the table
 *    admin-only until it is hidden again or removed from the query.
 *
 * THE CHOKE POINT IS THE JOIN'S. `Join\JoinGuard::is_dark()` delegates here
 * for `site_query` tables, and every visitor read already asks it --
 * `Frontend\ManagedView::applies()` (renderer, server page route, children,
 * detail page, public write surface) and, directly, the Pro `Policy::read()`
 * seam (public shell, query, facet, export, view, charts). A site query is
 * also never a join input (`Join\JoinEligibility`: `site_query`), so a copy
 * of a copy cannot outlive this guard.
 *
 * Pure over (TableDef, SchemaPolicy) -- no database read at all: the verdicts
 * and classes are policy facts, and column visibility is the TableDef's.
 * `is_dark()` memoizes per TableDef instance, like JoinGuard.
 *
 * Admin surfaces (data grid, admin export, authenticated REST, the builder's
 * own preview) still read a dark site query: they belong to
 * `manage_options`, who can read the database anyway.
 *
 * @since 3.19.0
 */
final class QueryGuard {

	public const STATE_OK       = 'ok';
	public const STATE_POLICY   = 'policy';
	public const STATE_PERSONAL = 'personal';
	public const STATE_BROKEN   = 'broken';

	/** @var \WeakMap<TableDef,bool>|null */
	private static ?\WeakMap $memo = null;

	public static function is_dark( TableDef $table ): bool {
		if ( Sources::SITE_QUERY !== $table->source_type() ) {
			return false;
		}
		if ( null === self::$memo ) {
			self::$memo = new \WeakMap();
		}
		if ( self::$memo->offsetExists( $table ) ) {
			return (bool) self::$memo->offsetGet( $table );
		}

		$dark = self::STATE_OK !== self::state( $table, SitePolicy::current() );
		self::$memo->offsetSet( $table, $dark );

		return $dark;
	}

	/**
	 * @return string One of the STATE_* constants.
	 */
	public static function state( TableDef $table, SchemaPolicy $policy ): string {
		if ( Sources::SITE_QUERY !== $table->source_type() ) {
			return self::STATE_OK;
		}

		$ref = SiteQueryRef::from_json( $table->source_ref() );
		if ( null === $ref ) {
			return self::STATE_BROKEN;
		}

		if ( ! hash_equals( $ref->privacy(), PrivacyFingerprint::compute( $ref->definition(), $policy ) ) ) {
			return self::STATE_POLICY;
		}

		return array() === self::visible_personal( $table, $ref->definition(), $policy ) ? self::STATE_OK : self::STATE_PERSONAL;
	}

	/**
	 * The labels of the table's VISIBLE columns that the policy classifies
	 * personal. Output column N of the definition is stored under key `cN`
	 * (the service mints them in select order); a column the administrator
	 * deleted is simply not exposed.
	 *
	 * @return list<string>
	 */
	public static function visible_personal( TableDef $table, Definition $definition, SchemaPolicy $policy ): array {
		$tables = $definition->tables();
		$out    = array();
		foreach ( $definition->columns() as $i => $column ) {
			if ( SchemaPolicy::CLASS_PERSONAL !== Compiler::output_class( $policy, $tables[ $column['t'] ]['name'], $column['c'], $column['agg'] ?? '' ) ) {
				continue;
			}
			$def = $table->columns()->get( 'c' . ( $i + 1 ) );
			if ( null !== $def && $def->is_visible() ) {
				$out[] = $def->label();
			}
		}

		return $out;
	}
}
