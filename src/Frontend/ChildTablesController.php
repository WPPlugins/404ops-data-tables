<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Rest\TablesController;
use Ops404DataTables\Table\TableDef;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The child-rows route: how `assets/js/table.js` fetches a parent row's
 * linked child section when the wrapper carries `data-children="1"` and the
 * table renders in server mode (issue dt#8 / P08).
 *
 * THE SHAPE OF THE REQUEST. Server mode holds one page of parent rows in the
 * DOM at a time; baking child sections into that markup (the client-mode
 * behaviour) would freeze every fetched row's children at fetch time, so the
 * expansion fetches fresh -- every expansion -- and this route answers with
 * markup built by the SAME `ChildTables::section()` the client-mode render
 * baked. One section builder, two transports; a fetched child set is
 * indistinguishable from a rendered one, and an edit or delete to a child
 * row is reflected on the very next expansion.
 *
 * THE MODE CHECK IS THE GATE, AND IT RUNS FIRST -- the exact ordering
 * Frontend\PageController pins for the paging route this one sits beside:
 * existence, managed view, server mode, then (and only then) the link.
 * Client-mode tables do not expose child rows through this route.
 * The link check re-runs against LIVE data (`ChildTables::link()`), so a
 * parent row of a table whose link broke after the page rendered is refused
 * here too -- the client shows its load-failed line rather than a stale
 * promise. The one exception is a TEMPLATE-ONLY table (a detail body
 * template with no live link -- Frontend\DetailTemplate): its expansion is
 * the template itself, so the route answers it with the template rendered
 * for the row and no section (`found` 0). Every other gate -- existence,
 * managed view, server mode, the row's own live-batch and hidden-row scope
 * -- runs exactly as for a linked table.
 *
 * The parent ROW is identified by its own id, and must still belong to the
 * parent table's LIVE batch -- the same scoping the public write surface
 * applies before it touches a row. The JOIN itself stays a value join: the
 * row's CURRENT key cell value is read at request time, never a cached
 * positional index.
 *
 * For a visitor holding the CHILD table's own editing config, the answer
 * also carries the child editing affordances' data -- the additive
 * `child_edit` config object and `edit_rows` identity map, both computed
 * through the child's own EditSurface (see section() below); the markup
 * itself stays marker-free, so the response's `html` is byte-identical
 * for every actor.
 *
 * NO NONCE AT THE RENDER SEAM. Nothing this plugin serves bakes a
 * per-user credential into a cacheable page -- the route's base authority
 * is the render-mode seam plus already-public data, under a
 * `Cache-Control: private, no-store` header. What the visitor MAY attach
 * is core's own wp_rest nonce on the REQUEST (assets/js/table.js fetches
 * it lazily from admin-ajax, exactly as the page route's editing slice
 * does): cookie-authenticated REST requires it, and it is how the child
 * editing transport learns who is asking. Without it the request reads
 * anonymous -- which is a complete, correct answer for every visitor the
 * child table does not equip.
 *
 * @since 2.6.0
 */
final class ChildTablesController {

	public const ROUTE = '/tables/(?P<id>\d+)/children';

	private ChildTables $children;

