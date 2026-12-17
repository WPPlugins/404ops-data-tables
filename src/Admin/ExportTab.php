<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Admin\TableEditorScreen;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Export\ColumnFormat;
use Ops404DataTables\Export\DocxLayout;
use Ops404DataTables\Export\PdfWriter;
use Ops404DataTables\Table\TableDef;
use Ops404DataTables\Export\DocxTemplates;
use Ops404DataTables\Export\Report;
use Ops404DataTables\Export\ReportLogo;

defined( 'ABSPATH' ) || exit;

/**
 * The export tab: the Word and PDF REPORT flavor's admin surface -- the one
 * place an admin says "lay this table's DOCX and PDF exports out as a
 * report" and authors
 * the report's static text (title page introduction, footer line) and picks
 * the document's default typeface and body size from the writer's curated
 * enums.
 *
 * MOUNTED AND SAVED EXACTLY LIKE THE HIGHLIGHTING TAB, by design: a tab on
 * free's own table editor through free's `ops404_data_tables_editor_tabs`
 * filter (the `pro` chip included), a save at `load-{$hook}` priority 9 --
 * free's handler redirects and exits at 10, so nine is the only workable
 * slot -- and a TWO-LAYER addressed submission: this tab's own POST
 * NAMESPACE (`self::FIELD`, shared with no other tab) and, inside it, a
 * MARKER naming this tab specifically, so a THIRD pro tab tomorrow can share
 * nothing and still never make a Charts save look like an export save that
 * should reset the report flavor. THE SAME CONTROLS DRIVE BOTH DOCUMENT
 * FORMATS (dt#20 P09 added PDF without a second save path or stored key --
 * see `Report`'s naming-debt note); the tab says where the PDF differs: the
 * font is mapped to a PDF core family (Calibri prints as Helvetica), other
 * scripts print in the embedded Noto faces (`PdfFonts`; CJK needs the
 * installed font of `PdfFontSection`, rendered after this tab's form), and
 * the column count decides orientation and refusal (thresholds per paper),
 * and the page-number footer is the PDF's alone. An unchecked checkbox is absent from
 * `$_POST`, so "report off" is stored as the real value `flat` by the same
 * save that would store `report` -- never by silence.
 */
final class ExportTab {

	public const TAB   = 'export';
	public const FIELD = 'ops404_dt_export';

	/** Present only in a submission that came from THIS tab. See the class docblock. */
	public const MARKER = 'tab';

	private TableRepository $tables;

	public function __construct( ?TableRepository $tables = null ) {
		$this->tables = $tables ?? new TableRepository();
	}

