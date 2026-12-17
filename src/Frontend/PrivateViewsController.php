<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Rest\JsonBody;
use Ops404DataTables\Rest\TablesController;
use Ops404DataTables\Table\TableDef;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `/tables/{id}/my-views` -- the logged-in visitor's PRIVATE saved views
 * (dt#29, see `PrivateViews`): GET lists them, POST saves one, DELETE removes
 * one. Only the user who saved a view ever reads it: every handler keys the
 * store by `get_current_user_id()`, never by anything the request names.
 *
 * THE BOUNDARY, IN ORDER, BEFORE ANY BODY IS PARSED (the convention
 * `PageController` and `EditController` follow):
 *
 *  1. a verified identity -- a logged-in user holding the
 *     `ops404_data_tables_private_views_capability` capability (default
 *     `read`), else `401`/`403 my_views_anonymous`. A browser session needs
 *     core's `X-WP-Nonce` to count as logged in on a REST request at all
 *     (core treats a cookie request without it as anonymous): that is the
 *     CSRF control, and `assets/js/table.js` fetches it lazily from core's
 *     `rest-nonce` endpoint, never from the cacheable page;
 *  2. the table exists (`404 my_views_table_missing`) and is not a managed
 *     public view (`404 my_views_unavailable`, the page route's own rule);
 *  3. the table opted in (`PrivateViews::SETTING`), else
 *     `403 my_views_disabled`.
 *
 * The body is CLOSED (`Rest\JsonBody`): POST takes `name`, `combine`,
 * `conditions`, `sorts`, `columns`, `search`; DELETE takes `name`. Every
 * answer is the caller's current list, `Cache-Control: private, no-store`.
 *
 * @since 3.28.0
 */
final class PrivateViewsController {

	public const ROUTE = '/tables/(?P<id>\d+)/my-views';

	private TableRepository $tables;
	private PrivateViews $views;

	public function __construct( ?TableRepository $tables = null, ?PrivateViews $views = null ) {
		$this->tables = $tables ?? new TableRepository();
		$this->views  = $views ?? new PrivateViews( $this->tables );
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
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_views' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_view' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_view' ),
					'permission_callback' => array( $this, 'authorize' ),
				),
			)
		);
	}

	/** The endpoint URL (for tests and documentation). */
	public static function url( int $table_id ): string {
		return rest_url( TablesController::NAMESPACE_V1 . '/tables/' . $table_id . '/my-views' );
	}

	/**
	 * The routes' permission_callback: the boundary (see the class docblock)
	 * as `true` or its WP_Error. The handlers run it again, and key every
	 * read and write by `get_current_user_id()`, as defence in depth.
	 *
	 * @return true|WP_Error
	 */
	public function authorize( WP_REST_Request $request ) {
		$table = $this->boundary( $request );

		return $table instanceof WP_Error ? $table : true;
	}

	/** @return WP_REST_Response|WP_Error */
	public function list_views( WP_REST_Request $request ) {
		$table = $this->boundary( $request );
		if ( $table instanceof WP_Error ) {
			return $table;
		}

		return self::respond( 'ok', $this->views->for_user( get_current_user_id(), $table ) );
	}

	/** @return WP_REST_Response|WP_Error */
	public function save_view( WP_REST_Request $request ) {
		$table = $this->boundary( $request );
		if ( $table instanceof WP_Error ) {
			return $table;
		}

		$read = JsonBody::read( $request, array( 'name', 'combine', 'conditions', 'sorts', 'columns', 'search' ) );
		if ( null !== $read['error'] ) {
			return $read['error'];
		}

		$result = $this->views->save( get_current_user_id(), $table, $read['body'] );

		if ( 'invalid' === $result['status'] ) {
			return new WP_Error( 'my_views_invalid', __( 'That view could not be saved: give it a name, and use only columns, filters and sorting this table offers.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}
		if ( 'limit' === $result['status'] ) {
			return new WP_Error(
				'my_views_limit',
				sprintf(
					/* translators: %d: the most views one person can save per table. */
					__( 'You already have %d saved views for this table. Delete one first.', '404ops-data-tables' ),
					PrivateViews::MAX_PER_TABLE
				),
				array( 'status' => 409 )
			);
		}
		if ( 'write_failed' === $result['status'] ) {
			return new WP_Error( 'my_views_write_failed', __( 'Your view could not be saved. Try again.', '404ops-data-tables' ), array( 'status' => 500 ) );
		}

		return self::respond( 'saved', $result['views'] );
	}

	/** @return WP_REST_Response|WP_Error */
	public function delete_view( WP_REST_Request $request ) {
		$table = $this->boundary( $request );
		if ( $table instanceof WP_Error ) {
			return $table;
		}

		$read = JsonBody::read( $request, array( 'name' ) );
		if ( null !== $read['error'] ) {
			return $read['error'];
		}
		$name = $read['body']['name'] ?? null;
		if ( ! is_string( $name ) || '' === trim( $name ) ) {
			return new WP_Error( 'my_views_invalid', __( 'Name the view to delete.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}

		$result = $this->views->delete( get_current_user_id(), $table, $name );
		if ( 'missing' === $result['status'] ) {
			return new WP_Error( 'my_views_missing', __( 'You have no saved view with that name.', '404ops-data-tables' ), array( 'status' => 404 ) );
		}
		if ( 'write_failed' === $result['status'] ) {
			return new WP_Error( 'my_views_write_failed', __( 'Your view could not be deleted. Try again.', '404ops-data-tables' ), array( 'status' => 500 ) );
		}

		return self::respond( 'deleted', $result['views'] );
	}

	/**
	 * The boundary (see the class docblock), before any body is read.
	 *
	 * @return TableDef|WP_Error
	 */
	private function boundary( WP_REST_Request $request ) {
		/**
		 * The capability a logged-in user needs to keep private saved views.
		 *
		 * @since 3.28.0
		 * @param string $capability Default `read`.
		 */
		$capability = (string) apply_filters( 'ops404_data_tables_private_views_capability', 'read' );

		if ( ! is_user_logged_in() || ! current_user_can( $capability ) ) {
			return new WP_Error( 'my_views_anonymous', __( 'Log in to keep your own saved views.', '404ops-data-tables' ), array( 'status' => rest_authorization_required_code() ) );
		}

		$table = $this->tables->find( absint( $request->get_param( 'id' ) ) );
		if ( null === $table ) {
			return new WP_Error( 'my_views_table_missing', __( 'This table no longer exists.', '404ops-data-tables' ), array( 'status' => 404 ) );
		}
		if ( ManagedView::applies( $table ) ) {
			return new WP_Error( 'my_views_unavailable', __( 'This table is temporarily unavailable.', '404ops-data-tables' ), array( 'status' => 404 ) );
		}
		if ( ! PrivateViews::enabled( $table ) ) {
			return new WP_Error( 'my_views_disabled', __( 'Saving your own views is not turned on for this table.', '404ops-data-tables' ), array( 'status' => 403 ) );
		}

		return $table;
	}

	/**
	 * @param list<array<string,mixed>> $views
	 */
	private static function respond( string $status, array $views ): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'status' => $status,
				'views'  => $views,
			)
		);
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );

		return $response;
	}
}
