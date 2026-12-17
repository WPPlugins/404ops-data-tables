<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sheets;

defined( 'ABSPATH' ) || exit;

/**
 * A parsed Google service-account credential: the value object every
 * Google-facing call in this namespace reads, and the ONLY thing that ever
 * holds the private key outside `CredentialsStore`'s sealed storage.
 *
 * PARSING IS VALIDATION, NOT TRUST. `from_json()` answers exactly three
 * questions -- is this JSON, does it name a service account, can its key be
 * loaded by the PHP openssl extension -- and nothing else. It never makes a
 * network call and never proves the account exists: only the token
 * endpoint can answer that, and `TokenClient` is where that answer is
 * asked. This split is what makes the import form's failures
 * distinguishable: "this text is not a service account key" (here, before
 * anything is stored) versus "Google does not recognise this account"
 * (there, at test time).
 *
 * THE KEY IS CARRIED, NEVER LOGGED. No method of this class returns or
 * renders the private key except `private_key()`, whose only production
 * callers are `GoogleJwt::sign()` (to produce a signature) and
 * `openssl_pkey_get_private()` inside this class itself (to validate it).
 * Nothing string-interpolates it.
 *
 * PHP 8.0 NOTE: signing uses `openssl_sign()` with `OPENSSL_ALGO_SHA256`
 * (RS256) rather than any JWT library, because this plugin ships ZERO
 * composer dependencies and the openssl extension is present on every host
 * that can run WordPress's own HTTPS requests; the fallback-less choice is
 * deliberate and documented at `GoogleJwt`.
 *
 * @since 2.9.0
 */
final class ServiceAccount {

	/** Google's own token endpoint, used when the JSON omits token_uri. */
	public const DEFAULT_TOKEN_URI = 'https://oauth2.googleapis.com/token';

	/** The least-privilege scope this integration needs: read-only. */
	public const SCOPE_READONLY = 'https://www.googleapis.com/auth/spreadsheets.readonly';

	/**
	 * An RSA private key cannot be larger than this. Google-issued keys are
	 * ~1.7 KiB; the bound exists so a hostile paste cannot smuggle megabytes
	 * into the option row, not to reject real keys.
	 */
	public const MAX_JSON_BYTES = 65536;

	private string $project_id;
	private string $client_email;
	private string $private_key;
	private string $token_uri;

	private function __construct( string $project_id, string $client_email, string $private_key, string $token_uri ) {
		$this->project_id   = $project_id;
		$this->client_email = $client_email;
		$this->private_key  = $private_key;
		$this->token_uri    = $token_uri;
	}

	/**
	 * Parses and validates a pasted service-account JSON document.
	 *
	 * @throws SheetsException KIND_CONFIG when the text is not JSON or does
	 *                         not carry the fields a service account needs;
	 *                         KIND_KEY when its private key cannot be loaded.
	 */
	public static function from_json( string $json ): self {
		$json = trim( $json );

		if ( '' === $json ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'Paste the service account\'s JSON key file. Nothing was pasted.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		if ( strlen( $json ) > self::MAX_JSON_BYTES ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( sprintf( /* translators: %s: a human-readable size, e.g. "64 KB". */ esc_html__( 'The pasted text is larger than %s and cannot be a service account key file.', '404ops-data-tables' ), esc_html( (string) size_format( self::MAX_JSON_BYTES ) ) ), SheetsException::KIND_CONFIG );
		}

		$decoded = json_decode( $json, true );
		if ( ! is_array( $decoded ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'The pasted text is not valid JSON. Copy the whole key file Google issued, from the opening { to the closing }, and paste it again.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		$type = isset( $decoded['type'] ) && is_string( $decoded['type'] ) ? $decoded['type'] : '';
		if ( 'service_account' !== $type ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'That JSON is not a service account key (its "type" field is missing or is not "service_account"). In Google Cloud Console, create a service account, add a KEYS key of type JSON, and paste that file.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		$client_email = isset( $decoded['client_email'] ) && is_string( $decoded['client_email'] ) ? trim( $decoded['client_email'] ) : '';
		if ( ! is_email( $client_email ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'The key file has no usable "client_email" address. Download the key file again from Google Cloud Console rather than editing it by hand.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		$private_key = isset( $decoded['private_key'] ) && is_string( $decoded['private_key'] ) ? $decoded['private_key'] : '';
		if ( '' === $private_key || ! str_contains( $private_key, '-----BEGIN' ) || ! str_contains( $private_key, 'PRIVATE KEY-----' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'The key file has no private key in it. Download the key file again from Google Cloud Console rather than copying parts of it by hand.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		self::assert_key_loads( $private_key );

		$token_uri = isset( $decoded['token_uri'] ) && is_string( $decoded['token_uri'] ) ? trim( $decoded['token_uri'] ) : self::DEFAULT_TOKEN_URI;
		if ( '' === $token_uri ) {
			$token_uri = self::DEFAULT_TOKEN_URI;
		}
		if ( self::DEFAULT_TOKEN_URI !== $token_uri && 'https://accounts.google.com/o/oauth2/token' !== $token_uri ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'The key file\'s "token_uri" is not a supported Google token endpoint. Download the key file again rather than editing it by hand.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		$project_id = isset( $decoded['project_id'] ) && is_string( $decoded['project_id'] ) ? trim( $decoded['project_id'] ) : '';

		if ( array_key_exists( 'project_id', $decoded ) && ( ! is_string( $decoded['project_id'] ) || ! preg_match( '/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D', $project_id ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped above the output boundary. The second argument selects the internal error kind.
			throw new SheetsException( esc_html__( 'The key file contains an invalid Google Cloud project ID.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		return new self( $project_id, $client_email, $private_key, $token_uri );
	}

	/**
	 * Proves the key is a loadable private key BEFORE it is stored, so a
	 * mangled paste is rejected at save time with a sentence about the key,
	 * not a signing failure at some later refresh nobody is watching.
	 *
	 * The openssl error text is deliberately NOT surfaced: it can quote key
	 * material, and the actionable answer is the copy/paste advice below.
	 *
	 * @throws SheetsException KIND_KEY when the key cannot be loaded.
	 */
	private static function assert_key_loads( string $private_key ): void {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- openssl_pkey_get_private() raises a PHP warning (not an exception) for a bad key; the @ and the false check below are the fail-closed pair, and the error text is deliberately not read.
		$key = @openssl_pkey_get_private( $private_key );

		if ( false === $key ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'The private key in that JSON could not be read. This is usually a copy/paste mangling: download the key file again and paste the whole thing, without adding or removing line breaks.', '404ops-data-tables' ), SheetsException::KIND_KEY );
		}
	}

	public function project_id(): string {
		return $this->project_id;
	}

	/**
	 * The account's email address. Unlike the key, this is NOT a secret --
	 * it is the address the admin must share spreadsheets with, so it is
	 * safe to display, store unsealed for that display, and interpolate
	 * into failure messages that need to name it.
	 */
	public function client_email(): string {
		return $this->client_email;
	}

	/**
	 * The RSA private key, for signing only. NEVER log, render, or
	 * string-interpolate the return value; the only production caller is
	 * `GoogleJwt::sign()`.
	 */
	public function private_key(): string {
		return $this->private_key;
	}

	public function token_uri(): string {
		return $this->token_uri;
	}
}
