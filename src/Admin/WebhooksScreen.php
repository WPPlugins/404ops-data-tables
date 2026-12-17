<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Webhooks\Deliverer;
use Ops404DataTables\Webhooks\DeliveryLog;
use Ops404DataTables\Webhooks\Endpoints;
use Ops404DataTables\Webhooks\UrlGuard;

defined( 'ABSPATH' ) || exit;

/**
 * The Webhooks screen (dt#29): the administrator's outbound webhook
 * endpoints -- add one (URL, which changes, which tables, whether row values
 * ride along), send it a signed test, rotate its secret, pause or delete it
 * -- and the delivery log.
 *
 * FREE, like the authenticated REST automation surface it complements: a
 * webhook announces changes the free plugin itself makes (docs/webhooks.md
 * records the tiering decision). Every write is one `admin_post_` handler:
 * capability first, then the nonce, then a redirect that carries only a
 * closed notice code -- and, once, the secret of an endpoint just minted or
 * rotated, through a per-user transient the next render reads and deletes.
 * The secret is the HMAC key the receiver verifies with; after that one
 * showing only its last four characters are displayed.
 */
final class WebhooksScreen {

	public const ACTION = 'ops404_dt_webhooks';
	public const NONCE  = 'ops404_dt_webhooks';

	/** Per-user transient holding a just-minted secret for one render. */
	public const REVEAL = 'ops404_data_tables_webhook_reveal';

	/** How many tables the table chooser lists. */
	private const MAX_TABLE_CHOICES = 200;

	private TableRepository $tables;
	private Deliverer $deliverer;

	public function __construct( TableRepository $tables, ?Deliverer $deliverer = null ) {
		$this->tables    = $tables;
		$this->deliverer = $deliverer ?? new Deliverer();
	}

