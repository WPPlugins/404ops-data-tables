<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Rest;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\TemplateApplier;
use Ops404DataTables\Table\TemplateReport;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Template apply over REST (dt#29, origin dt#17 P01's named deferral "REST /
 * automation apply"): list the saved templates, preview an apply, and apply
 * one to a table -- for an external client, through the SAME
 * `Data\TemplateApplier` the templates screen's two-step confirm runs.
 *
 * THE CONSENT DESIGN. The screen's apply is never one click: a read-only
 * preview of the mapping, then a POST whose nonce is scoped to the (table,
 * template) pair. The REST equivalent keeps both halves:
 *
 *  - `dry_run: true` answers the exact plan (`TemplateApplier::preview()` --
 *    the same `TemplatePlanner` output the write stores) and writes nothing;
 *  - the write must name the table REVISION the client last saw (the
 *    automation surface's CAS, `Rest\AutomationController`), so an apply
 *    decided on a stale preview is refused (`409`) rather than landed on a
 *    table that changed underneath it.
 *
 * PERMISSION: `Admin\Menu::CAPABILITY` on every route, GET included, exactly
 * like the automation and read surfaces -- a template is admin-only state
 * (the option is never read by a visitor path). Authentication is WordPress
 * core's: an Application Password, or a logged-in session that carries
 * core's `X-WP-Nonce` (core treats a cookie request WITHOUT that nonce as
 * logged out, so the capability check then refuses it -- the CSRF control
 * for browser sessions). No plugin nonce rides a REST route
 * (`docs/REST-API.md`).
 *
 * CLOSED BODY (`Rest\JsonBody`): `template`, `revision`, `dry_run` and
 * nothing else. The response carries the integer outcome and the per-unit
 * report as CLOSED codes (`Table\TemplateReport`) plus the template's own
 * names for the units -- never a row value, a source ref, or text a request
 * supplied. `Cache-Control: private, no-store`.
 *
 * @since 3.28.0
 */
final class TemplatesController {

	public const ROUTE_LIST  = '/templates';
	public const ROUTE_APPLY = '/tables/(?P<id>\d+)/template';

	private TableRepository $tables;
	private TemplateApplier $applier;

	public function __construct( TableRepository $tables, TemplateApplier $applier ) {
		$this->tables  = $tables;
		$this->applier = $applier;
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROUTE_LIST,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_templates' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			TablesController::NAMESPACE_V1,
			self::ROUTE_APPLY,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'apply' ),
					'permission_callback' => array( $this, 'check_permission' ),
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

		return new WP_Error(
			'ops404_data_tables_rest_forbidden',
			__( 'Sorry, you are not allowed to manage 404ops Data Tables templates.', '404ops-data-tables' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * `GET /templates` -- the saved templates, as the ids an apply names.
	 */
	public function list_templates(): WP_REST_Response {
		$out = array();
		foreach ( $this->applier->templates()->all() as $template ) {
			$labels = array();
			$count  = $template->column_count();
			for ( $ordinal = 0; $ordinal < $count; $ordinal++ ) {
				$labels[] = $template->column_label( $ordinal );
			}
			$out[] = array(
				'id'         => $template->id(),
				'name'       => $template->name(),
				'created_at' => $template->created_at(),
				'columns'    => $labels,
			);
		}

		return self::private_response( $out );
	}

	/**
	 * `POST /tables/{id}/template` -- preview (`dry_run`) or apply.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function apply( WP_REST_Request $request ) {
		$table = $this->tables->find( absint( $request->get_param( 'id' ) ) );
		if ( null === $table ) {
			return new WP_Error(
				'ops404_data_tables_rest_table_not_found',
				__( 'No table exists with that id.', '404ops-data-tables' ),
				array( 'status' => 404 )
			);
		}

		$read = JsonBody::read( $request, array( 'template', 'revision', 'dry_run' ) );
		if ( null !== $read['error'] ) {
			return $read['error'];
		}
		$body = $read['body'];

		$template_id = $body['template'] ?? null;
		$dry_run     = $body['dry_run'] ?? false;
		if ( ! is_int( $template_id ) || $template_id < 1 || ! is_bool( $dry_run ) ) {
			return new WP_Error(
				'template_parameters',
				__( 'Send "template" as a template id and "dry_run" as true or false.', '404ops-data-tables' ),
				array( 'status' => 400 )
			);
		}

		if ( null === $this->applier->templates()->find( $template_id ) ) {
			return new WP_Error(
				'template_not_found',
				__( 'No template exists with that id.', '404ops-data-tables' ),
				array( 'status' => 404 )
			);
		}

		if ( $dry_run ) {
			$plan = $this->applier->preview( $table->id(), $template_id );
			if ( null === $plan ) {
				return self::write_failed( 'template_not_found', 404 );
			}

			return self::private_response( self::outcome( 'preview', $table->id(), $template_id, $table->revision(), $plan->report() ) );
		}

		$revision = $body['revision'] ?? null;
		if ( ! is_int( $revision ) || $revision !== $table->revision() ) {
			return new WP_Error(
				'automation_revision_stale',
				__( 'The named revision is stale. Re-read the table and retry.', '404ops-data-tables' ),
				array(
					'status' => 409,
					'params' => array( 'current_revision' => $table->revision() ),
				)
			);
		}

		$outcome = $this->applier->apply( $table->id(), $template_id );

		if ( 'missing' === $outcome['status'] || null === $outcome['report'] ) {
			return self::write_failed( 'template_not_found', 404 );
		}
		if ( 'failed' === $outcome['status'] ) {
			return self::write_failed( 'template_apply_failed', 500 );
		}

		$after = $this->tables->find( $table->id() );
		$data  = self::outcome( $outcome['status'], $table->id(), $template_id, null === $after ? $table->revision() : $after->revision(), $outcome['report'] );

		if ( 'partial' === $outcome['status'] ) {
			// The columns landed and the display settings did not: a write
			// failure the client must see, never a blanket success.
			return new WP_Error(
				'template_apply_partial',
				__( 'The column settings were applied but the display settings could not be saved. Re-read the table and apply again.', '404ops-data-tables' ),
				array(
					'status' => 500,
					'params' => $data,
				)
			);
		}

		return self::private_response( $data );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function outcome( string $status, int $table_id, int $template_id, int $revision, TemplateReport $report ): array {
		$units = array();
		foreach ( $report->entries() as $entry ) {
			$units[] = array(
				'status'  => $entry['status'],
				'code'    => $entry['code'],
				'subject' => $entry['subject'],
			);
		}

		return array(
			'status'   => $status,
			'table'    => $table_id,
			'template' => $template_id,
			'revision' => $revision,
			'applied'  => $report->applied_count(),
			'skipped'  => $report->skipped_count(),
			'units'    => $units,
		);
	}

	private static function write_failed( string $code, int $status ): WP_Error {
		return new WP_Error(
			$code,
			404 === $status ? __( 'No template exists with that id.', '404ops-data-tables' ) : __( 'The template could not be applied. The table is unchanged.', '404ops-data-tables' ),
			array( 'status' => $status )
		);
	}

	/**
	 * @param array<mixed> $data
	 */
	private static function private_response( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );

		return $response;
	}
}
