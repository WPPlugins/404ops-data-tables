<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Rest;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\TableDef;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * A read-only REST surface over the same two repositories every other reader
 * in this plugin already uses (`Admin\TablesListScreen`, `Frontend\Renderer`,
 * `Export\TableExporter`): `Data\TableRepository` and `Data\RowRepository`.
 * Nothing here writes anything -- `set_cells`/`add_row`/`delete_rows` stay
 * `Ajax\GridController`'s alone, on `wp_ajax_` with a nonce, which a stateless
 * external client cannot carry. A write surface is a materially bigger
 * review (validation, ownership checks, revision bumps to keep in step with
 * `TableDef::fingerprint()`) and is deliberately left for a follow-up rather
 * than folded in here.
 *
 * GATED ON `Menu::CAPABILITY` FOR EVERY ROUTE, GET included. This plugin puts
 * no "published" or "public" concept on a table -- a table with rows never
 * embedded anywhere is exactly as reachable, ID for ID, as one that is
 * embedded on the homepage, so there is no cheap, already-existing signal
 * this class could use to tell "meant to be public" apart from "not embedded
 * yet." Cross-referencing `Frontend\EmbedIndex` was considered and rejected
 * for the same reason its own docblock disqualifies it here: `posts_embedding()`
 * counts a table as "embedded" from a DRAFT, PENDING, or PRIVATE post, none of
 * which a site visitor can read, so treating "has an embed" as "is public"
 * would leak a table that only appears in an unpublished draft. The safe
 * default is the same one every state-changing surface in this plugin already
 * uses: `current_user_can( Menu::CAPABILITY )`, authenticated the way core's
 * REST API expects (a logged-in session for `wp-admin`-hosted JS, or an
 * Application Password for an external client) -- never a nonce, which is
 * this plugin's OWN admin-ajax convention and not how `WP_REST_Server`
 * authenticates a request.
 *
 * @since 1.3.0
 */
final class TablesController {

	public const NAMESPACE_V1 = 'ops404-data-tables/v1';

	/**
	 * Honest pagination validation: the raw request value must itself be an
	 * integer within [1, $max] — no silent sanitizing. The original args used
	 * `sanitize_callback => 'absint'`, so 'abc' became 0 and -5 became 5
	 * before core's minimum/maximum checks ran, and a caller with a wrong
	 * parameter got differently-paged data instead of the 400 WordPress
	 * promises (#24).
	 *
	 * @param mixed              $value Raw request value.
	 * @param WP_REST_Request    $request Unused: part of the callback shape.
	 * @param string             $param  Parameter name, for the error message.
	 * @param int|null           $max    Optional upper bound checked when given.
	 * @return bool
	 */
	private static function validate_pagination_param( $value, $request, $param, $max = null ) {
		if ( ! is_numeric( $value ) || (string) (int) $value !== (string) $value ) {
			return false;
		}
		$int = (int) $value;
		if ( $int < 1 ) {
			return false;
		}
		return null === $max || $int <= $max;
	}

