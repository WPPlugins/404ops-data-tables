<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sheets;

use Ops404DataTables\Sync\JsonRemoteSource;

defined( 'ABSPATH' ) || exit;

/**
 * Reads cell values from one Google spreadsheet through the Sheets v4
 * REST API (`GET /v4/spreadsheets/{id}/values/{range}`), authenticated
 * with a service-account bearer token.
 *
 * BOUNDED EXACTLY LIKE THE OTHER REMOTE SOURCES. The JSON URL source's
 * numbers are the precedent and the numbers used here: a 10 MiB response
 * cap (`JsonRemoteSource::MAX_TOTAL_BYTES`), a 50 000-row cap
 * (`PreparedJson::MAX_ROWS`) and a 100-column cap (`JsonMapping::MAX_FIELDS`).
 * `limit_response_size` is passed AND the body length is re-checked, for
 * the same reason `RemoteSource` re-checks it: the cURL transport honours
 * the cap but it is not guaranteed across every transport, and truncating
 * instead of failing would import a sheet cut off mid-row. A sheet that
 * genuinely needs more than this should be published as an extract, not
 * streamed into a WordPress table.
 *
 * WHAT LEAVES THE SITE: the bearer token (minted from the stored service
 * account) and the spreadsheet id + range the admin chose. Nothing about
 * this site -- no table data, no visitor data, no site URL beyond the
 * standard User-Agent -- is sent to Google. The User-Agent identifies the
 * fetch in the source server's logs, exactly as `RemoteSource` documents.
 *
 * VALUES ARE VERBATIM STRINGS. The values API's FORMATTED_VALUE render (the
 * default, requested explicitly here) returns every cell the way the sheet
 * displays it: numbers carry their display format, dates are display
 * strings, and a formula comes back as its computed, displayed value --
 * never its source. There are no types to map, so nothing is coerced:
 * typing happens later, once, through the import's own `TypeDetector`.
 *
 * @since 2.9.0
 */
final class SheetsValuesClient {

	/** Response body ceiling, mirroring the JSON source's total download cap. */
	public const MAX_BYTES = JsonRemoteSource::MAX_TOTAL_BYTES; // 10 MiB.

	/** Row ceiling, mirroring the JSON source's projected-row cap. */
	public const MAX_ROWS = 50000;

	/** Column ceiling, mirroring the JSON source's mapped-field cap. */
	public const MAX_COLUMNS = 100;

	/**
	 * The range used when the admin names no tab and no range: an unbounded
	 * column range with no sheet name, which the values API resolves
	 * against the spreadsheet's FIRST sheet and returns every populated
	 * cell of. Trailing empty columns cost nothing -- the API omits empty
	 * trailing cells per row, and the 10 MiB / 50k-row caps bound a
	 * pathological sheet either way.
	 */
	public const DEFAULT_RANGE = 'A:ZZ';

	/** A hung Sheets API must not hold a request (or a cron worker). */
	public const TIMEOUT_SECONDS = 20;

	private const API_ROOT = 'https://sheets.googleapis.com/v4/spreadsheets/';

	private TokenClient $tokens;

	public function __construct( ?TokenClient $tokens = null ) {
		$this->tokens = $tokens ?? new TokenClient();
	}

	/**
	 * Fetches the grid. The id is normalized first (a full-URL paste is
	 * unwrapped; anything id-shaped-but-wrong is refused). Rows are arrays
	 * of verbatim strings with trailing empty cells trimmed; the caller
	 * (the source service) decides headers, padding and column mapping.
	 *
	 * @return array<int,array<int,string>>
	 * @throws SheetsException Classified: not found (404), access denied
	 *                         (403), auth refused twice in a row (401),
	 *                         unreachable, over a cap, or an unusable body.
	 */
	public function values( ServiceAccount $account, string $spreadsheet_id, string $range ): array {
		$id = self::normalize_spreadsheet_id( $spreadsheet_id );

		return $this->fetch( $account, $id, $range, false );
	}