	public function register(): void {
		add_filter( 'ops404_data_tables_editor_tabs', array( $this, 'add_tab' ), 10, 1 );
		// Priority 9, BEFORE free's own save handler redirects: the exact
		// slot HighlightingTab proved out (see that class's docblock).
		add_action( 'admin_menu', array( $this, 'attach_save' ), 11 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/** The logo picker's script (WordPress's media modal), on this tab only. */
	public function assets( string $hook ): void {
		if ( Menu::edit_screen_hook() !== $hook || self::TAB !== TableEditorScreen::current_tab() ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script( 'csv-tables-export-logo', plugins_url( 'assets/js/export-logo.js', OPS404_DATA_TABLES_FILE ), array(), OPS404_DATA_TABLES_VERSION, true );
	}

	/**
	 * @param array<string,array{label:string,callback:mixed,pro:bool}> $tabs
	 * @return array<string,array{label:string,callback:mixed,pro:bool}>
	 */
	public function add_tab( array $tabs ): array {
		$tabs[ self::TAB ] = array(
			'label'    => __( 'Export', '404ops-data-tables' ),
			'callback' => array( $this, 'render' ),
			'pro'      => false,
		);

		return $tabs;
	}

	public function attach_save(): void {
		$hook = Menu::edit_screen_hook();

		if ( '' === $hook ) {
			return;
		}

		add_action( 'load-' . $hook, array( $this, 'save' ), 9 );
	}

	/**
	 * Reads this tab's own fields and writes the report flavor into the
	 * table's settings. Deliberately does NOT redirect: free's handler owns
	 * the POST/Redirect/GET for this screen and runs immediately after.
	 * Capability and nonce are re-checked here independently -- this method
	 * writes to the database on its own account, and "the handler after me
	 * will check" is not a check.
	 */
	public function save(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the marker only selects whether this handler is the addressee; the nonce is verified below, before anything is read for storage or written.
		if ( ! isset( $_POST[ self::FIELD ] ) || ! is_array( $_POST[ self::FIELD ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		$marker = isset( $_POST[ self::FIELD ][ self::MARKER ] ) && is_scalar( $_POST[ self::FIELD ][ self::MARKER ] )
			? sanitize_key( wp_unslash( (string) $_POST[ self::FIELD ][ self::MARKER ] ) )
			: '';

		if ( self::TAB !== $marker ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		check_admin_referer( TableEditorScreen::NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() ran immediately above.
		$table_id = isset( $_POST['table'] ) ? absint( wp_unslash( $_POST['table'] ) ) : 0;
		$table    = $this->tables->find( $table_id );

		if ( null === $table ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$report = Report::sanitize( wp_unslash( $_POST[ self::FIELD ] ), $table );

		$settings                    = $table->settings();
		$settings[ Report::SETTING ] = $report;

		$this->tables->update_settings( $table_id, $settings );
	}

	public function render( TableDef $table ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$report    = Report::from_table( $table );
		$is_report = 'report' === $report['presentation'];

		echo '<div data-testid="csv-tables-pro-export">';
		printf(
			'<input type="hidden" name="%s[%s]" value="%s" />',
			esc_attr( self::FIELD ),
			esc_attr( self::MARKER ),
			esc_attr( self::TAB )
		);

		echo '<h2>' . esc_html__( 'Report layout (Word and PDF)', '404ops-data-tables' ) . '</h2>';
		echo '<table class="form-table">';

		echo '<tr><th scope="row">' . esc_html__( 'Report layout', '404ops-data-tables' ) . '</th><td>';
		echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[presentation]' ) . '" value="report"' . checked( $is_report, true, false ) . ' /> ';
		echo esc_html__( 'Lay out this table\'s Word and PDF exports as a report', '404ops-data-tables' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'A title page (title, export date and introduction), a page break, then the table with its header row repeating on every page and a closing footer line. Off, Word and PDF exports keep the plain titled table.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-export-title">' . esc_html__( 'Report title', '404ops-data-tables' ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" id="ops404-dt-export-title" name="' . esc_attr( self::FIELD . '[title]' ) . '" value="' . esc_attr( $report['title'] ) . '" />';
		echo '<p class="description">' . esc_html__( 'Shown on the title page instead of the table name. Left empty, the table name is used.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-export-intro">' . esc_html__( 'Introduction', '404ops-data-tables' ) . '</label></th><td>';
		echo '<textarea class="large-text" rows="4" id="ops404-dt-export-intro" name="' . esc_attr( self::FIELD . '[intro]' ) . '">' . esc_textarea( $report['intro'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'A short paragraph on the title page, under the title. Plain text; it is escaped in the document.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-export-footer">' . esc_html__( 'Footer line', '404ops-data-tables' ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" id="ops404-dt-export-footer" name="' . esc_attr( self::FIELD . '[footer]' ) . '" value="' . esc_attr( $report['footer'] ) . '" />';
		echo '<p class="description">' . esc_html__( 'A closing line after the table, e.g. who prepared the report.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-export-font">' . esc_html__( 'Body font', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="ops404-dt-export-font" name="' . esc_attr( self::FIELD . '[font]' ) . '">';
		foreach ( DocxLayout::FONTS as $font ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $font ), selected( $font, $report['font'], false ), esc_html( $font ) );
		}
		echo '</select><p class="description">' . esc_html__( 'The document\'s default typeface. Word core fonts only, so every recipient sees the same document. In PDF exports, Western European text uses the nearest standard PDF font: Arial, Calibri and Verdana print as Helvetica, Times New Roman and Georgia as Times, Courier New as Courier. Choosing Calibri gives a Helvetica PDF. Text in other scripts prints in the embedded Noto Sans fonts, which are sans-serif whichever font is chosen.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="ops404-dt-export-size">' . esc_html__( 'Body text size', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="ops404-dt-export-size" name="' . esc_attr( self::FIELD . '[size]' ) . '">';
		foreach ( DocxLayout::SIZES as $size ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $size,
				selected( $size, $report['size'], false ),
				/* translators: %s: body text size in points. */
				esc_html( sprintf( __( '%s pt', '404ops-data-tables' ), number_format_i18n( $size / 2, 1 ) ) )
			);
		}
		echo '</select></td></tr>';

		// Closed selects (never a checkbox, so a save always carries a real
		// value): the paper and margins drive Word and PDF, the page numbering
		// both documents' footer, the profile the PDF alone.
		$papers = array(
			DocxLayout::PAPER_A4      => __( 'A4 (210 x 297 mm)', '404ops-data-tables' ),
			DocxLayout::PAPER_LETTER  => __( 'US Letter', '404ops-data-tables' ),
			DocxLayout::PAPER_LEGAL   => __( 'US Legal', '404ops-data-tables' ),
			DocxLayout::PAPER_A3      => __( 'A3 (297 x 420 mm)', '404ops-data-tables' ),
			DocxLayout::PAPER_A5      => __( 'A5 (148 x 210 mm)', '404ops-data-tables' ),
			DocxLayout::PAPER_TABLOID => __( 'Tabloid / Ledger (11 x 17 in)', '404ops-data-tables' ),
		);
		echo '<tr><th scope="row"><label for="ops404-dt-export-paper">' . esc_html__( 'Paper size', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="ops404-dt-export-paper" name="' . esc_attr( self::FIELD . '[paper]' ) . '">';
		foreach ( $papers as $paper => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $paper ), selected( $paper, $report['paper'], false ), esc_html( $label ) );
		}
		echo '</select><p class="description">' . esc_html__( 'The page size of Word and PDF exports, portrait. Wide tables turn the whole document landscape (Tabloid landscape is Ledger). The column limits below follow the paper and the margins.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Margins (mm)', '404ops-data-tables' ) . '</th><td data-testid="csv-tables-pro-export-margins">';
		$sides = array(
			'top'    => __( 'Top', '404ops-data-tables' ),
			'right'  => __( 'Right', '404ops-data-tables' ),
			'bottom' => __( 'Bottom', '404ops-data-tables' ),
			'left'   => __( 'Left', '404ops-data-tables' ),
		);
		foreach ( $sides as $side => $label ) {
			printf(
				'<label style="margin-right:1em">%1$s <input type="number" class="small-text" min="%2$d" max="%3$d" step="1" name="%4$s" value="%5$d" /></label>',
				esc_html( $label ),
				(int) DocxLayout::MIN_MARGIN_MM,
				(int) DocxLayout::MAX_MARGIN_MM,
				esc_attr( self::FIELD . '[margins][' . $side . ']' ),
				(int) $report['margins'][ $side ]
			);
		}
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: the smallest margin, 2: the largest margin, 3: the default margin, all in millimetres. */
				__( 'Whole millimetres, %1$d to %2$d (default %3$d). Word and PDF use the same margins; a value outside the range is stored as the default.', '404ops-data-tables' ),
				DocxLayout::MIN_MARGIN_MM,
				DocxLayout::MAX_MARGIN_MM,
				DocxLayout::DEFAULT_MARGIN_MM
			)
		) . '</p></td></tr>';

		$numbering = array(
			DocxLayout::PAGE_NUMBERS_PAGE  => __( 'Page n', '404ops-data-tables' ),
			DocxLayout::PAGE_NUMBERS_TOTAL => __( 'Page n of N', '404ops-data-tables' ),
		);
		echo '<tr><th scope="row"><label for="ops404-dt-export-page-numbers">' . esc_html__( 'Page numbers', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="ops404-dt-export-page-numbers" name="' . esc_attr( self::FIELD . '[page_numbers]' ) . '">';
		foreach ( $numbering as $mode => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $mode ), selected( $mode, $report['page_numbers'], false ), esc_html( $label ) );
		}
		echo '</select><p class="description">' . esc_html__( 'The footer on every page of PDF and Word exports. In Word the numbers are page fields that Word fills in when it opens or prints the document.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		$profiles = array(
			DocxLayout::PDF_STANDARD => __( 'Standard', '404ops-data-tables' ),
			DocxLayout::PDF_TAGGED   => __( 'Tagged PDF (accessible structure)', '404ops-data-tables' ),
			DocxLayout::PDF_A        => __( 'PDF/A-2b-style archival (tagged, every font embedded)', '404ops-data-tables' ),
		);
		echo '<tr><th scope="row"><label for="ops404-dt-export-pdf-profile">' . esc_html__( 'PDF profile', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="ops404-dt-export-pdf-profile" name="' . esc_attr( self::FIELD . '[pdf_profile]' ) . '">';
		foreach ( $profiles as $profile => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $profile ), selected( $profile, $report['pdf_profile'], false ), esc_html( $label ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Tagged adds a structure tree (table, header and data cells), the document language and a title for screen readers. The archival profile is also tagged, embeds every font (all text prints in the included Noto Sans, whichever body font is chosen), and adds XMP metadata and an sRGB output intent. It is built to the PDF/A-2b structure but has not been run through a PDF/A validator, so it is not certified as conforming. PDF only.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		// The logo: a Media Library JPEG or PNG, read from this server's own uploads.
		$logo_id = (int) $report['logo'];
		echo '<tr><th scope="row">' . esc_html__( 'Logo', '404ops-data-tables' ) . '</th><td><div data-ops404-logo-picker data-testid="csv-tables-pro-export-logo">';
		printf( '<input type="hidden" name="%s" value="%d" />', esc_attr( self::FIELD . '[logo]' ), (int) $logo_id );
		echo '<span data-logo-preview>';
		if ( $logo_id > 0 ) {
			echo wp_get_attachment_image( $logo_id, 'thumbnail', false, array( 'style' => 'max-height:48px;width:auto' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core's attachment markup.
		}
		echo '</span> ';
		printf(
			'<button type="button" class="button" data-logo-choose data-title="%1$s" data-button="%2$s">%3$s</button> ',
			esc_attr__( 'Choose a report logo', '404ops-data-tables' ),
			esc_attr__( 'Use this image', '404ops-data-tables' ),
			esc_html__( 'Choose from the Media Library', '404ops-data-tables' )
		);
		printf(
			'<button type="button" class="button" data-logo-remove%1$s>%2$s</button>',
			$logo_id > 0 ? '' : ' hidden',
			esc_html__( 'Remove', '404ops-data-tables' )
		);
		echo '</div>';
		if ( $logo_id > 0 && null !== ReportLogo::state( $logo_id ) ) {
			echo '<p class="notice notice-warning inline" data-testid="csv-tables-pro-export-logo-problem">' . esc_html__( 'The chosen image cannot be used in exports (it is missing from this server\'s uploads folder, over 2 MB, over 1,000,000 pixels, or not a plain JPEG or PNG), so documents are exported without a logo.', '404ops-data-tables' ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'A JPEG or PNG from the Media Library, shown above the title (at most 1.7 cm tall) in Word and PDF exports. It is read from this site\'s uploads folder; nothing is downloaded. Up to 2 MB and 1,000,000 pixels. Transparent PNGs keep their transparency.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		// Group breaks and per-column layout, by the table's own columns.
		echo '<tr><th scope="row"><label for="ops404-dt-export-group-by">' . esc_html__( 'Group rows by', '404ops-data-tables' ) . '</label></th><td>';
		echo '<select id="ops404-dt-export-group-by" name="' . esc_attr( self::FIELD . '[group_by]' ) . '"><option value="">' . esc_html__( 'No grouping', '404ops-data-tables' ) . '</option>';
		foreach ( $table->columns() as $column ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $column->key() ), selected( $column->key(), $report['group_by'], false ), esc_html( $column->label() ) );
		}
		echo '</select><p class="description">' . esc_html__( 'A heading where each run of rows with the same value starts, and for number and currency columns an exact subtotal where it ends plus a grand total. Rows are never reordered: sort the table by this column to get one group per value. A column that is not published on the public table does not group its exports.', '404ops-data-tables' ) . '</p>';
		echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[xlsx_groups]' ) . '" value="1"' . checked( $report['xlsx_groups'], true, false ) . ' /> ' . esc_html__( 'Also group XLSX exports (heading and subtotal rows, rows outlined under them)', '404ops-data-tables' ) . '</label>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Columns', '404ops-data-tables' ) . '</th><td>';
		echo '<table class="widefat striped" style="max-width:640px" data-testid="csv-tables-pro-export-columns"><thead><tr><th>' . esc_html__( 'Column', '404ops-data-tables' ) . '</th><th>' . esc_html__( 'Alignment', '404ops-data-tables' ) . '</th><th>' . esc_html__( 'Relative width', '404ops-data-tables' ) . '</th><th>' . esc_html__( 'Sum in subtotals', '404ops-data-tables' ) . '</th></tr></thead><tbody>';
		$aligns = array(
			ColumnFormat::ALIGN_AUTO   => __( 'Automatic (numbers right)', '404ops-data-tables' ),
			ColumnFormat::ALIGN_LEFT   => __( 'Left', '404ops-data-tables' ),
			ColumnFormat::ALIGN_CENTER => __( 'Centre', '404ops-data-tables' ),
			ColumnFormat::ALIGN_RIGHT  => __( 'Right', '404ops-data-tables' ),
		);
		foreach ( $table->columns() as $column ) {
			$key     = $column->key();
			$setting = $report['columns'][ $key ] ?? array(
				'align' => ColumnFormat::ALIGN_AUTO,
				'width' => 0,
				'sum'   => true,
			);
			$base    = self::FIELD . '[columns][' . $key . ']';
			echo '<tr><td>' . esc_html( $column->label() ) . '</td><td><select name="' . esc_attr( $base . '[align]' ) . '">';
			foreach ( $aligns as $align => $label ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $align ), selected( $align, $setting['align'], false ), esc_html( $label ) );
			}
			echo '</select></td><td><select name="' . esc_attr( $base . '[width]' ) . '"><option value="0"' . selected( 0, $setting['width'], false ) . '>' . esc_html__( 'Automatic', '404ops-data-tables' ) . '</option>';
			for ( $weight = 1; $weight <= ColumnFormat::MAX_WEIGHT; ++$weight ) {
				printf( '<option value="%1$d"%2$s>%1$d</option>', (int) $weight, selected( $weight, $setting['width'], false ) );
			}
			echo '</select></td><td>';
			if ( in_array( $column->type(), array( 'number', 'currency' ), true ) ) {
				printf( '<input type="hidden" name="%1$s" value="0" /><label><input type="checkbox" name="%1$s" value="1"%2$s /> %3$s</label>', esc_attr( $base . '[sum]' ), checked( $setting['sum'], true, false ), esc_html__( 'Sum', '404ops-data-tables' ) );
			} else {
				echo '&ndash;';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table><p class="description">' . esc_html__( 'Numbers are right-aligned automatically. When any column has a relative width, every column is sized by its share (Automatic counts as 1); otherwise widths follow the content. Applies to Word and PDF.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';

		$template = DocxTemplates::installed();
		echo '<tr><th scope="row">' . esc_html__( 'Word template', '404ops-data-tables' ) . '</th><td>';
		echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[template]' ) . '" value="1"' . checked( $report['template'], true, false ) . ' /> ' . esc_html__( 'Use the site\'s Word template for this table\'s Word exports', '404ops-data-tables' ) . '</label>';
		echo '<p class="description">' . esc_html( null === $template ? __( 'No template is installed yet: install one under "Word template (all tables)" below.', '404ops-data-tables' ) : __( 'The template\'s styles, header and footer replace the plugin\'s own (including its page-number footer).', '404ops-data-tables' ) ) . '</p>';
		echo '</td></tr>';

		echo '</table>';

		// The PDF limitations, stated where the admin chooses the layout: a
		// limitation nobody is told about is a silent one.
		echo '<h3>' . esc_html__( 'PDF export limits', '404ops-data-tables' ) . '</h3>';
		echo '<ul class="description" data-testid="csv-tables-pro-export-pdf-limits">';
		echo '<li>' . esc_html__( 'Greek, Cyrillic, Hebrew and Arabic text, and Latin beyond Western European, prints in the included Noto fonts, embedded with only the characters each export uses, so the text can be searched and copied. Hebrew and Arabic read right to left and Arabic letters are joined; vowel marks keep their default position.', '404ops-data-tables' ) . '</li>';
		echo '<li>' . esc_html__( 'Chinese, Japanese and Korean need a font installed under PDF fonts below. Characters no font can draw (emoji, and scripts such as Thai or Devanagari) print as a question mark. Nothing is dropped silently: the number replaced is reported in the X-Ops404-Pdf-Substituted response header. For those, use your browser\'s Print, then Save as PDF.', '404ops-data-tables' ) . '</li>';
		echo '<li>' . esc_html__( 'Tables with more than 8 columns print in landscape. A table with more than 14 columns on A4, or more than 13 on US Letter, cannot be exported as PDF: the export is refused with a message rather than squashed, so export those as XLSX instead.', '404ops-data-tables' ) . '</li>';
		echo '<li data-testid="csv-tables-pro-export-pdf-thresholds">' . esc_html__( 'The limits for the chosen paper and margins:', '404ops-data-tables' ) . ' ' . esc_html(
			sprintf(
				/* translators: 1: paper name, 2: columns above which the document turns landscape, 3: most columns a PDF holds. */
				__( '%1$s: landscape above %2$d columns, at most %3$d columns.', '404ops-data-tables' ),
				$papers[ $report['paper'] ],
				PdfWriter::landscape_above_for( Report::layout( $table ) ),
				PdfWriter::max_columns_for( Report::layout( $table ) )
			)
		) . '</li>';
		echo '<li>' . esc_html__( 'Cell text longer than 500 characters is cut with an ellipsis (counted in the X-Ops404-Pdf-Clipped response header). Each page carries the page-number footer chosen above.', '404ops-data-tables' ) . '</li>';
		echo '</ul>';

		echo '</div>';
	}
}
