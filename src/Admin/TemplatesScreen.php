<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\StarterTemplates;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\TemplateApplier;
use Ops404DataTables\Support\Nonce;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\FixedLayout;
use Ops404DataTables\Table\PageLength;
use Ops404DataTables\Table\Template;
use Ops404DataTables\Table\TemplateDocument;
use Ops404DataTables\Table\TemplateMapping;
use Ops404DataTables\Table\TemplatePlan;
use Ops404DataTables\Table\TemplateReport;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The "Table templates" screen (`Menu::SLUG_TEMPLATES`): the saved list, the
 * apply PREVIEW and the delete CONFIRMATION -- three read-only views. Every
 * write they lead to is `Admin\TemplateActions`' POST, never a GET.
 *
 * THE TWO-STEP CONFIRM. Applying a template OVERWRITES a table's display
 * settings and each matched column's flags and format, and nothing here is a
 * trash can, so the apply is never one click. Step one (this screen, `view=
 * apply`) is READ-ONLY: it runs `Table\TemplatePlanner` -- the very code the
 * write will run -- and shows the mapping (which template column lands on
 * which of your columns, and by what rule), what will be skipped and why, and
 * which of your columns stay untouched. Step two is a POST carrying a nonce
 * scoped to that (table, template) pair. Delete is the same shape as the
 * table delete: a read-only confirmation reached with a `template_confirm_
 * delete` nonce for that one id, then a POST with its own `template_delete`
 * nonce.
 *
 * The preview needs only the capability, not a nonce: it changes nothing, and
 * the nonce that matters is the one on the POST it leads to. A failed
 * confirm-delete proof falls through to the ordinary list rather than dying,
 * as `TablesListScreen::confirm_delete_request()` does -- an expired link
 * should put the admin back on the list, not in front of a wp_die().
 *
 * DT#29 adds `view=edit` -- the template's settings and structure edited in
 * place (`Table\TemplateEdit`) -- and lists, in the apply preview, the
 * applied units that change more than the look (retyped columns, the date
 * order, added filter sets and saved views; `applied_text()`).
 *
 * SLICE 2 adds two more read-only views -- `view=rename` (the name form) and
 * `view=create` (what the empty table will look like, and its name) -- and,
 * on the list, per-template Export, the import form and the built-in starter
 * templates. Every one of them leads to a `TemplateActions` POST; nothing on
 * this screen writes on a GET.
 *
 * @since 3.14.0
 */
final class TemplatesScreen {

	private TableRepository $tables;
	private TemplateApplier $applier;
	private StarterTemplates $starters;

	public function __construct( TableRepository $tables, TemplateApplier $applier, ?StarterTemplates $starters = null ) {
		$this->tables   = $tables;
		$this->applier  = $applier;
		$this->starters = $starters ?? new StarterTemplates();
	}