	public function __construct( ?ChildTables $children = null ) {
		$this->children = $children ?? new ChildTables();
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
					// A PUBLIC route by design, like PageController's: no
					// identity is required, but the boundary (existence,
					// managed views, render mode, link) is the
					// permission_callback and the handler runs it again.
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'serve' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
			)
		);
	}

	/** The endpoint URL the client derives; kept beside PageController::url(). */
	public static function url( int $table_id ): string {
		return rest_url( TablesController::NAMESPACE_V1 . '/tables/' . $table_id . '/children' );
	}

	/**
	 * The route's permission_callback: the boundary below as `true` or the
	 * same WP_Error `serve()` would return.
	 *
	 * @return true|WP_Error
	 */
	public function authorize( WP_REST_Request $request ) {
		$table = $this->boundary( $request );

		return $table instanceof WP_Error ? $table : true;
	}

	/**
	 * Boundary, in order, BEFORE any parameter parsing -- identical to
	 * PageController's, plus the link check that route does not need: 404
	 * missing / unavailable / no link, 401/403 not in server mode.
	 *
	 * @return TableDef|WP_Error
	 */
	private function boundary( WP_REST_Request $request ) {
		$table = ( new TableRepository() )->find( absint( $request->get_param( 'id' ) ) );
		if ( null === $table ) {
			return new WP_Error( 'children_table_missing', __( 'This table no longer exists.', '404ops-data-tables' ), array( 'status' => 404 ) );
		}
		if ( ManagedView::applies( $table ) ) {
			return new WP_Error( 'children_unavailable', __( 'This table is temporarily unavailable.', '404ops-data-tables' ), array( 'status' => 404 ) );
		}
		if ( 'server' !== Renderer::mode( $table ) ) {
			return new WP_Error( 'children_not_server_mode', __( 'This table is not served page by page.', '404ops-data-tables' ), array( 'status' => rest_authorization_required_code() ) );
		}
		// A live link, OR a detail body template (the template-only
		// slice): either is detail content this transport exists to
		// carry. Neither -- no link, no template -- is the pre-slice
		// refusal, unchanged.
		$link = ChildTables::link( $table, new TableRepository() );
		if ( null === $link && ! DetailTemplate::active( $table ) ) {
			return new WP_Error( 'children_link_missing', __( 'This table has no linked child table.', '404ops-data-tables' ), array( 'status' => 404 ) );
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
			$data = $this->section( $table, $this->parameters( $request ) );
		} catch ( QueryException $error ) {
			return new WP_Error( $error->error_code(), $error->getMessage(), array( 'status' => $error->http_status() ) );
		}

		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		return $response;
	}

	/**
	 * Strict request validation before the row read: the body is JSON with
	 * exactly one key, a positive integer row id. Anything else is malformed
	 * or forged.
	 *
	 * @return int The parent row id.
	 * @throws QueryException 400 on any violation.
	 */
	private function parameters( WP_REST_Request $request ): int {
		$body = $request->get_json_params();
		// Real defence, not a dead check -- see PageController::parameters()
		// for the identical stance on get_json_params()'s broader-than-real
		// declared type.
		// @phpstan-ignore-next-line function.alreadyNarrowedType (see comment above)
		if ( ! is_array( $body ) || array() !== array_diff( array_keys( $body ), array( 'row' ) ) ) {
			throw self::invalid();
		}

		$row = $body['row'] ?? 0;
		if ( ! is_int( $row ) || $row < 1 ) {
			throw self::invalid();
		}

		return $row;
	}

	/**
	 * Loads the parent row -- scoped to THIS table and its LIVE batch, so a
	 * row id from another table (or stranded in a superseded batch) is
	 * simply not found -- and renders the child section through the SAME
	 * builder the client-mode page render used, plus the two pieces of the
	 * detail-destination controls (dt#8 remainder / P08) that ride drawer
	 * markup in BOTH transports: the template heading (DetailTitle) and,
	 * under the `both` destination, the full-view link. The dedicated page
	 * never passes through here, so a page never links to itself.
	 *
	 * The CHILD EDITING transport (dt#8's named deferral, this slice): the
	 * markup is built with the section builder's edit affordances held back
	 * (with_edit=false), so `html` stays byte-identical for every actor --
	 * the same discipline PageController pins for fetched parent rows.
	 * When the viewing actor holds the CHILD table's OWN EditSurface and
	 * the section rendered a mini-table, the response gains two additive
	 * keys the client binds affordances from: `child_edit` (the SAME config
	 * object the baked transport carries as the section's data-child-edit
	 * attribute -- one config builder, two transports) and `edit_rows` (the
	 * per-row identity map {row id => {rev, own}}, computed through the
	 * SAME EditSurface::row_identity() the markup transport bakes --
	 * one policy, two transports). An actor the child table refuses gets a
	 * response with neither key and unchanged bytes.
	 *
	 * @return array<string,mixed> {html: string, found: int} -- `html` is the
	 *                             complete drawer markup (heading, mini-table
	 *                             or the honest empty line, and the configured
	 *                             full-view link), `found` whether any child
	 *                             row rendered (0 covers an empty set, an
	 *                             empty parent key, and a refused link).
	 * @throws QueryException 404 when the parent row is gone or out of scope.
	 */
	private function section( TableDef $table, int $row_id ): array {
		$row = ( new RowRepository() )->find( $row_id );
		// A hidden row (dt#23 / P12) is not a row any visitor can see, so it has no drawer.
		if ( null === $row || $row['table_id'] !== $table->id() || $row['batch_id'] !== $table->active_batch_id() || $table->hidden_rows()->contains( (int) $row['id'] ) ) {
			throw self::row_missing();
		}

		$built = $this->children->build( $table, $row, null, false );

		// A detail BODY TEMPLATE (DetailTemplate) rides this transport too, in
		// the client mode's position: the SAME compose the baked drawer's
		// filter chain performs (template, with the section at `{children}`
		// or after it). One renderer, two transports.
		// The body is the one DetailTemplate::select() chooses for this row
		// (a variant whose value rule it meets, else the default) -- the
		// same choice the baked drawer's listener makes.
		$body = DetailTemplate::active( $table ) ? DetailTemplate::compose( DetailTemplate::select( $table, $row )['body'], $table, $row, $built['html'] ) : $built['html'];

		$out = array(
			'html'  => DetailTitle::heading( $table, $row ) . $body . DetailDestinations::full_view_link( $table, (int) $row['id'] ),
			'found' => $built['found'],
		);

		if ( 0 === $built['found'] ) {
			// The honest empty line carries no affordance: no mini-table to
			// edit, and a create affordance would need a value the empty
			// line's two cases do not both have (an empty parent key links
			// to nothing at all). Creating a first linked row stays the
			// child table's own surface's job.
			return $out;
		}

		$link = ChildTables::link( $table, new TableRepository() );
		if ( null === $link ) {
			// Unreachable -- serve() resolved the same link before this
			// method ran -- but the build's contract makes the null a real
			// shape, and the affordances must never ride a broken link.
			return $out;
		}

		$edit = EditSurface::for_table( $link['child'] );
		if ( null === $edit ) {
			// Every actor the child table itself refuses: the response is
			// unchanged, byte for byte.
			return $out;
		}

		$value = isset( $row['data'][ $link['parent_column'] ] ) ? trim( (string) $row['data'][ $link['parent_column'] ] ) : '';

		$out['child_edit'] = ChildTables::child_edit_config( $link['child'], $edit, $link['child_column'], $value );

		$edit_rows = array();
		foreach ( $built['matches'] as $match ) {
			// Whole RowRepository shapes (stream selects edit_revision and
			// the FULL data map), so the identity is the exact answer the
			// markup transport bakes: the current CAS token and, for
			// own-row actors, EditPolicy::owns_row()'s own verdict.
			$entry = $edit->row_identity( $link['child'], $match );
			if ( null === $entry ) {
				continue;
			}
			$edit_rows[ (string) $match['id'] ] = $entry;
		}
		$out['edit_rows'] = $edit_rows;

		return $out;
	}

	private static function row_missing(): QueryException {
		return new QueryException( 'children_row_missing', __( 'This row is no longer in the table.', '404ops-data-tables' ), 404 );
	}

	private static function invalid(): QueryException {
		return new QueryException( 'children_parameters', __( 'Name the parent row whose linked rows to load.', '404ops-data-tables' ) );
	}
}
