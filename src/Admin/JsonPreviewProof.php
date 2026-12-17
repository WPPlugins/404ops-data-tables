<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Table\TableDef;

/** Short-lived user-bound evidence of the exact settings/data that were reviewed. */
final class JsonPreviewProof {
	public const TTL = 900;

	/** @param array<string,mixed> $context Only fingerprints and nonsecret action context. */
	public static function issue( string $purpose, array $context ): string {
		$expires = time() + self::TTL;
		$digest  = self::digest( $purpose, $context, $expires );
		return $expires . '.' . hash_hmac( 'sha256', $digest, wp_salt( 'auth' ) );
	}

	/** @param array<string,mixed> $context */
	public static function verify( string $token, string $purpose, array $context ): void {
		if ( 1 !== preg_match( '/^([0-9]{10})\.([a-f0-9]{64})$/D', $token, $parts ) || (int) $parts[1] < time() || (int) $parts[1] > time() + self::TTL || ! hash_equals( hash_hmac( 'sha256', self::digest( $purpose, $context, (int) $parts[1] ), wp_salt( 'auth' ) ), $parts[2] ) ) {
			throw new ImportException( esc_html__( 'The preview expired or the table, source or mapping changed. Preview again before continuing.', '404ops-data-tables' ) );
		}
	}

	/** @param array<string,mixed> $context */
	private static function digest( string $purpose, array $context, int $expires ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'purpose' => $purpose,
					'user'    => get_current_user_id(),
					'expires' => $expires,
					'context' => $context,
				)
			)
		);
	}

	public static function snapshot( ?TableDef $table ): string {
		return null === $table ? 'new' : hash( 'sha256', (string) wp_json_encode( array( $table->id(), $table->source_type(), $table->source_ref(), $table->columns()->to_json(), $table->settings(), $table->active_batch_id(), $table->revision(), $table->sync_schedule(), $table->sync_new_cols() ) ) );
	}
}
