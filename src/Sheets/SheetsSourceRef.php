<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sheets;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Sync\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * The stored source descriptor for a Google Sheets table: which
 * spreadsheet, which range inside it, and whether its first row is
 * labels. Stored as the table's `source_ref` (JSON), so a refresh
 * re-reads the SAME sheet through the SAME shape -- the exact pattern
 * `FileSourceRef` and `JsonSourceConfig` use for their own sources.
 *
 * Plain JSON with a version field, never serialized objects: the option
 * and DB rows of this plugin must stay readable without its classes.
 *
 * @since 2.9.0
 */
final class SheetsSourceRef {

	private const VERSION = 1;

	private string $spreadsheet_id;
	private string $range;
	private bool $first_row_is_header;

	private function __construct( string $spreadsheet_id, string $range, bool $first_row_is_header ) {
		$this->spreadsheet_id      = $spreadsheet_id;
		$this->range               = $range;
		$this->first_row_is_header = $first_row_is_header;
	}

	/**
	 * Validates the spreadsheet id shape at construction, so every writer
	 * (import, refresh) and every reader of a stored ref answers the same
	 * question. The range is stored verbatim: the A1 grammar belongs to
	 * Google, and the values client's URL-encoding is what bounds it.
	 *
	 * @throws ImportException When the descriptor would not resolve to a
	 *                         real Sheets request.
	 */
	public static function from_parts( string $spreadsheet_id, string $range, bool $first_row_is_header ): self {
		try {
			// Normalizing here means a full-URL paste stores the BARE id in
			// the descriptor: the stored ref is what a refresh re-reads, and
			// it must name a real spreadsheet, not whatever shape was pasted.
			$normalized = SheetsValuesClient::normalize_spreadsheet_id( $spreadsheet_id );
		} catch ( SheetsException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is re-thrown verbatim from the values client, whose messages are esc_html__()-escaped translated text at their mint; the other arguments are an int code and the previous exception.
			throw new ImportException( $error->getMessage(), 0, $error );
		}

		if ( strlen( $range ) > 512 ) {
			throw new ImportException(
				esc_html__( 'The tab or range is too long to be an A1 range. Give a tab name, or a range like Sheet1!A1:Z99.', '404ops-data-tables' )
			);
		}

		if ( str_contains( $range, "\0" ) || str_contains( $range, "\n" ) || str_contains( $range, "\r" ) ) {
			throw new ImportException(
				esc_html__( 'The tab or range contains characters an A1 range cannot have. Give a tab name, or a range like Sheet1!A1:Z99.', '404ops-data-tables' )
			);
		}

		return new self( $normalized, trim( $range ), $first_row_is_header );
	}

	/**
	 * @throws ImportException When the stored ref is not a Sheets
	 *                         descriptor at all.
	 */
	public static function from_json( string $json ): self {
		$decoded = json_decode( $json, true );

		if ( ! is_array( $decoded )
			|| ( isset( $decoded['v'] ) && self::VERSION !== (int) $decoded['v'] )
			|| ! isset( $decoded['spreadsheet_id'], $decoded['header'] )
			|| ! is_string( $decoded['spreadsheet_id'] )
			|| ( isset( $decoded['range'] ) && ! is_string( $decoded['range'] ) ) ) {
			throw new ImportException(
				esc_html__( 'This table\'s Google Sheets source reference is unreadable, so it cannot be refreshed through the stored service account. Import the sheet again as a new table.', '404ops-data-tables' )
			);
		}

		$range = isset( $decoded['range'] ) ? $decoded['range'] : '';

		return self::from_parts( $decoded['spreadsheet_id'], $range, true === $decoded['header'] );
	}

	public function to_json(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Internal deterministic encoding of already-validated fields.
		return (string) json_encode(
			array(
				'v'              => self::VERSION,
				'spreadsheet_id' => $this->spreadsheet_id,
				'range'          => $this->range,
				'header'         => $this->first_row_is_header,
			)
		);
	}

	/** The source_type this descriptor belongs to -- a guard, not a default. */
	public function source_type(): string {
		return Sources::SHEETS;
	}

	public function spreadsheet_id(): string {
		return $this->spreadsheet_id;
	}

	/** '' means the whole first sheet (the values client substitutes its default). */
	public function range(): string {
		return $this->range;
	}

	public function first_row_is_header(): bool {
		return $this->first_row_is_header;
	}
}
