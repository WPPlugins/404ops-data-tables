<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\TableRepository;

defined( 'ABSPATH' ) || exit;

/**
 * `[ops404_dt_table id="12"]` / `[ops404_dt_table slug="price-list"]`.
 *
 * A missing table renders NOTHING for a visitor and an explanation for someone
 * who can act on it. A raw error on a public page is both a support ticket and
 * a small information leak about the site's internals.
 *
 * `missing()` gates on `edit_posts`, not `manage_options`. global-constraints.md's
 * Capability section documents this as its SECOND exception to "manage_options
 * on every admin screen ... never vary it": an Editor is exactly who embeds a
 * table in a post (WordPress's own `edit_posts` capability is what lets a role
 * publish content at all), so an Editor is exactly who needs to see WHY an
 * embed silently vanished -- gating on `manage_options` would hide that
 * explanation from the one role that can act on it (fix the id, pick a
 * different table) without also being able to grant themselves Administrator.
 *
 * @since 0.1.0
 */
final class Shortcode {

	public const LEGACY_TAG = 'data_table';
	public const TAG = 'ops404_dt_table';

	private Renderer $renderer;
	private TableRepository $tables;

	public function __construct( Renderer $renderer, TableRepository $tables ) {
		$this->renderer = $renderer;
		$this->tables   = $tables;
	}

	/**
	 * The exact text a user has to paste into a post to embed this table.
	 *
	 * Built from `self::TAG` rather than written out as a literal wherever it
	 * is displayed: the admin is the only place this string is ever shown, and
	 * a hardcoded `[ops404_dt_table id="…"]` in an admin screen would keep on
	 * rendering happily after a tag rename, handing every user a shortcode
	 * that silently resolves to nothing. One definition, one place to change.
	 *
	 * `id` and not `slug`, of the two forms `render()` accepts: the id is
	 * immutable for the life of the table, whereas a slug is a
	 * human-derived string, and offering both in the UI would only invite the
	 * user to pick one without being told which of them survives a rename.
	 */
	public static function embed_code( int $table_id ): string {
		return '[' . self::TAG . ' id="' . $table_id . '"]';
	}

	public function register(): void {
		add_action( 'init', array( $this, 'add_shortcode' ), 10 );
		foreach ( array( 'the_content', 'widget_text_content', 'widget_block_content', 'render_block_core/shortcode' ) as $hook ) {
			add_filter( $hook, array( $this, 'upgrade_embeds' ), 8 );
		}
	}

	/** Translate saved embeds on upgraded sites without claiming another plugin's tag. */
	public function upgrade_embeds( string $content ): string {
		if ( false === strpos( $content, '[data_table' ) || 'yes' !== get_option( \Ops404DataTables\Database\Schema::LEGACY_NAMES ) ) {
			return $content;
		}
		foreach ( array( self::LEGACY_TAG => self::TAG, EmailVerificationController::LEGACY_TAG => EmailVerificationController::TAG ) as $old => $new ) {
			if ( shortcode_exists( $old ) ) {
				continue;
			}
			$pattern = '/' . get_shortcode_regex( array( $old ) ) . '/s';
			$content = preg_replace_callback( $pattern, static function ( array $match ) use ( $old, $new ): string {
				if ( '[' === $match[1] && ']' === $match[6] ) {
					return $match[0];
				}
				$opening = '[' . $new . $match[3] . $match[4] . ']';
				$paired = str_ends_with( $match[0], '[/' . $old . ']' );
				return $opening . ( $paired ? $match[5] . '[/' . $new . ']' : '' );
			}, $content ) ?? $content;
		}
		return $content;
	}

	public function add_shortcode(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * @param array<string,string>|string $atts
	 */
	public function render( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'   => '0',
				'slug' => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::TAG
		);

		$id = absint( $atts['id'] );

		if ( 0 === $id && '' !== $atts['slug'] ) {
			$table = $this->tables->find_by_slug( sanitize_title( $atts['slug'] ) );
			$id    = null === $table ? 0 : $table->id();
		}

		if ( 0 === $id || null === $this->tables->find( $id ) ) {
			return $this->missing();
		}

		return $this->renderer->render( $id );
	}

	private function missing(): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}

		return '<p class="o4dt-missing">' . esc_html__( 'This data table no longer exists. (Only editors see this message.)', '404ops-data-tables' ) . '</p>';
	}
}
