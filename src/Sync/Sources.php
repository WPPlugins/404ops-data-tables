<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sync;

/**
 * The `source_type` vocabulary, in one place.
 *
 * These strings were previously written as literals in six files -- the
 * importer, the import screen, the TablePress importer, the list table's
 * label map, and now the scheduler. A typo in any one of them does not fail
 * anywhere: `find_by_source( 'tablepres', ... )` simply finds nothing and
 * imports a duplicate table, and a table saved as `'URL'` is quietly not
 * syncable. Constants make that a fatal instead of a silent wrong answer.
 *
 * @since 1.2.0
 */
final class Sources {
	public const PRIVATE_JSON = 'private_json';
	/** Versioned Free safety/adapter contract required by the paid private source implementation. */
	public const PRIVATE_BRIDGE_VERSION = 1;

	/** Rows typed into the editor; nothing to re-read. */
	public const MANUAL = 'manual';

	/** A one-off upload. Since 2.6.0 the file ALSO stays in a private store (see `SourceFileStore`) so the table can be refreshed; pre-2.6.0 tables keep the name-only ref. */
	public const CSV      = 'csv';
	public const XLSX     = 'xlsx';
	public const JSON     = 'json';
	public const JSON_URL = 'json_url';

	/**
	 * A legacy .xls (BIFF 8, Excel 97-2003) upload (dt#23, P12). Read by the
	 * hand-rolled OLE + BIFF 8 parser; BIFF 5 and earlier are refused by
	 * name, as are password-protected workbooks.
	 *
	 * @since 2.9.0
	 */
	public const XLS = 'xls';

	/**
	 * An OpenDocument Spreadsheet (.ods) upload (dt#23, P12): the zip's
	 * content.xml through the repo's canonical-safe XML guard, with the
	 * caps the XML source itself carries.
	 *
	 * @since 2.9.0
	 */
	public const ODS = 'ods';

	/**
	 * An XML file upload, mapped by record element (dt#18, P02).
	 *
	 * @since 2.6.0
	 */
	public const XML = 'xml';

	/**
	 * A developer-registered PHP array (dt#18, P02). Registered through the
	 * `ops404_data_tables_php_sources` filter; the source_ref is the
	 * registration key, so a refresh re-reads the live registration.
	 *
	 * @since 2.6.0
	 */
	public const PHP_ARRAY = 'php_array';

	/** A TablePress table on this same site, re-readable from the database. */
	public const TABLEPRESS = 'tablepress';

	/**
	 * A Ninja Tables table on this same site, imported by
	 * `Import\NinjaTablesImporter` (source_ref = the Ninja post id).
	 * Re-imported from its own screen, not by the scheduled sync.
	 *
	 * @since 3.17.0
	 */
	public const NINJA_TABLES = 'ninja_tables';

	/**
	 * A Visualizer chart's (or table's) stored data on this same site,
	 * imported by `Import\VisualizerImporter` (source_ref = the Visualizer
	 * post id, which the `[visualizer id=N]` compatibility shim resolves
	 * through). Re-imported from its own screen, not by the scheduled sync:
	 * a Visualizer chart filled from a remote source is a SNAPSHOT here.
	 *
	 * @since 3.22.0
	 */
	public const VISUALIZER = 'visualizer';

	/**
	 * A snapshot of this site's own WordPress content (dt#21, P10): posts,
	 * pages and public custom post types queried through normal WordPress
	 * visibility, with named custom fields (and ACF fields when ACF is
	 * active) as chosen columns. The source_ref is the query descriptor
	 * (JSON), so a refresh re-runs the SAME query against the CURRENT
	 * content. Manual refresh only: scheduled re-queries of content that
	 * changes under the reader are the named next slice's decision, not
	 * this one's side effect.
	 *
	 * @since 2.8.0
	 */
	public const WP_CONTENT = 'wp_content';

	/**
	 * A snapshot of this site's WooCommerce catalog (dt#21, P10): products
	 * queried through `wc_get_products()` -- the official read API -- with
	 * prices, stock, categories and tags as typed columns. The whole source
	 * exists only while WooCommerce is active (absent = the section is
	 * absent, never a locked stub); the source_ref is the query descriptor
	 * (JSON), so a refresh re-runs the SAME query against the CURRENT
	 * catalog. Product VARIATIONS are deliberately not rows (a named
	 * deferral: a variable product's parent imports as one row, its price
	 * cell showing the range's minimum WooCommerce reports for the parent).
	 * Like the WordPress-content snapshot, refresh runs by hand from the
	 * tables list plus the same auto-refresh vocabulary every other
	 * refreshable source carries.
	 *
	 * @since 3.3.0
	 */
	public const WOO_PRODUCT = 'woo_product';

