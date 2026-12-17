<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Import;

defined( 'ABSPATH' ) || exit;

/**
 * The outcome of one import: rows written, per-line errors, and human notes.
 *
 * Retains at most MAX_SAMPLES error samples but counts ALL of them, and
 * `truncated()` tells the UI to say so. An undisclosed cap is how a user
 * concludes their import was clean when 4,000 rows failed.
 *
 * @since 0.1.0
 */
final class Report {

	public const MAX_SAMPLES = 100;

	private int $rows        = 0;
	private int $error_count = 0;
	/** @var array<int,array{line:int,message:string}> */
	private array $errors = array();
	/** @var string[] */
	private array $notes = array();

	public function add_error( int $line, string $message ): void {
		++$this->error_count;

		if ( count( $this->errors ) < self::MAX_SAMPLES ) {
			$this->errors[] = array(
				'line'    => $line,
				'message' => $message,
			);
		}
	}

	public function add_note( string $message ): void {
		$this->notes[] = $message;
	}

	public function bump_rows(): void {
		++$this->rows;
	}

	public function rows(): int {
		return $this->rows;
	}

	public function error_count(): int {
		return $this->error_count;
	}

	/**
	 * @return array<int,array{line:int,message:string}>
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * @return string[]
	 */
	public function notes(): array {
		return $this->notes;
	}

	public function truncated(): bool {
		return $this->error_count > count( $this->errors );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'rows'        => $this->rows,
			'error_count' => $this->error_count,
			'errors'      => $this->errors,
			'notes'       => $this->notes,
			'truncated'   => $this->truncated(),
		);
	}
}
