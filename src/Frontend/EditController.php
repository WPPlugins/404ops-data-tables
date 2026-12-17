<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Edit\EditPolicy;
use Ops404DataTables\Edit\RowWriteService;
use Ops404DataTables\Edit\SourceGate;
use Ops404DataTables\Rest\TablesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The public-safe write surface (dt#5 foundation): typed row
 * create/update/delete against an EXISTING table, behind the boundary
 * every guarded surface in this plugin follows -- boundary FIRST, BEFORE a
 * single request parameter is parsed. It is the routes' `permission_callback`
 * (`authorize()`), so core refuses before a handler runs, and each handler
 * repeats it as defence in depth:
 *
 *  1. table missing -> 404 (same answer, id for id, as every other route);
 *  2. a managed view -> 404 (a separately published table is the
 *     managed-view surface's to serve, never this route's -- and it covers
 *     private-JSON mirrors, whose local edits a refresh would replace);
 *  3. per-table editing NOT enabled -> 403. `edit_enabled` defaults OFF,
 *     so on an ordinary install this route is a set of 403/404 answers
 *     and NOTHING a visitor sends is ever parsed (pinned by test);
 *  4. no verified identity at all -> 401/403. Front-end editing never
 *     accepts an anonymous request.
 *
 * Only then is the body parsed, and it is parsed STRICTLY: unknown keys
 * refuse, the cells subtree is validated against `Edit\EditPolicy`'s
 * writable whitelist, values are typed-checked through the same
 * `Table\TypeCaster` the read path formats with, and updates/deletes
 * carry the row's `edit_revision` -- a stale revision is refused with the
 * CURRENT row (409), never silently clobbered.
 *
 * NO NONCE, DELIBERATELY -- the same stance `PageController` takes, for
 * the write-side reason that fits this surface: a REST write is
 * authenticated by WordPress CORE (a logged-in cookie session the REST
 * API already validates, or an Application Password), which is strictly
 * more than a nonce proves. A nonce would additionally bind writes to a
 * specific page render -- exactly wrong for a surface whose whole design
 * is that later UI slices, other plugins and headless clients all speak
 * it without having scraped an admin page first. The authorization model
 * in `Edit\EditPolicy` is the real boundary, and it does not need the
 * visitor to have loaded anything first.
 *
 * @since 1.10.0
 */
final class EditController {

	public const ROWS_ROUTE  = '/tables/(?P<id>\d+)/rows';
	public const ROW_ROUTE   = '/tables/(?P<id>\d+)/rows/(?P<row_id>\d+)';
	public const MAX_PAYLOAD = 65536;

	private TableRepository $tables;
	private RowWriteService $writes;

	public function __construct( ?TableRepository $tables = null, ?RowWriteService $writes = null ) {
		$this->tables = $tables ?? new TableRepository();
		$this->writes = $writes ?? new RowWriteService();
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROWS_ROUTE,
			array(
				array(
					// The boundary (existence, managed views, edit_enabled,
					// source gate, identity) is the permission_callback, so
					// core refuses before the handler -- let alone a body --
					// is reached. The handler runs the same boundary again as
					// defence in depth. REST-cookie visitors also need core's
					// X-WP-Nonce to be treated as logged in at all -- core's
					// own rule, not a second gate of ours.
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_row' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
			)
		);

		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROW_ROUTE,
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_row' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_row' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
			)
		);
	}

	/**
	 * The routes' permission_callback: the boundary below, answered as
	 * `true` or the same WP_Error the handlers would have returned. It
	 * decides whether THIS table accepts front-end edits from THIS
	 * requester at all (404 missing / managed, 403 edit-disabled or
	 * source-refreshes, 401/403 anonymous); WHICH rows an identified
	 * requester may touch is the row-level model in `Edit\EditPolicy`, which
	 * needs the row and the typed body and so stays in `RowWriteService`.
	 *
	 * @return true|WP_Error
	 */
	public function authorize( WP_REST_Request $request ) {
		try {
			$this->boundary( $request );
		} catch ( QueryException $error ) {
			return self::error( $error );
		}

		return true;
	}

	/** @return WP_REST_Response|WP_Error */
	public function create_row( WP_REST_Request $request ) {
		try {
			$table    = $this->boundary( $request );
			$identity = EditPolicy::visitor_identity();
			$body     = $this->body( $request, array( 'cells' ) );
			$result   = $this->writes->create( $table, $identity, $body['cells'] );
		} catch ( QueryException $error ) {
			return self::error( $error );
		}

		if ( RowWriteService::OUTCOME_STORED !== $result['outcome'] ) {
			return self::failed();
		}

		$response = new WP_REST_Response( $result['row'], 201 );
		return self::no_store( $response );
	}

	/** @return WP_REST_Response|WP_Error */
	public function update_row( WP_REST_Request $request ) {
		try {
			$table    = $this->boundary( $request );
			$identity = EditPolicy::visitor_identity();
			$body     = $this->body( $request, array( 'revision', 'cells' ) );
			$result   = $this->writes->update( $table, $identity, absint( $request->get_param( 'row_id' ) ), $body['revision'], $body['cells'] );
		} catch ( QueryException $error ) {
			return self::error( $error );
		}

		return self::row_outcome( $result );
	}

	/** @return WP_REST_Response|WP_Error */
	public function delete_row( WP_REST_Request $request ) {
		try {
			$table    = $this->boundary( $request );
			$identity = EditPolicy::visitor_identity();
			$body     = $this->body( $request, array( 'revision' ) );
			$result   = $this->writes->delete( $table, $identity, absint( $request->get_param( 'row_id' ) ), $body['revision'] );
		} catch ( QueryException $error ) {
			return self::error( $error );
		}

		return self::row_outcome( $result );
	}

	/**
	 * THE boundary. Runs before any body parsing; every refusal here is a
	 * refusal that never looked at a parameter.
	 *
	 * @throws QueryException 404/403 per the class docblock's order.
	 */
	private function boundary( WP_REST_Request $request ): \Ops404DataTables\Table\TableDef {
		$table = $this->tables->find( absint( $request->get_param( 'id' ) ) );
		if ( null === $table ) {
			throw self::table_missing();
		}
		if ( ManagedView::applies( $table ) ) {
			throw self::unavailable();
		}
		if ( ! EditPolicy::enabled( $table ) ) {
			throw self::disabled();
		}
		// THE edited-imported-row contract (P02), the same gate the admin
		// grid asks: a table whose source this plugin re-reads refuses
		// local row edits, because the next refresh -- possibly an hourly
		// cron -- would silently discard them.
		$source_gate = SourceGate::check( $table );
		if ( is_wp_error( $source_gate ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the gate's message is built from translated literals and a source label; QueryException carries it to the REST error factory, which renders it as JSON text.
			throw new QueryException( 'edit_source_refreshes', $source_gate->get_error_message(), 403 );
		}
		if ( null === EditPolicy::visitor_identity() ) {
			throw self::anonymous();
		}
		return $table;
	}

	/**
	 * Strict body parsing: exactly the allowed keys, a bounded size, an
	 * integer revision where one is expected. Runs only AFTER boundary().
	 *
	 * @param string[] $allowed
	 * @return array<string,mixed>
	 * @throws QueryException 400 `edit_parameters`.
	 */
	private function body( WP_REST_Request $request, array $allowed ): array {
		$raw = $request->get_body();
		if ( strlen( (string) $raw ) > self::MAX_PAYLOAD ) {
			throw self::invalid();
		}

		$body = $request->get_json_params();
		// get_json_params() answers null or false for a body that is not
		// JSON at all, whatever the stub's array-only type claims.
		// @phpstan-ignore-next-line function.alreadyNarrowedType (see comment above)
		if ( ! is_array( $body ) || array() !== array_diff( array_keys( $body ), $allowed ) ) {
			throw self::invalid();
		}

		$out = array();
		if ( in_array( 'revision', $allowed, true ) ) {
			if ( ! isset( $body['revision'] ) || ! is_int( $body['revision'] ) || $body['revision'] < 0 ) {
				throw self::invalid();
			}
			$out['revision'] = $body['revision'];
		}
		if ( in_array( 'cells', $allowed, true ) ) {
			if ( ! array_key_exists( 'cells', $body ) ) {
				throw self::invalid();
			}
			$out['cells'] = $body['cells'];
		}

		return $out;
	}

	/**
	 * The shared update/delete answer: stored -> 200 with the row; stale ->
	 * 409 WITH THE CURRENT ROW (the whole point of the refusal is that the
	 * sender can rebase onto what it gets back); missing -> 404; anything
	 * else is a write that did not land and says so with 503, the same
	 * "visible in the console" rule GridController's failure answer follows.
	 *
	 * @param array{outcome:string,row:array<string,mixed>} $result
	 * @return WP_REST_Response|WP_Error
	 */
	private static function row_outcome( array $result ) {
		switch ( $result['outcome'] ) {
			case RowWriteService::OUTCOME_STORED:
				return self::no_store( new WP_REST_Response( $result['row'] ) );
			case RowWriteService::OUTCOME_STALE:
				$error = new WP_Error(
					'edit_row_stale',
					__( 'This row changed while you were editing it. Your change was not saved; the current row is included.', '404ops-data-tables' ),
					array(
						'status' => 409,
						'row'    => $result['row'],
					)
				);
				return $error;
			case RowWriteService::OUTCOME_MISSING:
				return new WP_Error(
					'edit_row_missing',
					__( 'This row is no longer in the table.', '404ops-data-tables' ),
					array( 'status' => 404 )
				);
			default:
				return self::failed();
		}
	}

	private static function no_store( WP_REST_Response $response ): WP_REST_Response {
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		return $response;
	}

	private static function error( QueryException $error ): WP_Error {
		return new WP_Error( $error->error_code(), $error->getMessage(), array( 'status' => $error->http_status() ) );
	}

	private static function table_missing(): QueryException {
		return new QueryException( 'edit_table_missing', __( 'This table no longer exists.', '404ops-data-tables' ), 404 );
	}

	private static function unavailable(): QueryException {
		return new QueryException( 'edit_unavailable', __( 'This table is temporarily unavailable.', '404ops-data-tables' ), 404 );
	}

	private static function disabled(): QueryException {
		return new QueryException( 'edit_disabled', __( 'This table does not accept edits.', '404ops-data-tables' ), rest_authorization_required_code() );
	}

	private static function anonymous(): QueryException {
		return new QueryException( 'edit_anonymous', __( 'You need to be signed in to edit this table.', '404ops-data-tables' ), rest_authorization_required_code() );
	}

	private static function invalid(): QueryException {
		return new QueryException( 'edit_parameters', __( 'Use the expected fields with bounded values.', '404ops-data-tables' ) );
	}

	private static function failed(): WP_Error {
		return new WP_Error(
			'edit_write_failed',
			__( 'That change could not be saved. The table is unchanged — reload the page and try again.', '404ops-data-tables' ),
			array( 'status' => 500 )
		);
	}
}
