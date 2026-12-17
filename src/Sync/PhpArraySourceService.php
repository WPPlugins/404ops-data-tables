<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\PhpArraySource;

/**
 * Import orchestration for the registered PHP-array source. Refresh lives in
 * `FileRefreshService` (it re-resolves the same registration key); this class
 * only creates tables.
 *
 * @since 2.6.0
 */
final class PhpArraySourceService {

	private Importer $importer;

	public function __construct( Importer $importer ) {
		$this->importer = $importer;
	}

	/**
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 */
	public function create( string $key, string $name ): array {
		$source   = PhpArraySource::resolve( $key );
		$material = PhpArraySource::materialize( $source );
		$rows     = $material['rows'];

		return $this->importer->create_from_rows(
			$this->generator( $rows ),
			'' !== trim( $name ) ? $name : $source['label'],
			Sources::PHP_ARRAY,
			sanitize_key( $key ),
			false,
			'mdy',
			$material['columns']
		);
	}

	/**
	 * @param array<int,string[]> $rows
	 * @return \Generator<int,string[]>
	 */
	private function generator( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield $row;
		}
	}
}