	/**
	 * @param bool $retried True on the one 401 retry: the cached token was
	 *                      discarded and a fresh one was fetched already.
	 * @return array<int,array<int,string>>
	 */
	private function fetch( ServiceAccount $account, string $spreadsheet_id, string $range, bool $retried ): array {
		$token = $this->tokens->token( $account );

		$range_value = '' === trim( $range ) ? self::DEFAULT_RANGE : trim( $range );

		$response = wp_remote_get(
			self::API_ROOT . rawurlencode( $spreadsheet_id ) . '/values/' . rawurlencode( $range_value ) . '?majorDimension=ROWS&valueRenderOption=FORMATTED_VALUE',
			array(
				'timeout'             => self::TIMEOUT_SECONDS,
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::MAX_BYTES + 1,
				'decompress'          => false,
				'cookies'             => array(),
				'headers'             => array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $token,
				),
				// Identifies the fetch in Google's logs, exactly as
				// RemoteSource's own fetch does for every URL source.
				'user-agent'          => '404ops-data-tables/' . OPS404_DATA_TABLES_VERSION . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( sprintf( /* translators: %s: the error reported by the HTTP request. */ esc_html__( 'Google Sheets could not be reached: %s. Check the site\'s outbound HTTPS connection and try again.', '404ops-data-tables' ), esc_html( $response->get_error_message() ) ), SheetsException::KIND_UNREACHABLE );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( 401 === $code && ! $retried ) {
			// The cached token is the only thing that can go stale quietly:
			// drop it, fetch a fresh one, and try exactly once more. A 401
			// on a FRESH token is a real credential problem, not a cache
			// problem, and the retry's own failure is reported below.
			TokenClient::clear_cache();

			return $this->fetch( $account, $spreadsheet_id, $range, true );
		}

		if ( 401 === $code ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'Google rejected the access token even though it was just issued. Re-run Test connection on the Google Sheets screen; if it repeats, the service account may have been deleted or disabled in Google Cloud Console.', '404ops-data-tables' ), SheetsException::KIND_AUTH );
		}

