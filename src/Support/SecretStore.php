<?php
/**
 * Encryption at rest for private plugin data.
 *
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts/decrypts private plugin data at rest. The
 * estate precedent is 404ops-mail-relay's `Support\Secret` (dt#19 P03 adapts
 * it rather than inventing a second scheme); the differences are scoped to
 * what this plugin actually needs: one key scope, no network baseline, and
 * no legacy read path -- this plugin never stored connector passwords in any
 * earlier encoding, so every value that is not prefixed is simply not ours.
 *
 * Sodium (`sodium_crypto_secretbox`, XSalsa20-Poly1305, authenticated) is
 * the primary cipher. When sodium isn't available the fallback is OpenSSL
 * AES-256-**GCM** (also authenticated, tag verified on decrypt) -- never
 * AES-256-CBC, which has no built-in integrity check. Stored values look
 * like `enc:v1:` + base64( nonce_or_iv [ . tag ] . ciphertext ). The key is
 * CSPRNG-generated once and stored in its own non-autoloaded option
 * (self::KEY_OPTION); it is never exported or logged.
 *
 * Every public entry point fails closed: any \Throwable during encrypt or
 * decrypt, a missing/corrupt key option, a decoded key that isn't exactly
 * 32 bytes, or a too-short/tampered blob all resolve to '' rather than
 * surfacing an exception or leaking a partial/corrupted plaintext.
 *
 * Callers must keep decrypted bytes private and use them only for the
 * operation that owns the protected data.
 *
 * @since 2.6.0
 */
final class SecretStore {

	/**
	 * Non-autoloaded option holding the base64-encoded 32-byte key.
	 *
	 * @var string
	 */
	public const KEY_OPTION = 'ops404_data_tables_secret_key';

	/**
	 * Stored-value prefix marking an encrypted value.
	 *
	 * @var string
	 */
	private const PREFIX = 'enc:v1:';

	/**
	 * Raw key length in bytes. Both sodium secretbox and AES-256 use
	 * 32-byte keys, so one constant covers both ciphers.
	 *
	 * @var int
	 */
	private const KEY_BYTES = 32;

	/**
	 * OpenSSL fallback cipher: AES-256-GCM, authenticated (has a tag).
	 *
	 * @var string
	 */
	private const CIPHER_GCM = 'aes-256-gcm';

	/**
	 * GCM authentication tag length in bytes.
	 *
	 * @var int
	 */
	private const GCM_TAG_BYTES = 16;