	/**
	 * Independent of `RowRepository::MAX_LIMIT`: that ceiling exists to keep
	 * one `$wpdb->get_results()` call bounded, and stays the ceiling for
	 * `/rows`. `/tables` never approaches it -- a site does not have 5,000
	 * tables -- so it gets its own, smaller default and cap, matching
	 * `wp/v2/posts`' own `per_page` shape rather than inheriting a number
	 * chosen for a different query entirely.
	 */
	public const MAX_TABLES_PER_PAGE = 100;

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( TableRepository $tables, RowRepository $rows ) {
		$this->tables = $tables;
		$this->rows   = $rows;
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE_V1,
			'/tables',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_tables' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'validate_callback' => function ( $value, $request, $param ) {
								return self::validate_pagination_param( $value, $request, $param );
							},
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => self::MAX_TABLES_PER_PAGE,
							'validate_callback' => function ( $value, $request, $param ) {
								return self::validate_pagination_param( $value, $request, $param, self::MAX_TABLES_PER_PAGE );
							},
						),
						'search'   => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/tables/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_table' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/tables/(?P<id>\d+)/rows',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_rows' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'validate_callback' => function ( $value, $request, $param ) {
								return self::validate_pagination_param( $value, $request, $param );
							},
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 100,
							'minimum'           => 1,
							'maximum'           => RowRepository::MAX_LIMIT,
							'validate_callback' => function ( $value, $request, $param ) {
								return self::validate_pagination_param( $value, $request, $param, RowRepository::MAX_LIMIT );
							},
						),
					),
				),
			)
		);
	}

	/**
	 * One capability, on every route, GET included -- see this class's own
	 * docblock for why a table is never treated as public by default.
	 *
	 * @return true|WP_Error
	 */
	public function check_permission() {
		if ( current_user_can( Menu::CAPABILITY ) ) {
			return true;
		}

		return new WP_Error(
			'ops404_data_tables_rest_forbidden',
			__( 'Sorry, you are not allowed to read 404ops Data Tables data.', '404ops-data-tables' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	public function list_tables( WP_REST_Request $request ): WP_REST_Response {
		$per_page = max( 1, min( self::MAX_TABLES_PER_PAGE, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$search   = (string) $request->get_param( 'search' );

		$found = $this->tables->all( $per_page, ( $page - 1 ) * $per_page, $search );
		$total = $this->tables->count( $search );
		$out   = array_map( array( self::class, 'table_summary' ), $found );

		return self::paged_response( $out, $total, $per_page );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_table( WP_REST_Request $request ) {
		$table = $this->find_table( $request );

		if ( $table instanceof WP_Error ) {
			return $table;
		}

		return rest_ensure_response( self::table_detail( $table ) );
	}

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_rows( WP_REST_Request $request ) {
		$table = $this->find_table( $request );

		if ( $table instanceof WP_Error ) {
			return $table;
		}

		$per_page = max( 1, min( RowRepository::MAX_LIMIT, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );

		$found = $this->rows->page( $table->id(), $table->active_batch_id(), $per_page, ( $page - 1 ) * $per_page );
		$out   = array_map(
			static function ( array $row ): array {
				return array(
					'id'   => $row['id'],
					'data' => $row['data'],
				);
			},
			$found
		);

		return self::paged_response( $out, $table->row_count(), $per_page );
	}

	/**
	 * @return TableDef|WP_Error
	 */
	private function find_table( WP_REST_Request $request ) {
		$table = $this->tables->find( absint( $request->get_param( 'id' ) ) );

		if ( null === $table ) {
			return new WP_Error(
				'ops404_data_tables_rest_table_not_found',
				__( 'No table exists with that id.', '404ops-data-tables' ),
				array( 'status' => 404 )
			);
		}

		return $table;
	}

	/**
	 * `X-WP-Total`/`X-WP-TotalPages`, the same collection-pagination headers
	 * `wp/v2/*` itself sends -- so a REST client (or a library written
	 * against core's own conventions) does not have to learn a second
	 * pagination shape for this plugin's namespace.
	 *
	 * @param array<int,array<string,mixed>> $items
	 */
	private static function paged_response( array $items, int $total, int $per_page ): WP_REST_Response {
		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) ( $total > 0 ? (int) ceil( $total / $per_page ) : 0 ) );

		return $response;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function table_summary( TableDef $table ): array {
		return array(
			'id'           => $table->id(),
			'name'         => $table->name(),
			'slug'         => $table->slug(),
			'source_type'  => $table->source_type(),
			'row_count'    => $table->row_count(),
			'column_count' => $table->columns()->count(),
			// dt#21: admin organisation, safe here because every route that
			// returns a summary (this controller and AutomationController)
			// requires Menu::CAPABILITY. Never add it to a public route.
			'folder'       => $table->folder(),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function table_detail( TableDef $table ): array {
		$out             = self::table_summary( $table );
		$out['columns']  = $table->columns()->to_array();
		$out['revision'] = $table->revision();

		return $out;
	}
}