	public function register(): void {
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_WEBHOOKS === $slug ) {
			$this->render();
		}
	}

	/**
	 * The one write handler: capability, nonce, then the operation.
	 */
	public function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		check_admin_referer( self::NONCE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer() ran immediately above.
		$op       = isset( $_POST['webhook_op'] ) ? sanitize_key( wp_unslash( $_POST['webhook_op'] ) ) : '';
		$endpoint = isset( $_POST['webhook_endpoint'] ) ? sanitize_key( wp_unslash( $_POST['webhook_endpoint'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$notice = $this->process( $op, $endpoint );

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- NOT Symfony's redirect(); Menu::page_url() builds an admin URL from a fixed page slug and a closed notice code.
		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_WEBHOOKS, array( 'webhook_notice' => $notice ) ) ) ) {
			exit;
		}
	}

	/**
	 * Runs one operation; answers the closed notice code to show.
	 */
	public function process( string $op, string $endpoint ): string {
		switch ( $op ) {
			case 'add':
				// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle() verified the nonce; process() is also called directly by tests after setting $_POST.
				$url          = isset( $_POST['webhook_url'] ) && is_string( $_POST['webhook_url'] ) ? sanitize_text_field( wp_unslash( $_POST['webhook_url'] ) ) : '';
				$events       = array();
				if ( isset( $_POST['webhook_events'] ) && is_array( $_POST['webhook_events'] ) ) {
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Only strings are unslashed and sanitized below; Endpoints::add() checks the event allowlist.
					foreach ( $_POST['webhook_events'] as $event ) {
						if ( is_string( $event ) ) {
							$events[] = sanitize_text_field( wp_unslash( $event ) );
						}
					}
				}
				$tables = array();
				if ( isset( $_POST['webhook_tables'] ) ) {
					if ( ! is_array( $_POST['webhook_tables'] ) ) {
						return 'add_invalid_table';
					}
					foreach ( wp_unslash( $_POST['webhook_tables'] ) as $value ) {
						$id = is_string( $value ) || is_int( $value ) ? filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) : false;
						if ( false === $id ) {
							return 'add_invalid_table';
						}
						$tables[] = $id;
					}
				}
				$include_rows = isset( $_POST['webhook_include_rows'] ) && '1' === sanitize_key( wp_unslash( $_POST['webhook_include_rows'] ) );
				// phpcs:enable WordPress.Security.NonceVerification.Missing
				$added = Endpoints::add( $url, $events, $tables, $include_rows );
				if ( is_string( $added ) ) {
					return 'add_' . $added;
				}
				$this->reveal( $added['id'], $added['secret'] );

				return 'added';
			case 'rotate':
				$updated = Endpoints::update( $endpoint, array( 'rotate' => true ) );
				if ( null === $updated ) {
					return 'missing';
				}
				$this->reveal( $updated['id'], $updated['secret'] );

				return 'rotated';
			case 'toggle':
				$current = Endpoints::find( $endpoint );

				return null !== $current && null !== Endpoints::update( $endpoint, array( 'active' => ! $current['active'] ) ) ? ( $current['active'] ? 'paused' : 'resumed' ) : 'missing';
			case 'delete':
				return Endpoints::delete( $endpoint ) ? 'deleted' : 'missing';
			case 'test':
				return $this->send_test( $endpoint );
		}

		return 'unknown';
	}

	/**
	 * One signed `ping`, sent now (not queued) so the administrator sees the
	 * receiver's answer; logged like any delivery, never retried.
	 */
	private function send_test( string $endpoint_id ): string {
		$endpoint = Endpoints::find( $endpoint_id );
		if ( null === $endpoint ) {
			return 'missing';
		}
		$id       = bin2hex( random_bytes( 16 ) );
		$delivery = array(
			'id'       => $id,
			'endpoint' => $endpoint['id'],
			'event'    => 'ping',
			'table_id' => 0,
			'attempt'  => 1,
			'body'     => (string) wp_json_encode(
				array(
					'id'         => $id,
					'event'      => 'ping',
					'created_at' => gmdate( 'c' ),
					'site'       => home_url( '/' ),
				),
				JSON_UNESCAPED_SLASHES
			),
		);
		$result   = $this->deliverer->attempt( $delivery );
		DeliveryLog::add(
			array(
				'delivery' => $id,
				'endpoint' => $endpoint['id'],
				'event'    => 'ping',
				'table_id' => 0,
				'attempt'  => 1,
				'outcome'  => $result['outcome'],
				'code'     => $result['code'],
			)
		);

		return 'delivered' === $result['outcome'] ? 'test_delivered' : 'test_failed';
	}

	private function reveal( string $id, string $secret ): void {
		set_transient(
			self::REVEAL . '_' . get_current_user_id(),
			array(
				'id'     => $id,
				'secret' => $secret,
			),
			300
		);
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-webhooks">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Webhooks', '404ops-data-tables' ),
			__( 'Tell other systems when your tables change. Each notification is a signed JSON POST, sent in the background, retried a few times if the receiver is down, and recorded below.', '404ops-data-tables' )
		);
		Menu::page_nav( Menu::SLUG_WEBHOOKS );

		$this->render_notice();
		$this->render_add_form();
		$this->render_endpoints();
		$this->render_log();

		echo '</div>';
	}

	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own redirect target: a closed code mapped to fixed sentences below.
		$code = isset( $_GET['webhook_notice'] ) ? sanitize_key( wp_unslash( $_GET['webhook_notice'] ) ) : '';
		if ( '' === $code ) {
			return;
		}

		$messages = array(
			'added'            => array( 'success', __( 'Webhook added. Copy its secret now: it is shown only this once.', '404ops-data-tables' ) ),
			'rotated'          => array( 'success', __( 'New secret minted. Copy it now and update the receiver: deliveries are signed with it from now on.', '404ops-data-tables' ) ),
			'paused'           => array( 'info', __( 'Webhook paused. Changes are not sent to it until you resume it.', '404ops-data-tables' ) ),
			'resumed'          => array( 'success', __( 'Webhook resumed.', '404ops-data-tables' ) ),
			'deleted'          => array( 'success', __( 'Webhook deleted. Deliveries still queued for it are dropped.', '404ops-data-tables' ) ),
			'test_delivered'   => array( 'success', __( 'Test delivered: the receiver answered with a 2xx status.', '404ops-data-tables' ) ),
			'test_failed'      => array( 'error', __( 'The test was not delivered. The log below shows the status or reason.', '404ops-data-tables' ) ),
			'add_invalid_table' => array( 'error', __( 'Choose valid table IDs for the webhook.', '404ops-data-tables' ) ),
			'add_no_events'    => array( 'error', __( 'Choose at least one kind of change to send.', '404ops-data-tables' ) ),
			'add_too_many'     => array( 'error', __( 'This site already has the most webhooks it allows. Delete one first.', '404ops-data-tables' ) ),
			'add_write_failed' => array( 'error', __( 'The webhook could not be saved.', '404ops-data-tables' ) ),
			'missing'          => array( 'error', __( 'That webhook no longer exists.', '404ops-data-tables' ) ),
			'add_invalid'      => array( 'error', UrlGuard::message( 'invalid' ) ),
			'add_private_host' => array( 'error', UrlGuard::message( 'private_host' ) ),
			'add_unresolvable' => array( 'error', UrlGuard::message( 'unresolvable' ) ),
		);
		$message  = $messages[ $code ] ?? array( 'error', __( 'Nothing was changed.', '404ops-data-tables' ) );

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( $message[0], esc_html( $message[1] ), 'csv-tables-webhook-notice' );

		$key    = self::REVEAL . '_' . get_current_user_id();
		$reveal = get_transient( $key );
		delete_transient( $key );
		if ( is_array( $reveal ) && isset( $reveal['id'], $reveal['secret'] ) && in_array( $code, array( 'added', 'rotated' ), true ) ) {
			printf(
				'<p><label for="ops404-dt-webhook-secret">%1$s</label><br /><input type="text" id="ops404-dt-webhook-secret" class="large-text code" readonly value="%2$s" data-testid="csv-tables-webhook-secret" /></p>',
				esc_html__( 'Signing secret (shown once)', '404ops-data-tables' ),
				esc_attr( (string) $reveal['secret'] )
			);
		}
	}

	private function render_add_form(): void {
		echo '<h2>' . esc_html__( 'Add a webhook', '404ops-data-tables' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-testid="csv-tables-webhook-form">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="webhook_op" value="add" />';

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="ops404-dt-webhook-url">' . esc_html__( 'Receiver URL', '404ops-data-tables' ) . '</label></th><td>';
		echo '<input type="url" id="ops404-dt-webhook-url" name="webhook_url" class="regular-text code" required maxlength="' . esc_attr( (string) UrlGuard::MAX_URL ) . '" placeholder="https://" data-testid="csv-tables-webhook-url" />';
		echo '<p class="description">' . esc_html__( 'Must be a public http or https address. Addresses on this server or a private network are refused.', '404ops-data-tables' ) . '</p></td></tr>';

		$labels = array(
			'rows.changed'         => __( 'Rows added, changed or deleted (front-end editing, agent tools)', '404ops-data-tables' ),
			'table.data_replaced'  => __( 'New data imported, refreshed or synced', '404ops-data-tables' ),
			'table.refresh_failed' => __( 'A refresh or sync failed', '404ops-data-tables' ),
			'table.changed'        => __( 'Any other change (grid edits, column and display settings)', '404ops-data-tables' ),
			'table.deleted'        => __( 'Table deleted', '404ops-data-tables' ),
		);
		echo '<tr><th scope="row">' . esc_html__( 'Send', '404ops-data-tables' ) . '</th><td><fieldset>';
		foreach ( Endpoints::EVENTS as $event ) {
			printf(
				'<label><input type="checkbox" name="webhook_events[]" value="%1$s" checked data-testid="csv-tables-webhook-event" /> %2$s <code>%1$s</code></label><br />',
				esc_attr( $event ),
				esc_html( $labels[ $event ] )
			);
		}
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-webhook-tables">' . esc_html__( 'Tables', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="ops404-dt-webhook-tables" name="webhook_tables[]" multiple size="6" data-testid="csv-tables-webhook-tables">';
		foreach ( $this->tables->all( self::MAX_TABLE_CHOICES ) as $table ) {
			printf( '<option value="%1$d">%2$s</option>', (int) $table->id(), esc_html( $table->name() ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Leave empty for every table, including tables created later.', '404ops-data-tables' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Row values', '404ops-data-tables' ) . '</th><td>';
		echo '<label><input type="checkbox" name="webhook_include_rows" value="1" data-testid="csv-tables-webhook-include-rows" /> ' . esc_html__( 'Include the values of added and changed rows', '404ops-data-tables' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off: notifications carry row ids and counts only. On: added and changed rows are sent as a visitor sees them -- visible columns only, never hidden rows, at most 50 rows -- and never for tables of orders, customers, form entries or private API data.', '404ops-data-tables' ) . '</p></td></tr>';

		echo '</tbody></table>';
		echo '<p><button type="submit" class="button button-primary" data-testid="csv-tables-webhook-add">' . esc_html__( 'Add webhook', '404ops-data-tables' ) . '</button></p>';
		echo '</form>';
	}

	private function render_endpoints(): void {
		$endpoints = Endpoints::all();
		echo '<h2>' . esc_html__( 'Webhooks', '404ops-data-tables' ) . '</h2>';
		if ( array() === $endpoints ) {
			echo '<p data-testid="csv-tables-webhook-none">' . esc_html__( 'No webhooks yet.', '404ops-data-tables' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped" data-testid="csv-tables-webhook-list"><thead><tr>';
		foreach ( array( __( 'Receiver', '404ops-data-tables' ), __( 'Sends', '404ops-data-tables' ), __( 'Tables', '404ops-data-tables' ), __( 'Row values', '404ops-data-tables' ), __( 'Secret', '404ops-data-tables' ), __( 'Status', '404ops-data-tables' ), '' ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $endpoints as $endpoint ) {
			echo '<tr>';
			echo '<td><code>' . esc_html( $endpoint['url'] ) . '</code></td>';
			echo '<td>' . esc_html( implode( ', ', $endpoint['events'] ) ) . '</td>';
			echo '<td>' . esc_html( array() === $endpoint['tables'] ? __( 'All tables', '404ops-data-tables' ) : implode( ', ', array_map( 'strval', $endpoint['tables'] ) ) ) . '</td>';
			echo '<td>' . esc_html( $endpoint['include_rows'] ? __( 'Included', '404ops-data-tables' ) : __( 'Ids and counts only', '404ops-data-tables' ) ) . '</td>';
			echo '<td><code>&hellip;' . esc_html( substr( $endpoint['secret'], -4 ) ) . '</code></td>';
			echo '<td>' . esc_html( $endpoint['active'] ? __( 'Active', '404ops-data-tables' ) : __( 'Paused', '404ops-data-tables' ) ) . '</td>';
			echo '<td>';
			$this->action_button( $endpoint['id'], 'test', __( 'Send test', '404ops-data-tables' ), 'csv-tables-webhook-test' );
			$this->action_button( $endpoint['id'], 'toggle', $endpoint['active'] ? __( 'Pause', '404ops-data-tables' ) : __( 'Resume', '404ops-data-tables' ), 'csv-tables-webhook-toggle' );
			$this->action_button( $endpoint['id'], 'rotate', __( 'New secret', '404ops-data-tables' ), 'csv-tables-webhook-rotate' );
			$this->action_button( $endpoint['id'], 'delete', __( 'Delete', '404ops-data-tables' ), 'csv-tables-webhook-delete' );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private function action_button( string $id, string $op, string $label, string $testid ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="webhook_op" value="' . esc_attr( $op ) . '" />';
		echo '<input type="hidden" name="webhook_endpoint" value="' . esc_attr( $id ) . '" />';
		echo '<button type="submit" class="button button-small" data-testid="' . esc_attr( $testid ) . '" data-endpoint="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</button> ';
		echo '</form>';
	}

	private function render_log(): void {
		$entries = DeliveryLog::recent( 50 );
		echo '<h2>' . esc_html__( 'Recent deliveries', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'One line per attempt: the outcome and the receiver\'s HTTP status or the reason. Payloads and responses are not stored.', '404ops-data-tables' ) . '</p>';
		if ( array() === $entries ) {
			echo '<p data-testid="csv-tables-webhook-log-empty">' . esc_html__( 'Nothing has been sent yet.', '404ops-data-tables' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" data-testid="csv-tables-webhook-log"><thead><tr>';
		foreach ( array( __( 'When (UTC)', '404ops-data-tables' ), __( 'Webhook', '404ops-data-tables' ), __( 'Event', '404ops-data-tables' ), __( 'Table', '404ops-data-tables' ), __( 'Attempt', '404ops-data-tables' ), __( 'Outcome', '404ops-data-tables' ), __( 'Status or reason', '404ops-data-tables' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $entries as $entry ) {
			echo '<tr>';
			foreach ( array( $entry['at'], $entry['endpoint'], $entry['event'], 0 === $entry['table_id'] ? '' : (string) $entry['table_id'], (string) $entry['attempt'], $entry['outcome'], $entry['code'] ) as $cell ) {
				echo '<td>' . esc_html( $cell ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
}