		if ( 404 === $code ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'Google has no spreadsheet with that ID. It may have been deleted, or the ID pasted into this table\'s source is not the long string from the sheet\'s own URL between /d/ and /edit.', '404ops-data-tables' ), SheetsException::KIND_NOT_FOUND );
		}

		if ( 403 === $code ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'Google denied access to the spreadsheet. Share it again with the service account\'s email address (shown on the Google Sheets screen) -- Viewer access is enough -- and make sure the Sheets API is enabled for the project the key came from.', '404ops-data-tables' ), SheetsException::KIND_AUTH );
		}

		if ( $code < 200 || $code >= 300 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( sprintf( /* translators: %s: HTTP status code. */ esc_html__( 'The Google Sheets API answered %s rather than values. Try again; if it repeats, the request may exceed Google\'s own limits for this spreadsheet.', '404ops-data-tables' ), esc_html( (string) $code ) ), SheetsException::KIND_REMOTE );
		}

		if ( strlen( $body ) > self::MAX_BYTES ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( sprintf( /* translators: %s: a human-readable size, e.g. "10 MB". */ esc_html__( 'That spreadsheet range is larger than the %s limit this plugin fetches. Export a smaller range: give a specific tab or A1 range in the source settings.', '404ops-data-tables' ), esc_html( (string) size_format( self::MAX_BYTES ) ) ), SheetsException::KIND_LIMITED );
		}

		return $this->parse( $body );
	}

	/**
	 * A spreadsheet id is the long opaque string in the sheet's own URL.
	 * Validating its SHAPE before it is interpolated into the API URL keeps
	 * path traversal and query injection out of the endpoint: a real id is
	 * letters, digits, dashes and underscores only.
	 *
	 * @throws SheetsException KIND_CONFIG naming what to paste instead.
	 */
	/**
	 * A spreadsheet id is the long opaque string in the sheet's own URL.
	 * Validating its SHAPE before it is interpolated into the API URL keeps
	 * path traversal and query injection out of the endpoint: a real id is
	 * letters, digits, dashes and underscores only.
	 *
	 * Returns the NORMALIZED id -- the common paste of the whole
	 * spreadsheet URL is unwrapped to the id itself, so the fetch and the
	 * stored descriptor both carry the bare id.
	 *
	 * @throws SheetsException KIND_CONFIG naming what to paste instead.
	 */
	public static function normalize_spreadsheet_id( string $raw ): string {
		$id = trim( $raw );

		if ( '' === $id ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'Paste the spreadsheet\'s ID -- the long string in its URL between /d/ and /edit.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		// A common paste is the WHOLE URL. That is fixable, not fatal: take
		// the /d/<id>/ segment out of it rather than sending the admin away.
		if ( str_contains( $id, '/' ) ) {
			if ( 1 === preg_match( '#/d/([A-Za-z0-9_-]+)#', $id, $m ) ) {
				$id = $m[1];
			} else {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
				throw new SheetsException( esc_html__( 'That looks like a spreadsheet URL, but not one Google Sheets produced. Paste the ID itself -- the long string between /d/ and /edit in the URL.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
			}
		}

		if ( strlen( $id ) > 128 || 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $id ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'That is not a Google spreadsheet ID. It is the long string of letters, numbers, dashes and underscores in the sheet\'s URL between /d/ and /edit.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		return $id;
	}

	/**
	 * Decodes and bounds the response body.
	 *
	 * @return array<int,array<int,string>>
	 * @throws SheetsException KIND_REMOTE on a body that is not a values
	 *                         response; KIND_LIMITED on a grid over the caps.
	 */
	private function parse( string $body ): array {
		$data = json_decode( $body, true, 64 );
		if ( ! is_array( $data ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'Google answered, but the answer was not the values document the Sheets API promises. Try again; if it repeats, check the site\'s proxy or security plugins for response rewriting.', '404ops-data-tables' ), SheetsException::KIND_REMOTE );
		}

		$rows = $data['values'] ?? array();
		if ( ! is_array( $rows ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'Google answered, but the answer was not the values document the Sheets API promises. Try again; if it repeats, check the site\'s proxy or security plugins for response rewriting.', '404ops-data-tables' ), SheetsException::KIND_REMOTE );
		}

		// No "values" key at all IS a meaningful answer (an empty tab, or a
		// range with no populated cells) -- the API returns 200 with the
		// field omitted. An empty grid flows through so the import layer can
		// state what that means for the table.
		if ( count( $rows ) > self::MAX_ROWS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( sprintf( /* translators: %s: the row limit, formatted per the site locale. */ esc_html__( 'That range holds more than %1$s rows, which is this plugin\'s import limit. Give a narrower range (an A1 span) or split the sheet.', '404ops-data-tables' ), esc_html( number_format_i18n( self::MAX_ROWS ) ) ), SheetsException::KIND_LIMITED );
		}

		$grid = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
				throw new SheetsException( esc_html__( 'Google answered, but the answer was not the values document the Sheets API promises. Try again; if it repeats, check the site\'s proxy or security plugins for response rewriting.', '404ops-data-tables' ), SheetsException::KIND_REMOTE );
			}

			$cells = array();
			foreach ( $row as $cell ) {
				if ( null === $cell ) {
					$cells[] = '';

					continue;
				}
				if ( is_scalar( $cell ) ) {
					$cells[] = (string) $cell;

					continue;
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
				throw new SheetsException( esc_html__( 'Google answered with a value this import cannot carry (a nested object rather than a cell). Try a narrower range, and check whether a Sheets add-on is writing non-cell content into the tab.', '404ops-data-tables' ), SheetsException::KIND_REMOTE );
			}

			// Trailing empty cells are trimmed here, ONCE: the values API
			// omits them inconsistently (padded in some ranges, omitted in
			// whole-sheet reads), and every layer below wants the same
			// shape -- cells that exist are meaningful, cells after the
			// last non-empty one are not.
			$last = count( $cells ) - 1;
			while ( $last >= 0 && '' === $cells[ $last ] ) {
				unset( $cells[ $last ] );
				--$last;
			}

			$grid[] = array_values( $cells );
		}

		foreach ( $grid as $row ) {
			if ( count( $row ) > self::MAX_COLUMNS ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
				throw new SheetsException( sprintf( /* translators: %s: the column limit, formatted per the site locale. */ esc_html__( 'That range holds more than %1$s columns, which is this plugin\'s import limit. Give a narrower range (an A1 span) or split the sheet.', '404ops-data-tables' ), esc_html( number_format_i18n( self::MAX_COLUMNS ) ) ), SheetsException::KIND_LIMITED );
			}
		}

		return $grid;
	}
}
