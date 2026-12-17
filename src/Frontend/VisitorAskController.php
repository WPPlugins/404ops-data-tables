<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Ai\VisitorAsk;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Rest\TablesController;
use Ops404DataTables\Table\TableDef;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The public endpoint of the visitor "Ask about this table" (dt#29):
 * `GET /tables/{id}/ask` hands out a fresh form token, `POST /tables/{id}/ask`
 * answers one question.
 *
 * BOUNDARY FIRST, PARSING SECOND -- the convention of every public route in
 * this plugin (`PageController`, the edit surface): the table must exist and
 * `Ai\VisitorAsk::unavailable()` must have nothing to say (the per-table
 * opt-in is ON, an AI connection exists, the table is not personal by
 * construction, not a managed view, not live, not dark) before a single
 * request parameter is read. Every refusal of that boundary is the same
 * 404, so the route tells nobody which tables exist or why one is closed.
 * The boundary is each route's `permission_callback` (`authorize_token()`,
 * `authorize_ask()`) and each handler repeats it: a refusal never reaches
 * the handler, let alone the AI client.
 *
 * THE FORM TOKEN. Nothing is baked into the cacheable page (a nonce in
 * cached HTML is the defect `Renderer::wrapper_attributes()` documents):
 * the widget GETs a fresh token from this route when the visitor first
 * asks, and the POST must carry it (`wp_verify_nonce()`, action
 * `VisitorAsk::NONCE . '_' . table id`). For a logged-out visitor a
 * WordPress nonce is not an identity -- it binds the question to a token
 * this site minted recently, which a blind cross-site form post never
 * read; the per-visitor, per-table and per-site windows in
 * `Ai\VisitorAsk` are what bound the cost.
 *
 * Every answer -- success or refusal -- is `Cache-Control: private,
 * no-store`, `X-Content-Type-Options: nosniff` and `X-Robots-Tag: noindex`:
 * an answer is computed per request from table data and must never sit in
 * a shared cache.
 */
final class VisitorAskController {

	public const ROUTE = '/tables/(?P<id>\d+)/ask';

	private TableRepository $tables;
	private VisitorAsk $asker;

	public function __construct( ?TableRepository $tables = null, ?VisitorAsk $asker = null ) {
		$this->tables = $tables ?? new TableRepository();
		$this->asker  = $asker ?? new VisitorAsk();
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// A permission_callback refusal never reaches the handlers' reply(),
		// so this puts the same no-store headers on it (see below).
		add_filter( 'rest_request_after_callbacks', array( $this, 'mark_refusal_private' ), 10, 3 );
	}

