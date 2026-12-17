<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The dedicated full-view render (dt#8 remainder / P08):
 * `?ops404_dt_detail={table_id}:{row_id}` serves ONE parent row's rich
 * detail -- the child section and anything else the
 * `ops404_data_tables_row_detail` filter composes (Pro's hidden-fields
 * drawer, when present) -- as its own page.
 *
 * THE PERMISSION CLASSES ARE THE INLINE RENDER'S, BY CONSTRUCTION. The body
 * is the SAME filter pipeline the inline drawer bakes, running on the SAME
 * live row read: the child section answers through ChildTables (the child
 * table's own visibility is enforced inside it -- a hidden child column
 * never renders here for exactly the reason it never renders inline), and
 * any other listener answers under its own policy, the same policy it
 * applies on the public table. Nothing is readable on this page that the
 * parent table's own embed does not already show a visitor; the page exists
 * to give the row's detail ROOM, never REACH.
 *
 * THE PAGE IS OPT-IN PER TABLE. It answers only when the table's detail
 * destination is `both` -- the one enum member that promises a page render
 * (DetailDestinations' docblock) -- and only when the table has detail to
 * show: a child link that resolves against live data, or a detail body
 * template (Frontend\DetailTemplate; a template-only table's page is the
 * template alone). A table whose admin never asked for the page, a
 * managed view, a missing table and a missing or re-batched row all answer
 * 404 BEFORE any markup is composed: boundary first, parsing second, the
 * ordering every guarded surface in this plugin follows.
 *
 * NOINDEX, BOTH WAYS. A detail page is per-row boilerplate a search index
 * has no business crawling: `X-Robots-Tag` on the response AND a
 * `<meta name="robots">` in the document (the header governs the URL even
 * when the markup never parses; the meta survives a header-stripping
 * proxy). The response is also `Cache-Control: private, no-store` -- the
 * filter's output is actor-dependent wherever a hidden-fields drawer
 * answers, and a shared-cache hit serving actor A's drawer to visitor B is
 * the exact failure the inline render's own transport avoids.
 *
 * BOUNDED. One table read, one row read (scoped to the table and its live
 * batch, the same scoping ChildTablesController applies), one child stream
 * through the section builder's existing MAX_CHILD_ROWS cap.
 *
 * The internal split -- resolve() (the gates, wp_die on refusal), document()
 * (the whole HTML document as a string), render() (headers + echo + exit) --
 * exists for the test tier: every gate and every byte of the document is
 * assertable in-process, while a real request still answers through one
 * terminal template_redirect call.
 *
 * @since 2.9.0
 */
final class DetailPageController {

	public const QUERY_VAR = 'ops404_dt_detail';

	/** The robots directive, emitted as both a header and a meta tag. */
	public const ROBOTS = 'noindex, nofollow';

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( ?TableRepository $tables = null, ?RowRepository $rows = null ) {
		$this->tables = $tables ?? new TableRepository();
		$this->rows   = $rows ?? new RowRepository();
	}

	public function register(): void {
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_action( 'template_redirect', array( $this, 'maybe_serve' ) );
	}

	/**
	 * Registers the query var the render answers. Registered
	 * query_vars-wide (not behind is_admin()): front-end requests only ever
	 * reach template_redirect, and the var costs nothing on requests that
	 * do not carry it.
	 *
	 * @param array<int,string> $vars Registered query variable names.
	 * @return array<int,string>
	 */
	public function register_query_var( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		if ( 'yes' === get_option( \Ops404DataTables\Database\Schema::LEGACY_NAMES ) ) {
			$vars[] = 'csv_tables_detail';
		}

		return $vars;
	}

	/**
	 * The template_redirect listener: answers ONLY a request carrying the
	 * query var; every other front-end request returns untouched.
	 */
	public function maybe_serve(): void {
		$raw = get_query_var( self::QUERY_VAR );
		if ( '' === $raw && 'yes' === get_option( \Ops404DataTables\Database\Schema::LEGACY_NAMES ) ) {
			$raw = get_query_var( 'csv_tables_detail' );
		}
		if ( ! is_string( $raw ) || '' === $raw ) {
			return;
		}

		$parsed = self::parse( $raw );
		if ( null === $parsed ) {
			$this->refuse_404( __( 'This detail view does not exist.', '404ops-data-tables' ) );
		}

		$resolved = $this->resolve( $parsed['table_id'], $parsed['row_id'] );
		$this->render( $resolved['table'], $resolved['row'] );
	}

	/**
	 * The value grammar: `{table_id}:{row_id}`, both bounded positive
	 * integers. Anything else -- a table id alone, a second colon, a
	 * negative number, trailing garbage -- is malformed, not partial.
	 *
	 * @return array{table_id:int,row_id:int}|null
	 */
	public static function parse( string $raw ): ?array {
		if ( ! preg_match( '/^(\d{1,9}):(\d{1,9})$/', $raw, $m ) ) {
			return null;
		}

		$table_id = absint( $m[1] );
		$row_id   = absint( $m[2] );
		if ( $table_id < 1 || $row_id < 1 ) {
			return null;
		}

		return array(
			'table_id' => $table_id,
			'row_id'   => $row_id,
		);
	}

	/**
	 * The boundary, in order, BEFORE any markup is composed: the table must
	 * exist, must not be a managed view, must have opted into the page
	 * destination, must carry a live child link or a detail body template,
	 * and the row must belong to
	 * THAT table's live batch. Every refusal is a 404 wp_die with its own
	 * sentence -- "does not exist", "no full-view page" and "row gone" are
	 * different repairs, so they are different messages.
	 *
	 * Public for the test tier, which asserts each refusal as a
	 * WPDieException and the success shape as the returned pair; a real
	 * request reaches it only through maybe_serve().
	 *
	 * @return array{table:TableDef,row:array<string,mixed>}
	 */
	public function resolve( int $table_id, int $row_id ): array {
		$table = $this->tables->find( $table_id );
		if ( null === $table ) {
			$this->refuse_404( __( 'This table no longer exists.', '404ops-data-tables' ) );
		}
		if ( ManagedView::applies( $table ) ) {
			$this->refuse_404( __( 'This table is temporarily unavailable.', '404ops-data-tables' ) );
		}
		if ( DetailDestinations::BOTH !== DetailDestinations::destination( $table ) ) {
			// The page destination is the admin's opt-in. A table configured
			// inline-only (or modal-only) has no page render to answer with.
			$this->refuse_404( __( 'This table has no full-view page.', '404ops-data-tables' ) );
		}
		// A live child link OR a detail body template is detail worth a page
		// (the template-only slice); neither is the unchanged refusal.
		if ( null === ChildTables::link( $table, $this->tables ) && ! DetailTemplate::active( $table ) ) {
			$this->refuse_404( __( 'This row has no linked detail to show.', '404ops-data-tables' ) );
		}

		$row = $this->rows->find( $row_id );
		// A hidden row (dt#23 / P12) answers exactly as a missing one: a
		// crafted id must not be an oracle for what the table hides.
		if ( null === $row || (int) $row['table_id'] !== $table->id() || (int) $row['batch_id'] !== $table->active_batch_id() || $table->hidden_rows()->contains( (int) $row['id'] ) ) {
			$this->refuse_404( __( 'This row is no longer in the table.', '404ops-data-tables' ) );
		}

		return array(
			'table' => $table,
			'row'   => $row,
		);
	}

	/**
	 * The response headers, as a map -- declared here, applied in render(),
	 * asserted whole in the test tier. noindex rides BOTH channels: the
	 * header answers for the URL before any markup parses, the meta survives
	 * a proxy that strips response headers.
	 *
	 * @return array<string,string> Header name => value.
	 */
	public static function headers(): array {
		return array(
			'Content-Type'  => 'text/html; charset=utf-8',
			'X-Robots-Tag'  => self::ROBOTS,
			'Cache-Control' => 'private, no-store, max-age=0',
		);
	}

	/**
	 * Composes and SENDS the page, then exits -- a terminal route, not a
	 * filter. The body runs through the SAME row-detail filter the inline
	 * drawer bakes -- inside DetailDestinations::page_render(), whose
	 * context tells the child-section listener to hold back the inline
	 * heading: the page renders the template title as its own `<h1>`
	 * instead, so the heading says the title exactly once.
	 *
	 * @param TableDef            $table The resolved parent table.
	 * @param array<string,mixed> $row   The resolved parent row.
	 */
	private function render( TableDef $table, array $row ): void {
		foreach ( self::headers() as $name => $value ) {
			header( $name . ': ' . $value );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- document() escapes everything it interpolates.
		echo self::document( $table, $row );
		exit;
	}

	/**
	 * The whole HTML document as one string. Public for the test tier only;
	 * a real request reaches it through render(), which has already run
	 * every gate.
	 *
	 * @param TableDef            $table The resolved parent table.
	 * @param array<string,mixed> $row   The resolved parent row.
	 */
	public function document( TableDef $table, array $row ): string {
		$title = DetailTitle::text( $table, $row );
		if ( '' === trim( $title ) ) {
			// No template (or one that substituted to nothing): the table's
			// own name is the honest heading.
			$title = $table->name();
		}

		$detail = DetailDestinations::page_render(
			static function () use ( $table, $row ): string {
				/** @var mixed $filtered Any plugin may return anything from a filter. */
				$filtered = apply_filters( 'ops404_data_tables_row_detail', '', $row, $table );
				return is_string( $filtered ) ? $filtered : '';
			}
		);

		// The kses pass the inline drawer already applies
		// (Renderer::row_markup()), applied to the same markup on its second
		// transport.
		$detail = wp_kses_post( $detail );
		if ( '' === trim( $detail ) ) {
			$detail = '<p class="o4dt-child-empty">' . esc_html__( 'Nothing to show for this row.', '404ops-data-tables' ) . '</p>';
		}

		$head  = '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
		$head .= '<meta name="robots" content="' . esc_attr( self::ROBOTS ) . '">' . "\n";

		$out = '<!DOCTYPE html>' . "\n" . '<html ' . get_language_attributes() . '><head>' . "\n" . '<meta charset="utf-8">' . "\n" . $head;
		// The detail markup is styled by the same stylesheet the embed uses;
		// the inline heading suppression above is why no table script runs
		// here -- there is no drawer left for it to enhance.
		( new Assets() )->register_assets();
		Assets::enqueue_table();
		// The document title rides core's own <title> machinery (themes that
		// support title-tag render exactly one, from wp_head) -- this
		// controller's value answers pre_get_document_title for the duration
		// of the head, so the browser tab says the row's heading and the
		// document never carries two <title> tags. Removed immediately after,
		// because wp_head() is the only consumer this render owns.
		$title_filter = static function () use ( $title ): string {
			return $title;
		};
		add_filter( 'pre_get_document_title', $title_filter );
		ob_start();
		wp_head();
		remove_filter( 'pre_get_document_title', $title_filter );
		$out .= (string) ob_get_clean() . '</head><body><main class="o4dt-detail-page">';
		$out .= '<h1 class="o4dt-detail-page-title">' . esc_html( $title ) . '</h1>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses_post() above is the escape.
		$out .= '<div class="o4dt-detail-page-content">' . $detail . '</div>';
		$out .= '</main>';
		ob_start();
		wp_footer();
		$out .= (string) ob_get_clean() . '</body></html>' . "\n";

		return $out;
	}

	/**
	 * The refusal shape: a 404 wp_die, sent before any output. `wp_die()`
	 * terminates the request in production and throws WPDieException under
	 * the WP test die handler, so this method never returns -- asserted by
	 * the `never` annotation the static analysis (which cannot see through
	 * wp_die's stub) relies on to keep every caller's control flow total.
	 *
	 * @phpstan-return never
	 */
	private function refuse_404( string $message ): void {
		wp_die( esc_html( $message ), '', array( 'response' => 404 ) );
	}
}
