<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sheets;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the RS256-signed JSON Web Token a Google service account
 * authenticates with (RFC 7523: a JWT exchanged for an access token at the
 * token endpoint).
 *
 * ZERO-DEPENDENCY SIGNING, ON PURPOSE. This plugin ships no composer
 * libraries, and a service-account JWT needs exactly one cryptographic
 * primitive: RS256 = RSA PKCS#1 v1.5 over SHA-256. That is
 * `openssl_sign( $input, $signature, $key, OPENSSL_ALGO_SHA256 )` -- the
 * openssl extension, which WordPress itself cannot make HTTPS requests
 * without, so its presence is already this plugin's floor. base64url is
 * two `strtr()`s away from `base64_encode()`; no JWT library is involved,
 * and none is missed.
 *
 * DETERMINISM: PKCS#1 v1.5 padding is deterministic (RFC 8017 section
 * 9.2.1 -- unlike PSS, it uses no random salt), so signing the same
 * header/payload with the same key yields byte-identical signatures. That
 * is what makes the token endpoint's signature check reproducible and the
 * tests able to pin an exact signature against a fixture key.
 *
 * @since 2.9.0
 */
final class GoogleJwt {

	/** How long the token's `exp` is set ahead of `iat`. Google accepts up to an hour. */
	public const LIFETIME_SECONDS = 3600;

	private function __construct() {}

	/**
	 * Signs a service-account JWT for the given scopes.
	 *
	 * @param ServiceAccount    $account The parsed credential.
	 * @param string[]          $scopes  OAuth scopes, space-joined into the claim.
	 * @param int               $now     Current Unix time (injected so a test can
	 *                                   pin every claim and signature byte).
	 * @return string The compact JWT: header.payload.signature.
	 * @throws SheetsException KIND_KEY when the key cannot sign.
	 */
	public static function sign( ServiceAccount $account, array $scopes, int $now ): string {
		$header  = array(
			'alg' => 'RS256',
			'typ' => 'JWT',
		);
		$payload = array(
			'iss'   => $account->client_email(),
			'scope' => implode( ' ', $scopes ),
			'aud'   => $account->token_uri(),
			'exp'   => $now + self::LIFETIME_SECONDS,
			'iat'   => $now,
		);

		$signing_input = self::b64url( (string) wp_json_encode( $header ) )
			. '.' . self::b64url( (string) wp_json_encode( $payload ) );

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- openssl_sign() raises a PHP warning for an unusable key; the @ and the false check are the fail-closed pair, and the error text (which can quote key material) is deliberately not read.
		$ok = @openssl_sign( $signing_input, $signature, $account->private_key(), OPENSSL_ALGO_SHA256 );

		if ( true !== $ok || ! is_string( $signature ) || '' === $signature ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'The stored service account\'s private key could not sign a token. Re-paste the key file on the Google Sheets screen; if the key came from a copy, download it again.', '404ops-data-tables' ), SheetsException::KIND_KEY );
		}

		return $signing_input . '.' . self::b64url( $signature );
	}

	/**
	 * Base64url, RFC 4648 section 5: `-_` alphabet, no padding.
	 *
	 * JWT sections are compared and re-signed by hand in the tests, so this
	 * is public on purpose -- it is the encoding contract with Google, not
	 * an internal detail.
	 */
	public static function b64url( string $raw ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT wire encoding per RFC 7515, not obfuscation.
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/**
	 * The inverse of b64url(), for the tests that decode and re-verify the
	 * signed token byte for byte.
	 */
	public static function b64url_decode( string $encoded ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- JWT wire encoding per RFC 7515, not obfuscation.
		return (string) base64_decode( strtr( $encoded, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( $encoded ) % 4 ) % 4 ), true );
	}
}
