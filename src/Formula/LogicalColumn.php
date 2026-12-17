<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

/** One immutable physical or calculated column in the server-owned logical schema. */
final class LogicalColumn {
	/** @param list<string> $dependencies */
	public function __construct(
		private string $key,
		private string $label,
		private string $type,
		private string $currency,
		private int $precision,
		private bool $formula,
		private bool $readable,
		private bool $dependency_readable,
		private bool $visible,
		private bool $filterable,
		private bool $sortable,
		private bool $searchable,
		private array $dependencies = array()
	) {}

	public function key(): string {
		return $this->key;
	}

	public function label(): string {
		return $this->label;
	}

	public function type(): string {
		return $this->type;
	}

	public function currency(): string {
		return $this->currency;
	}

	public function precision(): int {
		return $this->precision;
	}

	public function is_formula(): bool {
		return $this->formula;
	}

	public function is_readable(): bool {
		return $this->readable;
	}

	public function is_dependency_readable(): bool {
		return $this->dependency_readable;
	}

	public function is_visible(): bool {
		return $this->visible;
	}

	public function is_filterable(): bool {
		return $this->filterable;
	}

	public function is_sortable(): bool {
		return $this->sortable;
	}

	public function is_searchable(): bool {
		return $this->searchable;
	}

	/** @return list<string> */
	public function dependencies(): array {
		return $this->dependencies;
	}

	/** @return array<string,mixed> */
	public function canonical(): array {
		return array(
			'key'                 => $this->key,
			'type'                => $this->type,
			'currency'            => $this->currency,
			'precision'           => $this->precision,
			'formula'             => $this->formula,
			'readable'            => $this->readable,
			'dependency_readable' => $this->dependency_readable,
			'visible'             => $this->visible,
			'filterable'          => $this->filterable,
			'sortable'            => $this->sortable,
			'searchable'          => $this->searchable,
			'dependencies'        => $this->dependencies,
		);
	}
}
