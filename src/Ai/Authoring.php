<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Ai;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Sends Data Tables prompts through the site's WordPress AI connector.
 */
final class Authoring {

	public const CONSENT_OPTION = 'ops404_data_tables_wp_ai_enabled';

	public static function supported(): bool {
		return function_exists( 'wp_ai_client_prompt' );
	}

	public static function enabled(): bool {
		return '1' === get_option( self::CONSENT_OPTION );
	}

	public static function available(): bool {
		if ( ! self::supported() || ! self::enabled() ) {
			return false;
		}

		try {
			return wp_ai_client_prompt()->is_supported_for_text_generation();
		} catch ( \Throwable $error ) {
			// A connector can fail to load. Keep the rest of Data Tables usable.
			return false;
		}
	}

	public static function complete( string $system, string $user, int $max_tokens ): string|WP_Error {
		if ( ! self::supported() || ! self::enabled() ) {
			return new WP_Error( 'dt_ai_disabled', __( 'Enable AI for Data Tables and configure a WordPress connector first.', '404ops-data-tables' ) );
		}

		try {
			$prompt = wp_ai_client_prompt( $user )
				->using_system_instruction( $system )
				->using_max_tokens( $max_tokens );
			if ( $prompt->as_json_response()->is_supported_for_text_generation() ) {
				$result = $prompt->generate_text();
			} else {
				// The domain prompts already require JSON. A text-only connector
				// can answer them without a second generation request.
				$result = wp_ai_client_prompt( $user )
					->using_system_instruction( $system )
					->using_max_tokens( $max_tokens )
					->generate_text();
			}
		} catch ( \Throwable $error ) {
			$result = null;
		}

		// Provider failures may contain request details or credentials.
		return is_string( $result )
			? $result
			: new WP_Error( 'dt_ai_unavailable', __( 'The WordPress AI connector could not complete the request. Check your connector settings and try again.', '404ops-data-tables' ) );
	}
}