	public function register_routes(): void {
		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROUTE,
			array(
				array(
					// PUBLIC by design -- the point is that a logged-out
					// reader may ask -- so no identity is required; what the
					// permission_callbacks enforce is the table's opt-in
					// boundary (and, on the POST that spends an AI call, the
					// form token). The handlers repeat both as defence in
					// depth.
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'token' ),
					'permission_callback' => array( $this, 'authorize_token' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'ask' ),
					'permission_callback' => array( $this, 'authorize_ask' ),
				),
			)
		);
	}

	/** The endpoint URL the widget calls. */
	public static function url( int $table_id ): string {
		return rest_url( TablesController::NAMESPACE_V1 . '/tables/' . $table_id . '/ask' );
	}

	/**
	 * The GET route's permission_callback: the table must be one the public
	 * surface may serve (the uniform 404 otherwise).
	 *
	 * @return true|WP_Error
	 */
	public function authorize_token( WP_REST_Request $request ) {
		return null === $this->boundary( $request ) ? self::refusal() : true;
	}

	/**
	 * The POST route's permission_callback -- the one that guards a paid AI
	 * call: the same boundary, then the form token minted by the GET above
	 * (`wp_verify_nonce()`, bound to this table). A request without a valid
	 * token is refused here, before the handler or the AI client is
	 * reached. The question text and the rate windows are still the
	 * handler's (`ask()` and `Ai\VisitorAsk`): they need the parsed body.
	 *
	 * @return true|WP_Error
	 */
	public function authorize_ask( WP_REST_Request $request ) {
		$table = $this->boundary( $request );
		if ( null === $table ) {
			return self::refusal();
		}

		$body = $request->get_json_params();
		// get_json_params() answers null for a body that is not JSON at all,
		// whatever its stub's type claims.
		// @phpstan-ignore-next-line function.alreadyNarrowedType (see comment above)
		$token = is_array( $body ) && isset( $body['nonce'] ) && is_string( $body['nonce'] ) ? $body['nonce'] : '';
		if ( '' === $token || false === wp_verify_nonce( $token, VisitorAsk::NONCE . '_' . $table->id() ) ) {
			return new WP_Error( 'ask_token', __( 'This form has expired. Reload the page and ask again.', '404ops-data-tables' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Gives a permission_callback refusal on this route the same private,
	 * no-store, noindex headers every handler answer carries: a shared cache
	 * must never keep a 404 that would turn into an answer once the table
	 * opts in.
	 *
	 * @param mixed           $response Result so far (WP_REST_Response, WP_Error or other).
	 * @param array<mixed>    $handler  Matched route handler.
	 * @param WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public function mark_refusal_private( $response, $handler, $request ) {
		if ( ! $response instanceof WP_Error ) {
			return $response;
		}
		if ( 1 !== preg_match( '#^/' . preg_quote( TablesController::NAMESPACE_V1, '#' ) . self::ROUTE . '$#', $request->get_route() ) ) {
			return $response;
		}

		$status = $response->get_error_data();
		$status = is_array( $status ) && isset( $status['status'] ) ? (int) $status['status'] : 400;

		return self::error( (string) $response->get_error_code(), $response->get_error_message(), $status );
	}

	/**
	 * `GET /tables/{id}/ask`: a fresh form token, the disclosure, the bound.
	 */
	public function token( WP_REST_Request $request ): WP_REST_Response {
		$table = $this->boundary( $request );
		if ( null === $table ) {
			return self::refused();
		}

		return self::reply(
			array(
				'nonce'        => wp_create_nonce( VisitorAsk::NONCE . '_' . $table->id() ),
				'disclosure'   => VisitorAsk::disclosure(),
				'max_question' => VisitorAsk::MAX_QUESTION,
			),
			200
		);
	}

	/**
	 * `POST /tables/{id}/ask`: `{"question": "...", "nonce": "..."}`, closed.
	 */
	public function ask( WP_REST_Request $request ): WP_REST_Response {
		$table = $this->boundary( $request );
		if ( null === $table ) {
			return self::refused();
		}

		$body = $request->get_json_params();
		// get_json_params() answers null for a body that is not JSON at all,
		// whatever its stub's type claims.
		// @phpstan-ignore-next-line function.alreadyNarrowedType (see comment above)
		if ( ! is_array( $body ) || array() !== array_diff( array_keys( $body ), array( 'question', 'nonce' ) ) || ! isset( $body['question'], $body['nonce'] ) || ! is_string( $body['question'] ) || ! is_string( $body['nonce'] ) || strlen( $body['question'] ) > 4 * VisitorAsk::MAX_QUESTION ) {
			return self::error( 'ask_parameters', __( 'Send a question and the form token.', '404ops-data-tables' ), 400 );
		}

		if ( false === wp_verify_nonce( $body['nonce'], VisitorAsk::NONCE . '_' . $table->id() ) ) {
			return self::error( 'ask_token', __( 'This form has expired. Reload the page and ask again.', '404ops-data-tables' ), 403 );
		}

		try {
			$answer = $this->asker->ask( $table, $body['question'], VisitorAsk::visitor_key() );
		} catch ( ImportException $error ) {
			return VisitorAsk::LIMITED === $error->getCode()
				? self::error( 'ask_limited', $error->getMessage(), 429 )
				: self::error( 'ask_refused', $error->getMessage(), 400 );
		}

		return self::reply( $answer, 200 );
	}

	/**
	 * The table, when the public surface may serve it; null otherwise (one
	 * answer for every reason).
	 */
	private function boundary( WP_REST_Request $request ): ?TableDef {
		$table = $this->tables->find( absint( $request->get_param( 'id' ) ) );

		return null === $table || null !== VisitorAsk::unavailable( $table ) ? null : $table;
	}

	private static function refusal(): WP_Error {
		return new WP_Error( 'ask_unavailable', __( 'Questions are not available for this table.', '404ops-data-tables' ), array( 'status' => 404 ) );
	}

	private static function refused(): WP_REST_Response {
		return self::error( 'ask_unavailable', __( 'Questions are not available for this table.', '404ops-data-tables' ), 404 );
	}

	private static function error( string $code, string $message, int $status ): WP_REST_Response {
		return self::reply(
			array(
				'code'    => $code,
				'message' => $message,
				'data'    => array( 'status' => $status ),
			),
			$status
		);
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private static function reply( array $data, int $status ): WP_REST_Response {
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'X-Robots-Tag', 'noindex' );

		return $response;
	}
}
