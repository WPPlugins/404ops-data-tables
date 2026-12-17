<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\TemplateRepository;
use Ops404DataTables\Frontend\Shortcode;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The table editor shell and its tab registry.
 *
 * `tabs()` is filtered so later features attach their own tabs WITHOUT editing
 * this class: `Admin\SourceTab` (T11), `Pro\Admin\FormattingTab` and
 * `ChartTab` (T21), `Pro\Admin\EditingTab` (T22). Each Pro tab is registered
 * only inside `if ( Gate::is_pro() )` in `Plugin::boot()`, so with Pro off the
 * tab genuinely does not exist rather than rendering a locked stub.
 *
 * @since 0.1.0
 */
final class TableEditorScreen {

	public const NONCE = 'ops404_dt_table_save';

	/**
	 * Fires AFTER the editor's form closes, with the table and the current tab
	 * slug: the add-on bridge seam for a tab that needs a form of its OWN
	 * (nested forms are invalid HTML, and a POST to this screen would run
	 * TableEditorSaveHandler). The Pro export tab's PDF font upload -- a
	 * multipart form to admin-post -- renders here. Free installs fire it and
	 * nothing listens.
	 *
	 * @since 3.21.0
	 */
	public const AFTER_FORM_HOOK = 'ops404_data_tables_editor_after_form';

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( TableRepository $tables, RowRepository $rows ) {
		$this->tables = $tables;
		$this->rows   = $rows;
	}

