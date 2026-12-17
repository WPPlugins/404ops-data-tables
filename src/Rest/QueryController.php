<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Rest;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\QueryService;
use Ops404DataTables\Data\SearchProjection;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Frontend\FilterGrammar;
use Ops404DataTables\Frontend\ManagedView;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/** Administrator-only indexed queries; existing table/row routes keep their contracts. */
final class QueryController {

	private QueryService $queries;

	public function __construct( QueryService $queries ) {
		$this->queries = $queries;
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			TablesController::NAMESPACE_V1,
			'/tables/(?P<id>\d+)/query-index',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'status' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'build' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'operation' => array(
							'type'     => 'string',
							'enum'     => array( 'start', 'advance' ),
							'required' => true,
						),
						'token'     => array(
							'type'      => 'string',
							'default'   => '',
							'maxLength' => 128,
						),
					),
				),
			)
		);
		register_rest_route(
			TablesController::NAMESPACE_V1,
			'/tables/(?P<id>\d+)/query',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'query' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'page'       => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
						'maximum' => 1000000,
					),
					'per_page'   => array(
						'type'    => 'integer',
						'default' => 25,
						'minimum' => 1,
						'maximum' => 100,
					),
					'sort'       => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 64,
					),
					'direction'  => array(
						'type'    => 'string',
						'enum'    => array( 'asc', 'desc' ),
						'default' => 'asc',
					),
					'generation' => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 128,
					),
					'filters'    => array(
						'type'     => 'array',
						'default'  => array(),
						'maxItems' => 8,
						'items'    => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'column', 'operator', 'value' ),
							'properties'           => array(
								'column'   => array(
									'type'      => 'string',
									'maxLength' => 64,
								),
								'operator' => array(
									'type' => 'string',
									'enum' => array( 'eq', 'prefix', 'gt', 'gte', 'lt', 'lte' ),
								),
								'value'    => array(
									'type'      => 'string',
									'maxLength' => 191,
								),
							),
						),
					),
				),
			)
		);
	}

	/** @return true|WP_Error */
	public function check_permission() {
		return current_user_can( Menu::CAPABILITY ) ? true : new WP_Error(
			'ops404_query_forbidden',
			__( 'You are not allowed to query this table.', '404ops-data-tables' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/** @return WP_REST_Response|WP_Error */
	public function status( WP_REST_Request $request ) {
		$id = (int) $request['id'];
		return $this->respond(
			function () use ( $id ): array {
				$projection = $this->paging_projection( $id );
				$status     = $this->queries->status( $id, true, $projection );
				if ( in_array( $status['state'] ?? '', array( 'ready', 'building' ), true ) && ( $status['projection_hash'] ?? '' ) !== ( $projection ? $projection->hash() : '' ) ) {
					$status['state'] = 'dirty';
					$status['token'] = '';
				}
				return $status;
			}
		);
	}

	/** @return WP_REST_Response|WP_Error */
	public function build( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ): array {
				$id         = (int) $request['id'];
				$projection = $this->paging_projection( $id );
				return 'advance' === $request['operation']
					? $this->queries->advance( $id, (string) $request['token'], $projection )
					: $this->queries->start( $id, $projection );
			}
		);
	}

	/** @return WP_REST_Response|WP_Error */
	public function query( WP_REST_Request $request ) {
		$params = array();
		foreach ( array( 'page', 'per_page', 'sort', 'direction', 'generation', 'filters' ) as $key ) {
			$params[ $key ] = $request[ $key ];
		}
		$id = (int) $request['id'];
		return $this->respond( fn(): array => $this->queries->query( $id, $params, null, $this->paging_projection( $id ) ) );
	}

	private function paging_projection( int $id ): ?SearchProjection {
		$table = ( new TableRepository() )->find( $id, true );
		if ( null === $table || true !== $table->setting( 'public_server_paging' ) || ManagedView::applies( $table ) ) {
			return null;
		}
		return FilterGrammar::projection( $table );
	}

	/**
	 * @param callable():array<string,mixed> $operation Administrator operation.
	 * @return WP_REST_Response|WP_Error
	 */
	private function respond( callable $operation ) {
		try {
			$response = new WP_REST_Response( $operation() );
			$response->header( 'Cache-Control', 'private, no-store' );
			return $response;
		} catch ( QueryException $error ) {
			return new WP_Error( $error->error_code(), $error->getMessage(), array( 'status' => $error->http_status() ) );
		}
	}
}
