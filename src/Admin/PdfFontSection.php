<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Admin\TableEditorScreen;
use Ops404DataTables\Export\FontRefused;
use Ops404DataTables\Export\TrueTypeFont;
use Ops404DataTables\Table\TableDef;
use Ops404DataTables\Export\PdfFonts;

defined( 'ABSPATH' ) || exit;

/**
 * The Export tab's "PDF fonts" section (dt#20, Unicode PDF): what the PDF
 * export embeds, and the ONE place an admin installs a font for the scripts
 * the bundled Noto faces do not cover -- in practice Chinese, Japanese or
 * Korean, whose fonts are too large to bundle (see `PdfFonts`).
 *
 * SITE-WIDE, SHOWN PER TABLE: the installed font serves every table's PDF
 * export; the section sits on the Export tab because that is where an admin
 * reads the PDF's limits, and it says "all tables" in its heading.
 *
 * ITS OWN FORMS, AFTER THE EDITOR'S: an upload needs a multipart form, and
 * the editor's form is neither multipart nor allowed to contain another form,
 * so the section renders through free's `TableEditorScreen::AFTER_FORM_HOOK`
 * and posts to admin-post -- the MapSourcesSection shape: POST only, Pro
 * tier, screen capability, nonce, then a PRG redirect back to this tab with
 * a named notice.
 *
 * WHAT AN UPLOAD MUST SURVIVE BEFORE ANYTHING IS KEPT: PHP's own upload
 * checks, then `TrueTypeFont` on the TEMPORARY file (TrueType outlines, a
 * Unicode map, licence bits that allow embedding a subset, a regular default
 * instance, every table inside the file) -- a refusal names its reason and
 * nothing is moved. Only then is it moved by `wp_handle_upload()` into
 * `uploads/404ops-data-tables-pdf-fonts/` under its own SHA-256 as the name (so no
 * uploaded name ever reaches the filesystem), re-validated and re-hashed
 * there (`PdfFonts::adopt()`), and recorded. Every export re-verifies that
 * hash before embedding the file.
 *
 * @since 3.21.0
 */
final class PdfFontSection {

	public const ACTION = 'ops404_data_tables_pdf_font';
	public const NONCE  = 'ops404_data_tables_pdf_font_write';
	public const FIELD  = 'pdf_font_file';

	/**
	 * The PRG redirect's message parameters. This section's OWN names: the
	 * table editor renders no generic `ops404_error`/`ops404_notice_text`
	 * (only the import screens do), so the section shows its outcome itself,
	 * escaped, above its forms.
	 */
	public const NOTICE_PARAM = 'pdf_font_notice';
	public const ERROR_PARAM  = 'pdf_font_error';

