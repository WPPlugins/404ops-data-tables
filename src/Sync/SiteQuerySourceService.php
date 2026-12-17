<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\Report;
use Ops404DataTables\QueryBuilder\Catalog;
use Ops404DataTables\QueryBuilder\CompiledQuery;
use Ops404DataTables\QueryBuilder\Compiler;
use Ops404DataTables\QueryBuilder\Definition;
use Ops404DataTables\QueryBuilder\LiveSiteQuery;
use Ops404DataTables\QueryBuilder\PrivacyFingerprint;
use Ops404DataTables\QueryBuilder\QueryBuilderException;
use Ops404DataTables\QueryBuilder\QueryGuard;
use Ops404DataTables\QueryBuilder\QueryMessages;
use Ops404DataTables\QueryBuilder\Relations;
use Ops404DataTables\QueryBuilder\Runner;
use Ops404DataTables\QueryBuilder\SchemaPolicy;
use Ops404DataTables\QueryBuilder\SiteQueryRef;
use Ops404DataTables\QueryBuilder\SitePolicy;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): QueryBuilderException carries a fixed reason code and a context of validated identifiers, integers and enums, never request text; it is rendered through QueryMessages and escaped at output. ImportException messages here are QueryMessages plain text, escaped by every refresh-report consumer.

/**
 * The site-database query source (dt#19 P03, visual query builder slice):
 * preview, create, save and refresh -- the SAME shape as the WordPress-content
 * source (`WpContentSourceService`), riding the SAME machinery.
 *
 * - Create goes through `Importer::create_from_rows()` with a mapped
 *   ColumnSet, exactly as the database connector's snapshot and the join do,
 *   so the result is an ordinary stored table: server mode, saved views,
 *   facets, exports, charts and managed views work on it unchanged.
 * - Refresh is `FileRefreshService`'s: `Sources::SITE_QUERY` is a
 *   refreshable type, so the tables list's "Refresh source", the Source tab's
 *   auto-refresh vocabulary and SourceGate's "refreshable = read-only" rule
 *   all apply with no new code path. It re-runs the STORED definition,
 *   re-validated against the CURRENT catalog and policy, and replaces rows
 *   through `Importer::resync()` -- a refused or failed refresh leaves the
 *   table exactly as it was.
 * - Save (the builder's round trip) replaces an existing query table's
 *   definition and rows in one resync, when the new query returns the same
 *   number of columns.
 *
 * WHO MAY BUILD. Preview, create and save require `Menu::CAPABILITY`
 * (`manage_options`) HERE as well as at every route: the builder reads the
 * site's raw database, including users and every post status, which is an
 * administrator's view. Refresh does not re-check a user, so the scheduled
 * auto-refresh can run it: it re-runs a definition an administrator saved,
 * under the current policy, and can never widen what that definition reads.
 *
 * PERSONAL COLUMNS are imported HIDDEN, and the guard (QueryGuard) keeps the
 * table dark on visitor surfaces while one is visible. SECRET columns never
 * compile at all.
 *
 * LIVE (since 3.28.0): create and save may mark the table LIVE
 * (QueryBuilder\LiveSiteQuery) -- the snapshot is still taken (it is the
 * administrator's copy: the data grid, admin export and AI panels read it),
 * but visitors are served the query at view time by the Pro add-on's live
 * path. Marking a table live needs the same capability as building one AND
 * something that serves it (`LiveSiteQuery::available()`, re-asked at write
 * time, so a form can never outlive the add-on that offered it); turning it
 * back into a snapshot needs only the capability. Refresh keeps the marker.
 *
 * @since 3.19.0
 */
final class SiteQuerySourceService {

	public const PREVIEW_ROWS = 25;

	private Importer $importer;
	private TableRepository $tables;
	private Runner $runner;

	public function __construct( Importer $importer, TableRepository $tables, ?Runner $runner = null ) {
		$this->importer = $importer;
		$this->tables   = $tables;
		$this->runner   = $runner ?? new Runner();
	}

