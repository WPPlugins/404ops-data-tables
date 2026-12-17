<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\QueryService;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Rest\TablesController;
use Ops404DataTables\Table\CellSums;
use Ops404DataTables\Table\Structure;
use Ops404DataTables\Table\TableDef;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The server-mode page route: how `assets/js/table.js` fetches pages when the
 * wrapper carries `data-mode="server"` (issue dt#7, completion slice).
 *
 * The route accepts tables configured for public server paging, including
 * those selected by the render-mode filter. It rejects managed views and
 * client-mode tables before parsing the request.
 *
 * NO NONCE, DELIBERATELY. The request is a bounded, read-only query whose
 * entire authority is the render-mode seam above; the page it answers is
 * already public HTML (the server-mode render emits the first page to every
 * anonymous visitor). A nonce would be a per-user, per-session value baked
 * into a cacheable page -- the exact defect that got the old `data-nonce`
 * deleted (see Renderer::wrapper_attributes()'s own comment). The Pro
 * public-tables routes take the same stance for the same reason.
 *
 * The index still has to be READY: `QueryService::query()` refuses an
 * absent, building, failed or changed generation with 409/503, and the
 * client surfaces that as "preparing" rather than showing partial data.
 * Building is not this route's job -- an anonymous request must never be
 * able to make the server do index work (the Pro add-on's Preparation owns
 * maintenance), which is the same "anonymous reads never schedule or build"
 * rule that class documents.
 *
 * @since 1.9.0
 */
final class PageController {

	public const ROUTE = '/tables/(?P<id>\d+)/page';

	private QueryService $queries;
	private TableRepository $tables;

	public function __construct( ?QueryService $queries = null, ?TableRepository $tables = null ) {
		$this->queries = $queries ?? new QueryService();
		$this->tables  = $tables ?? new TableRepository();
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROUTE,
			array(
				array(
					// A PUBLIC route by design (the page it pages through is
					// already public HTML), so no identity is required -- but
					// the boundary (existence, managed views, render mode) is
					// the permission_callback, ahead of any parsing, and the
					// handler runs it again as defence in depth.
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'serve' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
			)
		);
	}

	/** The endpoint URL Renderer::wrapper_attributes() emits in server mode. */
	public static function url( int $table_id ): string {
		return rest_url( TablesController::NAMESPACE_V1 . '/tables/' . $table_id . '/page' );
	}

	/**
	 * The route's permission_callback: the boundary below as `true` or the
	 * same WP_Error `serve()` would return. The route needs no identity (see
	 * the class docblock), so "permitted" means "this table may be served
	 * page by page at all".
	 *
	 * @return true|WP_Error
	 */
	public function authorize( WP_REST_Request $request ) {
		$table = $this->boundary( $request );

		return $table instanceof WP_Error ? $table : true;
	}

	/**
	 * The boundary, in order, BEFORE any parameter parsing: 404 missing /
	 * unavailable, 401/403 not in server mode.
	 *
	 * @return TableDef|WP_Error
	 */
	private function boundary( WP_REST_Request $request ) {
		$table = $this->tables->find( absint( $request->get_param( 'id' ) ) );
		if ( null === $table ) {
			return new WP_Error( 'page_table_missing', __( 'This table no longer exists.', '404ops-data-tables' ), array( 'status' => 404 ) );
		}
		if ( ManagedView::applies( $table ) ) {
			// A separately published table is the managed-view surface's
			// to serve, never this route's.
			return new WP_Error( 'page_unavailable', __( 'This table is temporarily unavailable.', '404ops-data-tables' ), array( 'status' => 404 ) );
		}
		if ( 'server' !== Renderer::mode( $table ) ) {
			return new WP_Error( 'page_not_server_mode', __( 'This table is not served page by page.', '404ops-data-tables' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return $table;
	}

	/** @return WP_REST_Response|WP_Error */
	public function serve( WP_REST_Request $request ) {
		$table = $this->boundary( $request );
		if ( $table instanceof WP_Error ) {
			return $table;
		}

		try {
			$data = $this->query( $table, $this->parameters( $table, $request ) );
		} catch ( QueryException $error ) {
			return new WP_Error( $error->error_code(), $error->getMessage(), array( 'status' => $error->http_status() ) );
		}

		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		return $response;
	}

	/**
	 * Strict request validation. Everything untrusted is checked here before
	 * `Data\QuerySpec` ever sees it: unknown keys, paging bounds, operator
	 * enum per column family, column whitelist against the VISIBLE columns,
	 * value/search length caps, bounded condition and sort counts. The wire
	 * shape is the CLIENT'S OWN condition shape -- {column, op, value} lists
	 * with an all/any combine -- translated by FilterGrammar into the typed
	 * where-node/search shapes the query layer parses.
	 *
	 * @return array<string,mixed> QueryService parameters.
	 * @throws QueryException 400 on any violation.
	 */
	private function parameters( TableDef $table, WP_REST_Request $request ): array {
		$body = $request->get_json_params();
		// get_json_params() answers null or false for a body that is not
		// JSON at all, whatever the stub's array-only type claims -- the
		// is_array() below is real defence, not a dead check.
		// @phpstan-ignore-next-line function.alreadyNarrowedType (see comment above)
		if ( ! is_array( $body ) || array() !== array_diff( array_keys( $body ), array( 'page', 'per_page', 'generation', 'search', 'combine', 'conditions', 'sorts' ) ) ) {
			throw self::invalid();
		}

		$page     = $body['page'] ?? 1;
		$per_page = $body['per_page'] ?? 25;
		if ( ! is_int( $page ) || $page < 1 || $page > 10000000 || ! is_int( $per_page ) || $per_page < 1 || $per_page > QueryService::MAX_PAGE ) {
			throw self::invalid();
		}

		$generation = $body['generation'] ?? '';
		if ( ! is_string( $generation ) || strlen( $generation ) > 128 ) {
			throw self::invalid();
		}

		// The one shared whitelist/projection: conditions may name only the
		// table's visible columns, and a search -- when present -- spans
		// exactly the projection's keys (QueryService rejects any other set).
		$projection = FilterGrammar::projection( $table );
		$search     = FilterGrammar::search_param( isset( $body['search'] ) ? $body['search'] : '', $projection->keys() );
		$where      = FilterGrammar::conditions_node( $table, isset( $body['conditions'] ) ? $body['conditions'] : array(), is_string( $body['combine'] ?? null ) ? $body['combine'] : FilterGrammar::COMBINE_ALL );

		$sorts     = array();
		$raw_sorts = $body['sorts'] ?? array();
		if ( ! is_array( $raw_sorts ) || array_values( $raw_sorts ) !== $raw_sorts || count( $raw_sorts ) > 3 ) {
			throw self::invalid();
		}
		foreach ( $raw_sorts as $sort ) {
			if ( ! is_array( $sort ) || array() !== array_diff( array_keys( $sort ), array( 'column', 'direction' ) ) || ! isset( $sort['column'], $sort['direction'] ) || ! is_string( $sort['column'] ) || strlen( $sort['column'] ) > FilterGrammar::MAX_COLUMN_CHARS || ! in_array( $sort['direction'], array( 'asc', 'desc' ), true ) ) {
				throw self::invalid();
			}
			if ( null === $table->columns()->get( $sort['column'] ) || ! $table->columns()->get( $sort['column'] )->is_sortable() || ! $table->columns()->get( $sort['column'] )->is_visible() ) {
				throw self::invalid();
			}
			$sorts[] = array(
				'column'    => $sort['column'],
				'direction' => $sort['direction'],
			);
		}

		$params = array(
			'page'       => $page,
			'per_page'   => $per_page,
			'sorts'      => $sorts,
			'generation' => $generation,
		);
		if ( null !== $search ) {
			$params['search'] = $search;
		}
		if ( null !== $where ) {
			$params['where'] = $where;
		}
		return $params;
	}

	/**
	 * Runs the typed query and shapes the response the client consumes. Rows
	 * come back as RENDERED <tr> markup from the same Renderer::row() the
	 * server-mode page render itself used -- one escaping/formatting path for
	 * the first page and every fetched page, so a fetched row is
	 * indistinguishable from a rendered one (data-v sort keys, escaping and
	 * type formatting included).
	 *
	 * The editing half (dt#17's server-mode slice): when EditSurface grants
	 * THIS visitor a config at all, the response gains ONE additive key,
	 * `edit_rows` -- the parallel structured array {row id => {rev, own}}
	 * the client binds the fetched rows' editing affordances from. It is
	 * computed through EditSurface::row_identity(), the same EditPolicy path
	 * that bakes data-rev/data-own-row into a server-rendered page's markup
	 * -- one policy, two transports. The markup itself is NEVER marked: for
	 * every actor, `rows[].html` is byte-identical to a pre-editing
	 * response, and when for_table() answers null (anonymous, editing off,
	 * nothing writable) the key is simply absent -- a non-editing response
	 * does not change shape at all, the same pinned degradation contract
	 * the wrapper attribute follows.
	 *
	 * @param array<string,mixed> $params Validated QueryService parameters.
	 * @return array<string,mixed>
	 * @throws QueryException From QueryService (409 stale, 503 database, 400 values).
	 */
	private function query( TableDef $table, array $params ): array {
		$projection = FilterGrammar::projection( $table );
		$result     = $this->queries->query( $table->id(), $params, $projection->keys(), $projection );

		$caster   = $table->caster();
		$renderer = new Renderer( $this->tables, new RowRepository() );

		/*
		 * The merged-cells slice's ONE-SEAM rule, fetch side: a fetched page
		 * renders through the SAME run machine the first page used
		 * (Renderer::render_rows), merge spans included -- computed over
		 * THIS page's rows in THIS page's order, drawer-safe, exactly like
		 * render_table() and render_page().
		 */
		$rendered = $renderer->render_rows( $table, $result['rows'], $caster );

		$rows = array();
		foreach ( $result['rows'] as $position => $row ) {
			$rows[] = array(
				'id'   => $row['id'],
				'html' => $rendered[ $position ],
			);
		}

		$out = array(
			'total'       => $result['total'],
			'page'        => $result['page'],
			'per_page'    => $result['per_page'],
			'total_pages' => $result['total_pages'],
			'generation'  => $result['generation'],
			'rows'        => $rows,
		);

		/*
		 * The merged-cells slice's server-mode footer: when the table
		 * switched footer sums on, EVERY fetched response recomputes them
		 * over the CURRENT filtered set -- the same params this page was
		 * read with, through QueryService::sums()'s own generation-anchored
		 * aggregate -- and the client updates the tfoot cells in place. The
		 * key is additive and self-describing ({column key => display
		 * string}, formatted by Table\CellSums::format_sum(), the exact
		 * function the first render's server-side pass uses), so a table
		 * with the sums switch off keeps the pre-feature response shape
		 * byte for byte.
		 */
		$structure = Structure::from_settings( $table->settings() );
		$sum_keys  = $structure->sum_keys( iterator_to_array( $table->columns()->visible() ) );
		if ( array() !== $sum_keys ) {
			$raw_sums = $this->queries->sums( $table->id(), $params, $sum_keys, $projection->keys(), $projection );
			$sums     = array();
			foreach ( iterator_to_array( $table->columns()->visible() ) as $column ) {
				if ( in_array( $column->key(), $sum_keys, true ) ) {
					$sums[ $column->key() ] = CellSums::format_sum( $column, $raw_sums[ $column->key() ] ?? '0' );
				}
			}
			$out['footer'] = array( 'sums' => $sums );
		}

		// The `has_children` trigger mode (dt#8 remainder / P08): which
		// fetched rows may carry a child disclosure rides the response as
		// ONE additive key -- {row id => 0|1}, the shape `edit_rows` below
		// established -- computed by ChildTables::presence_map() (one whole-
		// shape read + one bounded stream pass over the child batch). The key
		// exists ONLY for a table whose link is live AND whose trigger mode
		// is has_children; every other response keeps its pre-feature shape,
		// and the client treats a missing map as "every row may expand" --
		// today's behaviour.
		$link = ChildTables::link( $table, $this->tables );
		if ( null !== $link && DetailDestinations::TRIGGER_HAS_CHILDREN === DetailDestinations::trigger_when( $table ) ) {
			$out['child_presence'] = ChildTables::presence_map( $link, $table, $result['rows'] );
		}

		$edit = EditSurface::for_table( $table );
		if ( null !== $edit ) {
			$out['edit_rows'] = $this->edit_rows( $table, $edit, $result['rows'] );
		}

		return $out;
	}

	/**
	 * The per-fetch identity map for ONE fetched page, keyed by row id.
	 *
	 * The typed query's projected rows carry neither `edit_revision` nor,
	 * for an invisible column, the ownership value -- so the identities are
	 * computed from RowRepository::by_ids()' WHOLE row shapes (the same
	 * read the write boundary re-validates against): current CAS token and
	 * full data map, exactly what EditPolicy::owns_row() reads. One bounded
	 * SELECT per page fetch, and only for a visitor who may write at all.
	 *
	 * @param list<array{id:int,data:array<string,mixed>}> $rows The projected page rows.
	 * @return array<int,array{rev:int,own:bool}> Keyed by row id (PHP normalizes
	 *                                            numeric string keys to int; wp_json_encode()
	 *                                            puts them back on the wire as the JSON
	 *                                            object's string keys, which is what the
	 *                                            client reads).
	 */
	private function edit_rows( TableDef $table, EditSurface $edit, array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			$ids[ (int) $row['id'] ] = true;
		}

		$whole = array();
		if ( array() !== $ids ) {
			foreach ( ( new RowRepository() )->by_ids( array_keys( $ids ) ) as $row ) {
				$whole[ $row['id'] ] = $row;
			}
		}

		$out = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $whole[ $row['id'] ] ) ) {
				// Gone between the page query and this read (a concurrent
				// delete): the client's render already shows what the page
				// query saw, but there is no row left to hand a token to.
				continue;
			}
			$entry = $edit->row_identity( $table, $whole[ $row['id'] ] );
			if ( null === $entry ) {
				continue;
			}
			$out[ (string) $row['id'] ] = $entry;
		}
		return $out;
	}

	private static function invalid(): QueryException {
		return new QueryException( 'query_parameters', __( 'Use supported columns and bounded search, filters, sorting, and page options.', '404ops-data-tables' ) );
	}
}
