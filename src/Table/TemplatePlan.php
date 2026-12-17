<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

defined( 'ABSPATH' ) || exit;

/**
 * What applying one template to one table WOULD write: the resulting columns,
 * the resulting settings map, the match table that produced them and the
 * per-unit report. A value, not an action -- `TemplatePlanner::plan()` builds
 * it with no I/O, the preview screen shows it, and only
 * `Data\TemplateApplier::apply()` ever writes it.
 *
 * @since 3.14.0
 */
final class TemplatePlan {

	private ColumnSet $columns;
	/** @var array<string,mixed> */
	private array $settings;
	private TemplateMapping $mapping;
	private TemplateReport $report;

	/**
	 * @param array<string,mixed> $settings The COMPLETE settings map to store.
	 */
	public function __construct( ColumnSet $columns, array $settings, TemplateMapping $mapping, TemplateReport $report ) {
		$this->columns  = $columns;
		$this->settings = $settings;
		$this->mapping  = $mapping;
		$this->report   = $report;
	}

	public function columns(): ColumnSet {
		return $this->columns;
	}

	/** @return array<string,mixed> */
	public function settings(): array {
		return $this->settings;
	}

	public function mapping(): TemplateMapping {
		return $this->mapping;
	}

	public function report(): TemplateReport {
		return $this->report;
	}
}