	/**
	 * A snapshot of this site's WooCommerce ORDERS (dt#21 P10's orders
	 * half), read through `wc_get_orders()` and re-readable from the
	 * stored query on demand -- refreshable by hand and on a schedule like
	 * the products source, but ALWAYS gated behind `manage_woocommerce`:
	 * an order is customer data, and there is no public tail of one to
	 * relax into.
	 *
	 * @since 3.7.0
	 */
	public const WOO_ORDER = 'woo_order';

	/**
	 * A snapshot of this site's WooCommerce CUSTOMERS (dt#21 P10's customers
	 * half): the `customer`-role users, read through WooCommerce's own
	 * `WC_Customer` (there is no `wc_get_customers()`), re-readable from the
	 * stored query, and -- like orders -- ALWAYS gated behind
	 * `manage_woocommerce`: a customer list is personal data with no public
	 * tail.
	 *
	 * @since 3.8.0
	 */
	public const WOO_CUSTOMER = 'woo_customer';

	/**
	 * A snapshot of one table on an EXTERNAL MySQL server (dt#19 P03),
	 * re-readable from the stored connection on demand -- but not on a
	 * schedule: `SyncRunner::syncable_source_types()` deliberately does not
	 * list it, because a scheduled re-snapshot of a live database is the
	 * next slice's decision to make, not this one's side effect. Refresh
	 * runs through the connector screen's re-snapshot action, which goes
	 * through `DbConnector\SnapshotImporter`'s single import path.
	 *
	 * @since 2.6.0
	 */
	public const DB_MYSQL = 'db_mysql';

	/**
	 * A snapshot of one table on an EXTERNAL PostgreSQL server: the
	 * `PgDriver` implementation of the same `Driver` contract, through the
	 * same `SnapshotImporter` single import path as `DB_MYSQL` -- only the
	 * source_type records WHICH kind of external server the connection
	 * points at. The source_ref grammar is shared (`{connection_id}:{table}`,
	 * split on the first colon), and like MySQL snapshots these are manual
	 * re-snapshots only: `SyncRunner::syncable_source_types()` deliberately
	 * does not list this type either.
	 *
	 * @since 3.1.0
	 */
	public const DB_POSTGRES = 'db_postgres';

	/**
	 * A MATERIALIZED JOIN of two existing tables (dt#19 P03, first slice): a new
	 * ordinary table built from two others by key equality and stored like any
	 * table. The source_ref is an opaque build token, never a locator -- the
	 * definition lives in the `join_spec` table setting (Join\JoinSpec), and
	 * the rows are re-derived from the two input tables by hand
	 * (Join\JoinRefresher), never from a file or a network. Deliberately NOT
	 * in `FileRefreshService::refreshable_source_types()` or
	 * `SyncRunner::syncable_source_types()`: there is no scheduled or
	 * automatic rebuild in this slice, and a refresh must never re-read a
	 * join's inputs on a request the administrator did not make.
	 *
	 * @since 3.14.0
	 */
	public const JOIN = 'join';

	/**
	 * A snapshot of a query over THIS SITE'S OWN DATABASE, built with the
	 * visual query builder (dt#19 P03, second slice). The source_ref is the
	 * structured definition plus the privacy fingerprint it was built under
	 * (`QueryBuilder\SiteQueryRef`) -- never SQL: the server compiles the
	 * definition against the live schema and the allow-list on every create,
	 * save and refresh. Refreshable (FileRefreshService), so it is read-only
	 * to row edits (SourceGate) and carries the auto-refresh vocabulary; a
	 * refresh re-validates under the current policy. Guarded on every
	 * visitor surface by `QueryBuilder\QueryGuard` through Join\JoinGuard's
	 * choke point.
	 *
	 * @since 3.19.0
	 */
	public const SITE_QUERY = 'site_query';