	public function register(): void {
		add_action( TableEditorScreen::AFTER_FORM_HOOK, array( $this, 'render' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/** The admin-post entry: decide, then redirect back to the Export tab. */
	public function handle(): void {
		$outcome = $this->decide();
		wp_safe_redirect( add_query_arg( $outcome['params'], admin_url( 'admin.php?page=' . Menu::SLUG_EDIT . '&tab=' . ExportTab::TAB . '&table=' . $outcome['table'] ) ) );
		exit;
	}

	/**
	 * The whole decision, without the redirect (so it is testable): gates,
	 * then install or remove. Dies on a gate failure, like every other
	 * admin-post handler in the add-on.
	 *
	 * @return array{table:int,params:array<string,string>}
	 */
	public function decide(): array {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) || ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE );

		$table     = isset( $_POST['table'] ) ? absint( wp_unslash( $_POST['table'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$operation = isset( $_POST['pdf_font_operation'] ) ? sanitize_key( wp_unslash( $_POST['pdf_font_operation'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.

		if ( 'remove' === $operation ) {
			PdfFonts::remove();
			return self::notice( $table, __( 'Removed the installed PDF font. Characters only it could draw print as a counted question mark again.', '404ops-data-tables' ) );
		}

		if ( 'install' !== $operation ) {
			return self::error( $table, __( 'Nothing was changed.', '404ops-data-tables' ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- the array's error/size/tmp_name are inspected below and the BYTES are validated as a font before anything is kept; the nonce ran above.
		$file = isset( $_FILES[ self::FIELD ] ) && is_array( $_FILES[ self::FIELD ] ) ? $_FILES[ self::FIELD ] : array();

		return $this->install( $table, $file );
	}

	/**
	 * @param array<string,mixed> $file One `$_FILES` entry.
	 * @return array{table:int,params:array<string,string>}
	 */
	private function install( int $table, array $file ): array {
		$error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return self::error(
				$table,
				sprintf(
					/* translators: %s: the server's upload size limit, formatted. */
					__( 'That file is larger than this server accepts for an upload (%s). Ask your host to raise the upload limit, or choose a smaller font file -- for example the Regular file of one script only.', '404ops-data-tables' ),
					size_format( wp_max_upload_size() )
				)
			);
		}
		$tmp = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		if ( is_array( $error ) || UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return self::error( $table, __( 'Choose a TrueType font file (.ttf) to install.', '404ops-data-tables' ) );
		}

		$refusal = PdfFonts::refusal( $tmp );
		if ( null !== $refusal ) {
			return self::error( $table, self::refusal_message( $refusal ) );
		}

		$sha256 = (string) hash_file( 'sha256', $tmp );
		$dir    = untrailingslashit( PdfFonts::directory() );
		$place  = static function ( array $dirs ) use ( $dir ): array {
			$dirs['path']   = $dir;
			$dirs['subdir'] = '/' . PdfFonts::DIR;
			$dirs['url']    = trailingslashit( (string) $dirs['baseurl'] ) . PdfFonts::DIR;
			$dirs['error']  = false;
			return $dirs;
		};
		add_filter( 'upload_dir', $place );
		$moved = wp_handle_upload(
			$file,
			array(
				'test_form'                => false,
				// The type test is the font validation above, which is far
				// stricter than an extension/MIME guess; the stored name is
				// fixed below, so no uploaded name or extension is ever kept.
				'test_type'                => false,
				'unique_filename_callback' => static fn(): string => $sha256 . '.ttf',
			)
		);
		remove_filter( 'upload_dir', $place );

		if ( isset( $moved['error'] ) || ! isset( $moved['file'] ) ) {
			return self::error( $table, __( 'The font could not be saved to the uploads folder. Check that WordPress can write there, then try again.', '404ops-data-tables' ) );
		}

		$adopted = PdfFonts::adopt( (string) $moved['file'] );
		if ( isset( $adopted['error'] ) || ! isset( $adopted['record'] ) ) {
			return self::error( $table, self::refusal_message( (string) ( $adopted['error'] ?? FontRefused::MALFORMED ) ) );
		}

		return self::notice(
			$table,
			sprintf(
				/* translators: 1: the font's PostScript name, 2: its glyph count. */
				__( 'Installed the PDF font %1$s (%2$s glyphs). PDF exports now draw the characters it covers that the bundled fonts do not.', '404ops-data-tables' ),
				$adopted['record']['name'],
				number_format_i18n( $adopted['record']['glyphs'] )
			)
		);
	}

	/** The admin-facing sentence for each refusal reason. */
	public static function refusal_message( string $reason ): string {
		switch ( $reason ) {
			case FontRefused::TOO_LARGE:
				return sprintf(
					/* translators: %s: the size limit, formatted. */
					__( 'That font file is larger than %s, the most the PDF export reads.', '404ops-data-tables' ),
					size_format( TrueTypeFont::MAX_BYTES )
				);
			case FontRefused::NOT_TRUETYPE:
				return __( 'That is not a TrueType font. Upload a single .ttf file: font collections (.ttc), OpenType CFF fonts (.otf) and web fonts (.woff, .woff2) cannot be embedded by the PDF export.', '404ops-data-tables' );
			case FontRefused::NO_UNICODE_MAP:
				return __( 'That font has no Unicode character map, so the PDF export cannot look characters up in it.', '404ops-data-tables' );
			case FontRefused::RESTRICTED:
				return __( 'That font\'s licence does not allow embedding it in documents (its embedding permissions forbid it). Choose a font licensed for embedding, such as an Open Font License font.', '404ops-data-tables' );
			case FontRefused::VARIABLE_DEFAULT:
				return __( 'That is a variable font whose default style is not Regular, so text would print in the wrong weight. Upload the static Regular file instead (Google Fonts downloads include one in their "static" folder).', '404ops-data-tables' );
		}

		return __( 'That font file is damaged or incomplete, so it was not installed.', '404ops-data-tables' );
	}

	/**
	 * The section, on the Export tab only. Render-only; every write goes
	 * through handle().
	 */
	public function render( TableDef $table, string $tab = '' ): void {
		if ( ExportTab::TAB !== $tab || ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$record = PdfFonts::installed();
		$state  = PdfFonts::state();
		$action = admin_url( 'admin-post.php' );

		echo '<div class="o4dt-pdf-fonts" data-testid="csv-tables-pro-pdf-fonts">';
		echo '<h2>' . esc_html__( 'PDF fonts (all tables)', '404ops-data-tables' ) . '</h2>';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only render of this section's own PRG redirect message; sanitized here, escaped below.
		$message = array(
			'notice-success' => isset( $_GET[ self::NOTICE_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::NOTICE_PARAM ] ) ) : '',
			'notice-error'   => isset( $_GET[ self::ERROR_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::ERROR_PARAM ] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		foreach ( $message as $class => $text ) {
			if ( '' !== $text ) {
				printf( '<div class="notice %1$s inline" data-testid="csv-tables-pro-pdf-font-message"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $text ) );
			}
		}
		echo '<p class="description">' . esc_html__( 'PDF exports embed only the characters a document uses, so the file stays small and its text can be searched and copied. Included: Noto Sans for Latin, Greek and Cyrillic, Noto Sans Hebrew and Noto Sans Arabic (regular and bold, SIL Open Font License). Chinese, Japanese and Korean fonts are too large to include: install one here if your tables use those scripts.', '404ops-data-tables' ) . '</p>';

		if ( null !== $record ) {
			echo '<p data-testid="csv-tables-pro-pdf-font-installed">';
			printf(
				/* translators: 1: font name, 2: glyph count, 3: file size, 4: checksum prefix. */
				esc_html__( 'Installed font: %1$s, %2$s glyphs, %3$s (SHA-256 %4$s…).', '404ops-data-tables' ),
				'<strong>' . esc_html( $record['name'] ) . '</strong>',
				esc_html( number_format_i18n( $record['glyphs'] ) ),
				esc_html( (string) size_format( $record['bytes'] ) ),
				'<code>' . esc_html( substr( $record['sha256'], 0, 12 ) ) . '</code>'
			);
			echo '</p>';
			if ( 'changed' === $state ) {
				echo '<p class="notice notice-warning inline" data-testid="csv-tables-pro-pdf-font-changed">' . esc_html__( 'The installed font file is missing or no longer matches the file that was uploaded, so PDF exports are not using it. Upload it again, or remove it.', '404ops-data-tables' ) . '</p>';
			}
			printf(
				'<form method="post" action="%1$s">%2$s',
				esc_url( $action ),
				wp_nonce_field( self::NONCE, '_wpnonce', true, false ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field's generated hidden fields.
			);
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION ) );
			printf( '<input type="hidden" name="table" value="%d" />', (int) $table->id() );
			echo '<input type="hidden" name="pdf_font_operation" value="remove" />';
			printf( '<button type="submit" class="button" data-testid="csv-tables-pro-pdf-font-remove">%s</button></form>', esc_html__( 'Remove installed font', '404ops-data-tables' ) );
		}

		printf(
			'<form method="post" action="%1$s" enctype="multipart/form-data" style="margin-top:1em">%2$s',
			esc_url( $action ),
			wp_nonce_field( self::NONCE, '_wpnonce', true, false ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field's generated hidden fields.
		);
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION ) );
		printf( '<input type="hidden" name="table" value="%d" />', (int) $table->id() );
		echo '<input type="hidden" name="pdf_font_operation" value="install" />';
		echo '<p><label for="ops404-dt-pdf-font-file">' . esc_html( null === $record ? __( 'Install a font', '404ops-data-tables' ) : __( 'Replace the installed font', '404ops-data-tables' ) ) . '</label> ';
		printf( '<input type="file" id="ops404-dt-pdf-font-file" name="%s" accept=".ttf,font/ttf,font/sfnt" data-testid="csv-tables-pro-pdf-font-file" /> ', esc_attr( self::FIELD ) );
		printf( '<button type="submit" class="button" data-testid="csv-tables-pro-pdf-font-upload">%s</button></p>', esc_html__( 'Install font', '404ops-data-tables' ) );
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: the server's upload size limit, formatted. */
				__( 'A single TrueType file (.ttf) whose licence allows embedding, for example Noto Sans SC, TC, JP or KR Regular from Google Fonts (use the file in the download\'s "static" folder). Up to %s on this server. The font is checked before it is kept and its checksum is verified at every export. An installed font has one weight: bold text in it (the header row, group headings and subtotals) is drawn with a synthesized bold.', '404ops-data-tables' ),
				size_format( min( wp_max_upload_size(), TrueTypeFont::MAX_BYTES ) )
			)
		) . '</p>';
		echo '</form></div>';
	}

	/** @return array{table:int,params:array<string,string>} */
	private static function notice( int $table, string $text ): array {
		return array(
			'table'  => $table,
			'params' => array( self::NOTICE_PARAM => rawurlencode( $text ) ),
		);
	}

	/** @return array{table:int,params:array<string,string>} */
	private static function error( int $table, string $text ): array {
		return array(
			'table'  => $table,
			'params' => array( self::ERROR_PARAM => rawurlencode( $text ) ),
		);
	}
}