	/**
	 * Everything the builder UI draws: allowed tables and their columns
	 * (secret ones included, flagged, so the admin sees why they are locked),
	 * the suggested relations, the operator vocabulary per column family and
	 * the bounds.
	 *
	 * @return array<string,mixed>
	 * @throws QueryBuilderException PERMISSION.
	 */
	public function schema(): array {
		self::assert_may_build();
		$policy  = SitePolicy::current();
		$catalog = Catalog::load( $policy );

		$tables = array();
		foreach ( $catalog->tables() as $table ) {
			$columns = array();
			foreach ( $catalog->columns( $table ) as $column ) {
				$meta      = (array) $catalog->column( $table, $column );
				$family    = Catalog::comparison_kind( (string) ( $meta['type'] ?? '' ) );
				$columns[] = array(
					'name'   => $column,
					'type'   => (string) ( $meta['column_type'] ?? '' ),
					'family' => $family,
					'class'  => $policy->column_class( $table, $column ),
				);
			}
			$tables[] = array(
				'name'    => $table,
				'label'   => $policy->unprefixed( $table ),
				'columns' => $columns,
			);
		}

		$operators = array();
		foreach ( array( 'text', 'integer', 'decimal', 'date', 'time' ) as $family ) {
			$operators[ $family ] = Catalog::operators_for( $family );
		}

		return array(
			'tables'     => $tables,
			'relations'  => Relations::suggested( $catalog, $policy ),
			'operators'  => $operators,
			'aggregates' => Definition::AGGREGATES,
			'having'     => Definition::HAVING_OPERATORS,
			'subqueries' => Definition::SUBQUERY_OPERATORS,
			'live'       => array(
				'available' => LiveSiteQuery::available(),
				'ttls'      => LiveSiteQuery::TTLS,
				'default'   => LiveSiteQuery::DEFAULT_TTL,
			),
			'limits'     => array(
				'tables'     => Definition::MAX_TABLES,
				'columns'    => Definition::MAX_COLUMNS,
				'groups'     => Definition::MAX_GROUPS,
				'conditions' => Definition::MAX_CONDITIONS,
				'order'      => Definition::MAX_ORDER,
				'rows'       => Definition::MAX_ROWS,
				'preview'    => self::PREVIEW_ROWS,
				'in_values'  => Definition::MAX_IN_VALUES,
				'join_keys'  => Definition::MAX_JOIN_KEYS,
				'group'      => Definition::MAX_GROUP_BY,
				'subqueries' => Definition::MAX_SUBQUERIES,
				'sub_conds'  => Definition::MAX_SUB_CONDITIONS,
			),
		);
	}