	public function register(): void {
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_TEMPLATES === $slug ) {
			$this->render();
		}
	}

	/**
	 * The template id whose deletion the current request asks to confirm, or
	 * 0 for an ordinary view. All three must hold: `view=delete`, a template
	 * named, and a nonce that verifies against the ID-SCOPED
	 * `template_confirm_delete` action for THAT id -- so a confirmation link
	 * obtained for template A cannot be made to offer up B's delete button.
	 */
	public static function confirm_delete_request(): int {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce for this request is verified below via Support\Nonce::verify_row_action(); phpcs cannot see across that call.
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$id    = isset( $_GET['template'] ) ? absint( wp_unslash( $_GET['template'] ) ) : 0;
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'delete' !== $view || 0 === $id ) {
			return 0;
		}

		return Nonce::verify_row_action( 'template_confirm_delete', $id, $nonce ) ? $id : 0;
	}

	/**
	 * The one renderer of a skip reason. A CLOSED map from the codes
	 * `Table\TemplateReport` documents to translated sentences: the code is
	 * looked up, never echoed, so nothing a request or a template carries can
	 * paint text through it.
	 */
	public static function reason_text( string $code ): string {
		$map = array(
			'no_matching_column'     => __( 'No column of this table matches it, so it was ignored.', '404ops-data-tables' ),
			'format_type_mismatch'   => __( 'Its display format was not applied: the two columns are different types.', '404ops-data-tables' ),
			'rules_type_mismatch'    => __( 'Its conditional formatting was not applied: the two columns are different types.', '404ops-data-tables' ),
			'filter_type_mismatch'   => __( 'Its filter style was not applied: the two columns are different types.', '404ops-data-tables' ),
			'group_member_unmatched' => __( 'This column group was not applied: one of its columns has no match in this table.', '404ops-data-tables' ),
			'group_refused'          => __( 'This column group was not applied: this table\'s columns cannot hold it (they are not side by side, or it overlaps another group).', '404ops-data-tables' ),
			'structure_refused'      => __( 'None of the template\'s column groups fit this table, so the table\'s own groups were kept.', '404ops-data-tables' ),
			'subheader_unmatched'    => __( 'Its subtitle was not applied: the column has no match in this table.', '404ops-data-tables' ),
			'merge_unmatched'        => __( 'The merge column was not applied: it has no match in this table, so the current one was kept.', '404ops-data-tables' ),
			'group_by_unmatched'     => __( 'The row-grouping column was not applied: it has no match in this table, so the current one was kept.', '404ops-data-tables' ),
			// dt#29: the named queries a template carries.
			'preset_unmatched'       => __( 'This filter set was not added: a column it filters has no match in this table.', '404ops-data-tables' ),
			'view_unmatched'         => __( 'This saved view was not added: a column it uses has no match in this table.', '404ops-data-tables' ),
			'preset_refused'         => __( 'This filter set was not added: this table\'s columns do not accept its conditions.', '404ops-data-tables' ),
			'view_refused'           => __( 'This saved view was not added: this table\'s columns do not accept its conditions, sort or shown columns.', '404ops-data-tables' ),
			'preset_limit'           => __( 'This filter set was not added: the table already has as many filter sets as it can hold.', '404ops-data-tables' ),
			'view_limit'             => __( 'This saved view was not added: the table already has as many saved views as it can hold.', '404ops-data-tables' ),
			'queries_unvalidated'    => __( 'This named filter was not added: it could not be checked against this table.', '404ops-data-tables' ),
		);

		return $map[ $code ] ?? __( 'This part was not applied.', '404ops-data-tables' );
	}

	/**
	 * The one renderer of the APPLIED units that change more than the look
	 * (dt#29): retyped columns, the date order, and the filter sets and
	 * saved views a template adds. A closed map like `reason_text()`; the
	 * preview lists them so the admin sees each before confirming.
	 */
	public static function applied_text( string $code, string $subject ): string {
		$orders = array(
			'mdy' => __( 'Month/Day/Year (US)', '404ops-data-tables' ),
			'dmy' => __( 'Day/Month/Year', '404ops-data-tables' ),
			'ymd' => __( 'Year-Month-Day (ISO)', '404ops-data-tables' ),
		);

		switch ( $code ) {
			case 'column_retyped':
				/* translators: %s: column name. */
				return sprintf( __( '%s: the column takes the template\'s type.', '404ops-data-tables' ), $subject );
			case 'date_order':
				/* translators: %s: a date order such as "Day/Month/Year". */
				return sprintf( __( 'Dates are read as %s.', '404ops-data-tables' ), $orders[ $subject ] ?? $subject );
			case 'preset':
				/* translators: %s: filter set name. */
				return sprintf( __( 'Filter set "%s" is added (or replaces the one with that name).', '404ops-data-tables' ), $subject );
			case 'view':
				/* translators: %s: saved view name. */
				return sprintf( __( 'Saved view "%s" is added (or replaces the one with that name).', '404ops-data-tables' ), $subject );
		}

		return '';
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view selector; every write is a POST with its own nonce.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-templates">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Table templates', '404ops-data-tables' ),
			__( 'Saved layouts you can apply to other tables: the look and structure, never the data.', '404ops-data-tables' )
		);
		Menu::page_nav( Menu::SLUG_TEMPLATES );
		Notices::render();

		$confirm_id = self::confirm_delete_request();
		$confirming = 0 === $confirm_id ? null : $this->applier->templates()->find( $confirm_id );

		if ( null !== $confirming ) {
			$this->render_delete_confirmation( $confirming );
		} elseif ( 'apply' === $view ) {
			$this->render_apply();
		} elseif ( 'rename' === $view || 'create' === $view ) {
			$this->render_template_form( $view );
		} elseif ( 'edit' === $view ) {
			$this->render_edit();
		} else {
			$this->render_list();
		}

		echo '</div>';
	}

	private function render_list(): void {
		$templates = $this->applier->templates()->all();

		$this->render_import_receipt();

		echo '<p class="description">' . esc_html__( 'Save a template from a table\'s editor ("Save as template", below its tabs). Apply it from the same place, pick it when you add a table, or start an empty table from it here.', '404ops-data-tables' ) . '</p>';

		if ( array() === $templates ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::empty_state(
				__( 'No templates yet', '404ops-data-tables' ),
				__( 'Open a table you have styled and use "Save as template" under its tabs, add a starter template below, or import a template file.', '404ops-data-tables' ),
				'csv-tables-templates-empty'
			);
		} else {
			echo '<table class="o4o-table widefat" data-testid="csv-tables-templates-list"><thead><tr>';
			foreach ( array( __( 'Name', '404ops-data-tables' ), __( 'Columns', '404ops-data-tables' ), __( 'Saved', '404ops-data-tables' ), __( 'Actions', '404ops-data-tables' ) ) as $heading ) {
				echo '<th scope="col">' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';

			foreach ( $templates as $template ) {
				$id = (string) $template->id();
				echo '<tr>';
				echo '<td>' . esc_html( $template->name() ) . '</td>';
				echo '<td class="o4o-num">' . esc_html( number_format_i18n( $template->column_count() ) ) . '</td>';
				echo '<td>' . esc_html( '' === $template->created_at() ? '—' : $template->created_at() ) . '</td>';
				echo '<td class="o4o-actions">';
				echo '<a href="' . esc_url( self::view_url( 'create', $template ) ) . '" data-testid="csv-tables-template-create-' . esc_attr( $id ) . '">' . esc_html__( 'New table', '404ops-data-tables' ) . '</a> · ';
				echo '<a href="' . esc_url( self::view_url( 'edit', $template ) ) . '" data-testid="csv-tables-template-edit-' . esc_attr( $id ) . '">' . esc_html__( 'Edit', '404ops-data-tables' ) . '</a> · ';
				echo '<a href="' . esc_url( self::view_url( 'rename', $template ) ) . '" data-testid="csv-tables-template-rename-' . esc_attr( $id ) . '">' . esc_html__( 'Rename', '404ops-data-tables' ) . '</a> · ';
				echo '<a href="' . esc_url( self::delete_url( $template ) ) . '" data-testid="csv-tables-template-delete-' . esc_attr( $id ) . '">' . esc_html__( 'Delete', '404ops-data-tables' ) . '</a> ';
				// Export is a POST button, not a link: a GET answering a file
				// would carry its nonce into logs and history (TemplateActions).
				echo '<form method="post" action="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" class="o4dt-inline-form" data-testid="csv-tables-template-export-form-' . esc_attr( $id ) . '">';
				wp_nonce_field( Nonce::row_action( 'template_export', $template->id() ), '_wpnonce', false );
				echo '<input type="hidden" name="' . esc_attr( TemplateActions::FIELD ) . '" value="export" />';
				echo '<input type="hidden" name="template" value="' . esc_attr( $id ) . '" />';
				// One fixed testid for the button (the audit matches it literally);
				// the row's form carries the per-template one.
				echo '<button type="submit" class="button-link" data-testid="csv-tables-template-export">' . esc_html__( 'Export', '404ops-data-tables' ) . '</button>';
				echo '</form>';
				echo '</td>';
				echo '</tr>';
			}

			echo '</tbody></table>';
		}

		$this->render_import_form();
		$this->render_starters( $templates );
	}

	/**
	 * The one-shot import receipt: under what name the template was stored
	 * (and whether it was suffixed), and what the file carried that was
	 * dropped or corrected. Only on the two import notices; nothing when the
	 * file was clean and the name free.
	 */
	private function render_import_receipt(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only render of this plugin's own PRG outcome code; looked up in a fixed list, never echoed.
		$code = isset( $_GET[ Notices::ARG ] ) ? sanitize_key( wp_unslash( $_GET[ Notices::ARG ] ) ) : '';

		if ( ! in_array( $code, array( 'template_imported', 'template_starter_added' ), true ) ) {
			return;
		}

		$receipt = TemplateActions::take_import_receipt();

		if ( null === $receipt || ( ! $receipt['renamed'] && 0 === $receipt['dropped_count'] && 0 === $receipt['adjusted_count'] ) ) {
			return;
		}

		$html = '';
		if ( $receipt['renamed'] ) {
			$html .= '<p>' . esc_html(
				sprintf(
					/* translators: %s: the name the template was saved under. */
					__( 'A template with that name already existed, so this one was saved as "%s".', '404ops-data-tables' ),
					$receipt['name']
				)
			) . '</p>';
		}

		foreach ( array(
			'dropped'  => array( 'dropped_count', __( 'Left out — a template never carries these (hidden rows, publishing settings, cell styles, row data, or keys this version does not know):', '404ops-data-tables' ) ),
			'adjusted' => array( 'adjusted_count', __( 'Corrected — these values were not valid for a template and were reset or trimmed, exactly as they would be for one saved here:', '404ops-data-tables' ) ),
		) as $list => $meta ) {
			if ( 0 === $receipt[ $meta[0] ] ) {
				continue;
			}
			$html .= '<p>' . esc_html( $meta[1] ) . '</p><ul>';
			foreach ( $receipt[ $list ] as $path ) {
				$html .= '<li><code>' . esc_html( $path ) . '</code></li>';
			}
			$more = $receipt[ $meta[0] ] - count( $receipt[ $list ] );
			if ( $more > 0 ) {
				$html .= '<li>' . esc_html(
					sprintf(
						/* translators: %s: number of further entries not listed. */
						__( '…and %s more.', '404ops-data-tables' ),
						number_format_i18n( $more )
					)
				) . '</li>';
			}
			$html .= '</ul>';
		}

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'info', $html, 'csv-tables-template-import-receipt' );
	}

	private function render_import_form(): void {
		echo '<h2>' . esc_html__( 'Import a template', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %d: the largest file accepted, in kilobytes. */
				__( 'A .json file exported from 404ops Data Tables on this or another site, at most %d KB. It is checked exactly like a template saved here: anything a template cannot hold is left out, and you are told what.', '404ops-data-tables' ),
				(int) ( TemplateDocument::MAX_BYTES / 1024 )
			)
		) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" data-testid="csv-tables-template-import-form">';
		wp_nonce_field( TemplateActions::IMPORT_NONCE );
		echo '<input type="hidden" name="' . esc_attr( TemplateActions::FIELD ) . '" value="import" />';
		echo '<p><label for="ops404-dt-template-file">' . esc_html__( 'Template file', '404ops-data-tables' ) . '</label><br />';
		echo '<input type="file" id="ops404-dt-template-file" name="' . esc_attr( TemplateUpload::FIELD ) . '" accept=".json,application/json" required data-testid="csv-tables-template-import-file" /></p>';
		submit_button( esc_html__( 'Import template', '404ops-data-tables' ), 'secondary', 'ops404_dt_template_import', false, array( 'data-testid' => 'csv-tables-template-import' ) );
		echo '</form>';
	}

	/**
	 * The built-in starters. Each "Add to my templates" is its own POST with
	 * a nonce scoped to that starter's slug; nothing is added until it is
	 * pressed. A starter whose name a saved template already uses is marked,
	 * and adding it again stores a suffixed copy.
	 *
	 * @param list<Template> $templates The saved templates.
	 */
	private function render_starters( array $templates ): void {
		$starters = $this->starters->all();

		if ( array() === $starters ) {
			return;
		}

		$names = array();
		foreach ( $templates as $template ) {
			$names[ mb_strtolower( $template->name() ) ] = true;
		}

		echo '<h2>' . esc_html__( 'Starter templates', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Ready-made looks that ship with the plugin. Add one to your templates, then start a new table from it or apply it to a table you have.', '404ops-data-tables' ) . '</p>';
		echo '<table class="o4o-table widefat" data-testid="csv-tables-template-starters"><thead><tr>';
		foreach ( array( __( 'Starter', '404ops-data-tables' ), __( 'Columns', '404ops-data-tables' ), __( 'Actions', '404ops-data-tables' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $starters as $starter ) {
			$labels = array();
			foreach ( $starter['template']->columns() as $index => $column ) {
				$labels[] = $starter['template']->column_label( $index );
			}

			echo '<tr>';
			echo '<td><strong>' . esc_html( $starter['name'] ) . '</strong><br /><span class="o4o-muted">' . esc_html( $starter['description'] ) . '</span></td>';
			echo '<td>' . esc_html( implode( ', ', $labels ) ) . '</td>';
			echo '<td>';
			echo '<form method="post" action="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '">';
			wp_nonce_field( Nonce::named_action( 'template_starter', $starter['slug'] ), '_wpnonce', false );
			echo '<input type="hidden" name="' . esc_attr( TemplateActions::FIELD ) . '" value="starter" />';
			echo '<input type="hidden" name="' . esc_attr( TemplateActions::STARTER_FIELD ) . '" value="' . esc_attr( $starter['slug'] ) . '" />';
			echo '<button type="submit" class="o4o-btn" data-testid="csv-tables-template-starter-' . esc_attr( $starter['slug'] ) . '">' . esc_html__( 'Add to my templates', '404ops-data-tables' ) . '</button>';
			if ( isset( $names[ mb_strtolower( $starter['name'] ) ] ) ) {
				echo ' <span class="o4o-muted">' . esc_html__( '(already in your templates — adding it again keeps a numbered copy)', '404ops-data-tables' ) . '</span>';
			}
			echo '</form></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * The read-only link into `view=rename` or `view=create` for one
	 * template. Capability only, like the apply preview: the nonce that
	 * matters is on the POST each view leads to.
	 */
	private static function view_url( string $view, Template $template ): string {
		return Menu::page_url(
			Menu::SLUG_TEMPLATES,
			array(
				'view'     => $view,
				'template' => $template->id(),
			)
		);
	}

	/**
	 * `view=rename` (the new name) or `view=create` (the columns the empty
	 * table will get, and its name). Both read-only; the form posts to
	 * `TemplateActions` with a nonce scoped to this template.
	 */
	private function render_template_form( string $view ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view selector; the POST it leads to carries its own nonce.
		$id       = isset( $_GET['template'] ) ? absint( wp_unslash( $_GET['template'] ) ) : 0;
		$template = $this->applier->templates()->find( $id );

		if ( null === $template ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', '<p>' . esc_html__( 'That template no longer exists.', '404ops-data-tables' ) . '</p>', 'csv-tables-template-form-missing' );
			$this->render_list();

			return;
		}

		$makes_table = 'create' === $view;

		echo '<h2>' . esc_html(
			sprintf(
				/* translators: %s: template name. */
				$makes_table ? __( 'New table from "%s"', '404ops-data-tables' ) : __( 'Rename "%s"', '404ops-data-tables' ),
				$template->name()
			)
		) . '</h2>';

		if ( $makes_table ) {
			echo '<p class="description">' . esc_html__( 'Creates an empty table with these columns and the template\'s look already applied. It has no rows until you add them on its Data tab.', '404ops-data-tables' ) . '</p>';
			echo '<ol data-testid="csv-tables-template-create-columns">';
			$count = $template->column_count();
			for ( $ordinal = 0; $ordinal < $count; $ordinal++ ) {
				$label = $template->column_label( $ordinal );
				echo '<li>' . esc_html( '' === $label ? __( '(no name)', '404ops-data-tables' ) : $label ) . ' <span class="o4o-muted">(' . esc_html( ColumnType::label( $template->column_type( $ordinal ) ) ) . ')</span></li>';
			}
			echo '</ol>';
		}

		$field = $makes_table ? 'table_name' : 'template_name';
		$max   = $makes_table ? TemplateApplier::MAX_TABLE_NAME_CHARS : Template::MAX_NAME_CHARS;

		echo '<form method="post" action="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" data-testid="csv-tables-template-' . esc_attr( $view ) . '-form">';
		wp_nonce_field( Nonce::row_action( $makes_table ? 'template_create' : 'template_rename', $template->id() ) );
		echo '<input type="hidden" name="' . esc_attr( TemplateActions::FIELD ) . '" value="' . esc_attr( $view ) . '" />';
		echo '<input type="hidden" name="template" value="' . esc_attr( (string) $template->id() ) . '" />';
		echo '<p><label for="ops404-dt-template-' . esc_attr( $view ) . '-name">' . esc_html( $makes_table ? __( 'Table name', '404ops-data-tables' ) : __( 'Template name', '404ops-data-tables' ) ) . '</label><br />';
		echo '<input type="text" id="ops404-dt-template-' . esc_attr( $view ) . '-name" name="' . esc_attr( $field ) . '" class="regular-text" maxlength="' . esc_attr( (string) $max ) . '" value="' . esc_attr( $template->name() ) . '" required data-testid="csv-tables-template-' . esc_attr( $view ) . '-name" /></p>';
		echo '<p class="o4o-actions">';
		submit_button( $makes_table ? esc_html__( 'Create table', '404ops-data-tables' ) : esc_html__( 'Rename template', '404ops-data-tables' ), 'primary', 'ops404_dt_template_' . $view . '_go', false, array( 'data-testid' => 'csv-tables-template-' . $view . '-go' ) );
		echo ' <a class="o4o-btn" href="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" data-testid="csv-tables-template-' . esc_attr( $view ) . '-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</a>';
		echo '</p></form>';
	}

	/**
	 * `view=edit` (dt#29): the template's settings and structure, edited in
	 * place. Read-only render; the POST goes to `TemplateActions::run_edit()`
	 * with a nonce scoped to this template, and `Table\TemplateEdit` turns
	 * it into the next template through the one normalizer
	 * (`Template::from_array()`).
	 */
	private function render_edit(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view selector; the POST it leads to carries its own nonce.
		$id       = isset( $_GET['template'] ) ? absint( wp_unslash( $_GET['template'] ) ) : 0;
		$template = $this->applier->templates()->find( $id );

		if ( null === $template ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', '<p>' . esc_html__( 'That template no longer exists.', '404ops-data-tables' ) . '</p>', 'csv-tables-template-form-missing' );
			$this->render_list();

			return;
		}

		$s      = $template->settings();
		$fixed  = FixedLayout::from_array( $s['fixed_layout'] ?? null );
		$count  = $template->column_count();
		$labels = array();
		for ( $ordinal = 0; $ordinal < $count; $ordinal++ ) {
			$labels[ $ordinal ] = $template->column_label( $ordinal );
		}

		echo '<h2>' . esc_html(
			sprintf(
				/* translators: %s: template name. */
				__( 'Edit "%s"', '404ops-data-tables' ),
				$template->name()
			)
		) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Changes here change the saved template only. Tables it was applied to keep what they got until you apply it again.', '404ops-data-tables' ) . '</p>';

		echo '<form method="post" action="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" data-testid="csv-tables-template-edit-form">';
		wp_nonce_field( Nonce::row_action( 'template_edit', $template->id() ) );
		echo '<input type="hidden" name="' . esc_attr( TemplateActions::FIELD ) . '" value="edit" />';
		echo '<input type="hidden" name="template" value="' . esc_attr( (string) $template->id() ) . '" />';

		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="ops404-dt-tpl-name">' . esc_html__( 'Template name', '404ops-data-tables' ) . '</label></th><td>';
		echo '<input type="text" id="ops404-dt-tpl-name" name="tpl[name]" class="regular-text" maxlength="' . esc_attr( (string) Template::MAX_NAME_CHARS ) . '" value="' . esc_attr( $template->name() ) . '" required data-testid="csv-tables-template-edit-name" /></td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-tpl-preset">' . esc_html__( 'Style preset', '404ops-data-tables' ) . '</label></th><td><select id="ops404-dt-tpl-preset" name="tpl[settings][preset]">';
		foreach ( Template::PRESETS as $preset ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $preset ), selected( $preset, (string) $s['preset'], false ), esc_html( ucfirst( $preset ) ) );
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-tpl-accent">' . esc_html__( 'Accent colour', '404ops-data-tables' ) . '</label></th><td>';
		echo '<input type="text" id="ops404-dt-tpl-accent" name="tpl[settings][accent]" class="small-text" maxlength="7" value="' . esc_attr( (string) $s['accent'] ) . '" placeholder="#2271b1" /></td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-tpl-page-size">' . esc_html__( 'Rows per page', '404ops-data-tables' ) . '</label></th><td><select id="ops404-dt-tpl-page-size" name="tpl[settings][page_size]">';
		$sizes = PageLength::SIZES;
		if ( ! in_array( (int) $s['page_size'], $sizes, true ) ) {
			$sizes[] = (int) $s['page_size'];
		}
		foreach ( $sizes as $size ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', absint( $size ), selected( $size, (int) $s['page_size'], false ), 0 === $size ? esc_html__( 'All rows', '404ops-data-tables' ) : esc_html( number_format_i18n( $size ) ) );
		}
		echo '</select> ';
		echo '<label><input type="checkbox" name="tpl[settings][page_length_choices]" value="1"' . checked( ! empty( $s['page_length_choices'] ), true, false ) . ' data-testid="csv-tables-template-edit-page-length" /> ' . esc_html__( 'Let visitors change the rows per page', '404ops-data-tables' ) . '</label>';
		echo '<p><label for="ops404-dt-tpl-page-length-sizes">' . esc_html__( 'Sizes visitors can choose', '404ops-data-tables' ) . '</label> <input type="text" id="ops404-dt-tpl-page-length-sizes" name="tpl[settings][page_length_sizes]" class="regular-text" maxlength="120" value="' . esc_attr( implode( ', ', array_map( 'strval', PageLength::sizes( $s['page_length_sizes'] ?? array() ) ) ) ) . '" data-testid="csv-tables-template-edit-page-length-sizes" aria-describedby="ops404-dt-tpl-page-length-sizes-help" /></p>';
		echo '<p class="description" id="ops404-dt-tpl-page-length-sizes-help">' . esc_html__( 'Comma-separated whole numbers; 0 means every row. Leave empty for the standard sizes (10, 25, 50, 100).', '404ops-data-tables' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Responsive mode', '404ops-data-tables' ) . '</th><td>';
		foreach ( array(
			'scroll'   => __( 'Horizontal scroll', '404ops-data-tables' ),
			'collapse' => __( 'Collapse to rows', '404ops-data-tables' ),
			'priority' => __( 'Priority columns', '404ops-data-tables' ),
		) as $mode => $label ) {
			echo '<label><input type="radio" name="tpl[settings][responsive]" value="' . esc_attr( $mode ) . '"' . checked( $mode, (string) $s['responsive'], false ) . ' /> ' . esc_html( $label ) . '</label><br />';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Search and filtering', '404ops-data-tables' ) . '</th><td>';
		foreach ( array(
			'global_search'  => __( 'Search box', '404ops-data-tables' ),
			'fuzzy_search'   => __( 'Forgiving (fuzzy) search', '404ops-data-tables' ),
			'filter_builder' => __( 'Combined-conditions filter builder', '404ops-data-tables' ),
		) as $flag => $label ) {
			echo '<label><input type="checkbox" name="tpl[settings][' . esc_attr( $flag ) . ']" value="1"' . checked( ! empty( $s[ $flag ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Visitor export buttons', '404ops-data-tables' ) . '</th><td>';
		foreach ( array(
			'csv'   => __( 'CSV', '404ops-data-tables' ),
			'copy'  => __( 'Copy', '404ops-data-tables' ),
			'print' => __( 'Print', '404ops-data-tables' ),
		) as $key => $label ) {
			echo '<label><input type="checkbox" name="tpl[settings][exports][' . esc_attr( $key ) . ']" value="1"' . checked( ! empty( $s['exports'][ $key ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label> ';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Footer row', '404ops-data-tables' ) . '</th><td>';
		echo '<label>' . esc_html__( 'Footer label', '404ops-data-tables' ) . ' <input type="text" name="tpl[settings][footer][label]" class="regular-text" value="' . esc_attr( (string) ( $s['footer']['label'] ?? '' ) ) . '" /></label><br />';
		echo '<label><input type="checkbox" name="tpl[settings][footer][sums]" value="1"' . checked( ! empty( $s['footer']['sums'] ), true, false ) . ' /> ' . esc_html__( 'Show sums under number and currency columns', '404ops-data-tables' ) . '</label></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Fixed header and columns', '404ops-data-tables' ) . '</th><td>';
		echo '<label><input type="checkbox" name="tpl[settings][fixed_layout][header]" value="1"' . checked( $fixed->header(), true, false ) . ' data-testid="csv-tables-template-edit-fixed-header" /> ' . esc_html__( 'Keep the header row in view while the table scrolls', '404ops-data-tables' ) . '</label><br />';
		echo '<label>' . esc_html__( 'Pinned left columns', '404ops-data-tables' ) . ' <select name="tpl[settings][fixed_layout][cols]">';
		for ( $pinned = 0; $pinned <= FixedLayout::MAX_COLS; $pinned++ ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', absint( $pinned ), selected( $pinned, $fixed->cols(), false ), 0 === $pinned ? esc_html__( 'None', '404ops-data-tables' ) : esc_html( (string) $pinned ) );
		}
		echo '</select></label><br />';
		printf(
			'<label>%1$s <input type="number" name="tpl[settings][fixed_layout][max_height]" value="%2$d" min="%3$d" max="%4$d" step="10" class="small-text" /></label>',
			esc_html__( 'Scroll box height (pixels)', '404ops-data-tables' ),
			absint( $fixed->max_height() ),
			absint( FixedLayout::MIN_HEIGHT ),
			absint( FixedLayout::MAX_HEIGHT )
		);
		echo '<br /><label><input type="checkbox" name="tpl[settings][fixed_layout][page_header]" value="1"' . checked( $fixed->page_header(), true, false ) . ' /> ' . esc_html__( 'Keep the header in view while the page scrolls', '404ops-data-tables' ) . '</label><br />';
		printf(
			'<label>%1$s <input type="number" name="tpl[settings][fixed_layout][page_offset]" value="%2$d" min="0" max="%3$d" step="1" class="small-text" /></label><br />',
			esc_html__( 'Page header offset (pixels)', '404ops-data-tables' ),
			absint( $fixed->page_offset() ),
			absint( FixedLayout::MAX_PAGE_OFFSET )
		);
		echo '<label>' . esc_html__( 'Pinned right columns', '404ops-data-tables' ) . ' <select name="tpl[settings][fixed_layout][end_cols]">';
		for ( $pinned = 0; $pinned <= FixedLayout::MAX_END_COLS; $pinned++ ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', absint( $pinned ), selected( $pinned, $fixed->end_cols(), false ), 0 === $pinned ? esc_html__( 'None', '404ops-data-tables' ) : esc_html( (string) $pinned ) );
		}
		echo '</select></label><br />';
		echo '<label><input type="checkbox" name="tpl[settings][fixed_layout][footer]" value="1"' . checked( $fixed->footer(), true, false ) . ' /> ' . esc_html__( 'Keep the footer row in view', '404ops-data-tables' ) . '</label>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-tpl-date-order">' . esc_html__( 'Date order', '404ops-data-tables' ) . '</label></th><td><select id="ops404-dt-tpl-date-order" name="tpl[settings][date_order]" data-testid="csv-tables-template-edit-date-order">';
		foreach ( array(
			''    => __( 'Leave each table\'s own', '404ops-data-tables' ),
			'mdy' => __( 'Month/Day/Year (US)', '404ops-data-tables' ),
			'dmy' => __( 'Day/Month/Year', '404ops-data-tables' ),
			'ymd' => __( 'Year-Month-Day (ISO)', '404ops-data-tables' ),
		) as $order => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $order ), selected( $order, (string) $s['date_order'], false ), esc_html( $label ) );
		}
		echo '</select><p class="description">' . esc_html__( 'How ambiguous dates like 3/4/24 are read. Setting it changes what a date means on the tables you apply this to, so the apply preview lists it.', '404ops-data-tables' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Column types', '404ops-data-tables' ) . '</th><td><label><input type="checkbox" name="tpl[settings][retype_columns]" value="1"' . checked( ! empty( $s['retype_columns'] ), true, false ) . ' data-testid="csv-tables-template-edit-retype" /> ' . esc_html__( 'Change matched columns to the type set below', '404ops-data-tables' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off: a template never changes a column\'s type, and formats or rules for a different type are skipped. On: a matched column takes the type below, which changes how its values sort, filter and add up.', '404ops-data-tables' ) . '</p></td></tr>';

		foreach ( array(
			'merge_rows' => __( 'Merge repeated values in', '404ops-data-tables' ),
			'group_by'   => __( 'Group rows by', '404ops-data-tables' ),
		) as $key => $label ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><select name="tpl[settings][' . esc_attr( $key ) . ']" aria-label="' . esc_attr( $label ) . '">';
			echo '<option value="">' . esc_html__( 'None', '404ops-data-tables' ) . '</option>';
			foreach ( $labels as $ordinal => $column_label ) {
				printf( '<option value="%1$d"%2$s>%3$s</option>', absint( $ordinal ), selected( is_int( $s[ $key ] ) && $s[ $key ] === $ordinal, true, false ), esc_html( $column_label ) );
			}
			echo '</select></td></tr>';
		}
		echo '</table>';

		$this->render_edit_columns( $template, $s );
		$this->render_edit_lists( $s, $labels );

		echo '<p class="o4o-actions">';
		submit_button( esc_html__( 'Save template', '404ops-data-tables' ), 'primary', 'ops404_dt_template_edit_go', false, array( 'data-testid' => 'csv-tables-template-edit-go' ) );
		echo ' <a class="o4o-btn" href="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" data-testid="csv-tables-template-edit-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</a>';
		echo '</p></form>';
	}

	/**
	 * The per-column rows of the edit form, plus the one "add a column" row.
	 *
	 * @param array<string,mixed> $s The template's settings.
	 */
	private function render_edit_columns( Template $template, array $s ): void {
		echo '<h3>' . esc_html__( 'Columns', '404ops-data-tables' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Columns are matched to a table\'s columns by name first, then by position. Display formats and colour rules saved with a column are kept; a type change keeps only those the new type can use.', '404ops-data-tables' ) . '</p>';
		echo '<table class="o4o-table widefat" data-testid="csv-tables-template-edit-columns"><thead><tr>';
		foreach ( array( __( 'Name', '404ops-data-tables' ), __( 'Type', '404ops-data-tables' ), __( 'Shown', '404ops-data-tables' ), __( 'Sortable', '404ops-data-tables' ), __( 'Filterable', '404ops-data-tables' ), __( 'Filter style', '404ops-data-tables' ), __( 'Priority', '404ops-data-tables' ), __( 'Width', '404ops-data-tables' ), __( 'Currency', '404ops-data-tables' ), __( 'Subtitle', '404ops-data-tables' ), __( 'Remove', '404ops-data-tables' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		$flags = array(
			'visible'    => __( 'Shown', '404ops-data-tables' ),
			'sortable'   => __( 'Sortable', '404ops-data-tables' ),
			'filterable' => __( 'Filterable', '404ops-data-tables' ),
		);

		foreach ( $template->columns() as $ordinal => $column ) {
			$field = 'tpl[columns][' . absint( $ordinal ) . ']';
			$name  = $template->column_label( $ordinal );
			echo '<tr>';
			echo '<td><input type="text" name="' . esc_attr( $field ) . '[label]" value="' . esc_attr( $name ) . '" maxlength="' . esc_attr( (string) Template::MAX_LABEL_CHARS ) . '" aria-label="' . esc_attr__( 'Column name', '404ops-data-tables' ) . '" /></td>';
			echo '<td><select name="' . esc_attr( $field ) . '[type]" aria-label="' . esc_attr__( 'Column type', '404ops-data-tables' ) . '">';
			foreach ( ColumnType::all() as $type ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $type ), selected( $type, $template->column_type( $ordinal ), false ), esc_html( ColumnType::label( $type ) ) );
			}
			echo '</select></td>';
			foreach ( $flags as $flag => $flag_label ) {
				echo '<td><input type="checkbox" name="' . esc_attr( $field ) . '[' . esc_attr( $flag ) . ']" value="1"' . checked( ! empty( $column[ $flag ] ), true, false ) . ' aria-label="' . esc_attr( $name . ': ' . $flag_label ) . '" /></td>';
			}
			echo '<td><select name="' . esc_attr( $field ) . '[filter]" aria-label="' . esc_attr__( 'Filter style', '404ops-data-tables' ) . '">';
			foreach ( array( 'auto', 'text', 'range', 'select' ) as $style ) {
				printf( '<option value="%1$s"%2$s>%1$s</option>', esc_attr( $style ), selected( $style, (string) ( $column['filter'] ?? 'auto' ), false ) );
			}
			echo '</select></td>';
			echo '<td><select name="' . esc_attr( $field ) . '[priority]" aria-label="' . esc_attr__( 'Priority', '404ops-data-tables' ) . '">';
			foreach ( array( 1, 2, 3 ) as $priority ) {
				printf( '<option value="%1$d"%2$s>%1$d</option>', absint( $priority ), selected( $priority, (int) ( $column['priority'] ?? 1 ), false ) );
			}
			echo '</select></td>';
			echo '<td><input type="text" class="small-text" name="' . esc_attr( $field ) . '[width]" value="' . esc_attr( (string) ( $column['width'] ?? '' ) ) . '" placeholder="auto" aria-label="' . esc_attr__( 'Width', '404ops-data-tables' ) . '" /></td>';
			echo '<td><input type="text" class="small-text" name="' . esc_attr( $field ) . '[currency]" value="' . esc_attr( (string) ( $column['currency'] ?? 'USD' ) ) . '" maxlength="3" aria-label="' . esc_attr__( 'Currency code', '404ops-data-tables' ) . '" /></td>';
			echo '<td><input type="text" name="' . esc_attr( $field ) . '[subtitle]" value="' . esc_attr( (string) ( $s['subheader'][ $ordinal ] ?? '' ) ) . '" aria-label="' . esc_attr__( 'Subtitle', '404ops-data-tables' ) . '" /></td>';
			echo '<td><input type="checkbox" name="' . esc_attr( $field ) . '[remove]" value="1" aria-label="' . esc_attr__( 'Remove this column', '404ops-data-tables' ) . '" /></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		echo '<p><label>' . esc_html__( 'Add a column', '404ops-data-tables' ) . ' <input type="text" name="tpl[add][label]" maxlength="' . esc_attr( (string) Template::MAX_LABEL_CHARS ) . '" data-testid="csv-tables-template-edit-add" /></label> ';
		echo '<label>' . esc_html__( 'Type', '404ops-data-tables' ) . ' <select name="tpl[add][type]">';
		foreach ( ColumnType::all() as $type ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( $type ), esc_html( ColumnType::label( $type ) ) );
		}
		echo '</select></label></p>';
	}

	/**
	 * Column groups (label / remove) and the named queries (remove only).
	 *
	 * @param array<string,mixed> $s      The template's settings.
	 * @param array<int,string>   $labels Template column labels by ordinal.
	 */
	private function render_edit_lists( array $s, array $labels ): void {
		if ( is_array( $s['column_groups'] ) && array() !== $s['column_groups'] ) {
			echo '<h3>' . esc_html__( 'Column groups', '404ops-data-tables' ) . '</h3><ul data-testid="csv-tables-template-edit-groups">';
			foreach ( $s['column_groups'] as $index => $group ) {
				$members = array();
				foreach ( $group['columns'] as $ordinal ) {
					$members[] = $labels[ $ordinal ] ?? '';
				}
				echo '<li><label>' . esc_html__( 'Group label', '404ops-data-tables' ) . ' <input type="text" name="tpl[groups][' . absint( $index ) . '][label]" value="' . esc_attr( (string) $group['label'] ) . '" /></label> ';
				echo '<span class="o4o-muted">(' . esc_html( implode( ', ', $members ) ) . ')</span> ';
				echo '<label><input type="checkbox" name="tpl[groups][' . absint( $index ) . '][remove]" value="1" /> ' . esc_html__( 'Remove', '404ops-data-tables' ) . '</label></li>';
			}
			echo '</ul>';
		}

		foreach ( array(
			'presets' => array( 'filter_presets', __( 'Filter sets', '404ops-data-tables' ) ),
			'views'   => array( 'saved_views', __( 'Saved views', '404ops-data-tables' ) ),
		) as $field => $meta ) {
			$entries = is_array( $s[ $meta[0] ] ?? null ) ? $s[ $meta[0] ] : array();
			if ( array() === $entries ) {
				continue;
			}
			echo '<h3>' . esc_html( $meta[1] ) . '</h3>';
			echo '<p class="description">' . esc_html__( 'Added to a table when the template is applied, if that table\'s columns accept them. To change one, edit it on a table\'s Display tab and save that table as a template.', '404ops-data-tables' ) . '</p>';
			echo '<ul data-testid="csv-tables-template-edit-' . esc_attr( $field ) . '">';
			foreach ( $entries as $index => $entry ) {
				echo '<li>' . esc_html( (string) $entry['name'] ) . ' <label><input type="checkbox" name="tpl[' . esc_attr( $field ) . '][' . absint( $index ) . '][remove]" value="1" /> ' . esc_html__( 'Remove', '404ops-data-tables' ) . '</label></li>';
			}
			echo '</ul>';
		}
	}

	private static function delete_url( Template $template ): string {
		return wp_nonce_url(
			Menu::page_url(
				Menu::SLUG_TEMPLATES,
				array(
					'view'     => 'delete',
					'template' => $template->id(),
				)
			),
			Nonce::row_action( 'template_confirm_delete', $template->id() )
		);
	}

	/**
	 * `.o4o-danger`, the design language's inverted panel, is reserved for
	 * confirmations that cannot be taken back (see
	 * `TablesListScreen::render_delete_confirmation()`). Deleting a template
	 * IS one -- there is no trash and no undo -- but it is a much smaller
	 * loss than a table: the panel says plainly that tables the template was
	 * applied to are not affected, because that is the fact that decides the
	 * answer.
	 */
	private function render_delete_confirmation( Template $template ): void {
		echo '<div class="o4o-danger" data-testid="csv-tables-template-delete-confirm">';

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header( __( 'Delete this template?', '404ops-data-tables' ), $template->name() );

		echo '<p>' . esc_html__( 'This permanently deletes the saved template. Tables it was applied to keep the settings they got, and nothing is changed on any table. It cannot be undone.', '404ops-data-tables' ) . '</p>';

		echo '<form method="post" action="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" class="o4o-actions">';
		wp_nonce_field( Nonce::row_action( 'template_delete', $template->id() ) );
		echo '<input type="hidden" name="' . esc_attr( TemplateActions::FIELD ) . '" value="delete" />';
		echo '<input type="hidden" name="template" value="' . esc_attr( (string) $template->id() ) . '" />';
		echo '<button type="submit" class="o4o-btn o4o-btn--danger" data-testid="csv-tables-template-delete-go">' . esc_html__( 'Delete template', '404ops-data-tables' ) . '</button> ';
		echo '<a class="o4o-btn" href="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" data-testid="csv-tables-template-delete-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</a>';
		echo '</form>';

		echo '</div>';
	}

	/**
	 * Step one of the apply: template choice, then the read-only mapping.
	 */
	private function render_apply(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only preview selectors; the apply itself is a POST with its own nonce.
		$table_id    = isset( $_GET['table'] ) ? absint( wp_unslash( $_GET['table'] ) ) : 0;
		$template_id = isset( $_GET['template'] ) ? absint( wp_unslash( $_GET['template'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$table     = $this->tables->find( $table_id );
		$templates = $this->applier->templates()->all();

		if ( null === $table ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', '<p>' . esc_html__( 'That table no longer exists.', '404ops-data-tables' ) . '</p>', 'csv-tables-template-apply-notable' );

			return;
		}

		echo '<h2>' . esc_html(
			sprintf(
				/* translators: %s: table name. */
				__( 'Apply a template to "%s"', '404ops-data-tables' ),
				$table->name()
			)
		) . '</h2>';

		if ( array() === $templates ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::empty_state(
				__( 'No templates yet', '404ops-data-tables' ),
				__( 'Save one from a table\'s editor first.', '404ops-data-tables' ),
				'csv-tables-templates-empty'
			);
			$this->cancel_link( $table );

			return;
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" data-testid="csv-tables-template-choose-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Menu::SLUG_TEMPLATES ) . '" />';
		echo '<input type="hidden" name="view" value="apply" />';
		echo '<input type="hidden" name="table" value="' . esc_attr( (string) $table->id() ) . '" />';
		echo '<p><label for="ops404-dt-template-choose">' . esc_html__( 'Template', '404ops-data-tables' ) . '</label><br />';
		echo '<select id="ops404-dt-template-choose" name="template" data-testid="csv-tables-template-choose">';
		foreach ( $templates as $template ) {
			printf(
				'<option value="%d"%s>%s</option>',
				(int) $template->id(),
				selected( $template_id, $template->id(), false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed attribute string.
				esc_html( $template->name() )
			);
		}
		echo '</select> ';
		submit_button( esc_html__( 'Preview', '404ops-data-tables' ), 'secondary', 'ops404_dt_template_preview', false, array( 'data-testid' => 'csv-tables-template-preview' ) );
		echo '</p></form>';

		$plan     = $template_id > 0 ? $this->applier->preview( $table->id(), $template_id ) : null;
		$selected = $template_id > 0 ? $this->applier->templates()->find( $template_id ) : null;

		if ( $template_id > 0 && ( null === $plan || null === $selected ) ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', '<p>' . esc_html__( 'That template no longer exists.', '404ops-data-tables' ) . '</p>', 'csv-tables-template-apply-notemplate' );
		}

		if ( null !== $plan && null !== $selected ) {
			$this->render_preview( $table, $selected, $plan );
		}

		$this->cancel_link( $table );
	}

	private function cancel_link( TableDef $table ): void {
		echo '<p><a class="o4o-btn" href="' . esc_url(
			Menu::page_url(
				Menu::SLUG_EDIT,
				array( 'table' => $table->id() )
			)
		) . '" data-testid="csv-tables-template-apply-cancel">' . esc_html__( 'Cancel', '404ops-data-tables' ) . '</a></p>';
	}

	/**
	 * The mapping table and the confirm form. `$plan` is what the write will
	 * store -- the same `TemplatePlanner` output -- so this cannot promise
	 * something the apply then does differently.
	 */
	private function render_preview( TableDef $table, Template $template, TemplatePlan $plan ): void {
		$report  = $plan->report();
		$mapping = $plan->mapping();

		echo '<div data-testid="csv-tables-template-preview-panel">';

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
			'warning',
			'<p>' . esc_html__( 'Applying overwrites this table\'s display settings (style, search, page size and the visitor rows-per-page switch, exports, footer, fixed header and pinned columns) and the visibility, sorting, filter, width and format of each matched column below. It never changes your rows, your column names or where the data comes from, and it changes column types or the date order only where listed below.', '404ops-data-tables' ) . '</p>',
			'csv-tables-template-overwrite-warning'
		);

		echo '<p data-testid="csv-tables-template-preview-summary">' . esc_html(
			sprintf(
				/* translators: 1: number of parts that would be applied, 2: number that would be skipped. */
				__( 'This would apply %1$s and skip %2$s.', '404ops-data-tables' ),
				number_format_i18n( $report->applied_count() ),
				number_format_i18n( $report->skipped_count() )
			)
		) . '</p>';

		echo '<table class="o4o-table widefat" data-testid="csv-tables-template-mapping"><thead><tr>';
		foreach ( array( __( 'Template column', '404ops-data-tables' ), __( 'Lands on', '404ops-data-tables' ), __( 'Matched by', '404ops-data-tables' ), __( 'Notes', '404ops-data-tables' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		$count = $template->column_count();
		for ( $ordinal = 0; $ordinal < $count; $ordinal++ ) {
			$key    = $mapping->key_for( $ordinal );
			$target = null === $key ? null : $table->columns()->get( $key );
			$by     = $mapping->by_for( $ordinal );

			echo '<tr>';
			echo '<td>' . esc_html( $template->column_label( $ordinal ) ) . ' <span class="o4o-muted">(' . esc_html( ColumnType::label( $template->column_type( $ordinal ) ) ) . ')</span></td>';
			echo '<td>' . ( null === $target
				? '<span class="o4o-muted">' . esc_html__( 'No match — ignored', '404ops-data-tables' ) . '</span>'
				: esc_html( $target->label() ) . ' <span class="o4o-muted">(' . esc_html( ColumnType::label( $target->type() ) ) . ')</span>' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both branches are built from esc_html()/esc_html__() fragments and fixed markup.
			echo '<td>' . esc_html( TemplateMapping::BY_LABEL === $by ? __( 'Name', '404ops-data-tables' ) : ( TemplateMapping::BY_POSITION === $by ? __( 'Position', '404ops-data-tables' ) : '—' ) ) . '</td>';
			echo '<td>';
			foreach ( $report->skip_codes_for( $ordinal ) as $code ) {
				echo '<span class="o4o-muted">' . esc_html( self::reason_text( $code ) ) . '</span><br />';
			}
			echo '</td></tr>';
		}

		echo '</tbody></table>';

		$untouched = array();
		foreach ( $mapping->unmatched_target() as $key ) {
			$col = $table->columns()->get( $key );
			if ( null !== $col ) {
				$untouched[] = $col->label();
			}
		}
		if ( array() !== $untouched ) {
			echo '<p data-testid="csv-tables-template-untouched">' . esc_html(
				sprintf(
					/* translators: %s: comma-separated list of this table's column names. */
					__( 'Left exactly as they are: %s.', '404ops-data-tables' ),
					implode( ', ', $untouched )
				)
			) . '</p>';
		}

		$changes = array();
		foreach ( $report->entries() as $entry ) {
			if ( TemplateReport::APPLIED === $entry['status'] ) {
				$text = self::applied_text( $entry['code'], $entry['subject'] );
				if ( '' !== $text ) {
					$changes[] = $text;
				}
			}
		}
		if ( array() !== $changes ) {
			echo '<p>' . esc_html__( 'This apply also:', '404ops-data-tables' ) . '</p><ul data-testid="csv-tables-template-preview-changes">';
			foreach ( $changes as $text ) {
				echo '<li>' . esc_html( $text ) . '</li>';
			}
			echo '</ul>';
		}

		$other = array();
		foreach ( $report->skipped_entries() as $entry ) {
			if ( -1 === $entry['ordinal'] ) {
				$other[] = $entry;
			}
		}
		if ( array() !== $other ) {
			echo '<ul data-testid="csv-tables-template-preview-skips">';
			foreach ( $other as $entry ) {
				echo '<li>' . esc_html( ( '' === $entry['subject'] ? '' : $entry['subject'] . ': ' ) . self::reason_text( $entry['code'] ) ) . '</li>';
			}
			echo '</ul>';
		}

		echo '<form method="post" action="' . esc_url( Menu::page_url( Menu::SLUG_TEMPLATES ) ) . '" data-testid="csv-tables-template-apply-form">';
		wp_nonce_field( Nonce::pair_action( 'template_apply', $table->id(), $template->id() ) );
		echo '<input type="hidden" name="' . esc_attr( TemplateActions::FIELD ) . '" value="apply" />';
		echo '<input type="hidden" name="table" value="' . esc_attr( (string) $table->id() ) . '" />';
		echo '<input type="hidden" name="template" value="' . esc_attr( (string) $template->id() ) . '" />';
		submit_button( esc_html__( 'Apply template', '404ops-data-tables' ), 'primary', 'ops404_dt_template_apply', false, array( 'data-testid' => 'csv-tables-template-apply' ) );
		echo '</form>';

		echo '</div>';
	}
}
