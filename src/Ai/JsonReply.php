<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Requests a JSON reply and checks its envelope. Each feature validates its own fields.
 */
final class JsonReply {

	/**
	 * @param callable(string,string,int):(string|\WP_Error)|null $completion Optional test completion.
	 * @return array{data?:array<string,mixed>,error?:string}
	 */
	public static function take( ?callable $completion, string $system, string $user, int $max_tokens ): array {
		$complete = $completion ?? array( Authoring::class, 'complete' );
		$response = $complete( $system, $user, $max_tokens );
		if ( is_wp_error( $response ) ) {
			return array( 'error' => $response->get_error_message() );
		}

		$text = trim( $response );

		if ( str_starts_with( $text, '```' ) ) {
			$text = (string) preg_replace( '/^```[a-zA-Z]*\s*/', '', $text );
			$text = (string) preg_replace( '/\s*```$/', '', $text );
			$text = trim( $text );
		}

		$decoded = json_decode( $text, true );

		if ( ! is_array( $decoded ) || ! str_starts_with( $text, '{' ) ) {
			return array(
				'error' => __(
					'The AI reply was not the expected data object, so nothing was proposed. Try again.',
					'404ops-data-tables'
				),
			);
		}

		return array( 'data' => $decoded );
	}
}
