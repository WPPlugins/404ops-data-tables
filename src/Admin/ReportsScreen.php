<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Frontend\UsageTracker;

defined( 'ABSPATH' ) || exit;

/**
 * Is anyone actually looking at these tables?
 *
 * `Frontend\UsageTracker` has recorded two integers per table per day since
 * 1.0.0 -- and had no reader. `totals()` and `daily()` existed with tests and
 * no caller outside them, `Menu::SLUG_REPORTS` was reserved and deliberately
 * not registered, and the beacon that fills the table was switched off because
 * shipping a collector with nowhere to look at it is worse than shipping
 * neither. This is the screen that closes that loop.
 *
 * WHY TRACKING IS STILL OPT-IN. `UsageTracker::enabled()` carried an
 * instruction to flip its default on in the change that shipped this screen.
 * I have not, and the reason is the paragraph directly above that instruction,
 * which did not stop being true when the screen arrived: the beacon POSTs to
 * admin-ajax.php on every anonymous view, which boots all of WordPress and
 * performs a write. On a page-cached site that turns each free cached view
 * back into a full uncached bootstrap. Defaulting that on would tax every site
 * with an embedded table, including the majority who will never open this
 * page, and it would falsify the readme's "a cached page costs exactly
 * nothing" -- a real selling point against competitors that phone home.
 *
 * So the switch lives here, next to the thing it fills in, with the cost
 * stated plainly. An owner who wants the numbers opts in; everyone else pays
 * nothing.
 *
 * @since 1.3.0
 */
final class ReportsScreen {

	/** The window every figure on this screen covers. */
	public const DAYS = 30;

	public const ACTION = 'ops404_dt_toggle_usage';
	public const NONCE  = 'ops404_dt_toggle_usage';

	private TableRepository $tables;
	private UsageTracker $usage;

	public function __construct( TableRepository $tables, UsageTracker $usage ) {
		$this->tables = $tables;
		$this->usage  = $usage;
	}

	public function register(): void {
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_toggle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_REPORTS !== $slug ) {
			return;
		}

		$this->render();
	}

	/**
	 * The opt-in switch.
	 *
	 * `admin_post_` rather than an inline form on this screen's own GET,
	 * because it CHANGES something: a state-changing request needs its own
	 * POST, a nonce and a capability check, and it must not be re-triggerable
	 * by a refresh. Redirects back rather than rendering, for the same
	 * reason every other write in this plugin does.
	 */
	public function handle_toggle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		check_admin_referer( self::NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() ran immediately above.
		$on = isset( $_POST['enable'] ) && '1' === sanitize_key( wp_unslash( $_POST['enable'] ) );

		update_option( UsageTracker::OPTION, $on );

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- NOT Symfony's redirect(); Menu::page_url() builds an admin URL from a fixed page slug, and nothing here is caller- or user-supplied.
		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_REPORTS ) ) ) {
			exit;
		}
	}

	private function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-reports">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Reports', '404ops-data-tables' ),
			__( 'Which of your tables people actually look at.', '404ops-data-tables' )
		);

		Menu::page_nav( Menu::SLUG_REPORTS );

		if ( ! UsageTracker::enabled() ) {
			$this->invitation();
			echo '</div>';

			return;
		}

		$this->usage_table();
		$this->switch_off();

		echo '</div>';
	}

	/**
	 * What an owner sees before opting in.
	 *
	 * States the cost as plainly as the benefit. A screen that only sold the
	 * upside would be collecting a performance tax by omission, and the whole
	 * reason this is opt-in is that the tax is real on a cached site.
	 */
	private function invitation(): void {
		echo '<p>' . esc_html__( 'Usage tracking is off, so there is nothing to show yet. Turn it on and this page will fill in as visitors load your tables.', '404ops-data-tables' ) . '</p>';

		echo '<div class="o4o-notice o4o-notice--nudge"><p>';
		echo esc_html__( 'What it costs, honestly: each view of an embedded table sends one small request back to your own site, which means a page your cache would have served for free runs WordPress instead. On a busy, well-cached site that is a real difference. Nothing is sent anywhere but your own database — no cookies, no identifiers, no IP addresses, and nothing leaves your server.', '404ops-data-tables' );
		echo '</p></div>';

		$this->toggle_form( true, __( 'Turn on usage tracking', '404ops-data-tables' ) );
	}

	private function switch_off(): void {
		echo '<p class="description">' . esc_html__( 'These are a “is anyone using this?” signal, not an audited count — a visitor who reloads is counted twice, and nothing here is throttled. Treat them the way you would a hit counter.', '404ops-data-tables' ) . '</p>';

		$this->toggle_form( false, __( 'Turn off usage tracking', '404ops-data-tables' ) );
	}

	private function toggle_form( bool $enable, string $label ): void {
		printf(
			'<form method="post" action="%s" data-testid="csv-tables-usage-toggle">',
			esc_url( admin_url( 'admin-post.php' ) )
		);
		wp_nonce_field( self::NONCE );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION ) );
		printf( '<input type="hidden" name="enable" value="%s" />', $enable ? '1' : '0' );
		submit_button( $label, $enable ? 'primary' : 'secondary', 'submit', false );
		echo '</form>';
	}

	private function usage_table(): void {
		// `all()` defaults to 50 and clamps at MAX_LIMIT; asking for the clamp
		// explicitly means this screen shows every table a site has rather
		// than the first fifty, which on a large site would silently omit the
		// long tail -- exactly the rows worth seeing here.
		$tables = $this->tables->all( TableRepository::MAX_LIMIT );
		$totals = $this->usage->totals_by_table( self::DAYS );

		if ( array() === $tables ) {
			echo '<p>' . esc_html__( 'You have no tables yet.', '404ops-data-tables' ) . '</p>';

			return;
		}

		$rows = array();

		foreach ( $tables as $table ) {
			$t      = $totals[ $table->id() ] ?? array(
				'renders'      => 0,
				'interactions' => 0,
			);
			$rows[] = array(
				'id'           => $table->id(),
				'name'         => $table->name(),
				'renders'      => $t['renders'],
				'interactions' => $t['interactions'],
			);
		}

		// Busiest first, then alphabetically. A table with no views sorts to
		// the bottom, which is where the question "should this still exist?"
		// belongs.
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return array( $b['renders'], $a['name'] ) <=> array( $a['renders'], $b['name'] );
			}
		);

		printf(
			'<h2>%s</h2>',
			esc_html(
				sprintf(
					/* translators: %d: number of days. */
					_n( 'Last %d day', 'Last %d days', self::DAYS, '404ops-data-tables' ),
					self::DAYS
				)
			)
		);

		echo '<table class="widefat striped o4o-table" data-testid="csv-tables-reports-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Table', '404ops-data-tables' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Views', '404ops-data-tables' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Interactions', '404ops-data-tables' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			printf(
				'<tr><td><a href="%s">%s</a></td><td class="o4o-num">%s</td><td class="o4o-num">%s</td></tr>',
				esc_url( Menu::page_url( Menu::SLUG_EDIT, array( 'table' => $row['id'] ) ) ),
				esc_html( $row['name'] ),
				esc_html( number_format_i18n( $row['renders'] ) ),
				esc_html( number_format_i18n( $row['interactions'] ) )
			);
		}

		echo '</tbody></table>';
	}
}
