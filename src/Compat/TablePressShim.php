<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Compat;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Frontend\Renderer;
use WP_Block_Type_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a post's existing `[table id="3" /]` shortcode and `tablepress/table`
 * block rendering AFTER TablePress is deactivated, by resolving TablePress's
 * own table id through the persisted migration map
 * (`Data\TableRepository::find_by_source( 'tablepress', $tp_id )`) and
 * rendering through this plugin's OWN `Frontend\Renderer` -- the same
 * renderer `Frontend\Shortcode`/`Frontend\Block` already use for this
 * plugin's native embeds.
 *
 * WHY A SHIM AND NOT REWRITING POST CONTENT: rewriting every post that embeds
 * a table would mean a destructive, hard-to-undo bulk edit across the whole
 * site's content -- and it would have to run again every time the migration
 * map changes (a table imported today, a second one next week). A shim reads
 * the map at RENDER time, so it stays correct automatically and touches no
 * post ever. The trade is that this plugin now owns two shortcode tags
 * ('ops404_dt_table' and, conditionally, 'table') and two block names -- judged
 * the smaller cost.
 *
 * WHY CONDITIONAL ON `class_exists( 'TablePress' )`: the whole point of this
 * plugin's "run both plugins side by side, verify, then deactivate
 * TablePress" workflow (see `Import\TablePressImporter`'s docblock) is that
 * TablePress's OWN shortcode/block keep working, untouched, for as long as
 * TablePress stays active -- this class must never contest that. TablePress
 * defines the `TablePress` class only while its own plugin file has actually
 * loaded, which happens during `plugins_loaded`, strictly before `init`
 * fires -- so by the time `maybe_register()` runs (on `init`), the check is
 * already stable for the whole request. The moment TablePress is
 * deactivated, that class stops being defined and this shim picks up the
 * SAME shortcode tag and block name TablePress used, resolving them through
 * whatever has already been imported.
 *
 * `shortcode_exists()`/`WP_Block_Type_Registry::is_registered()` are checked
 * before registering ours, in case some THIRD plugin -- not TablePress, not
 * this one -- already claims 'table'/'table-info'/'tablepress/table'; this
 * class defers to whatever got there first rather than fighting over a very
 * generic shortcode tag.
 *
 * SCOPE: this shim recognises only the `id` attribute (TablePress's own
 * `[table id="…" /]`/`tablepress/table {"id":"…"}` -- the one every embed
 * needs to resolve which table to show). TablePress's many per-embed render
 * overrides (`column_widths`, `hide_rows`, `show_columns`,
 * `datatables_*` overrides, and the rest of
 * `TablePress_Render::get_default_render_options()`) are shortcode/block
 * ATTRIBUTES a page author could add by hand; they are not part of a
 * table's own stored data, so there is nothing in the migration map to carry
 * them from, and they are silently ignored here rather than approximated.
 * `[table-info]` (TablePress's row/column-count info shortcode) is
 * registered as a no-op rather than left unhandled, so it disappears
 * cleanly instead of printing as raw shortcode text.
 *
 * @since 0.1.0
 */
final class TablePressShim {

	public const SHORTCODE_TAG      = 'table';
	public const SHORTCODE_INFO_TAG = 'table-info';
	public const BLOCK_NAME         = 'tablepress/table';

	private Renderer $renderer;
	private TableRepository $tables;

	public function __construct( Renderer $renderer, TableRepository $tables ) {
		$this->renderer = $renderer;
		$this->tables   = $tables;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'maybe_register' ), 20 );
	}

	public function maybe_register(): void {
		if ( self::tablepress_is_active() ) {
			return;
		}

		if ( ! shortcode_exists( self::SHORTCODE_TAG ) ) {
			add_shortcode( self::SHORTCODE_TAG, array( $this, 'render_shortcode' ) );
		}

		if ( ! shortcode_exists( self::SHORTCODE_INFO_TAG ) ) {
			// A no-op, not left unregistered: an unhandled Shortcode tag
			// prints as raw `[table-info id="3" /]` text on the page, which
			// is worse than quietly disappearing -- TablePress's own info
			// Shortcode has no equivalent here to render instead.
			add_shortcode( self::SHORTCODE_INFO_TAG, '__return_empty_string' );
		}

		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK_NAME ) ) {
			register_block_type(
				self::BLOCK_NAME,
				array(
					'attributes'      => array(
						'id'         => array(
							'type'    => 'string',
							'default' => '',
						),
						'parameters' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
					'render_callback' => array( $this, 'render_block' ),
				)
			);
		}
	}

	/**
	 * Whether the TablePress plugin's own code is currently loaded. See this
	 * class's docblock for why this -- and not, say, checking for its data --
	 * is the right gate: it answers "is TablePress's own shortcode/block
	 * handling this right now", not "does TablePress data exist".
	 */
	public static function tablepress_is_active(): bool {
		return class_exists( 'TablePress' );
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

		return $this->render_for_tablepress_id( (string) $atts['id'] );
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public function render_block( array $attributes ): string {
		return $this->render_for_tablepress_id( isset( $attributes['id'] ) ? (string) $attributes['id'] : '' );
	}

	private function render_for_tablepress_id( string $tp_id ): string {
		// Same sanitization TablePress's own shortcode_table() applies to
		// the id attribute (class-controller-frontend.php), so a stray
		// space or quote in old content resolves exactly as it did before.
		$tp_id = (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', $tp_id );

		if ( '' === $tp_id ) {
			return '';
		}

		$table = $this->tables->find_by_source( 'tablepress', $tp_id );

		if ( null === $table ) {
			return $this->missing();
		}

		return $this->renderer->render( $table->id() );
	}

	/**
	 * Mirrors `Frontend\Shortcode::missing()`: nothing for a visitor, a
	 * plain-text explanation for anyone who can act on it.
	 */
	private function missing(): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}

		return '<p class="o4dt-missing">' . esc_html__( 'This table has not been migrated from TablePress yet. (Only editors see this message.)', '404ops-data-tables' ) . '</p>';
	}
}
