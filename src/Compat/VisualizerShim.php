<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Compat;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Frontend\Renderer;
use Ops404DataTables\Import\VisualizerImporter;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a page's existing `[visualizer id="N"]` shortcode rendering AFTER
 * Visualizer is deactivated -- for charts that were MIGRATED, and only when
 * the site owner turned this on (dt#28).
 *
 * The `TablePressShim` precedent, with two differences the brief and the
 * shortcode's genericness call for:
 *
 * - OFF BY DEFAULT, behind an explicit toggle on the Visualizer import
 *   screen (`OPTION`, '1'/'0' -- a default-off switch stored as strings, the
 *   estate's update_option() rule). TablePress's `[table]` shim is always on
 *   because "table" content is what TablePress pages ARE; a Visualizer chart
 *   shortcode can sit in content the owner no longer wants rendered, so
 *   taking the tag over is their decision.
 * - It resolves `N` -- Visualizer's own post id -- through the persisted
 *   migration map (`TableRepository::find_by_source( 'visualizer', N )`)
 *   and renders ONLY what that map holds: the migrated chart, when the Pro
 *   add-on created one and it is published (`CHART_FILTER`), else the
 *   migrated table through this plugin's own `Frontend\Renderer`. An id that
 *   was never migrated renders nothing for visitors -- exactly what
 *   Visualizer's own shortcode returns for an unknown id -- and a plain-text
 *   note for editors. Nothing is ever read from Visualizer's storage here.
 *
 * REFUSES TO REGISTER WHILE VISUALIZER IS ACTIVE: `visualizer_is_active()`
 * (its `Visualizer_Plugin` class, or its `VISUALIZER_BASEFILE` constant,
 * both defined only while its plugin file has loaded, i.e. before `init`) --
 * and, like TablePress's shim, it defers to any third plugin that already
 * claims the tag (`shortcode_exists()`). Registration happens at `init`
 * priority 20, after every plugin's own `init` shortcode registrations.
 *
 * SCOPE: only the `id` attribute. Visualizer's `class`, `lazy` and
 * `use_image` attributes are per-embed presentation with nothing in the
 * migration map to carry them from, and are ignored rather than
 * approximated.
 *
 * @since 3.22.0
 */
final class VisualizerShim {

	public const SHORTCODE_TAG = 'visualizer';

	/** The toggle: '1' on, anything else (including absent) off. */
	public const OPTION = 'ops404_data_tables_visualizer_shim';

	/**
	 * Filter: the migrated CHART's markup for a Visualizer id, answered by
	 * the Pro add-on (`VisualizerChartImporter::render_for_shim()`) only for
	 * a chart it created and that is published. Receives `null` and the
	 * Visualizer id; a string answer is rendered instead of the table.
	 */
	public const CHART_FILTER = 'ops404_data_tables_visualizer_shim_chart';

	private Renderer $renderer;
	private TableRepository $tables;

	/**
	 * The "is Visualizer active" question, injectable so tests can answer it
	 * both ways in one process (a stub `Visualizer_Plugin` class, once
	 * declared, would stay declared for every later test). Production always
	 * gets `visualizer_is_active()`.
	 *
	 * @var \Closure():bool
	 */
	private \Closure $visualizer_active;

	public function __construct( Renderer $renderer, TableRepository $tables, ?\Closure $visualizer_active = null ) {
		$this->renderer          = $renderer;
		$this->tables            = $tables;
		$this->visualizer_active = $visualizer_active ?? static function (): bool {
			return self::visualizer_is_active();
		};
	}

	public function register(): void {
		add_action( 'init', array( $this, 'maybe_register' ), 20 );
	}

	/** Whether the owner switched the shim on. */
	public static function is_enabled(): bool {
		return '1' === get_option( self::OPTION, '0' );
	}

	/**
	 * Whether Visualizer's own code is loaded on this request -- the answer
	 * to "is Visualizer handling `[visualizer]` right now", not "does
	 * Visualizer data exist".
	 */
	public static function visualizer_is_active(): bool {
		return class_exists( 'Visualizer_Plugin', false ) || defined( 'VISUALIZER_BASEFILE' );
	}

	/** The `init` callback: see `try_register()`. */
	public function maybe_register(): void {
		$this->try_register();
	}

	/**
	 * Registers the shortcode when, and only when, every condition holds;
	 * answers which one stopped it (for the tests): 'registered',
	 * 'disabled', 'visualizer_active' or 'taken'.
	 */
	public function try_register(): string {
		if ( ! self::is_enabled() ) {
			return 'disabled';
		}

		if ( ( $this->visualizer_active )() ) {
			return 'visualizer_active';
		}

		if ( shortcode_exists( self::SHORTCODE_TAG ) ) {
			return 'taken';
		}

		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render_shortcode' ) );

		return 'registered';
	}

	/**
	 * @param array<string,string>|string $atts
	 */
	public function render_shortcode( $atts ): string {
		$atts = shortcode_atts(
			array( 'id' => '' ),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE_TAG
		);

		// Visualizer's own renderChart() casts the id with (int); only a
		// positive one can name a migrated chart.
		$id = (int) $atts['id'];
		if ( $id < 1 ) {
			return '';
		}

		$table = $this->tables->find_by_source( VisualizerImporter::SOURCE_TYPE, (string) $id );
		if ( null === $table ) {
			return $this->missing();
		}

		$chart = apply_filters( self::CHART_FILTER, null, $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::CHART_FILTER is the literal, properly-prefixed constant 'ops404_data_tables_visualizer_shim_chart' declared above; phpcs cannot resolve a class-constant hook name statically.
		if ( is_string( $chart ) && '' !== $chart ) {
			return $chart;
		}

		return $this->renderer->render( $table->id() );
	}

	/**
	 * Mirrors `TablePressShim::missing()`: nothing for a visitor, a
	 * plain-text explanation for anyone who can act on it.
	 */
	private function missing(): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}

		return '<p class="o4dt-missing">' . esc_html__( 'This Visualizer chart has not been migrated yet. (Only editors see this message.)', '404ops-data-tables' ) . '</p>';
	}
}
