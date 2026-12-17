<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Data;

/** Public, localized query failure. Database error text is never exposed. */
final class QueryException extends \RuntimeException {
	private string $error_code;
	private int $http_status;

	public function __construct( string $error_code, string $message, int $http_status = 400 ) {
		parent::__construct( $message );
		$this->error_code  = $error_code;
		$this->http_status = $http_status;
	}

	public function error_code(): string {
		return $this->error_code;
	}

	public function http_status(): int {
		return $this->http_status;
	}

	public static function database(): self {
		return new self( 'query_database', __( 'The query operation could not finish. Your original table is unchanged; try rebuilding the index.', '404ops-data-tables' ), 503 );
	}
}
