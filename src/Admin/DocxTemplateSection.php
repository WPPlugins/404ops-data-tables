<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Admin\TableEditorScreen;
use Ops404DataTables\Export\DocxTemplate;
use Ops404DataTables\Export\TemplateRefused;
use Ops404DataTables\Table\TableDef;
use Ops404DataTables\Export\DocxTemplates;

defined( 'ABSPATH' ) || exit;

/**
 * The Export tab's "Word template" section (dt#29): the ONE place an admin
 * installs a Word template (.dotx) whose styles, header and footer Word
 * report exports use (tables opt in on the Export tab).
 *
 * Built exactly like `PdfFontSection`, for the same reasons: its own
 * multipart forms after the table editor form, posting to admin-post.
 * The Word template is read from PHP's temporary upload and validated
 * before its encrypted contents are stored.
 *
 * @since 3.28.0
 */
final class DocxTemplateSection {

	public const ACTION = 'ops404_data_tables_docx_template';
	public const NONCE  = 'ops404_data_tables_docx_template_write';
	public const FIELD  = 'docx_template_file';

	public const NOTICE_PARAM = 'docx_template_notice';
	public const ERROR_PARAM  = 'docx_template_error';

	public function register(): void {
		add_action( TableEditorScreen::AFTER_FORM_HOOK, array( $this, 'render' ), 11, 2 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/** The admin-post entry: decide, then redirect back to the Export tab. */
	public function handle(): void {
		$outcome = $this->decide();
		wp_safe_redirect( add_query_arg( $outcome['params'], admin_url( 'admin.php?page=' . Menu::SLUG_EDIT . '&tab=' . ExportTab::TAB . '&table=' . $outcome['table'] ) ) );
		exit;
	}

	/**
	 * The whole decision, without the redirect (testable): gates, then
	 * install or remove. Dies on a gate failure.
	 *
	 * @return array{table:int,params:array<string,string>}
	 */
	public function decide(): array {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) || ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE );

		$table     = isset( $_POST['table'] ) ? absint( wp_unslash( $_POST['table'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$operation = isset( $_POST['docx_template_operation'] ) ? sanitize_key( wp_unslash( $_POST['docx_template_operation'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.

		if ( 'remove' === $operation ) {
			if ( ! DocxTemplates::remove() ) {
				return self::outcome( $table, self::ERROR_PARAM, __( 'The Word template could not be removed. Please try again.', '404ops-data-tables' ) );
			}
			return self::outcome( $table, self::NOTICE_PARAM, __( 'Removed the Word template. Word exports use the plugin\'s own styles and page-number footer again.', '404ops-data-tables' ) );
		}
		if ( 'install' !== $operation ) {
			return self::outcome( $table, self::ERROR_PARAM, __( 'Nothing was changed.', '404ops-data-tables' ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- the array's error/tmp_name are inspected below and the BYTES are validated as a template before anything is kept; the nonce ran above.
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
			return self::outcome( $table, self::ERROR_PARAM, self::refusal_message( TemplateRefused::TOO_LARGE ) );
		}
		$tmp = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		if ( is_array( $error ) || UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return self::outcome( $table, self::ERROR_PARAM, __( 'Choose a Word template file (.dotx) to install.', '404ops-data-tables' ) );
		}

		$adopted = DocxTemplates::install( $tmp );
		if ( isset( $adopted['error'] ) || ! isset( $adopted['record'] ) ) {
			return self::outcome( $table, self::ERROR_PARAM, self::refusal_message( (string) ( $adopted['error'] ?? TemplateRefused::NOT_ZIP ) ) );
		}

		return self::outcome(
			$table,
			self::NOTICE_PARAM,
			sprintf(
				/* translators: %s: what the template provides, e.g. "styles, header, footer". */
				__( 'Installed the Word template (%s). Tables that use it print their Word exports with its styles, header and footer.', '404ops-data-tables' ),
				$adopted['record']['summary']
			)
		);
	}

	/** The admin-facing sentence for each refusal reason. */
	public static function refusal_message( string $reason ): string {
		switch ( $reason ) {
			case TemplateRefused::STORAGE:
				return __( 'The Word template could not be saved securely. Check that WordPress can write to the uploads folder, then try again.', '404ops-data-tables' );
			case TemplateRefused::TOO_LARGE:
				return sprintf(
					/* translators: %s: the size limit, formatted. */
					__( 'That template, or a part or image inside it, is larger than the report reads (the file may be at most %s).', '404ops-data-tables' ),
					size_format( DocxTemplate::MAX_BYTES )
				);
			case TemplateRefused::NOT_ZIP:
				return __( 'That file is not a Word template: it is not a valid .dotx or .docx file, or it is damaged.', '404ops-data-tables' );
			case TemplateRefused::UNSAFE_ZIP:
				return __( 'That file is packed in a way the template reader does not accept (encrypted, oversized when unpacked, or with unusual file names). Save it again from Word as a .dotx file.', '404ops-data-tables' );
			case TemplateRefused::NOT_WORD:
				return __( 'That file is not a Word document or template, or a part it names is missing.', '404ops-data-tables' );
			case TemplateRefused::MACROS:
				return __( 'That template contains macros or ActiveX controls, which are never used. Save it as a Word Template (.dotx), not a macro-enabled template (.dotm).', '404ops-data-tables' );
			case TemplateRefused::UNSAFE_XML:
				return __( 'That template contains XML the reader does not accept (a document type declaration, entities, or malformed markup).', '404ops-data-tables' );
			case TemplateRefused::EXTERNAL:
				return __( 'That template\'s header or footer links to something outside the file (a web image or address). Insert pictures into the header and footer instead of linking them, then save the template again.', '404ops-data-tables' );
			case TemplateRefused::FIELDS:
				return __( 'That template\'s header or footer uses a field other than page numbers, dates or the title. Remove the other fields, then save the template again.', '404ops-data-tables' );
		}

		return __( 'That template\'s header or footer contains embedded objects or controls, or a picture that is not PNG, JPEG or GIF.', '404ops-data-tables' );
	}

	/** The section, on the Export tab only. Render-only; every write goes through handle(). */
	public function render( TableDef $table, string $tab = '' ): void {
		if ( ExportTab::TAB !== $tab || ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$record = DocxTemplates::installed();
		$action = admin_url( 'admin-post.php' );

		echo '<div class="o4dt-docx-template" data-testid="csv-tables-pro-docx-template">';
		echo '<h2>' . esc_html__( 'Word template (all tables)', '404ops-data-tables' ) . '</h2>';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only render of this section's own PRG redirect message; sanitized here, escaped below.
		$message = array(
			'notice-success' => isset( $_GET[ self::NOTICE_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::NOTICE_PARAM ] ) ) : '',
			'notice-error'   => isset( $_GET[ self::ERROR_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::ERROR_PARAM ] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		foreach ( $message as $class => $text ) {
			if ( '' !== $text ) {
				printf( '<div class="notice %1$s inline" data-testid="csv-tables-pro-docx-template-message"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $text ) );
			}
		}
		echo '<p class="description">' . esc_html__( 'A Word template (.dotx) whose styles, theme, header and footer the Word report exports of tables that opt in (above) use. It is checked before it is kept: macros, ActiveX, embedded objects, linked images and fields other than page numbers, dates and the title are refused, and its checksum and contents are verified again at every export. The template\'s body text is not used; PDF exports are not affected.', '404ops-data-tables' ) . '</p>';

		if ( null !== $record ) {
			echo '<p data-testid="csv-tables-pro-docx-template-installed">';
			printf(
				/* translators: 1: what the template provides, 2: file size, 3: checksum prefix. */
				esc_html__( 'Installed template: %1$s, %2$s (SHA-256 %3$s…).', '404ops-data-tables' ),
				'<strong>' . esc_html( $record['summary'] ) . '</strong>',
				esc_html( (string) size_format( $record['bytes'] ) ),
				'<code>' . esc_html( substr( $record['sha256'], 0, 12 ) ) . '</code>'
			);
			echo '</p>';
			if ( 'changed' === DocxTemplates::state() ) {
				echo '<p class="notice notice-warning inline" data-testid="csv-tables-pro-docx-template-changed">' . esc_html__( 'The installed template file is missing or no longer matches the file that was uploaded, so Word exports are not using it. Upload it again, or remove it.', '404ops-data-tables' ) . '</p>';
			}
			printf(
				'<form method="post" action="%1$s">%2$s',
				esc_url( $action ),
				wp_nonce_field( self::NONCE, '_wpnonce', true, false ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field's generated hidden fields.
			);
			printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION ) );
			printf( '<input type="hidden" name="table" value="%d" />', (int) $table->id() );
			echo '<input type="hidden" name="docx_template_operation" value="remove" />';
			printf( '<button type="submit" class="button" data-testid="csv-tables-pro-docx-template-remove">%s</button></form>', esc_html__( 'Remove the Word template', '404ops-data-tables' ) );
		}

		printf(
			'<form method="post" action="%1$s" enctype="multipart/form-data" style="margin-top:1em">%2$s',
			esc_url( $action ),
			wp_nonce_field( self::NONCE, '_wpnonce', true, false ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_nonce_field's generated hidden fields.
		);
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::ACTION ) );
		printf( '<input type="hidden" name="table" value="%d" />', (int) $table->id() );
		echo '<input type="hidden" name="docx_template_operation" value="install" />';
		echo '<p><label for="ops404-dt-docx-template-file">' . esc_html( null === $record ? __( 'Install a template', '404ops-data-tables' ) : __( 'Replace the template', '404ops-data-tables' ) ) . '</label> ';
		printf( '<input type="file" id="ops404-dt-docx-template-file" name="%s" accept=".dotx,.docx" data-testid="csv-tables-pro-docx-template-file" /> ', esc_attr( self::FIELD ) );
		printf( '<button type="submit" class="button" data-testid="csv-tables-pro-docx-template-upload">%s</button></p>', esc_html__( 'Install template', '404ops-data-tables' ) );
		echo '</form></div>';
	}

	/** @return array{table:int,params:array<string,string>} */
	private static function outcome( int $table, string $param, string $text ): array {
		return array(
			'table'  => $table,
			'params' => array( $param => rawurlencode( $text ) ),
		);
	}
}
