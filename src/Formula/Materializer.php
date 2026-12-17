<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

defined( 'ABSPATH' ) || exit;

/** Immutable add-on snapshot used throughout one locked build operation. */
interface Materializer {
	public function configuration(): Configuration;

	/** @param array<mixed> $source_row */
	public function evaluate( array $source_row ): ?MaterializedRow;
}
