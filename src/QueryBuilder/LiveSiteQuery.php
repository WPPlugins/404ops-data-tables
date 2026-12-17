<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): QueryBuilderException carries a fixed reason code and no request text; it is rendered through QueryMessages and escaped at output.

/**
 * A LIVE site query (dt#29, origin dt#19 P03): a query-builder table whose
 * stored, administrator-authored definition runs AT VIEW TIME instead of
 * being served from its snapshot.
 *
 * THE SAME TIERING AS LIVE EXTERNAL TABLES (DbConnector\LiveTables): free
 * holds the marker (in the protected `source_ref`, see SiteQueryRef), the
 * builder's "serve live" choice and the honest "no add-on, unavailable"
 * degradation; SERVING is the licensed add-on's (`Pro\LiveQuery`). Free asks
 * only the existing `LiveTables::AVAILABLE_FILTER` whether to OFFER the
 * choice -- it never asks a licence to turn anything on. A live table on a
 * site without the add-on is a separately managed view with no manager:
 * `ManagedView::applies_stored()` answers true and every visitor surface
 * shows the bounded unavailable state, never the (possibly old) snapshot
 * under a "live" label.
 *
 * WHAT A VISITOR CONTROLS: the page number. Nothing else. The SQL is the
 * Compiler's, from the stored definition, re-proved against the CURRENT
 * catalog and policy on every uncached read; the page size is the table's
 * own; the window never reaches past the definition's LIMIT (5,000 at
 * most); every statement carries the execution cap. The QueryGuard rules
 * stand unchanged: a moved privacy fingerprint or a visible personal column
 * puts a live table dark exactly as it does a snapshot.
 *
 * CACHING BOUNDS: every page result is cached for the table's `ttl` -- one of
 * TTLS, never less than a minute -- so anonymous traffic reaches the site
 * database at most once per page per cache period, however many visitors
 * read it.
 *
 * WHO MAY AUTHOR: `Menu::CAPABILITY` (`manage_options`), the query builder's
 * own capability, checked by SiteQuerySourceService before it writes the
 * marker; the marker can only be written there.
 *
 * Pure over a TableDef, except `available()` (one filter).
 *
 * @since 3.28.0
 */
final class LiveSiteQuery {

	/** The allowed cache periods, in seconds: 1, 5, 15 and 60 minutes. */
	public const TTLS = array( 60, 300, 900, 3600 );

	public const DEFAULT_TTL = 300;

	/**
	 * Whether this table is a live site query: a site-query table whose
	 * stored ref parses AND carries a valid live marker. A ref that does not
	 * parse is not "live" here -- it is BROKEN, which QueryGuard keeps dark.
	 */
	public static function applies( TableDef $table ): bool {
		return null !== self::ttl( $table );
	}

	/**
	 * The live cache period in seconds, or null for a snapshot (or not a site query).
	 */
	public static function ttl( TableDef $table ): ?int {
		if ( Sources::SITE_QUERY !== $table->source_type() ) {
			return null;
		}
		$ref = SiteQueryRef::from_json( $table->source_ref() );

		return null === $ref ? null : $ref->live_ttl();
	}

	/**
	 * Whether something on this site serves live tables -- the same filter
	 * the database connector's "Serve live" consults (free's answer is no).
	 */
	public static function available(): bool {
		return (bool) apply_filters( LiveTables::AVAILABLE_FILTER, false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- LiveTables::AVAILABLE_FILTER is the literal, properly-prefixed constant 'ops404_data_tables_live_query_available'.
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * A requested live setting, validated: null = snapshot, otherwise an
	 * allowed ttl. `$raw` is the REST body's `live` member: absent/false/
	 * `{"enabled":false}` = snapshot; `{"enabled":true,"ttl":N}` = live.
	 *
	 * @param mixed $raw
	 * @throws QueryBuilderException BAD_LIVE.
	 */
	public static function parse_request( $raw ): ?int {
		if ( null === $raw || false === $raw ) {
			return null;
		}
		if ( ! is_array( $raw ) ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_LIVE );
		}
		if ( true !== ( $raw['enabled'] ?? false ) ) {
			return null;
		}
		$ttl = $raw['ttl'] ?? self::DEFAULT_TTL;
		if ( is_string( $ttl ) && 1 === preg_match( '/^[0-9]{1,5}$/D', $ttl ) ) {
			$ttl = (int) $ttl;
		}
		if ( ! is_int( $ttl ) || ! in_array( $ttl, self::TTLS, true ) ) {
			throw new QueryBuilderException( QueryBuilderException::BAD_LIVE );
		}

		return $ttl;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
