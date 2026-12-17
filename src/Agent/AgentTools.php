<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Agent;

use Ops404AgentGate\Extensions\Context as GateContext;
use Ops404AiAgentConnector\Integration\Context as ConnectorContext;
use Ops404AgentGate\Extensions\Registry as GateRegistry;
use Ops404AiAgentConnector\Integration\Registry as ConnectorRegistry;
use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Edit\EditPolicy;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * Data Tables' tools for AI agents, declared to Agent Gate's extension API
 * (404ops-agent-gate 0.10.0, `docs/EXTENSIONS.md`).
 *
 * DECLARED, NOT SERVED. This class only declares: an extension (`404ops-data-tables`,
 * this plugin's slug), two scopes and twelve tools. Agent Gate owns the route,
 * the scope check, the acting user's capability gate, argument validation
 * against the schemas below, rate budgets, the audit row, the approval queue
 * and the response bounds -- this plugin ships none of them, so it cannot ship
 * a weaker one. When Agent Gate is not active its registration action never
 * fires and nothing here runs; no `class_exists()` guard is needed because
 * the Agent Gate types are named only inside callbacks that action invokes.
 *
 * | Tool | Scope | Gate |
 * |---|---|---|
 * | `404ops-data-tables/list_tables` | `404ops-data-tables:tables:read` | `read` + per-table authority |
 * | `404ops-data-tables/query_rows` | `404ops-data-tables:tables:read` | `read` + per-table authority |
 * | `404ops-data-tables/describe_column` | `404ops-data-tables:tables:read` | `read` + per-table authority |
 * | `404ops-data-tables/add_rows` | `404ops-data-tables:tables:write` (queued) | `read` + per-table authority |
 * | `404ops-data-tables/update_cell` | `404ops-data-tables:tables:write` (queued) | `read` + per-table authority |
 * | `404ops-data-tables/refresh_table` | `404ops-data-tables:tables:write` (queued) | `Menu::CAPABILITY` |
 * | `404ops-data-tables/delete_rows` | `404ops-data-tables:tables:write` (queued) | `read` + per-table authority |
 * | `404ops-data-tables/hide_rows` | `404ops-data-tables:tables:write` (queued) | `Menu::CAPABILITY` |
 * | `404ops-data-tables/show_rows` | `404ops-data-tables:tables:write` (queued) | `Menu::CAPABILITY` |
 * | `404ops-data-tables/add_column` | `404ops-data-tables:tables:write` (queued) | `Menu::CAPABILITY` |
 * | `404ops-data-tables/update_column` | `404ops-data-tables:tables:write` (queued) | `Menu::CAPABILITY` |
 * | `404ops-data-tables/reorder_columns` | `404ops-data-tables:tables:write` (queued) | `Menu::CAPABILITY` |
 *
 * The Pro add-on declares its chart tools on the SAME extension through
 * `EXTEND_HOOK` (fired at the end of the registration with the extension
 * handle) -- the free plugin's ordinary filter/action seam, so nothing here
 * knows about Pro and nothing in Pro widens a free tool.
 *
 * The tool-level gate is deliberately the floor (`read`: a user with a role)
 * because this plugin's authority is PER TABLE -- a per-table front-end
 * editor may use exactly the tables they edit -- so the real decision is
 * `TableAccess::authority()`, made by every handler and prepare against the
 * acting user. See `TableAccess` for the model and the privacy projection,
 * `RowReader` and `RowWriter` for the tools, and docs/agent-tools.md for
 * the contract.
 *
 * @since 3.23.0
 */
final class AgentTools {

	/** Agent Gate's registration action. */
	public const HOOK = 'ops404_agent_gate_register_tools';

	public const SLUG        = '404ops-data-tables';
	public const SCOPE_READ  = '404ops-data-tables:tables:read';
	public const SCOPE_WRITE = '404ops-data-tables:tables:write';

	public const LIST_TABLES     = '404ops-data-tables/list_tables';
	public const QUERY_ROWS      = '404ops-data-tables/query_rows';
	public const DESCRIBE_COLUMN = '404ops-data-tables/describe_column';
	public const ADD_ROWS        = '404ops-data-tables/add_rows';
	public const UPDATE_CELL     = '404ops-data-tables/update_cell';
	public const REFRESH_TABLE   = '404ops-data-tables/refresh_table';
	public const DELETE_ROWS     = '404ops-data-tables/delete_rows';
	public const HIDE_ROWS       = '404ops-data-tables/hide_rows';
	public const SHOW_ROWS       = '404ops-data-tables/show_rows';
	public const ADD_COLUMN      = '404ops-data-tables/add_column';
	public const UPDATE_COLUMN   = '404ops-data-tables/update_column';
	public const REORDER_COLUMNS = '404ops-data-tables/reorder_columns';

	/**
	 * Fired at the end of the registration with Agent Gate's extension
	 * handle and registry: how the Pro add-on declares its chart tools
	 * (`Charts\ChartAgentTools` in the add-on) under this plugin's
	 * extension and scopes.
	 */
	public const EXTEND_HOOK = 'ops404_data_tables_agent_tools';

	/** The JSON text of a query's conditions is bounded (8 conditions of short values fit easily). */
	private const MAX_CONDITIONS_JSON = 4000;

	private RowReader $reader;
	private RowWriter $writer;
	private ColumnWriter $columns;

	public function __construct( RowReader $reader, RowWriter $writer, ?ColumnWriter $columns = null ) {
		$this->reader  = $reader;
		$this->writer  = $writer;
		$this->columns = $columns ?? new ColumnWriter( new TableRepository(), new RowRepository() );
	}

	public function register(): void {
		add_action( self::HOOK, array( $this, 'register_tools' ) );
		add_filter( 'ops404_aac_tools', array( $this, 'connector_tools' ) );
	}

	/**
	 * @param array<int,mixed> $tools Existing connector tools.
	 * @return array<int,mixed>
	 */
	public function connector_tools( array $tools ): array {
		$registry = new ConnectorRegistry();
		$this->register_tools( $registry );
		return array_merge(
			$tools,
			\Ops404AiAgentConnector\Integration\Adapter::tools(
				$registry,
				array(
					self::SCOPE_READ                  => 'tables.read',
					self::SCOPE_WRITE                 => 'tables.write',
					'404ops-data-tables:charts:read'  => 'tables.charts_read',
					'404ops-data-tables:charts:write' => 'tables.charts_write',
				),
				'tables'
			)
		);
	}

	/**
	 * The registration, against Agent Gate's documented contract.
	 */
	public function register_tools( GateRegistry|ConnectorRegistry $registry ): void {
		$extension = $registry->extension(
			self::SLUG,
			array(
				'label'       => __( 'Data Tables', '404ops-data-tables' ),
				'description' => __( 'Read tables (visible columns and rows only) and request row edits and source refreshes, which an administrator approves.', '404ops-data-tables' ),
			)
		);

		$extension->scope(
			self::SCOPE_READ,
			array(
				'label'       => __( 'Data Tables: read tables', '404ops-data-tables' ),
				'description' => __( 'List tables, query their rows and describe columns. Only what a site visitor could see: never hidden rows, hidden columns or personal-data tables.', '404ops-data-tables' ),
			)
		);
		$extension->scope(
			self::SCOPE_WRITE,
			array(
				'label'       => __( 'Data Tables: request table changes', '404ops-data-tables' ),
				'description' => __( 'Add, change or delete rows, hide or show rows, add or change columns, or refresh a table from its source. Every request waits for an administrator\'s approval.', '404ops-data-tables' ),
				'write'       => true,
			)
		);

		$reader  = $this->reader;
		$writer  = $this->writer;
		$columns = $this->columns;
		$table   = static fn (): array => Schema::id_property( __( 'The table id, as list_tables reports it.', '404ops-data-tables' ) );

		$extension->read_tool(
			self::LIST_TABLES,
			array(
				'title'        => __( 'List data tables', '404ops-data-tables' ),
				'description'  => __( 'Lists the tables the acting user may use: id, name, source, visible row count, the visible columns (key, label, type), and whether rows can be read, edited or refreshed. Paginated.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'search' => array(
							'type'        => 'string',
							'maxLength'   => 100,
							'description' => __( 'Only tables whose name contains this text.', '404ops-data-tables' ),
						),
					) + Schema::paging_properties(),
				),
				'scope'        => self::SCOPE_READ,
				'capability'   => 'read',
				'handler'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $reader->list_tables( $args, $context ),
			)
		);

		$extension->read_tool(
			self::QUERY_ROWS,
			array(
				'title'        => __( 'Query a table\'s rows', '404ops-data-tables' ),
				'description'  => __( 'Returns a page of a table\'s visible rows, optionally filtered and sorted. Each row has its id, its revision and its cells keyed by column key (stored values, as text). Conditions are a JSON list of {"column", "op", "value"}: text columns take contains, equals or startsWith; number, currency, date and time columns take eq, gt, gte, lt or lte. Tables over 5000 rows are read through their query index, which an administrator must have prepared; the answer says which was used.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id'       => $table(),
						'conditions'     => array(
							'type'        => 'string',
							'maxLength'   => self::MAX_CONDITIONS_JSON,
							'description' => __( 'JSON list of at most 8 conditions, e.g. [{"column":"c2","op":"gte","value":"30"}]. Omit for every row.', '404ops-data-tables' ),
						),
						'combine'        => array(
							'type'        => 'string',
							'enum'        => array( 'all', 'any' ),
							'description' => __( 'Whether a row must match all conditions (default) or any of them.', '404ops-data-tables' ),
						),
						'sort_column'    => array(
							'type'        => 'string',
							'maxLength'   => 64,
							'description' => __( 'Column key to sort by. Blank cells sort last.', '404ops-data-tables' ),
						),
						'sort_direction' => array(
							'type' => 'string',
							'enum' => array( 'asc', 'desc' ),
						),
						'columns'        => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'maxItems'    => 100,
							'description' => __( 'Only these column keys (default: every visible column).', '404ops-data-tables' ),
						),
					) + Schema::paging_properties(),
					'required'   => array( 'table_id' ),
				),
				'scope'        => self::SCOPE_READ,
				'capability'   => 'read',
				'handler'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $reader->query_rows( $args, $context ),
			)
		);

		$extension->read_tool(
			self::DESCRIBE_COLUMN,
			array(
				'title'        => __( 'Describe a table column', '404ops-data-tables' ),
				'description'  => __( 'Statistics for one visible column over the table\'s visible rows: how many are filled, blank and distinct, and for number, currency, date and time columns the smallest and largest value and how many cells do not parse as the type.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
						'column'   => array(
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => 64,
							'description' => __( 'The column key.', '404ops-data-tables' ),
						),
					),
					'required'   => array( 'table_id', 'column' ),
				),
				'scope'        => self::SCOPE_READ,
				'capability'   => 'read',
				'handler'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $reader->describe_column( $args, $context ),
			)
		);

		$extension->write_tool(
			self::ADD_ROWS,
			array(
				'title'        => __( 'Request new table rows', '404ops-data-tables' ),
				'description'  => __( 'Requests up to 25 new rows. Each row is an object of column key to text value; columns left out stay blank; every value must fit its column\'s type. Tables that re-read their source refuse row edits.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
						'rows'     => array(
							'description' => __( 'A list of 1 to 25 objects, e.g. [{"c1":"Mowing","c2":"40"}].', '404ops-data-tables' ),
						),
					),
					'required'   => array( 'table_id', 'rows' ),
				),
				'scope'        => self::SCOPE_WRITE,
				'capability'   => 'read',
				'prepare'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $writer->prepare_add_rows( $args, $context ),
				'apply'        => static fn ( array $args, GateContext|ConnectorContext $context ) => $writer->apply_add_rows( $args, $context ),
			)
		);

		$extension->write_tool(
			self::UPDATE_CELL,
			array(
				'title'        => __( 'Request a cell change', '404ops-data-tables' ),
				'description'  => __( 'Requests a new value for one cell. Pass the row\'s revision from query_rows so a row changed since you read it is refused rather than overwritten. The value must fit the column\'s type.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
						'row_id'   => Schema::id_property( __( 'The row id, as query_rows reports it.', '404ops-data-tables' ) ),
						'column'   => array(
							'type'      => 'string',
							'minLength' => 1,
							'maxLength' => 64,
						),
						'value'    => array(
							'type'        => 'string',
							'maxLength'   => EditPolicy::MAX_CELL_CHARS,
							'description' => __( 'The new value, as text. Empty clears the cell.', '404ops-data-tables' ),
						),
						'revision' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => __( 'The row revision you read.', '404ops-data-tables' ),
						),
					),
					'required'   => array( 'table_id', 'row_id', 'column', 'value' ),
				),
				'scope'        => self::SCOPE_WRITE,
				'capability'   => 'read',
				'idempotent'   => true,
				'destructive'  => true,
				'prepare'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $writer->prepare_update_cell( $args, $context ),
				'apply'        => static fn ( array $args, GateContext|ConnectorContext $context ) => $writer->apply_update_cell( $args, $context ),
			)
		);

		$extension->write_tool(
			self::REFRESH_TABLE,
			array(
				'title'        => __( 'Request a table refresh', '404ops-data-tables' ),
				'description'  => __( 'Requests that a source-backed table re-read its source (a URL, an uploaded file, a spreadsheet, site content) and replace its rows. On failure the table keeps its previous rows.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
					),
					'required'   => array( 'table_id' ),
				),
				'scope'        => self::SCOPE_WRITE,
				'capability'   => Menu::CAPABILITY,
				'idempotent'   => true,
				'destructive'  => true,
				'prepare'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $writer->prepare_refresh( $args, $context ),
				'apply'        => static fn ( array $args ) => $writer->apply_refresh( $args ),
			)
		);

		$this->register_row_tools( $extension, $table );
		$this->register_column_tools( $extension, $table, $columns );

		/**
		 * Lets an add-on declare further tools on this plugin's extension.
		 *
		 * @param \Ops404AgentGate\Extensions\Extension|\Ops404AiAgentConnector\Integration\Extension $extension The registration handle.
		 * @param GateRegistry|ConnectorRegistry          $registry  The host registry.
		 */
		do_action( self::EXTEND_HOOK, $extension, $registry ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- EXTEND_HOOK is the constant 'ops404_data_tables_agent_tools' (prefixed); the sniff cannot resolve class constants.
	}

	/**
	 * delete_rows, hide_rows, show_rows (dt#29).
	 *
	 * @param callable():array<string,mixed> $table The table_id property.
	 */
	private function register_row_tools( \Ops404AgentGate\Extensions\Extension|\Ops404AiAgentConnector\Integration\Extension $extension, callable $table ): void {
		$writer = $this->writer;

		$extension->write_tool(
			self::DELETE_ROWS,
			array(
				'title'        => __( 'Request row deletions', '404ops-data-tables' ),
				'description'  => sprintf(
					/* translators: %d: the most rows one request may delete. */
					__( 'Requests that up to %d rows be PERMANENTLY deleted. Name each row by its id, optionally with the revision query_rows returned, so a row changed since you read it is kept rather than deleted. The approver sees every row being deleted. Tables that re-read their source refuse row edits.', '404ops-data-tables' ),
					RowWriter::MAX_DELETE_ROWS
				),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
						'rows'     => array(
							'description' => __( 'A list of row ids, or of {"row_id": id, "revision": n} objects, e.g. [{"row_id":41,"revision":0}].', '404ops-data-tables' ),
						),
					),
					'required'   => array( 'table_id', 'rows' ),
				),
				'scope'        => self::SCOPE_WRITE,
				'capability'   => 'read',
				'destructive'  => true,
				'prepare'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $writer->prepare_delete_rows( $args, $context ),
				'apply'        => static fn ( array $args, GateContext|ConnectorContext $context ) => $writer->apply_delete_rows( $args, $context ),
			)
		);

		$extension->write_tool(
			self::HIDE_ROWS,
			array(
				'title'        => __( 'Request hiding rows from visitors', '404ops-data-tables' ),
				'description'  => sprintf(
					/* translators: %d: the most rows one request may name. */
					__( 'Requests that up to %d visible rows be hidden from visitors. The rows stay in the table and can be shown again; once hidden, agents no longer see them either.', '404ops-data-tables' ),
					RowWriter::MAX_VISIBILITY_ROWS
				),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
						'row_ids'  => array(
							'description' => __( 'A list of row ids, as query_rows reports them, e.g. [41, 42].', '404ops-data-tables' ),
						),
					),
					'required'   => array( 'table_id', 'row_ids' ),
				),
				'scope'        => self::SCOPE_WRITE,
				'capability'   => Menu::CAPABILITY,
				'idempotent'   => true,
				'prepare'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $writer->prepare_hide_rows( $args, $context ),
				'apply'        => static fn ( array $args ) => $writer->apply_hide_rows( $args ),
			)
		);

		$extension->write_tool(
			self::SHOW_ROWS,
			array(
				'title'        => __( 'Request showing hidden rows again', '404ops-data-tables' ),
				'description'  => __( 'Requests that hidden rows be shown to visitors again: name row ids (for example rows you hid earlier), or set "all" for every hidden row. Hidden rows are never shown to agents, so the answer is the same whether or not an id is hidden; an administrator reviews them before approving.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
						'row_ids'  => array(
							'description' => __( 'A list of row ids, e.g. [41, 42]. Omit when "all" is set.', '404ops-data-tables' ),
						),
						'all'      => array(
							'type'        => 'boolean',
							'description' => __( 'Show every row the table hides.', '404ops-data-tables' ),
						),
					),
					'required'   => array( 'table_id' ),
				),
				'scope'        => self::SCOPE_WRITE,
				'capability'   => Menu::CAPABILITY,
				'idempotent'   => true,
				'prepare'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $writer->prepare_show_rows( $args, $context ),
				'apply'        => static fn ( array $args ) => $writer->apply_show_rows( $args ),
			)
		);
	}

	/**
	 * add_column, update_column, reorder_columns (dt#29).
	 *
	 * @param callable():array<string,mixed> $table The table_id property.
	 */
	private function register_column_tools( \Ops404AgentGate\Extensions\Extension|\Ops404AiAgentConnector\Integration\Extension $extension, callable $table, ColumnWriter $columns ): void {
		$label    = static fn ( string $description ): array => array(
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => ColumnWriter::MAX_LABEL,
			'description' => $description,
		);
		$type     = static fn (): array => array(
			'type'        => 'string',
			'enum'        => ColumnType::all(),
			'description' => __( 'The column type.', '404ops-data-tables' ),
		);
		$version  = static fn (): array => array(
			'columns_version' => array(
				'type'        => 'string',
				'pattern'     => '^[a-f0-9]{64}$',
				'description' => __( 'Set by the approval plan, not by you: the request is refused if the table\'s columns changed since it was made.', '404ops-data-tables' ),
			),
		);
		$currency = static fn (): array => array(
			'type'        => 'string',
			'pattern'     => '^[A-Za-z]{3}$',
			'description' => __( 'For a currency column: a three-letter ISO 4217 code (default USD).', '404ops-data-tables' ),
		);

		$extension->write_tool(
			self::ADD_COLUMN,
			array(
				'title'        => __( 'Request a new column', '404ops-data-tables' ),
				'description'  => __( 'Requests a new column at the end of a table; every existing row gets an empty cell in it. Tables that re-read their source refuse it.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
						'label'    => $label( __( 'The new column\'s name.', '404ops-data-tables' ) ),
						'type'     => $type(),
						'currency' => $currency(),
					) + $version(),
					'required'   => array( 'table_id', 'label' ),
				),
				'scope'        => self::SCOPE_WRITE,
				'capability'   => Menu::CAPABILITY,
				'prepare'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $columns->prepare_add_column( $args, $context ),
				'apply'        => static fn ( array $args ) => $columns->apply_add_column( $args ),
			)
		);

		$extension->write_tool(
			self::UPDATE_COLUMN,
			array(
				'title'        => __( 'Request a column change', '404ops-data-tables' ),
				'description'  => __( 'Requests a change to one visible column: a new label, a new type (the preview counts the values that would not read as it), a currency, and/or hiding it from visitors. Refused if the columns change before approval.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
						'column'   => array(
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => 64,
							'description' => __( 'The column key.', '404ops-data-tables' ),
						),
						'label'    => $label( __( 'A new name for the column.', '404ops-data-tables' ) ),
						'type'     => $type(),
						'currency' => $currency(),
						'hide'     => array(
							'type'        => 'boolean',
							'description' => __( 'True hides the column from visitors (and agents). Showing a hidden column is an administrator\'s Columns-tab action.', '404ops-data-tables' ),
						),
					) + $version(),
					'required'   => array( 'table_id', 'column' ),
				),
				'scope'        => self::SCOPE_WRITE,
				'capability'   => Menu::CAPABILITY,
				'destructive'  => true,
				'prepare'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $columns->prepare_update_column( $args, $context ),
				'apply'        => static fn ( array $args ) => $columns->apply_update_column( $args ),
			)
		);

		$extension->write_tool(
			self::REORDER_COLUMNS,
			array(
				'title'        => __( 'Request a new column order', '404ops-data-tables' ),
				'description'  => __( 'Requests a new order for the visible columns: list every visible column key exactly once. Hidden columns keep their places.', '404ops-data-tables' ),
				'input_schema' => static fn (): array => array(
					'properties' => array(
						'table_id' => $table(),
						'columns'  => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'maxItems'    => 100,
							'description' => __( 'Every visible column key, in the new order.', '404ops-data-tables' ),
						),
					) + $version(),
					'required'   => array( 'table_id', 'columns' ),
				),
				'scope'        => self::SCOPE_WRITE,
				'capability'   => Menu::CAPABILITY,
				'idempotent'   => true,
				'prepare'      => static fn ( array $args, GateContext|ConnectorContext $context ) => $columns->prepare_reorder_columns( $args, $context ),
				'apply'        => static fn ( array $args ) => $columns->apply_reorder_columns( $args ),
			)
		);
	}
}
