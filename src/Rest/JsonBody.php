<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Rest;

use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * The strict-JSON-body contract for the authenticated automation routes
 * (`Rest\AutomationController` and the Pro chart automation controller).
 *
 * dt#6's acceptance names three refusals this helper exists to make uniform:
 * unexpected fields, malformed bodies and (at the callers' CAS checks) stale
 * revisions. A browser form post is naturally closed — a form cannot submit
 * a field its markup does not carry — but a JSON API call can carry anything,
 * so the automation surface CLOSES the body the way the admin chart form
 * already does (`Admin\ChartTab::require_closed_post()`): every top-level
 * field must be one the route declared, and the body must actually be a JSON
 * object. Nested fields keep the UI's own behaviour: the shared sanitizers
 * (`CellFormat::sanitize_for()`, `CellRules::sanitize_for()`,
 * `Structure::sanitize_groups()`, …) drop what they do not recognize, and
 * that dropping IS the reviewed validation, not a parallel grammar.
 *
 * @since 3.4.0
 */
final class JsonBody {

	/**
	 * Reads the request's JSON object body and enforces the closed field set.
	 *
	 * @param WP_REST_Request    $request The dispatched request.
	 * @param array<int,string>  $allowed The exact top-level field names this route accepts.
	 * @return array{body:array<string,mixed>,error:WP_Error|null} The decoded
	 *         body, or the refusal: `automation_body` for a non-object JSON
	 *         body, `automation_unexpected_field` naming the first unknown
	 *         field.
	 */
	public static function read( WP_REST_Request $request, array $allowed ): array {
		/** @var mixed $body Core's own PHPDoc promises an array; the runtime returns null when the body is not JSON at all. */
		$body = $request->get_json_params();

		$is_list = array() !== $body && array_keys( $body ) === range( 0, count( $body ) - 1 );

		if ( ! is_array( $body ) || $is_list ) {
			return array(
				'body'  => array(),
				'error' => new WP_Error(
					'automation_body',
					__( 'Send the request body as a JSON object.', '404ops-data-tables' ),
					array( 'status' => 400 )
				),
			);
		}

		foreach ( array_keys( $body ) as $field ) {
			if ( ! is_string( $field ) || ! in_array( $field, $allowed, true ) ) {
				return array(
					'body'  => array(),
					'error' => new WP_Error(
						'automation_unexpected_field',
						__( 'The request body carried a field this route does not accept.', '404ops-data-tables' ),
						array(
							'status' => 400,
							'params' => array( 'field' => (string) $field ),
						)
					),
				);
			}
		}

		return array(
			'body'  => $body,
			'error' => null,
		);
	}
}
