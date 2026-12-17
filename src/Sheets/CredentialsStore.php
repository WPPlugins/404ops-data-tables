<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sheets;

use Ops404DataTables\Support\SecretStore;

defined( 'ABSPATH' ) || exit;

/**
 * The site's stored Google service account: save / describe / reveal /
 * delete, with the ONLY decrypt site for the credentials JSON.
 *
 * ONE CREDENTIAL PER SITE, DELIBERATELY. Every sheet this plugin reads is
 * read through the same service account; pasting a new JSON replaces the
 * old one. A registry of accounts (the `DbConnector\Connections` shape)
 * exists to serve per-connection credentials for per-table choices; here
 * the credential is infrastructure, not a per-table choice, and a single
 * honest slot is easier to reason about, to audit, and to explain on the
 * screen that manages it.
 *
 * WRITE-ONLY CREDENTIALS, STRUCTURALLY. The stored row keeps the JSON
 * sealed under `json_sealed` (through `Support\SecretStore`, the same
 * cipher `DbConnector\Connections` uses -- no second scheme), and a few
 * UNSEALED metadata fields (`email`, `project_id`, `saved_at`) that exist
 * only so the screen can say what is stored WITHOUT rendering any secret
 * back. The service account's email is not a secret: it is the address
 * the admin must share spreadsheets with, and showing it is the point.
 * There is no "show key" path anywhere; `reveal()` is the single method
 * that decrypts, and its only production callers are `TokenClient` (to
 * sign a JWT) and the screen's "Test connection" (to prove the same).
 *
 * SEALING FAILS LOUD. `SecretStore::encrypt()` fails closed to '', which
 * for a NON-empty key would otherwise look exactly like "stored with no
 * key" -- the silent wrong answer `Connections::create()` already
 * documented. A non-empty JSON that seals to '' throws, and nothing is
 * written anywhere.
 *
 * @since 2.9.0
 */
final class CredentialsStore {

	/**
	 * The credentials option. Non-autoloaded: it holds a sealed private
	 * key and is read only on the Google Sheets screen and during a fetch,
	 * never on ordinary page loads.
	 *
	 * @var string
	 */
	public const OPTION = 'ops404_data_tables_sheets_credentials';

	/**
	 * Parses, validates and stores a pasted service-account JSON document,
	 * replacing whatever was stored.
	 *
	 * @return ServiceAccount The validated account (also returned so the
	 *                        screen can name the account it just stored).
	 * @throws SheetsException KIND_CONFIG/KIND_KEY from
	 *                         `ServiceAccount::from_json()`, or a sealing
	 *                         failure (KIND_CONFIG) when the storage
	 *                         cipher is unavailable.
	 */
	public function save( string $json ): ServiceAccount {
		$account = ServiceAccount::from_json( $json );

		$canonical = wp_json_encode(
			array(
				'type'         => 'service_account',
				'project_id'   => $account->project_id(),
				'client_email' => $account->client_email(),
				'private_key'  => $account->private_key(),
				'token_uri'    => $account->token_uri(),
			)
		);
		$sealed = is_string( $canonical ) ? SecretStore::encrypt( $canonical ) : '';

		if ( '' === $sealed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'The service account key could not be stored securely (encryption unavailable on this server). Nothing was saved; no key was written anywhere.', '404ops-data-tables' ), SheetsException::KIND_CONFIG );
		}

		update_option(
			self::OPTION,
			array(
				'json_sealed' => $sealed,
				'email'       => $account->client_email(),
				'project_id'  => $account->project_id(),
				'saved_at'    => gmdate( 'Y-m-d H:i:s' ),
			),
			false
		);

		return $account;
	}

	public function has(): bool {
		$stored = get_option( self::OPTION );

		return is_array( $stored ) && isset( $stored['json_sealed'] ) && is_string( $stored['json_sealed'] ) && '' !== $stored['json_sealed'];
	}

	/**
	 * Deletes the stored credentials. Tables already imported from the
	 * sheet keep their rows (they are snapshots); they can no longer be
	 * refreshed until an account is stored again -- and their refresh says
	 * exactly that rather than failing mysteriously.
	 */
	public function delete(): bool {
		if ( ! $this->has() ) {
			delete_option( self::OPTION );

			return false;
		}

		delete_option( self::OPTION );

		return true;
	}

	/**
	 * The one decrypt site for the credentials JSON. NEVER call this from a
	 * render path, a log call, or anything that string-interpolates: the
	 * result exists to be signed with and nothing else.
	 *
	 * @throws SheetsException KIND_NO_CREDENTIALS when nothing usable is
	 *                         stored; KIND_CONFIG/KIND_KEY when the stored
	 *                         value no longer parses (a corrupted or
	 *                         re-keyed SecretStore, most commonly).
	 */
	public function reveal(): ServiceAccount {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) || ! isset( $stored['json_sealed'] ) || ! is_string( $stored['json_sealed'] ) || '' === $stored['json_sealed'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'No Google service account is stored on this site yet. Add one on the Google Sheets screen first.', '404ops-data-tables' ), SheetsException::KIND_NO_CREDENTIALS );
		}

		$json = SecretStore::decrypt( $stored['json_sealed'] );

		if ( '' === $json ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is esc_html__()-escaped translated text (interpolated values are esc_html()'d, (int)-cast or fixed strings); the second argument is an internal outcome kind code, never output.
			throw new SheetsException( esc_html__( 'The stored service account key could not be decrypted (the site\'s encryption key may have been reset). Paste the key file again on the Google Sheets screen.', '404ops-data-tables' ), SheetsException::KIND_NO_CREDENTIALS );
		}

		return ServiceAccount::from_json( $json );
	}

	/**
	 * What the screen may show about the stored credential: the email and
	 * project it names and when it was stored. Contains no secret material
	 * by construction -- the key never appears in any of these fields.
	 *
	 * @return array{email:string,project_id:string,saved_at:string}|null
	 */
	public function describe(): ?array {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) || ! isset( $stored['email'] ) || ! is_string( $stored['email'] ) || '' === $stored['email'] ) {
			return null;
		}

		return array(
			'email'      => $stored['email'],
			'project_id' => isset( $stored['project_id'] ) && is_string( $stored['project_id'] ) ? $stored['project_id'] : '',
			'saved_at'   => isset( $stored['saved_at'] ) && is_string( $stored['saved_at'] ) ? $stored['saved_at'] : '',
		);
	}
}