	/**
	 * Whether a source_type is one of the connector's EXTERNAL DATABASE
	 * types (`DB_MYSQL`, `DB_POSTGRES`): one predicate so the screens'
	 * "which connector tables exist" scans and the Source tab's rules treat
	 * every driver alike without growing a per-driver branch each time one
	 * ships.
	 *
	 * @since 3.1.0
	 */
	public static function is_db( string $type ): bool {
		return self::DB_MYSQL === $type || self::DB_POSTGRES === $type;
	}

	/**
	 * A PRIVATE Google Sheet, read through Google's Sheets v4 values API
	 * with the site's stored service account (dt#20 P02). The source_ref is
	 * the `Sheets\SheetsSourceRef` descriptor (spreadsheet id, optional
	 * tab/range, header choice), so a refresh re-reads the SAME range
	 * through the CURRENTLY stored credentials. Manual refresh only, from
	 * the tables list: scheduled re-fetches are the named next slice's
	 * decision, and the credential store they would run unattended is this
	 * slice's honest boundary. The published-to-web CSV path stays a `url`
	 * source; this type exists for the sheet the admin never published.
	 *
	 * @since 2.9.0
	 */
	public const SHEETS = 'sheets';

	/**
	 * A CSV at an https address, re-readable on a schedule.
	 *
	 * @since 1.2.0
	 */
	public const URL = 'url';

	/**
	 * EVERY source type this build can actually produce, and no others.
	 *
	 * `TablesListTable` used to keep this map privately, with a standing
	 * instruction in its docblock: 'url' and 'sheets' had been listed there
	 * once, naming sources the plugin could not do, and were removed with the
	 * note "add a label here in the same change that ships a writer for its
	 * source type, not before". `url` is back because v1.2.0 ships that
	 * writer -- `Sync\RemoteSource`, `Sync\SyncRunner` and the Source tab
	 * that sets it. `sheets` is back for the same reason now (dt#20 P02):
	 * `Sheets\SheetsSourceService` is that writer -- a PRIVATE sheet read
	 * through Google's values API with the site's stored service account.
	 * A published-to-web sheet remains a plain `url` source; the two
	 * labels name two real, different readers.
	 *
	 * `column_default()` falls back to `ucfirst( $type )` for anything not
	 * listed, so an unknown value renders readably rather than fataling.
	 *
	 * @return array<string,string> value => label, for a <select>.
	 */
	public static function labels(): array {
		return array(
			self::PRIVATE_JSON => __( 'Private JSON API', '404ops-data-tables' ),
			self::MANUAL       => __( 'Manual', '404ops-data-tables' ),
			self::CSV          => __( 'CSV', '404ops-data-tables' ),
			self::XLSX         => __( 'Excel', '404ops-data-tables' ),
			self::XLS          => __( 'Excel 97-2003', '404ops-data-tables' ),
			self::ODS          => __( 'OpenDocument sheet', '404ops-data-tables' ),
			self::JSON         => __( 'JSON file', '404ops-data-tables' ),
			self::JSON_URL     => __( 'Public JSON URL', '404ops-data-tables' ),
			self::TABLEPRESS   => __( 'TablePress', '404ops-data-tables' ),
			self::NINJA_TABLES => __( 'Ninja Tables', '404ops-data-tables' ),
			self::VISUALIZER   => __( 'Visualizer', '404ops-data-tables' ),
			self::URL          => __( 'URL', '404ops-data-tables' ),
			self::DB_MYSQL     => __( 'MySQL database (snapshot)', '404ops-data-tables' ),
			self::DB_POSTGRES  => __( 'PostgreSQL database (snapshot)', '404ops-data-tables' ),
			self::XML          => __( 'XML file', '404ops-data-tables' ),
			self::PHP_ARRAY    => __( 'PHP array', '404ops-data-tables' ),
			self::WP_CONTENT   => __( 'WordPress content', '404ops-data-tables' ),
			self::WOO_PRODUCT  => __( 'WooCommerce products', '404ops-data-tables' ),
			self::WOO_ORDER    => __( 'WooCommerce orders', '404ops-data-tables' ),
			self::WOO_CUSTOMER => __( 'WooCommerce customers', '404ops-data-tables' ),
			self::JOIN         => __( 'Table join (snapshot)', '404ops-data-tables' ),
			self::SITE_QUERY   => __( 'Site database query (snapshot)', '404ops-data-tables' ),
			self::SHEETS       => __( 'Google Sheets (service account)', '404ops-data-tables' ),
		);
	}
}
