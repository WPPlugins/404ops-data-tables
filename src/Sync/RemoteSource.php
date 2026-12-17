<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\CsvReader;
use Ops404DataTables\Import\ImportException;

/**
 * Fetches a table's rows from a public HTTP or HTTPS URL.
 *
 * This is the source that makes a SCHEDULE worth having. A CSV or Excel file
 * uploaded through the import screen is a one-off: `wp_handle_upload()`'s file
 * is read and dropped, so there is nothing to go back to an hour later. A URL
 * is re-readable by definition, which is why "auto refresh from a URL" is the
 * feature every competitor charges for and the one thing `Scheduler` needs to
 * be more than a cron job with nothing to run.
 *
 * SECURITY. This is a URL supplied by an admin and then fetched REPEATEDLY,
 * unattended, by the server itself. That is textbook SSRF: the payoff is not
 * one response but a standing capability to reach anything the host can reach,
 * long after whoever set it up has gone.
 *
 * `wp_safe_remote_get()` is the whole defence and it is not optional here. It
 * runs the URL through `wp_http_validate_url()`, which rejects a non-http(s)
 * scheme, a login/password in the authority, a non-standard port, and -- the
 * part that matters -- any host resolving into private or loopback space,
 * unless the site owner has deliberately opened it with
 * `http_request_host_is_external`. It also refuses to follow a redirect out of
 * that same policy, which is what stops a public URL 302-ing to 169.254.169.254
 * on the second fetch, after review.
 *
 * The `reject_unsafe_urls` argument is passed anyway rather than relied on
 * implicitly: `wp_safe_remote_get()` sets it, but a plugin filtering
 * `http_request_args` can drop it, and a source that is safe only while no
 * other plugin misbehaves is not safe.
 */
final class RemoteSource {

	/**
	 * Hard ceiling on a fetched body.
	 *
	 * Not a preference. This runs on cron with no user watching, and the
	 * response body is held in memory as one string before it is parsed --
	 * so an endpoint that grows, or one that answers a 4GB file to a
	 * scheduled GET, takes the site down rather than failing an import.
	 * Streaming to a temp file would raise the ceiling but not remove it;
	 * this is the number a shared host can survive.
	 */
	public const MAX_BYTES = 20971520; // 20 MiB.

	/** Cron gets a short one: a hung endpoint must not hold a cron worker. */
	public const TIMEOUT_SECONDS = 20;

	/**
	 * @throws ImportException With a message written for the admin who set the URL.
	 */
	public static function fetch( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			throw new ImportException( esc_html__( 'This table has no source URL to sync from.', '404ops-data-tables' ) );
		}

		// Checked here as well as inside wp_safe_remote_get() so the admin
		// gets this sentence at the moment they save a bad URL, rather than a
		// generic failure on a cron run they are not watching.
		if ( ! self::is_allowed( $url ) ) {
			throw new ImportException(
				esc_html__( 'That URL cannot be fetched. It must be a public http:// or https:// address — WordPress blocks addresses on your own private network to stop a scheduled fetch being used to reach things it should not.', '404ops-data-tables' )
			);
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT_SECONDS,
				'redirection'         => 3,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::MAX_BYTES,
				// Identifies the fetch in the source server's logs, so whoever
				// runs it can see who is polling them and how often.
				'user-agent'          => '404ops-data-tables/' . OPS404_DATA_TABLES_VERSION . '; ' . home_url( '/' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: the error reported by the HTTP request. */
					esc_html__( 'The source could not be fetched: %s', '404ops-data-tables' ),
					esc_html( $response->get_error_message() )
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code > 299 ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: HTTP status code. */
					esc_html__( 'The source answered %s rather than a file. If it is a Google Sheet, use File → Share → Publish to web and choose the CSV format; the ordinary sharing link returns a web page, not data.', '404ops-data-tables' ),
					esc_html( (string) $code )
				)
			);
		}

		$body = (string) wp_remote_retrieve_body( $response );

		if ( '' === trim( $body ) ) {
			throw new ImportException( esc_html__( 'The source was reachable but returned nothing.', '404ops-data-tables' ) );
		}

		// `limit_response_size` is honoured by the cURL transport but is not
		// guaranteed across every transport, so the length is checked rather
		// than assumed. Truncating instead of failing would import a file cut
		// off mid-row and PROMOTE it over the good data.
		if ( strlen( $body ) >= self::MAX_BYTES ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: a human-readable file size, e.g. "20 MB". */
					esc_html__( 'The source is larger than the %s limit for scheduled fetches. Publish a smaller extract, or import the file by hand.', '404ops-data-tables' ),
					esc_html( (string) size_format( self::MAX_BYTES ) )
				)
			);
		}

		// An HTML error page served with a 200 is the single most common way
		// this goes wrong -- a Google Sheet shared with the wrong link, a
		// login wall, a CDN interstitial. Parsing it as CSV would "succeed",
		// and promote one row of markup over the table's real data.
		if ( self::looks_like_html( $body ) ) {
			throw new ImportException(
				esc_html__( 'The source returned a web page rather than data. If it is a Google Sheet, use File → Share → Publish to web and choose CSV; if it is behind a login, this plugin cannot reach it.', '404ops-data-tables' )
			);
		}

		return $body;
	}

	/**
	 * @return \Generator<int,string[]>
	 * @throws ImportException If the fetch fails; see fetch().
	 */
	public static function rows( string $url ): \Generator {
		$body = self::fetch( $url );

		// Delimiter is sniffed per fetch, not stored. A publisher who moves
		// from commas to semicolons between runs is not the admin's problem
		// to notice, and CsvReader already answers this question well.
		yield from CsvReader::autodetect( $body )->rows_from_string( $body );
	}

	/**
	 * Whether WordPress will fetch this URL at all.
	 *
	 * Exactly `wp_http_validate_url()`, with no rules of its own: a second,
	 * looser opinion about what is safe would be worse than none, because the
	 * one that decides is the one inside the HTTP call.
	 */
	public static function is_allowed( string $url ): bool {
		return false !== wp_http_validate_url( $url );
	}

	private static function looks_like_html( string $body ): bool {
		$head = strtolower( ltrim( substr( $body, 0, 512 ) ) );

		return str_starts_with( $head, '<!doctype html' )
			|| str_starts_with( $head, '<html' )
			|| str_contains( $head, '<head>' )
			|| str_contains( $head, '<title>' );
	}
}