	/**
	 * The first PREVIEW_ROWS rows of a definition, its output columns
	 * (with the personal flag) and the statement exactly as it runs.
	 *
	 * @param mixed $raw The definition, as decoded JSON.
	 * @return array{columns:list<array{label:string,type:string,personal:bool}>,rows:list<list<string>>,sql:string}
	 * @throws QueryBuilderException Every refusal.
	 */
	public function preview( $raw ): array {
		self::assert_may_build();
		$definition = Definition::from_array( $raw );
		$policy     = SitePolicy::current();
		$compiled   = Compiler::compile( $definition, Catalog::load( $policy ), $policy, self::PREVIEW_ROWS );

		return array(
			'columns' => self::public_columns( $compiled ),
			'rows'    => $this->runner->rows( $compiled ),
			'sql'     => $this->runner->statement( $compiled ),
		);
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * Runs the definition and stores the result as a NEW table.
	 *
	 * @param mixed $raw  The definition, as decoded JSON.
	 * @param mixed $live The request's `live` member (LiveSiteQuery::parse_request()); null = snapshot.
	 * @return array{table_id:int,report:Report,hidden:list<string>,live:bool}
	 * @throws QueryBuilderException Every refusal; no table remains.
	 */
	public function create( $raw, string $name, $live = null ): array {
		self::assert_may_build();
		$live_ttl   = self::live_ttl( $live );
		$definition = Definition::from_array( $raw );
		$policy     = SitePolicy::current();
		$compiled   = Compiler::compile( $definition, Catalog::load( $policy ), $policy );
		$rows       = $this->runner->rows( $compiled );
		$ref        = new SiteQueryRef( $definition, PrivacyFingerprint::compute( $definition, $policy ), $live_ttl );

		$name = trim( $name );
		try {
			$result = $this->importer->create_from_rows(
				self::generator( $rows ),
				'' !== $name ? mb_substr( $name, 0, 191, 'UTF-8' ) : __( 'Site query', '404ops-data-tables' ),
				Sources::SITE_QUERY,
				$ref->to_json(),
				false,
				'ymd',
				self::column_set( $compiled )
			);
		} catch ( ImportException $error ) {
			throw new QueryBuilderException( QueryBuilderException::IMPORT_FAILED, array( 'message' => $error->getMessage() ) );
		}

		$hidden = array();
		foreach ( $compiled->columns() as $column ) {
			if ( $column['personal'] ) {
				$hidden[] = $column['label'];
			}
		}

		return array(
			'table_id' => $result['table_id'],
			'report'   => $result['report'],
			'hidden'   => $hidden,
			'live'     => null !== $live_ttl,
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * The builder's round trip: replaces an existing query table's stored
	 * definition AND its rows, in one resync. The new query must return the
	 * same number of columns as the stored one (the rows are written under
	 * the table's own column keys, labels, types and visibility); otherwise
	 * it is `columns_changed` and the table is untouched.
	 *
	 * @param mixed                    $raw  The definition, as decoded JSON.
	 * @param array<string,mixed>|null $live The request's `live` member, or null to KEEP the table's current live setting.
	 * @return array{report:Report,visible_personal:list<string>}
	 * @throws QueryBuilderException Every refusal; the table keeps its previous data.
	 */
	public function save( TableDef $table, $raw, ?array $live = null ): array {
		self::assert_may_build();
		$stored   = self::stored( $table );
		$live_ttl = null === $live ? $stored->live_ttl() : self::live_ttl( $live );

		$definition = Definition::from_array( $raw );
		if ( count( $definition->columns() ) !== count( $stored->definition()->columns() ) ) {
			throw new QueryBuilderException(
				QueryBuilderException::COLUMNS_CHANGED,
				array(
					'table_columns' => count( $stored->definition()->columns() ),
					'query_columns' => count( $definition->columns() ),
				)
			);
		}

		$policy   = SitePolicy::current();
		$compiled = Compiler::compile( $definition, Catalog::load( $policy ), $policy );
		$report   = $this->replace( $table, $definition, $policy, $compiled, $live_ttl );
		$fresh    = $this->tables->find( $table->id() );

		return array(
			'report'           => $report,
			'visible_personal' => null === $fresh ? array() : QueryGuard::visible_personal( $fresh, $definition, $policy ),
		);
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Re-runs the table's stored definition against the site's CURRENT data,
	 * re-validated under the CURRENT policy and schema, and re-stamps its
	 * privacy fingerprint. Called by FileRefreshService (the tables list's
	 * "Refresh source" and the scheduled auto-refresh).
	 *
	 * @throws ImportException Every refusal or failure; the table is untouched.
	 */
	public function refresh( TableDef $table ): Report {
		try {
			$stored     = self::stored( $table );
			$definition = $stored->definition();
			$policy     = SitePolicy::current();
			$compiled   = Compiler::compile( $definition, Catalog::load( $policy ), $policy );

			return $this->replace( $table, $definition, $policy, $compiled, $stored->live_ttl() );
		} catch ( QueryBuilderException $error ) {
			throw new ImportException( esc_html( QueryMessages::text( $error ) ) );
		}
	}

	/**
	 * Whether a table's stored definition parses -- the refresh link's
	 * "can this work at all" answer (FileRefreshService::can_refresh()).
	 */
	public static function is_refreshable( TableDef $table ): bool {
		return Sources::SITE_QUERY === $table->source_type() && null !== SiteQueryRef::from_json( $table->source_ref() );
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @throws QueryBuilderException NOT_QUERY_TABLE or BROKEN_SOURCE.
	 */
	public static function stored( TableDef $table ): SiteQueryRef {
		if ( Sources::SITE_QUERY !== $table->source_type() ) {
			throw new QueryBuilderException( QueryBuilderException::NOT_QUERY_TABLE );
		}
		$ref = SiteQueryRef::from_json( $table->source_ref() );
		if ( null === $ref ) {
			throw new QueryBuilderException( QueryBuilderException::BROKEN_SOURCE );
		}

		return $ref;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * Runs $compiled and replaces $table's rows with the result, writing the
	 * new source_ref (definition + fresh fingerprint) INSIDE the resync's
	 * ownership, after every row is written and before promotion -- so a
	 * failure at any earlier point leaves the old rows AND the old definition.
	 *
	 * Rows are keyed to the table's OWN columns: output column N is key `cN`
	 * (minted in select order at create), so a column the administrator
	 * deleted is skipped and a reorder keeps each value under its column.
	 *
	 * @param int|null $live_ttl The live marker to store with the definition (null = snapshot).
	 * @throws QueryBuilderException Every refusal or failure; the table keeps its previous data.
	 */
	private function replace( TableDef $table, Definition $definition, SchemaPolicy $policy, CompiledQuery $compiled, ?int $live_ttl ): Report {
		$order = array();
		$width = count( $compiled->columns() );
		foreach ( $table->columns()->keys() as $key ) {
			$index = 1 === preg_match( '/^c([0-9]+)$/D', $key, $m ) ? (int) $m[1] - 1 : -1;
			if ( $index < 0 || $index >= $width ) {
				throw new QueryBuilderException(
					QueryBuilderException::COLUMNS_CHANGED,
					array(
						'table_columns' => $table->columns()->count(),
						'query_columns' => $width,
					)
				);
			}
			$order[] = $index;
		}

		$rows = array();
		foreach ( $this->runner->rows( $compiled ) as $row ) {
			$out = array();
			foreach ( $order as $index ) {
				$out[] = $row[ $index ] ?? '';
			}
			$rows[] = $out;
		}

		$ref    = ( new SiteQueryRef( $definition, PrivacyFingerprint::compute( $definition, $policy ), $live_ttl ) )->to_json();
		$tables = $this->tables;
		$id     = $table->id();

		try {
			return $this->importer->resync(
				$table,
				self::generator( $rows ),
				false,
				$table->columns(),
				static function () use ( $tables, $id, $table, $ref ): void {
					if ( ! $tables->update_source( $id, Sources::SITE_QUERY, $ref, $table->sync_schedule(), $table->sync_new_cols() ) ) {
						throw new ImportException( esc_html__( 'The saved query could not be stored. Existing data was retained.', '404ops-data-tables' ) );
					}
				}
			);
		} catch ( ImportException $error ) {
			throw new QueryBuilderException( QueryBuilderException::IMPORT_FAILED, array( 'message' => $error->getMessage() ) );
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Output columns as the new table's ColumnSet: keys c1..cN in select
	 * order, the compiled label and ColumnType, and PERSONAL COLUMNS HIDDEN.
	 */
	private static function column_set( CompiledQuery $compiled ): ColumnSet {
		$out = array();
		foreach ( $compiled->columns() as $i => $column ) {
			$out[] = new ColumnDef( 'c' . ( $i + 1 ), $column['label'], $column['type'], 'USD', ! $column['personal'] );
		}

		return new ColumnSet( $out );
	}

	/**
	 * @return list<array{label:string,type:string,personal:bool}>
	 */
	private static function public_columns( CompiledQuery $compiled ): array {
		$out = array();
		foreach ( $compiled->columns() as $column ) {
			$out[] = array(
				'label'    => $column['label'],
				'type'     => $column['type'],
				'personal' => $column['personal'],
			);
		}

		return $out;
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * The requested live setting, validated -- and refused when nothing on
	 * this site serves live tables (asked at write time, never trusted from
	 * the form that offered it).
	 *
	 * @param mixed $live
	 * @throws QueryBuilderException BAD_LIVE or LIVE_UNAVAILABLE.
	 */
	private static function live_ttl( $live ): ?int {
		$ttl = LiveSiteQuery::parse_request( $live );
		if ( null !== $ttl && ! LiveSiteQuery::available() ) {
			throw new QueryBuilderException( QueryBuilderException::LIVE_UNAVAILABLE );
		}

		return $ttl;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * @throws QueryBuilderException PERMISSION.
	 */
	private static function assert_may_build(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			throw new QueryBuilderException( QueryBuilderException::PERMISSION );
		}
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * @param list<list<string>> $rows
	 * @return \Generator<int,list<string>>
	 */
	private static function generator( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield $row;
		}
	}
}
