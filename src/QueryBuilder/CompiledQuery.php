<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * The Compiler's output: a SELECT TEMPLATE whose every value is a
 * `$wpdb->prepare()` placeholder, the values for those placeholders in
 * order, and the output columns (label, ColumnType, personal flag).
 *
 * The template is built ONLY from validated, catalog-proven identifiers,
 * compiler-minted aliases and fixed keywords; nothing a request typed is in
 * it except through `args()`. `Runner` is the one place it meets the
 * database.
 *
 * @since 3.19.0
 */
final class CompiledQuery {

	private string $sql;

	/** @var list<int|string> */
	private array $args;

	/** @var list<array{label:string,type:string,personal:bool,table:string,column:string}> */
	private array $columns;

	/**
	 * @param list<int|string>                                                               $args
	 * @param list<array{label:string,type:string,personal:bool,table:string,column:string}> $columns
	 */
	public function __construct( string $sql, array $args, array $columns ) {
		$this->sql     = $sql;
		$this->args    = $args;
		$this->columns = $columns;
	}

	public function sql(): string {
		return $this->sql;
	}

	/** @return list<int|string> */
	public function args(): array {
		return $this->args;
	}

	/** @return list<array{label:string,type:string,personal:bool,table:string,column:string}> */
	public function columns(): array {
		return $this->columns;
	}
}
