<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sheets;

defined( 'ABSPATH' ) || exit;

/**
 * Exchanges a service-account JWT for a Google OAuth access token, with a
 * short-lived cache so a refresh of many sheets does not re-sign and
 * re-exchange one token per request.
 *
 * THE REQUEST IS THE RFC. `POST https://oauth2.googleapis.com/token` with
 * `grant_type=urn:ietf:params:oauth:grant-type:jwt-bearer` and
 * `assertion=<jwt>` (RFC 7523 section 2.1), body form-encoded. The
 * endpoint is the credential's own `token_uri` -- which
 * `ServiceAccount::from_json()` has already constrained to HTTPS -- so a
 * key file that names a different (still-Google) token endpoint keeps
 * working without a rewrite here.
 *
 * CLASSIFIED FAILURES, because "the token was refused" is not an answer an
 * admin can act on. Google's own `error` code names the cause
 * (`invalid_client` = the account/key pair does not match a real service
 * account; `invalid_grant` = the key was revoked, or the server clock is
 * wrong by more than a few minutes -- a classic shared-host failure), and
 * each gets its own sentence naming what to DO. None of the messages carry
 * credential material.
 *
 * THE CACHE IS A TRANSIENT, not an option: it holds a bearer token valid
 * for minutes, and a site that stops using the source should never see a
 * stale token survive an uninstall -- the `_transient_ops404_data_tables_%`
 * sweep already covers it. Expiry is read from Google's own `expires_in`
 * with a safety skew, and a token is never served past it.
 *
 * @since 2.9.0
 */
final class TokenClient {

	/** Transient holding the cached token + its absolute expiry. */
	public const TRANSIENT = 'ops404_data_tables_sheets_token';

	/** Cached tokens are retired this many seconds before Google's own expiry. */
	public const CACHE_SKEW_SECONDS = 120;

	/** A hung token endpoint must not hold a request (or a cron worker). */
	public const TIMEOUT_SECONDS = 15;

	/** Token responses are a few hundred bytes; anything larger is not one. */
	public const MAX_RESPONSE_BYTES = 65536;

	/** Cap on the cached token value, so a corrupt response cannot grow the transient. */
	private const MAX_TOKEN_BYTES = 4096;

	/**
	 * Returns a valid access token, from the cache when it holds one that
	 * has not reached its skewed expiry, and from Google otherwise.
	 *
	 * @throws SheetsException Classified per the class docblock.
	 */
	public function token( ServiceAccount $account ): string {
		$cached = get_transient( self::TRANSIENT );

		if ( is_array( $cached ) && isset( $cached['token'], $cached['expires'] )
			&& is_string( $cached['token'] ) && '' !== $cached['token']
			&& is_int( $cached['expires'] ) && $cached['expires'] > time()
			&& strlen( $cached['token'] ) <= self::MAX_TOKEN_BYTES ) {
			return $cached['token'];
		}

		return $this->fresh_token( $account );
	}

	/**
	 * Always fetches a fresh token, bypassing (and replacing) the cache.
	 * This is what "Test connection" calls: the point of that button is to
	 * prove the endpoint accepts the credentials NOW, not that a cache
	 * could answer.
	 *
	 * @throws SheetsException Classified per the class docblock.
	 */
	public function fresh_token( ServiceAccount $account ): string {
		$now = time();
		$jwt = GoogleJwt::sign( $account, array( ServiceAccount::SCOPE_READONLY ), $now );

		$response = wp_remote_post(
			$account->token_uri(),
			array(
				'timeout'             => self::TIMEOUT_SECONDS,
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'body'                => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
				'headers'             => array(
					'Accept' => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( sprintf( /* translators: %s: the error reported by the HTTP request. */ esc_html__( 'Google\'s token endpoint could not be reached: %s. Check the site\'s outbound HTTPS connection and try again.', '404ops-data-tables' ), esc_html( $response->get_error_message() ) ), SheetsException::KIND_UNREACHABLE );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );
		$data = is_array( $data ) ? $data : array();

		if ( $code < 200 || $code >= 300 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw $this->refused( $code, $data );
		}

		$access  = isset( $data['access_token'] ) && is_string( $data['access_token'] ) ? $data['access_token'] : '';
		$expires = isset( $data['expires_in'] ) && is_numeric( $data['expires_in'] ) ? (int) $data['expires_in'] : 0;

		if ( '' === $access || strlen( $access ) > self::MAX_TOKEN_BYTES ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'Google answered the token request, but the answer was not a usable token. Try again; if it repeats, the key file may be for a different account than it claims.', '404ops-data-tables' ), SheetsException::KIND_REMOTE );
		}

		set_transient(
			self::TRANSIENT,
			array(
				'token'   => $access,
				'expires' => time() + max( 0, $expires ) - self::CACHE_SKEW_SECONDS,
			),
			max( 1, max( 0, $expires ) - self::CACHE_SKEW_SECONDS )
		);

		return $access;
	}

	/**
	 * Drops the cached token. Called when the Sheets API answers 401 with
	 * the cached value: the cache can only be stale, never wrong in a way
	 * a retry cannot fix.
	 */
	public static function clear_cache(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * A non-2xx token answer, translated into the sentence an admin can act
	 * on. The raw `error_description` is never interpolated: it is
	 * unbounded provider text, and Google's own error CODE is the
	 * actionable part.
	 *
	 * @param array<string,mixed> $data
	 */
	private function refused( int $code, array $data ): SheetsException {
		$code_name = isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : '';

		$by_error = array(
			'invalid_client'      => __( 'Google does not recognise this service account (invalid_client): the client email and the private key do not match a real account, or the key was deleted. Create a fresh key in Google Cloud Console and paste it again.', '404ops-data-tables' ),
			'invalid_grant'       => __( 'Google rejected the token request (invalid_grant). Either the key was revoked in Google Cloud Console, or this server\'s clock is more than a few minutes off -- server time drift is the most common cause on shared hosting.', '404ops-data-tables' ),
			'unauthorized_client' => __( 'Google refused the account (unauthorized_client): the service account is blocked from OAuth token exchange in this project. Check the service account\'s status in Google Cloud Console.', '404ops-data-tables' ),
		);

		if ( '' !== $code_name && isset( $by_error[ $code_name ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated identifiers are esc_html()'d); the second argument is an internal outcome kind code, never output.
			return new SheetsException( esc_html( $by_error[ $code_name ] ), SheetsException::KIND_AUTH );
		}

		$detail = '' !== $code_name
			? sprintf(
				/* translators: %s: Google's machine error code. */
				esc_html__( 'code %s', '404ops-data-tables' ),
				esc_html( $code_name )
			)
			: '';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text; the interpolated values are esc_html()'d or (int)-cast, never raw provider text.
		return new SheetsException( sprintf( /* translators: 1: HTTP status code, 2: Google's error code, if any. */ esc_html__( 'Google refused the token request (HTTP %1$s%2$s). Check the service account and its key in Google Cloud Console, then try again.', '404ops-data-tables' ), esc_html( (string) $code ), '' !== $detail ? ' ' . $detail : '' ), SheetsException::KIND_AUTH );
	}
}