	/**
	 * Encrypt a secret for storage.
	 *
	 * @param string $plaintext Secret value. Empty string is a no-op.
	 * @return string '' for '' input or on any failure; otherwise "enc:v1:<base64>".
	 */
	public static function encrypt( string $plaintext ): string {
		if ( '' === $plaintext ) {
			return '';
		}

		try {
			$key = self::get_or_create_key();
			if ( null === $key ) {
				return '';
			}

			$blob = function_exists( 'sodium_crypto_secretbox' )
				? self::encrypt_sodium( $plaintext, $key )
				: self::encrypt_openssl_gcm( $plaintext, $key );

			if ( null === $blob ) {
				return '';
			}

			return self::PREFIX . base64_encode( $blob ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- ciphertext storage encoding, not obfuscation
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Decrypt a value produced by encrypt().
	 *
	 * @param string $stored Stored value; must carry the "enc:v1:" prefix.
	 * @return string The original plaintext, or '' for empty/unprefixed/invalid/tampered input.
	 */
	public static function decrypt( string $stored ): string {
		if ( ! self::is_encrypted( $stored ) ) {
			return '';
		}

		try {
			$key = self::get_key();
			if ( null === $key ) {
				return '';
			}

			$blob = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- ciphertext storage encoding, not obfuscation
			if ( false === $blob || '' === $blob ) {
				return '';
			}

			$plaintext = function_exists( 'sodium_crypto_secretbox_open' )
				? self::decrypt_sodium( $blob, $key )
				: self::decrypt_openssl_gcm( $blob, $key );

			return $plaintext ?? '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/**
	 * Whether a stored value is in this class's encrypted format. Empty
	 * plaintexts never enter the cipher at all, so '' is by definition not
	 * an encrypted value.
	 *
	 * @param string $stored Stored value.
	 */
	public static function is_encrypted( string $stored ): bool {
		return str_starts_with( $stored, self::PREFIX );
	}

	/**
	 * Load the stored key, generating and persisting one on first use.
	 * A corrupt/wrong-length existing key is never silently replaced --
	 * that would orphan whatever it already protects -- so this returns
	 * null instead of regenerating.
	 */
	private static function get_or_create_key(): ?string {
		$encoded = get_option( self::KEY_OPTION );

		if ( is_string( $encoded ) && '' !== $encoded ) {
			return self::decode_key( $encoded );
		}

		$encoded = base64_encode( random_bytes( self::KEY_BYTES ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- key material storage encoding, not obfuscation
		update_option( self::KEY_OPTION, $encoded, false );

		return self::decode_key( $encoded );
	}

	/**
	 * Load the stored key without generating one. Used by decrypt() -- there
	 * is nothing to decrypt if no key was ever created.
	 */
	private static function get_key(): ?string {
		$encoded = get_option( self::KEY_OPTION );

		if ( ! is_string( $encoded ) || '' === $encoded ) {
			return null;
		}

		return self::decode_key( $encoded );
	}

	/**
	 * Decode a base64 key option value, validating it is exactly
	 * KEY_BYTES raw bytes before it is ever handed to a cipher.
	 *
	 * @param string $encoded Base64-encoded key material.
	 */
	private static function decode_key( string $encoded ): ?string {
		$key = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- key material storage encoding, not obfuscation

		if ( false === $key || self::KEY_BYTES !== strlen( $key ) ) {
			return null;
		}

		return $key;
	}

	/**
	 * Encrypt with libsodium's secretbox (nonce prepended to the
	 * MAC-then-ciphertext output secretbox already produces).
	 *
	 * @param string $plaintext Plaintext to encrypt.
	 * @param string $key       Raw 32-byte key.
	 */
	private static function encrypt_sodium( string $plaintext, string $key ): string {
		$nonce      = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ciphertext = sodium_crypto_secretbox( $plaintext, $nonce, $key );

		return $nonce . $ciphertext;
	}

	/**
	 * Decrypt a sodium secretbox blob (nonce . ciphertext).
	 *
	 * @param string $blob Raw nonce+ciphertext bytes.
	 * @param string $key  Raw 32-byte key.
	 */
	private static function decrypt_sodium( string $blob, string $key ): ?string {
		if ( strlen( $blob ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$nonce      = substr( $blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ciphertext = substr( $blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		$plaintext = sodium_crypto_secretbox_open( $ciphertext, $nonce, $key );

		return false === $plaintext ? null : $plaintext;
	}

	/**
	 * Encrypt with OpenSSL AES-256-GCM (authenticated; produces a tag).
	 * Blob layout: iv . tag . ciphertext.
	 *
	 * @param string $plaintext Plaintext to encrypt.
	 * @param string $key       Raw 32-byte key.
	 */
	private static function encrypt_openssl_gcm( string $plaintext, string $key ): ?string {
		$iv_length = openssl_cipher_iv_length( self::CIPHER_GCM );
		if ( $iv_length < 1 ) {
			return null;
		}

		$iv  = random_bytes( $iv_length );
		$tag = '';

		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER_GCM, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::GCM_TAG_BYTES );
		if ( false === $ciphertext ) {
			return null;
		}

		return $iv . $tag . $ciphertext;
	}

	/**
	 * Decrypt an AES-256-GCM blob, verifying the authentication tag.
	 *
	 * @param string $blob Raw iv+tag+ciphertext bytes.
	 * @param string $key  Raw 32-byte key.
	 */
	private static function decrypt_openssl_gcm( string $blob, string $key ): ?string {
		$iv_length = openssl_cipher_iv_length( self::CIPHER_GCM );
		if ( $iv_length < 1 ) {
			return null;
		}

		$header_length = $iv_length + self::GCM_TAG_BYTES;
		if ( strlen( $blob ) < $header_length ) {
			return null;
		}

		$iv         = substr( $blob, 0, $iv_length );
		$tag        = substr( $blob, $iv_length, self::GCM_TAG_BYTES );
		$ciphertext = substr( $blob, $header_length );

		// nosemgrep: php.lang.security.audit.openssl-decrypt-validate.openssl-decrypt-validate -- the `false` failure case IS handled, by the ternary on the very next line; the rule's pattern just doesn't recognize a ternary as validation.
		$plaintext = openssl_decrypt( $ciphertext, self::CIPHER_GCM, $key, OPENSSL_RAW_DATA, $iv, $tag );

		return false === $plaintext ? null : $plaintext;
	}
}
