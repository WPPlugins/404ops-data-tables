<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

defined( 'ABSPATH' ) || exit;

/** Free-only formula snapshot. */
final class EmptyMaterializer implements Materializer {
	private Configuration $configuration;

	public function __construct() {
		$this->configuration = Configuration::empty();
	}

	public function configuration(): Configuration {
		return $this->configuration;
	}

	/** @param array<mixed> $source_row */
	public function evaluate( array $source_row ): ?MaterializedRow {
		return null;
	}
}