	public function register(): void {
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_EDIT === $slug ) {
			$this->render();
		}
	}

	/**
	 * @return array<string,array{label:string,callback:mixed,pro:bool,standalone?:bool}>
	 */
	public static function tabs( TableDef $table ): array {
		$json_source = in_array( $table->source_type(), array( Sources::JSON, Sources::JSON_URL ), true );
		$tabs        = array(
			'data'    => array(
				'label'    => __( 'Data', '404ops-data-tables' ),
				'callback' => '__return_false',
				'pro'      => false,
			),
			'columns' => array(
				'label'    => __( 'Columns', '404ops-data-tables' ),
				'callback' => '__return_false',
				'pro'      => false,
			),
			'display' => array(
				'label'    => __( 'Display', '404ops-data-tables' ),
				'callback' => '__return_false',
				'pro'      => false,
			),
			'source'  => array(
				'label'      => __( 'Source', '404ops-data-tables' ),
				'callback'   => $json_source ? array( new SourceTab( new SyncLogRepository() ), 'render' ) : '__return_false',
				'pro'        => false,
				'standalone' => $json_source,
			),
		);

		// dt#29: the refresh rules (local edits over the source, source
		// transformations) -- a standalone tab with its own admin-post forms,
		// offered only where a source is re-read at all.
		if ( SourceRulesTab::applies( $table ) ) {
			$tabs[ SourceRulesTab::SLUG ] = array(
				'label'      => __( 'Refresh rules', '404ops-data-tables' ),
				'callback'   => array( new SourceRulesTab(), 'render' ),
				'pro'        => false,
				'standalone' => true,
			);
		}

		/**
		 * Filters the table editor's tabs.
		 *
		 * @param array<string,array{label:string,callback:callable,pro:bool,standalone?:bool}> $tabs  Registered tabs.
		 * @param TableDef                                                     $table The table being edited.
		 */
		/** @var mixed $filtered Any plugin may return anything from a filter. */
		$filtered = apply_filters( 'ops404_data_tables_editor_tabs', $tabs, $table );

		// The @var above is why this reads as live code rather than a dead
		// branch: phpstan-wordpress otherwise infers apply_filters()'s return
		// from $tabs (its own second argument) and calls the is_array() check
		// always true. That inference trusts every registered callback to
		// behave, which a third-party filter on this plugin's OWN hook is not
		// obliged to do. Declaring the real type beats suppressing the result.
		return is_array( $filtered ) ? $filtered : $tabs;
	}

	public static function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view selector, not a mutation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'data';

		return '' === $tab ? 'data' : $tab;
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		$table_id = isset( $_GET['table'] ) ? absint( wp_unslash( $_GET['table'] ) ) : 0;
		$table    = $this->tables->find( $table_id );

		if ( null === $table ) {
			// The not-found branch is a screen a user really lands on -- a
			// stale bookmark, a deleted table, the back button after a
			// delete -- and it was the one screen in this plugin that
			// rendered without the kit's page header, so it read as a bare
			// unstyled sentence against every sibling screen. The sentence
			// itself is unchanged; it now travels as the header's subtitle,
			// which is where the siblings put their one-line explanation.
			// Render::header() escapes both params internally, so neither is
			// pre-escaped here (see the note further down this method).
			echo '<div class="wrap o4o-wrap">';
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
				__( 'Edit Table', '404ops-data-tables' ),
				__( 'That table no longer exists.', '404ops-data-tables' )
			);
			echo '</div>';

			return;
		}

		$tabs = self::tabs( $table );
		$now  = isset( $tabs[ self::current_tab() ] ) ? self::current_tab() : 'data';

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-editor-' . esc_attr( (string) $table->id() ) . '">';
		// Deviation from task-7-brief.md's reference body (documented in
		// task-7-report.md, per BRIEF-AUDIT.md's "Correctness" finding and
		// ImportScreen::render()'s identical note): Ops404\DataTables\Vendor\Ops404\Ui\Render::header()
		// escapes both parameters internally (esc_html() -- see
		// vendor/404ops/ui-kit/src/Render.php), so passing already-escaped
		// strings double-encodes. Harmless for ImportScreen's static ASCII
		// copy; a real, visible bug here, where $table->name() is a
		// user-typed table name -- "Sales & Marketing" would render as
		// "Sales &amp;amp; Marketing".
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header( $table->name(), $table->slug() );

		// The outcome of the save this screen's own POST handler just
		// redirected back from. Without it, `TableEditorSaveHandler`'s
		// `ops404_notice=saved` arrived on a screen that re-renders itself
		// from the freshly saved row and therefore looks identical whether
		// the save worked or did nothing at all. See Admin\Notices.
		Notices::render();

		// The skip reasons after a template apply (dt#17 / P01): the headline
		// counts are the notice's; this is the one-shot detail. Renders
		// nothing unless the redirect carried an apply outcome.
		$templates = new TemplatePanel( new TemplateRepository() );
		$templates->render_receipt( $table );

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $tab ) {
			printf(
				'<a href="%s" class="nav-tab%s" data-testid="csv-tables-tab-%s">%s%s</a>',
				esc_url(
					Menu::page_url(
						Menu::SLUG_EDIT,
						array(
							'table' => $table->id(),
							'tab'   => $slug,
						)
					)
				),
				$slug === $now ? ' nav-tab-active' : '',
				esc_attr( $slug ),
				esc_html( $tab['label'] ),
				$tab['pro'] ? ' <span class="o4o-chip o4o-chip-blue">' . esc_html__( 'Pro', '404ops-data-tables' ) . '</span>' : ''
			);
		}
		echo '</nav>';

		// Query controls are read-only and must not submit the editor's save form.
		if ( 'query' === $now ) {
			( new QueryPreviewTab() )->render( $table );
			echo '</div>';
			return;
		}

		foreach ( $tabs as $slug => $tab ) {
			if ( $slug !== $now || true !== ( $tab['standalone'] ?? false ) || ! is_callable( $tab['callback'] ) ) {
				continue;
			}
			// Select a registered tab by name; the executable callback comes
			// exclusively from that trusted registry entry, never request data.
			// nosemgrep: php.lang.security.injection.tainted-callable.tainted-callable -- Same trusted PHP tab registry as the ordinary tab dispatcher below; the request can only select a registered slug, never supply the callable value. is_callable checks the registered value.
			call_user_func( $tab['callback'], $table );
			echo '</div>';
			return;
		}

		echo '<form method="post" action="' . esc_url(
			Menu::page_url(
				Menu::SLUG_EDIT,
				array(
					'table' => $table->id(),
					'tab'   => $now,
				)
			)
		) . '">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="table" value="' . esc_attr( (string) $table->id() ) . '" />';

		self::identity_fields( $table, array_keys( \Ops404DataTables\Table\Folder::sorted( $this->tables->folder_counts() ) ) );

		if ( 'columns' === $now ) {
			( new ColumnsTab( $this->tables ) )->render( $table );
		} elseif ( 'display' === $now ) {
			( new DisplayTab( $this->tables ) )->render( $table );
		} elseif ( 'data' === $now ) {
			( new DataGridTab( $this->rows ) )->render( $table );
		} elseif ( 'source' === $now ) {
			( new SourceTab( new SyncLogRepository() ) )->render( $table );
		} else {
			$callback = $tabs[ $now ]['callback'];
			if ( is_callable( $callback ) ) {
				// nosemgrep: php.lang.security.injection.tainted-callable.tainted-callable -- $callback's VALUE is never request-controlled: $now (from sanitize_key($_GET['tab'])) only selects an existing key in $tabs, guaranteed by the isset() fallback to 'data' above; $tabs's values come solely from this method's own hardcoded array and apply_filters('ops404_data_tables_editor_tabs', ...), which no request data reaches. is_callable() guards the rest.
				call_user_func( $callback, $table );
			}
		}

		submit_button( esc_html__( 'Save changes', '404ops-data-tables' ), 'primary', 'ops404_dt_save', false, array( 'data-testid' => 'csv-tables-editor-save' ) );
		echo '</form>';

		// AFTER the editor's own form, never inside it: nested forms are
		// invalid HTML, and this one posts to the templates screen -- a POST
		// to THIS screen would run TableEditorSaveHandler, whose nonce check
		// is unconditional. See Admin\TemplatePanel.
		$templates->render_actions( $table );

		do_action( self::AFTER_FORM_HOOK, $table, $now ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::AFTER_FORM_HOOK is the literal, properly-prefixed constant 'ops404_data_tables_editor_after_form' declared above; phpcs cannot resolve a class-constant hook name statically.

		echo '</div>';
	}

	/**
	 * The table's own identity: what it is called, and how to put it on a
	 * page. Two things a customer cannot use this plugin without, neither of
	 * which appeared anywhere in the admin before.
	 *
	 * **Name.** A table's name was write-once: `Importer` took it from the
	 * uploaded filename and `TableActions::handle_duplicate()` appended
	 * "(copy)", and no screen offered a way to change it afterwards. So a
	 * table imported from `export_final_v2 (3).csv` was called that forever,
	 * on the list screen, in this header, and in the front-end `<caption>` a
	 * screen reader announces. `TableRepository` had no write path for it
	 * either -- see `rename()` there, including why the slug deliberately
	 * does not move with it.
	 *
	 * **Shortcode.** `Frontend\Shortcode` has registered `[ops404_dt_table]` since
	 * 1.0.0 and `readme.txt` tells the user to embed with it, but no admin
	 * screen ever showed them the string. Finding it meant reading the
	 * readme, then guessing that the numeric `id` it wants is the one in the
	 * editor's own URL. It is `readonly` rather than disabled: a disabled
	 * input's text cannot be selected, which would defeat the entire point of
	 * showing it.
	 *
	 * Rendered as a `<table class="form-table">`, the same shape `DisplayTab`
	 * already uses and the shape the ui-kit restyles inside `.o4o-wrap`, so
	 * these two fields get the Console field treatment without this screen
	 * inventing a single class name. (A `Render::card()` wrapper was the
	 * other candidate and was dropped: the card's title rail and the
	 * form-table's own `border-top` land against each other as a doubled
	 * rule, and dropping the form-table to avoid that would leave both inputs
	 * styled as stock WordPress controls inside a Console box -- the exact
	 * "reads as two products at once" failure the design language names.)
	 *
	 * The shortcode field is `readonly`, never `disabled`: a disabled input's
	 * text cannot be selected, which would defeat the entire point of showing
	 * it. `class="code"` is WordPress's own admin convention for a field
	 * holding a machine value (core uses it for the permalink base), and the
	 * monospace it brings is the design language's one hard rule being
	 * followed rather than decoration -- this is a literal string a machine
	 * parses. Its label is display face, as it should be.
	 */
	/**
	 * **Folder** (dt#21) sits with the name because it is the same kind of
	 * fact: how the admin finds this table, never what a visitor sees. A
	 * text field with the existing folders as suggestions, so reusing one is
	 * a pick and creating one is just typing; `TableEditorSaveHandler::
	 * save_folder()` applies `Table\Folder`'s bounds.
	 *
	 * @param array<int|string,int|string> $folders Existing folder labels, for the suggestions.
	 */
	private static function identity_fields( TableDef $table, array $folders = array() ): void {
		echo '<table class="form-table" data-testid="csv-tables-identity">';

		echo '<tr><th scope="row"><label for="ops404-dt-table-name">'
			. esc_html__( 'Table name', '404ops-data-tables' )
			. '</label></th><td>'
			. '<input type="text" id="ops404-dt-table-name" name="table_name" class="regular-text"'
			. ' value="' . esc_attr( $table->name() ) . '" required'
			. ' data-testid="csv-tables-table-name" />'
			. '<p class="description">'
			. esc_html__( 'Shown on the tables list and read out to screen readers as the table caption.', '404ops-data-tables' )
			. '</p></td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-table-folder">'
			. esc_html__( 'Folder', '404ops-data-tables' )
			. '</label></th><td>'
			. '<input type="text" id="ops404-dt-table-folder" name="table_folder" class="regular-text" list="ops404-dt-folder-list"'
			. ' maxlength="' . (int) \Ops404DataTables\Table\Folder::MAX_CHARS . '"'
			. ' value="' . esc_attr( $table->folder() ) . '" aria-describedby="ops404-dt-table-folder-help"'
			. ' data-testid="csv-tables-table-folder" />';
		TablesListTable::folder_datalist( $folders );
		echo '<p class="description" id="ops404-dt-table-folder-help">'
			. esc_html__( 'Groups tables on the tables list. Only admins see it. Leave empty for Unfiled.', '404ops-data-tables' )
			. '</p></td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-shortcode">'
			. esc_html__( 'Shortcode', '404ops-data-tables' )
			. '</label></th><td>'
			. '<input type="text" id="ops404-dt-shortcode" class="regular-text code" readonly'
			. ' value="' . esc_attr( Shortcode::embed_code( $table->id() ) ) . '"'
			. ' data-testid="csv-tables-shortcode" />'
			. '<p class="description">'
			. esc_html__( 'Paste this into any post, page, or widget to show the table. In the block editor, insert the Data Table block instead.', '404ops-data-tables' )
			. '</p></td></tr>';

		echo '</table>';
	}
}
