<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Agent;

use Ops404AgentGate\Extensions\Context as GateContext;
use Ops404AiAgentConnector\Integration\Context as ConnectorContext;
use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Admin\TableEditorSaveHandler;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Edit\EditPolicy;
use Ops404DataTables\Edit\SourceGate;
use Ops404DataTables\Table\CellRules;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TableDef;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The COLUMN write tools (dt#29; scope `404ops-data-tables:tables:write`, each a
 * `prepare` + `apply` pair Agent Gate queues for an administrator): add a
 * column, change one column (rename, retype, hide), reorder the visible
 * columns.
 *
 * THE COLUMNS TAB'S AUTHORITY AND ITS PARSER. Column structure is an
 * administrator's decision on every other surface (the Columns tab, the
 * automation REST configuration route), so every tool here is gated on
 * `Admin\Menu::CAPABILITY` -- a per-table front-end editor's agent cannot
 * change columns. A changed column set is built as the Columns tab's own
 * submission (every column, in order, through
 * `Admin\TableEditorSaveHandler::columns_from_array()` -- the parser the tab
 * and `POST /tables/{id}/configuration` run), so an agent can never store a
 * column definition the tab could not: types normalize through
 * `ColumnType`, conditional rules the new type cannot express are dropped,
 * hand-painted cell styles survive. A new column is minted exactly as the
 * grid's "Add column" mints one (`TableRepository::next_column_key()`, then
 * `ColumnSet::with()`), and a source that re-reads its rows refuses it with
 * the grid's own sentence (`Edit\SourceGate`).
 *
 * THE VISITOR PROJECTION HOLDS. An agent names visible columns only (a
 * hidden column's key answers exactly like an unknown one), may HIDE a
 * visible column but never show a hidden one (publishing a column the agent
 * has never been allowed to read is a human's call, made on the Columns tab
 * with the values in front of them), and reorders the VISIBLE columns only:
 * hidden columns keep the positions they hold. Tables whose rows an agent
 * may not read (`TableAccess::rows_refusal()`) are refused here too.
 *
 * COMPARE-AND-SWAP ON THE COLUMN SET. Prepare pins a digest of the stored
 * column definitions (`ColumnSet::to_json()`) in the plan as the optional
 * `columns_version` argument -- Agent Gate stores and re-validates a plan's
 * arguments against the tool's published schema, so every pinned fact has
 * to be a schema property -- and prepare (which Agent Gate runs again at
 * approval) and apply both refuse (`columns_changed`, 409) when anything
 * about the columns changed since: a row edit in between does not matter, a
 * rename by an administrator does. Every accepted change bumps the table
 * revision, as every Columns-tab save does.
 */
final class ColumnWriter {

	/** A column label is at most this long (the grid's label field). */
	public const MAX_LABEL = 120;

	/** How many visible values a retype preview checks. */
	public const RETYPE_SCAN = 5000;

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( TableRepository $tables, RowRepository $rows ) {
		$this->tables = $tables;
		$this->rows   = $rows;
	}

	// -- add a column ------------------------------------------------------------

	/**
	 * `prepare` for `404ops-data-tables/add_column`.
	 *
	 * @param array<string,mixed> $args
	 * @return array{args:array<string,mixed>,preview:array<string,mixed>}|WP_Error
	 */
	public function prepare_add_column( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->target( $args, $context );
		if ( is_wp_error( $table ) ) {
			return $table;
		}
		$gate = SourceGate::check( $table );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}
		$pinned = self::pinned( $table, $args );
		if ( is_wp_error( $pinned ) ) {
			return $pinned;
		}

		$label = self::label( $args['label'] ?? null );
		if ( is_wp_error( $label ) ) {
			return $label;
		}
		$type = self::type( $args['type'] ?? ColumnType::TEXT );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$currency = self::currency( $args['currency'] ?? null, $type );
		if ( is_wp_error( $currency ) ) {
			return $currency;
		}

		return array(
			'args'    => array(
				'table_id'        => $table->id(),
				'label'           => $label,
				'type'            => $type,
				'currency'        => $currency,
				'columns_version' => self::digest( $table ),
			),
			'preview' => array(
				'summary' => sprintf(
					/* translators: 1: column label, 2: column type label, 3: table name. */
					__( 'Adds the column "%1$s" (%2$s) to the end of the table "%3$s". Every existing row gets an empty cell in it.', '404ops-data-tables' ),
					$label,
					ColumnType::label( $type ),
					$table->name()
				),
				'lines'   => array(
					/* translators: %s: comma-separated column labels. */
					sprintf( __( 'Columns now: %s', '404ops-data-tables' ), self::labels( TableAccess::columns( $table ) ) ),
				),
				'link'    => RowWriter::link( $table ),
			),
		);
	}

	/**
	 * `apply` for `404ops-data-tables/add_column`.
	 *
	 * @param array<string,mixed> $args The stored plan.
	 * @return true|WP_Error
	 */
	public function apply_add_column( array $args ) {
		$table = $this->apply_target( $args );
		if ( is_wp_error( $table ) ) {
			return $table;
		}
		$gate = SourceGate::check( $table );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		// The grid's add_column(): an empty key means the sequence did not
		// advance, and a GUESSED key could overwrite an existing column
		// (ColumnSet::with() is keyed), so that is a refusal, never a guess.
		$key = $this->tables->next_column_key( $table->id() );
		if ( '' === $key ) {
			return self::write_failed();
		}

		$columns = $table->columns()->with( new ColumnDef( $key, (string) ( $args['label'] ?? '' ), (string) ( $args['type'] ?? ColumnType::TEXT ), (string) ( $args['currency'] ?? 'USD' ) ) );

		return $this->store( $table, $columns );
	}

	// -- change one column -------------------------------------------------------

	/**
	 * `prepare` for `404ops-data-tables/update_column`: rename, retype and/or hide
	 * one visible column. A retype's preview counts how many of the column's
	 * visible values would not read as the new type, and how many of its
	 * highlight rules would stop applying.
	 *
	 * @param array<string,mixed> $args
	 * @return array{args:array<string,mixed>,preview:array<string,mixed>}|WP_Error
	 */
	public function prepare_update_column( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->target( $args, $context );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$pinned = self::pinned( $table, $args );
		if ( is_wp_error( $pinned ) ) {
			return $pinned;
		}
		$plan = $this->column_change( $table, $args );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		list( $column, $change ) = $plan;

		$lines = array();
		if ( isset( $change['label'] ) ) {
			/* translators: 1: old label, 2: new label. */
			$lines[] = sprintf( __( 'Name: "%1$s" becomes "%2$s"', '404ops-data-tables' ), RowWriter::quote( $column->label() ), RowWriter::quote( $change['label'] ) );
		}
		if ( isset( $change['type'] ) ) {
			$lines[] = sprintf(
				/* translators: 1: old type label, 2: new type label. */
				__( 'Type: %1$s becomes %2$s', '404ops-data-tables' ),
				ColumnType::label( $column->type() ),
				ColumnType::label( $change['type'] ) . ( ColumnType::CURRENCY === $change['type'] ? ' (' . $change['currency'] . ')' : '' )
			);
			$lines = array_merge( $lines, $this->retype_effects( $table, $column, $change['type'], $change['currency'] ?? 'USD' ) );
		} elseif ( isset( $change['currency'] ) ) {
			/* translators: 1: old currency code, 2: new currency code. */
			$lines[] = sprintf( __( 'Currency: %1$s becomes %2$s', '404ops-data-tables' ), $column->currency(), $change['currency'] );
		}
		if ( ! empty( $change['hide'] ) ) {
			$lines[] = __( 'Hidden from visitors: its values stay stored, and agents stop seeing the column. Showing it again is done on the Columns tab.', '404ops-data-tables' );
		}

		return array(
			'args'    => array_merge(
				array(
					'table_id' => $table->id(),
					'column'   => $column->key(),
				),
				array_intersect_key( $change, array_flip( array( 'label', 'type', 'currency', 'hide' ) ) ),
				array( 'columns_version' => self::digest( $table ) )
			),
			'preview' => array(
				'summary' => sprintf(
					/* translators: 1: column label, 2: table name. */
					__( 'Changes the column "%1$s" of the table "%2$s".', '404ops-data-tables' ),
					$column->label(),
					$table->name()
				),
				'warning' => isset( $change['type'] ) || ! empty( $change['hide'] ),
				'lines'   => $lines,
				'link'    => RowWriter::link( $table ),
			),
		);
	}

	/**
	 * `apply` for `404ops-data-tables/update_column`.
	 *
	 * @param array<string,mixed> $args The stored plan.
	 * @return true|WP_Error
	 */
	public function apply_update_column( array $args ) {
		$table = $this->apply_target( $args );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		// The change is re-derived from the plan's own arguments against the
		// table as it is NOW (the same validation prepare ran).
		$plan = $this->column_change( $table, $args );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$key    = $plan[0]->key();
		$change = $plan[1];
		$raw    = array();
		foreach ( $table->columns() as $column ) {
			$entry = $column->to_array();
			if ( $column->key() === $key ) {
				$entry = self::changed_entry( $entry, $change );
			}
			$raw[] = $entry;
		}

		return $this->store( $table, ( new TableEditorSaveHandler( $this->tables ) )->columns_from_array( $raw, $table ) );
	}

	// -- reorder ------------------------------------------------------------------

	/**
	 * `prepare` for `404ops-data-tables/reorder_columns`: a new order for the VISIBLE
	 * columns -- the list must name every visible column exactly once. Hidden
	 * columns keep the positions they hold, so the reorder neither reveals
	 * nor needs them.
	 *
	 * @param array<string,mixed> $args
	 * @return array{args:array<string,mixed>,preview:array<string,mixed>}|WP_Error
	 */
	public function prepare_reorder_columns( array $args, GateContext|ConnectorContext $context ) {
		$table = $this->target( $args, $context );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$pinned = self::pinned( $table, $args );
		if ( is_wp_error( $pinned ) ) {
			return $pinned;
		}
		$visible = TableAccess::columns( $table );
		$order   = $args['columns'] ?? null;
		if ( ! is_array( $order ) || array_values( $order ) !== $order || count( $order ) !== count( $visible ) || count( array_unique( $order ) ) !== count( $order ) || array() !== array_diff( $order, array_keys( $visible ) ) ) {
			return new WP_Error( 'bad_order', __( 'Send "columns" as every visible column key exactly once, in the new order.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}
		if ( array_keys( $visible ) === $order ) {
			return new WP_Error( 'no_change', __( 'The columns are already in that order.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}

		$next = array();
		foreach ( $order as $key ) {
			$next[ $key ] = $visible[ $key ];
		}

		return array(
			'args'    => array(
				'table_id'        => $table->id(),
				'columns'         => $order,
				'columns_version' => self::digest( $table ),
			),
			'preview' => array(
				'summary' => sprintf(
					/* translators: %s: table name. */
					__( 'Reorders the visible columns of the table "%s".', '404ops-data-tables' ),
					$table->name()
				),
				'lines'   => array(
					/* translators: %s: comma-separated column labels. */
					sprintf( __( 'New order: %s', '404ops-data-tables' ), self::labels( $next ) ),
					/* translators: %s: comma-separated column labels. */
					sprintf( __( 'Was: %s', '404ops-data-tables' ), self::labels( $visible ) ),
				),
				'link'    => RowWriter::link( $table ),
			),
		);
	}

	/**
	 * `apply` for `404ops-data-tables/reorder_columns`.
	 *
	 * @param array<string,mixed> $args The stored plan.
	 * @return true|WP_Error
	 */
	public function apply_reorder_columns( array $args ) {
		$table = $this->apply_target( $args );
		if ( is_wp_error( $table ) ) {
			return $table;
		}

		$order = array_values( array_map( 'strval', (array) ( $args['columns'] ?? array() ) ) );
		$raw   = array();
		foreach ( $table->columns() as $column ) {
			// A visible column's slot takes the next visible column of the
			// new order; a hidden column keeps its own slot.
			$entry = $column->is_visible() ? $table->columns()->get( (string) array_shift( $order ) ) : $column;
			if ( null === $entry ) {
				return self::columns_changed();
			}
			$raw[] = $entry->to_array();
		}

		return $this->store( $table, ( new TableEditorSaveHandler( $this->tables ) )->columns_from_array( $raw, $table ) );
	}

	// -- shared ------------------------------------------------------------------

	/**
	 * The table, for a prepare: the acting user may see it, holds the editor
	 * capability, and an agent may read its rows.
	 *
	 * @param array<string,mixed> $args
	 * @return TableDef|WP_Error
	 */
	private function target( array $args, GateContext|ConnectorContext $context ) {
		$table = TableAccess::find( $this->tables, (int) ( $args['table_id'] ?? 0 ), $context->user_id() );
		if ( is_wp_error( $table ) ) {
			return $table;
		}
		if ( ! user_can( $context->user_id(), Menu::CAPABILITY ) ) {
			return new WP_Error( 'forbidden', __( 'Only a user who manages tables may change its columns.', '404ops-data-tables' ), array( 'status' => 403 ) );
		}

		return TableAccess::rows_error( $table ) ?? $table;
	}

	/**
	 * The table for an apply: it still exists, an agent may still read its
	 * rows, and its columns are the ones the preview described.
	 *
	 * @param array<string,mixed> $args
	 * @return TableDef|WP_Error
	 */
	private function apply_target( array $args ) {
		$table = $this->tables->find( (int) ( $args['table_id'] ?? 0 ) );
		if ( null === $table ) {
			return new WP_Error( 'table_not_found', __( 'The table no longer exists.', '404ops-data-tables' ), array( 'status' => 404 ) );
		}
		$refused = TableAccess::rows_error( $table );
		if ( null !== $refused ) {
			return $refused;
		}
		$pinned = self::pinned( $table, $args );

		return is_wp_error( $pinned ) ? $pinned : $table;
	}

	/**
	 * Refuses when the request pins a column-set version that is no longer
	 * the table's (a plan being approved after the columns changed).
	 *
	 * @param array<string,mixed> $args
	 * @return true|WP_Error
	 */
	private static function pinned( TableDef $table, array $args ) {
		if ( isset( $args['columns_version'] ) && ! hash_equals( self::digest( $table ), (string) $args['columns_version'] ) ) {
			return self::columns_changed();
		}

		return true;
	}

	/**
	 * Validates an update_column request into the change it makes.
	 *
	 * @param array<string,mixed> $args
	 * @return array{0:ColumnDef,1:array<string,mixed>}|WP_Error
	 */
	private function column_change( TableDef $table, array $args ) {
		$visible = TableAccess::columns( $table );
		$key     = (string) ( $args['column'] ?? '' );
		if ( ! isset( $visible[ $key ] ) ) {
			return new WP_Error( 'unknown_column', __( 'Name visible column keys, as list_tables reports them.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}
		$column = $visible[ $key ];
		$change = array();

		if ( isset( $args['label'] ) ) {
			$label = self::label( $args['label'] );
			if ( is_wp_error( $label ) ) {
				return $label;
			}
			if ( $label !== $column->label() ) {
				$change['label'] = $label;
			}
		}

		$type = $column->type();
		if ( isset( $args['type'] ) ) {
			$type = self::type( $args['type'] );
			if ( is_wp_error( $type ) ) {
				return $type;
			}
		}
		if ( isset( $args['currency'] ) && ColumnType::CURRENCY !== $type ) {
			return new WP_Error( 'bad_currency', __( 'A currency code applies only to a currency column.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}
		$currency = self::currency( $args['currency'] ?? ( ColumnType::CURRENCY === $column->type() ? $column->currency() : null ), $type );
		if ( is_wp_error( $currency ) ) {
			return $currency;
		}
		if ( $type !== $column->type() ) {
			// The ownership column's values are identities (user ids,
			// emails) compared as text; retyping it could stop a visitor's
			// own rows from being theirs.
			if ( EditPolicy::ownership_column_key( $table ) === $key ) {
				return new WP_Error( 'ownership_column', __( 'The column that records who owns each row cannot change type.', '404ops-data-tables' ), array( 'status' => 400 ) );
			}
			$change['type'] = $type;
			if ( ColumnType::CURRENCY === $type ) {
				$change['currency'] = $currency;
			}
		} elseif ( ColumnType::CURRENCY === $type && $currency !== $column->currency() ) {
			$change['currency'] = $currency;
		}

		if ( array_key_exists( 'hide', $args ) ) {
			if ( true !== $args['hide'] ) {
				return new WP_Error( 'bad_hide', __( 'Set "hide" to true to hide the column from visitors. Showing a hidden column is done on the Columns tab.', '404ops-data-tables' ), array( 'status' => 400 ) );
			}
			$change['hide'] = true;
		}

		if ( array() === $change ) {
			return new WP_Error( 'no_change', __( 'Name at least one change: a new label, a new type or currency, or "hide": true.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}

		return array( $column, $change );
	}

	/**
	 * A column's Columns-tab entry with the change applied.
	 *
	 * @param array<string,mixed> $entry  ColumnDef::to_array().
	 * @param array<string,mixed> $change The validated change.
	 * @return array<string,mixed>
	 */
	private static function changed_entry( array $entry, array $change ): array {
		if ( isset( $change['label'] ) ) {
			$entry['label'] = (string) $change['label'];
		}
		if ( isset( $change['type'] ) ) {
			$entry['type'] = (string) $change['type'];
		}
		if ( isset( $change['currency'] ) ) {
			$entry['currency'] = (string) $change['currency'];
		}
		if ( ! empty( $change['hide'] ) ) {
			$entry['visible'] = false;
		}

		return $entry;
	}

	/**
	 * What a retype does to the data, in preview lines: how many of the
	 * column's visible values (the first RETYPE_SCAN read) do not read as the
	 * new type, and how many of its highlight rules the new type cannot
	 * express (they stop applying, as on the Columns tab).
	 *
	 * @return list<string>
	 */
	private function retype_effects( TableDef $table, ColumnDef $column, string $type, string $currency ): array {
		$probe   = new ColumnDef( $column->key(), $column->label(), $type, $currency );
		$caster  = $table->caster();
		$checked = 0;
		$invalid = 0;
		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id(), $table->hidden_rows()->ids() ) as $row ) {
			if ( $checked >= self::RETYPE_SCAN ) {
				break;
			}
			$raw = trim( (string) ( $row['data'][ $column->key() ] ?? '' ) );
			if ( '' === $raw ) {
				continue;
			}
			++$checked;
			if ( ! $caster->is_valid_value( $probe, $raw ) ) {
				++$invalid;
			}
		}

		$lines = array(
			sprintf(
				/* translators: 1: values that do not read as the type, 2: values checked, 3: type label. */
				__( '%1$d of the %2$d filled values checked do not read as %3$s; they keep their text, but sort, filter and total as missing.', '404ops-data-tables' ),
				$invalid,
				$checked,
				ColumnType::label( $type )
			),
		);

		$rules = count( $column->rules()->all() );
		$kept  = count( CellRules::from_array( $column->rules()->to_array(), $type, $currency )->all() );
		if ( $kept < $rules ) {
			$lines[] = sprintf(
				/* translators: %d: number of highlight rules. */
				_n( '%d highlight rule on this column tests something the new type cannot, and stops applying.', '%d highlight rules on this column test something the new type cannot, and stop applying.', $rules - $kept, '404ops-data-tables' ),
				$rules - $kept
			);
		}
		$lines[] = __( 'The table\'s query index and any chart built on it must be prepared again after a type change.', '404ops-data-tables' );

		return $lines;
	}

	/**
	 * Stores a column set and bumps the revision, as every Columns-tab save.
	 *
	 * @return true|WP_Error
	 */
	private function store( TableDef $table, ColumnSet $columns ) {
		if ( ! $this->tables->update_columns( $table->id(), $columns ) ) {
			return self::write_failed();
		}
		if ( 0 === $this->tables->bump_revision( $table->id() ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the reporting channel the editor save and GridController use for a failed bump; the write itself succeeded.
			error_log( sprintf( '404ops Data Tables: agent column change on table %d saved but its revision could not be bumped; cached output may be stale.', $table->id() ) );
		}

		return true;
	}

	/** The compare-and-swap token: a digest of the stored column definitions. */
	private static function digest( TableDef $table ): string {
		return hash( 'sha256', $table->columns()->to_json() );
	}

	/**
	 * @param mixed $raw
	 * @return string|WP_Error
	 */
	private static function label( $raw ) {
		$label = is_string( $raw ) ? trim( sanitize_text_field( $raw ) ) : '';
		if ( '' === $label || mb_strlen( $label ) > self::MAX_LABEL ) {
			return new WP_Error(
				'bad_label',
				sprintf(
					/* translators: %d: the longest label accepted. */
					__( 'A column label is 1 to %d characters of plain text.', '404ops-data-tables' ),
					self::MAX_LABEL
				),
				array( 'status' => 400 )
			);
		}

		return $label;
	}

	/**
	 * @param mixed $raw
	 * @return string|WP_Error
	 */
	private static function type( $raw ) {
		if ( ! is_string( $raw ) || ! ColumnType::is_valid( $raw ) ) {
			return new WP_Error(
				'bad_type',
				/* translators: %s: comma-separated column types. */
				sprintf( __( 'A column type is one of: %s.', '404ops-data-tables' ), implode( ', ', ColumnType::all() ) ),
				array( 'status' => 400 )
			);
		}

		return $raw;
	}

	/**
	 * @param mixed $raw
	 * @return string|WP_Error
	 */
	private static function currency( $raw, string $type ) {
		if ( ColumnType::CURRENCY !== $type ) {
			return 'USD';
		}
		if ( null === $raw ) {
			return 'USD';
		}
		if ( ! is_string( $raw ) || 1 !== preg_match( '/^[A-Za-z]{3}$/', $raw ) ) {
			return new WP_Error( 'bad_currency', __( 'A currency is a three-letter ISO 4217 code, such as USD or EUR.', '404ops-data-tables' ), array( 'status' => 400 ) );
		}

		return strtoupper( $raw );
	}

	/**
	 * @param array<string,ColumnDef> $columns
	 */
	private static function labels( array $columns ): string {
		return implode( ', ', array_map( static fn ( ColumnDef $column ): string => $column->label(), array_values( $columns ) ) );
	}

	private static function columns_changed(): WP_Error {
		return new WP_Error( 'columns_changed', __( 'The table\'s columns changed after this request was made, so nothing was changed. Ask the agent to read the table again.', '404ops-data-tables' ), array( 'status' => 409 ) );
	}

	private static function write_failed(): WP_Error {
		return new WP_Error( 'write_failed', __( 'That change could not be saved. The table is unchanged.', '404ops-data-tables' ), array( 'status' => 500 ) );
	}
}
