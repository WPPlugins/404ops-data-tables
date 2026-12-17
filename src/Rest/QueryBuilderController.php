<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Rest;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\QueryBuilder\QueryBuilderException;
use Ops404DataTables\QueryBuilder\QueryMessages;
use Ops404DataTables\Sync\SiteQuerySourceService;
use Ops404DataTables\Sync\Sources;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The visual query builder's routes (dt#19 P03, second slice). Admin-only:
 * every route's permission callback is `Menu::CAPABILITY`, cookie
 * authentication carries the `wp_rest` nonce, and the service re-checks the
 * capability before it reads anything.
 *
 *  - GET  /query-builder/schema           the allowed tables, columns (with
 *                                         their class), suggested relations
 *                                         and the operator vocabulary;
 *  - POST /query-builder/preview          {definition} -> first rows, output
 *                                         columns (personal flagged), the
 *                                         statement as it runs;
 *  - POST /query-builder/tables           {definition, name} -> a new table;
 *  - POST /query-builder/tables/{id}      {definition} -> the round trip:
 *                                         replace a query table's definition
 *                                         and rows.
 *
 * Since 3.28.0 the create and save bodies may carry `live`
 * (`{"enabled":true,"ttl":300}`): serve the table live through the Pro
 * add-on (QueryBuilder\LiveSiteQuery). Omitted on save = keep the table's
 * current setting.
 *
 * THE BODY CARRIES A DEFINITION, NEVER SQL. There is no parameter anywhere
 * that is compiled as SQL text; `definition` is decoded JSON handed to
 * `QueryBuilder\Definition` (shape) and `QueryBuilder\Compiler` (schema +
 * policy). Refusals answer 400 with the reason's plain-text message.
 *
 * @since 3.19.0
 */
final class QueryBuilderController {

	private SiteQuerySourceService $service;
	private TableRepository $tables;

	public function __construct( SiteQuerySourceService $service, TableRepository $tables ) {
		$this->service = $service;
		$this->tables  = $tables;
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$definition = array(
			'type'     => 'object',
			'required' => true,
		);
		// Since 3.28.0: `{"enabled": bool, "ttl": seconds}` -- serve the
		// table live (QueryBuilder\LiveSiteQuery). Validated by the
		// service, which also re-asks whether live serving is available.
		$live = array(
			'type'     => 'object',
			'required' => false,
		);

		register_rest_route(
			TablesController::NAMESPACE_V1,
			'/query-builder/schema',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'schema' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
		register_rest_route(
			TablesController::NAMESPACE_V1,
			'/query-builder/preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array( 'definition' => $definition ),
			)
		);
		register_rest_route(
			TablesController::NAMESPACE_V1,
			'/query-builder/tables',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'definition' => $definition,
					'name'       => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 191,
					),
					'live'       => $live,
				),
			)
		);
		register_rest_route(
			TablesController::NAMESPACE_V1,
			'/query-builder/tables/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'definition' => $definition,
					'live'       => $live,
				),
			)
		);
	}

	/**
	 * @return true|WP_Error
	 */
	public function check_permission() {
		if ( current_user_can( Menu::CAPABILITY ) ) {
			return true;
		}

		return new WP_Error( 'rest_forbidden', __( 'You do not have permission to query the site database.', '404ops-data-tables' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function schema() {
		try {
			return new WP_REST_Response( $this->service->schema(), 200 );
		} catch ( QueryBuilderException $error ) {
			return self::refused( $error );
		}
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function preview( WP_REST_Request $request ) {
		try {
			return new WP_REST_Response( $this->service->preview( $request->get_param( 'definition' ) ), 200 );
		} catch ( QueryBuilderException $error ) {
			return self::refused( $error );
		}
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ) {
		try {
			$created = $this->service->create( $request->get_param( 'definition' ), sanitize_text_field( (string) $request->get_param( 'name' ) ), $request->get_param( 'live' ) );
		} catch ( QueryBuilderException $error ) {
			return self::refused( $error );
		}

		return new WP_REST_Response(
			array(
				'table_id' => $created['table_id'],
				'rows'     => $created['report']->rows(),
				'hidden'   => $created['hidden'],
				'live'     => $created['live'],
				'edit_url' => Menu::page_url( Menu::SLUG_EDIT, array( 'table' => $created['table_id'] ) ),
			),
			201
		);
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $request ) {
		$table = $this->tables->find( (int) $request->get_param( 'id' ) );
		if ( null === $table || Sources::SITE_QUERY !== $table->source_type() ) {
			return self::refused( new QueryBuilderException( QueryBuilderException::NOT_QUERY_TABLE ), 404 );
		}

		try {
			$live  = $request->get_param( 'live' );
			$saved = $this->service->save( $table, $request->get_param( 'definition' ), is_array( $live ) ? $live : null );
		} catch ( QueryBuilderException $error ) {
			return self::refused( $error );
		}

		return new WP_REST_Response(
			array(
				'table_id'         => $table->id(),
				'rows'             => $saved['report']->rows(),
				'visible_personal' => $saved['visible_personal'],
				'edit_url'         => Menu::page_url( Menu::SLUG_EDIT, array( 'table' => $table->id() ) ),
			),
			200
		);
	}

	private static function refused( QueryBuilderException $error, int $status = 400 ): WP_Error {
		if ( QueryBuilderException::PERMISSION === $error->reason() ) {
			$status = rest_authorization_required_code();
		}

		return new WP_Error(
			'ops404_dt_query_builder_' . $error->reason(),
			QueryMessages::text( $error ),
			array(
				'status' => $status,
				'reason' => $error->reason(),
			)
		);
	}
}
