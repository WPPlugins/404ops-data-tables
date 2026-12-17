<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\QueryBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Every refusal the query builder can make, as a fixed REASON CODE plus a
 * small context array -- never a sentence built from request text.
 *
 * The same split the join slice uses (Join\JoinException / JoinMessages):
 * the pure core (Definition, Compiler, SchemaPolicy) throws codes and knows
 * no WordPress; `QueryMessages::text()` turns a code into translated,
 * plain text at the edge. Context values are identifiers that ALREADY
 * passed `SchemaPolicy::is_identifier()`, integers and enums -- a name that
 * failed the identifier check is never carried into a message.
 *
 * @since 3.19.0
 */
final class QueryBuilderException extends \RuntimeException {

	// Refusals of the definition's shape, raised while it is parsed.
	public const SHAPE              = 'shape';
	public const TOO_MANY_TABLES    = 'too_many_tables';
	public const NO_COLUMNS         = 'no_columns';
	public const TOO_MANY_COLUMNS   = 'too_many_columns';
	public const CARTESIAN          = 'cartesian';
	public const BAD_JOIN_TYPE      = 'bad_join_type';
	public const BAD_REFERENCE      = 'bad_reference';
	public const BAD_OPERATOR       = 'bad_operator';
	public const TOO_MANY_FILTERS   = 'too_many_filters';
	public const BAD_VALUE          = 'bad_value';
	public const BAD_ORDER          = 'bad_order';
	public const BAD_LIMIT          = 'bad_limit';
	public const BAD_IDENTIFIER     = 'bad_identifier';
	public const DEFINITION_TOO_BIG = 'definition_too_big';

	// Shape refusals of the 3.28.0 vocabulary (multi-key joins, aggregates, subqueries).
	public const BAD_JOIN_KEYS        = 'bad_join_keys';
	public const BAD_AGGREGATE        = 'bad_aggregate';
	public const BAD_GROUP            = 'bad_group';
	public const HAVING_NOT_AGGREGATE = 'having_not_aggregate';
	public const UNGROUPED_COLUMN     = 'ungrouped_column';
	public const BAD_SUBQUERY         = 'bad_subquery';

	// Refusals against the live schema and the privacy policy, raised by the compiler.
	public const TABLE_REFUSED  = 'table_refused';
	public const TABLE_UNKNOWN  = 'table_unknown';
	public const COLUMN_UNKNOWN = 'column_unknown';
	public const COLUMN_SECRET  = 'column_secret';
	public const OPERATOR_TYPE  = 'operator_type';
	public const VALUE_TYPE     = 'value_type';
	public const NOT_READ_ONLY  = 'not_read_only';
	public const AGGREGATE_TYPE = 'aggregate_type';
	public const SUBQUERY_TYPE  = 'subquery_type';

	// Failures while the statement runs.
	public const DATABASE = 'database';
	public const TIMEOUT  = 'timeout';

	// Refusals of the source service and its routes.
	public const PERMISSION       = 'permission';
	public const NOT_QUERY_TABLE  = 'not_query_table';
	public const BROKEN_SOURCE    = 'broken_source';
	public const COLUMNS_CHANGED  = 'columns_changed';
	public const IMPORT_FAILED    = 'import_failed';
	public const LIVE_UNAVAILABLE = 'live_unavailable';
	public const BAD_LIVE         = 'bad_live';

	private string $reason;

	/** @var array<string,int|string> */
	private array $context;

	/**
	 * @param array<string,int|string> $context
	 */
	public function __construct( string $reason, array $context = array() ) {
		parent::__construct( $reason );
		$this->reason  = $reason;
		$this->context = $context;
	}

	public function reason(): string {
		return $this->reason;
	}

	/**
	 * @return array<string,int|string>
	 */
	public function context(): array {
		return $this->context;
	}
}
