<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\TableRepository;
use WP_Block_Type_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * The `ops404/data-table` block. Its render callback is the SAME `Renderer`
 * the shortcode uses, so there is exactly one rendering path and the two
 * embeds cannot drift apart.
 *
 * `blocks/data-table/index.js` is a local file. No CDN, no remote script.
 *
 * `self::NAME`'s namespace is `ops404`, NOT the plugin's own `404ops`
 * branding (slug `404ops-data-tables`, text domain, Author) -- a deliberate,
 * demonstrated deviation from task-10-brief.md's pinned `'404ops/data-table'`.
 * Verified live in a real block editor, not assumed: `@wordpress/blocks`'
 * CLIENT-SIDE name validation (unlike WP_Block_Type_Registry::register()'s
 * looser server-side PHP regex, `/^[a-z0-9-]+\/[a-z0-9-]+$/`, which allows a
 * leading digit and is why register_block_type() and every PHPUnit test
 * pass regardless) requires a block name to "start with a letter" and
 * silently `console.warn()`s and refuses to register any name that doesn't
 * -- confirmed directly in a live browser console:
 * `wp.blocks.registerBlockType('404ops/data-table', {...})` warns "Block
 * names must ... start with a letter" and `wp.blocks.getBlockType(...)`
 * comes back undefined, while the SAME call with `ops404/data-table` (or
 * `a404ops/...`, or `test404/...`) registers cleanly. As pinned, the block
 * could never be inserted from the editor UI on ANY WordPress site --
 * completely invisible to `BlockTest`/`BootChainTest`, both of which only
 * exercise the server-side registry, exactly the class of defect this task
 * was warned to expect from a page nobody had actually loaded in a browser.
 * This is the SAME constraint this codebase's own PHP namespace already
 * solved the same way (`Ops404DataTables`, never `404DataTables` -- PHP
 * also disallows an identifier starting with a digit) and that every other
 * machine-facing identifier here already follows (`ops404_dt_*` tables,
 * nonces and AJAX actions; `ops404_data_tables_*` options) -- `404ops` is
 * reserved for human/URL-facing identity (the plugin slug, directory,
 * Author, Plugin URI) where no such restriction exists. See
 * task-10-report.md for the full reproduction.
 *
 * `self::EDITOR_SCRIPT_HANDLE` is registered explicitly, with a real
 * dependency list and a version tied to `OPS404_DATA_TABLES_VERSION`,
 * instead of leaning on block.json's `"file:./index.js"` auto-registration
 * (`Assets::HANDLE_CSS`/`HANDLE_JS` already establish this exact pattern for
 * the front end -- explicit handle, explicit deps, explicit version). With
 * no `*.asset.php` next to this file (optional per WordPress core --
 * https://core.trac.wordpress.org/ticket/60460 -- and there is no JS build
 * step here to generate one), the auto-registration path falls back to an
 * EMPTY dependency array and WordPress CORE's own version string as the
 * cache-busting query arg -- confirmed live (`index.js?ver=7.0.2`, the
 * running site's `$wp_version`, unrelated to this plugin's version). That
 * string never changes when this plugin ships an edited `index.js`, so a
 * browser that already cached the old file under the old `?ver=` keeps
 * serving it after an update, silently, until WordPress core itself next
 * changes version -- reproduced directly while verifying this task's own
 * fix (a fresh navigation kept re-running the OLD script from cache; an
 * explicit cache-busted fetch confirmed the server was serving the NEW one
 * the whole time). Explicit registration also removes any doubt about
 * script load order: `wp-blocks`/`wp-element`/`wp-block-editor`/
 * `wp-components`/`wp-i18n` are now REAL declared dependencies, so the
 * editor is guaranteed to have them defined before this script runs, rather
 * than relying on the block editor's own bundle happening to already be
 * enqueued first.
 *
 * `register_block()` is defensive against being asked to register
 * `self::NAME` a second time: `WP_Block_Type_Registry::register()` calls
 * `_doing_it_wrong()` on a duplicate, which `WP_UnitTestCase` treats as a
 * test failure. This never happens on a real request -- `Plugin::$booted`
 * guards `Plugin::boot()` itself -- but several integration tests in this
 * codebase deliberately reset that guard and re-fire `init` to prove wiring
 * through a REAL hook dispatch rather than a hand-built instance (see
 * `BootChainTest` and this class's own test file); without the guard, the
 * second dispatch within the same PHP process fails on the duplicate-
 * registration warning instead of on anything this class actually got wrong.
 *
 * @since 0.1.0
 */
final class Block {

	public const NAME                 = 'ops404/data-table';
	public const EDITOR_SCRIPT_HANDLE = 'ops404-data-table-editor';

	private Renderer $renderer;

	public function __construct( Renderer $renderer ) {
		$this->renderer = $renderer;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'register_block' ), 10 );
		// A real table list is only ever useful INSIDE the block editor, so
		// this is deliberately on enqueue_block_editor_assets, not init --
		// localizing it on every request (including anonymous front-end
		// ones, where init always fires) would run a query nothing on that
		// request could ever use.
		add_action( 'enqueue_block_editor_assets', array( $this, 'localize_editor_data' ), 10 );
	}

	public function register_block(): void {
		if ( WP_Block_Type_Registry::get_instance()->is_registered( self::NAME ) ) {
			return;
		}

		// See this class's own docblock for why this is registered
		// explicitly rather than left to block.json's file-path
		// auto-registration. plugins_url()/OPS404_DATA_TABLES_FILE rather
		// than OPS404_DATA_TABLES_URL directly: Assets::register_assets()
		// already documents (and Menu.php's own asset methods already prove
		// clean against composer stan) that PHPStan cannot resolve
		// OPS404_DATA_TABLES_URL's or _DIR's value -- each is a function
		// call (plugin_dir_url()/plugin_dir_path(), both given __FILE__), not
		// a literal -- and reports "Constant ... not found" wherever
		// referenced directly. OPS404_DATA_TABLES_FILE's value is __FILE__
		// itself, a magic constant PHPStan resolves fine, so recomputing
		// the same path/URL through the same core functions here sidesteps
		// the false positive instead of suppressing it.
		wp_register_script(
			self::EDITOR_SCRIPT_HANDLE,
			plugins_url( 'blocks/data-table/index.js', OPS404_DATA_TABLES_FILE ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			OPS404_DATA_TABLES_VERSION,
			true
		);

		wp_set_script_translations(
			self::EDITOR_SCRIPT_HANDLE,
			'404ops-data-tables',
			plugin_dir_path( OPS404_DATA_TABLES_FILE ) . 'languages'
		);

		// block.json's own "editorScript" is the BARE handle above (no
		// "file:" prefix), which tells register_block_type() to use the
		// script already registered above rather than auto-registering its
		// own -- the same "pre-registered handle" pattern WordPress core's
		// own block.json files use.
		register_block_type(
			plugin_dir_path( OPS404_DATA_TABLES_FILE ) . 'blocks/data-table',
			array( 'render_callback' => array( $this, 'render' ) )
		);
	}

	/**
	 * Gives the editor's `SelectControl` (`blocks/data-table/index.js`) a
	 * real list of tables to choose from via `window.ops404DataTablesBlock.tables`.
	 * Without this, that global is never defined and the picker can only
	 * ever show its own placeholder option -- a live control with no code
	 * path behind it, exactly the "dead control" class
	 * global-constraints.md's "Dead controls are a gate, not a review
	 * finding" section names as a shipping blocker, not a nice-to-have.
	 *
	 * Bounded at `TableRepository::MAX_LIMIT` (200) tables, newest first,
	 * matching the "Unbounded queries" global constraint; a site with more
	 * than that showing the picker an incomplete list is an accepted, tiny
	 * admin-only UX gap for v1, not a data-safety one -- nothing this method
	 * returns is ever written anywhere.
	 */
	public function localize_editor_data(): void {
		if ( ! wp_script_is( self::EDITOR_SCRIPT_HANDLE, 'registered' ) ) {
			return;
		}

		wp_localize_script(
			self::EDITOR_SCRIPT_HANDLE,
			'ops404DataTablesBlock',
			array( 'tables' => self::tables_for_picker() )
		);
	}

	/**
	 * @return array<int,array{id:int,name:string}>
	 */
	private static function tables_for_picker(): array {
		$out = array();

		foreach ( ( new TableRepository() )->all( TableRepository::MAX_LIMIT ) as $table ) {
			$out[] = array(
				'id'   => $table->id(),
				'name' => $table->name(),
			);
		}

		return $out;
	}

	/**
	 * @param array<string,mixed> $attributes
	 */
	public function render( array $attributes ): string {
		$id = isset( $attributes['tableId'] ) ? absint( $attributes['tableId'] ) : 0;

		return 0 === $id ? '' : $this->renderer->render( $id );
	}
}
