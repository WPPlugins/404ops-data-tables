<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Forms -> entries -> table, for every registered `FormEntriesAdapter`: the
 * detect -> import -> refresh walk `Import\TablePressImporter` established,
 * generalized over the adapter registry instead of one hard-wired source.
 *
 * READ-ONLY ON EVERY SOURCE, ALWAYS: all reads go through the adapters'
 * contract (see `FormEntriesAdapter`); every write targets a freshly created
 * or already-imported OWN table through `Import\Importer` -- never the form
 * plugin's storage. There is no entry write-back to any form plugin, by
 * design.
 *
 * REFRESH HONESTY (the two failure modes the dt#22 brief names, and this
 * class's two named treatments for them):
 *
 * - SOURCE PLUGIN DEACTIVATED between import and refresh: the adapter is no
 *   longer in the registry (or reports itself unavailable). The refresh
 *   fails with the source NAMED in the message and the table is left
 *   untouched -- `Import\Importer::resync()` writes a new batch and only
 *   promotes it at the end, and every named check below throws BEFORE the
 *   first write, so a failed refresh leaves the previous batch live.
 * - FORM FIELDS CHANGED between import and refresh (fields added or removed
 *   in the form builder): positional safety decides the treatment. A field
 *   APPENDED at the end of the form is adopted on refresh -- the extended
 *   column set carries the live columns as an exact prefix (asserted again
 *   inside `Import\Importer::resync()`'s ownership window, so a table that
 *   changed mid-refresh takes the lost-race exit), the appended columns are
 *   typed through `FieldColumnMapper` from a bounded sample of real values,
 *   and older entries read blank in them, exactly as they would on a
 *   re-import. Every OTHER change -- a field removed, renamed, reordered, or
 *   inserted before the end, any of which moves where existing values sit --
 *   fails the refresh naming exactly which labels were added and which were
 *   removed, with the instruction that picks the changed layout up on
 *   purpose: a re-import. (This adoption is the later slice the first
 *   form-entries slice refused honestly in favour of; dt#22 P11's
 *   "handle schema changes" acceptance is it.)
 *
 * @since 2.8.0
 */
final class FormEntriesImporter {

	/** `ops404_dt_tables.source_type` for every table this importer mints (12 chars, within the column's 20). */
	public const SOURCE_TYPE = 'form-entries';

	private Registry $registry;
	private TableRepository $tables;
	private Importer $importer;

	public function __construct( Registry $registry, TableRepository $tables, Importer $importer ) {
		$this->registry = $registry;
		$this->tables   = $tables;
		$this->importer = $importer;
	}

	/**
	 * One preview row per importable form, grouped per adapter in registry
	 * order -- the import screen's list. Never writes anything.
	 *
	 * @return array<int,array{adapter:string,adapter_label:string,id:string,title:string,entries:int,columns:int,truncated_forms:bool,already_imported:bool,target_table_id:int,target_table_name:string}>
	 */
	public function preview(): array {
		$out = array();

		foreach ( $this->registry->all() as $adapter ) {
			$list      = $adapter->list_forms();
			$truncated = $list['truncated'];

			foreach ( $list['forms'] as $form ) {
				$snapshot = $adapter->form( $form['id'] );
				$existing = $this->tables->find_by_source( self::SOURCE_TYPE, self::source_ref( $adapter->id(), $form['id'] ) );

				$out[] = array(
					'adapter'           => $adapter->id(),
					'adapter_label'     => $adapter->label(),
					'id'                => $form['id'],
					'title'             => '' !== $form['title'] ? $form['title'] : $form['id'],
					'entries'           => $form['entries'],
					'columns'           => null === $snapshot ? 0 : count( $snapshot['fields'] ),
					'truncated_forms'   => $truncated,
					'already_imported'  => null !== $existing,
					'target_table_id'   => null !== $existing ? $existing->id() : 0,
					'target_table_name' => null !== $existing ? $existing->name() : '',
				);
			}
		}

		return $out;
	}

	/**
	 * Imports (or re-syncs) exactly one form. The single entry point behind
	 * the import screen's per-form button.
	 *
	 * @return array{table_id:int, created:bool, rows:int, children:list<array{table_id:int,label:string,rows:int,created:bool,linked:bool}>}
	 * @throws ImportException With the failure NAMED -- source gone, form
	 *   gone, or nothing importable in it -- and never after a partial write.
	 */
	public function import_form( string $adapter_id, string $form_id ): array {
		$adapter = $this->require_adapter( $adapter_id );
		$def     = $this->with_entry_field( $adapter, $this->require_form( $adapter, $form_id ) );
		$columns = $this->require_columns( $adapter, $def );

		$existing = $this->tables->find_by_source( self::SOURCE_TYPE, self::source_ref( $adapter->id(), $form_id ) );

		// dt#29: every repeating group's layout is checked BEFORE the parent
		// is written, so a changed group refuses the whole import by name
		// instead of leaving a refreshed parent beside a stale child.
		$children = $this->plan_children( $adapter, $def );

		if ( null !== $existing ) {
			// The Re-sync button and the Import button land here together once
			// a table exists. An appended field is adopted (see the class
			// docblock); any other layout change refuses before a write, via
			// layout_extension() -> require_unchanged_layout().
			$extended = $this->layout_extension( $existing, $adapter, $def );

			$report   = $this->importer->resync( $existing, $this->rows_generator( $adapter, $def ), false, null, null, $extended );
			$children = $this->write_children( $adapter, $def, $existing->id(), $children );
			return array(
				'table_id' => $existing->id(),
				'created'  => false,
				'rows'     => $report->rows(),
				'children' => $children,
			);
		}

		$result = $this->importer->create_from_rows(
			$this->rows_generator( $adapter, $def ),
			'' !== $def['title'] ? $def['title'] : $form_id,
			self::SOURCE_TYPE,
			self::source_ref( $adapter->id(), $form_id ),
			false,
			'mdy',
			$columns
		);

		// The Entry ID is a join key, not content (dt#29): hidden at creation,
		// undoable in the Columns tab. A no-op for a form without groups.
		$this->hide_entry_column( $result['table_id'] );

		return array(
			'table_id' => $result['table_id'],
			'created'  => true,
			'rows'     => $result['report']->rows(),
			'children' => $this->write_children( $adapter, $def, $result['table_id'], $children ),
		);
	}

	/**
	 * Refreshes an already-imported form-entries table from its source. The
	 * named-failure contract is this method's product: every branch below
	 * says WHAT went away, in the message, before anything is written.
	 *
	 * @return array{rows:int,children:list<array{table_id:int,label:string,rows:int,created:bool,linked:bool}>}
	 * @throws ImportException Named; the table is left untouched.
	 */
	public function refresh( int $table_id ): array {
		$table = $this->tables->find( $table_id );

		if ( null === $table ) {
			throw new ImportException( esc_html__( 'That table could not be found.', '404ops-data-tables' ) );
		}

		if ( self::SOURCE_TYPE !== $table->source_type() ) {
			throw new ImportException(
				esc_html__( 'That table was not imported from a form source, so there is nothing here to refresh.', '404ops-data-tables' )
			);
		}

		$ref = self::parse_source_ref( $table->source_ref() );

		if ( null === $ref ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: the stored source reference. */
					esc_html__( 'This table\'s form source reference ("%s") is not a form-entries reference this plugin wrote, so it cannot be refreshed. The table was left unchanged.', '404ops-data-tables' ),
					esc_html( $table->source_ref() )
				)
			);
		}

		// THE DEACTIVATED-SOURCE CASE. The adapter ids registered are exactly
		// the sources whose plugin code is present this request; a missing id
		// means its plugin is gone, and the message names it -- the table's
		// owner is told the actual plugin, not "source missing".
		$adapter = $this->registry->find( $ref['adapter'] );

		if ( null === $adapter ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: the source plugin's registered name. */
					esc_html__( 'The source plugin for this table (%s) is no longer available -- it may have been deactivated or removed. The table was left unchanged.', '404ops-data-tables' ),
					esc_html( self::source_display_name( $ref['adapter'] ) )
				)
			);
		}

		if ( ! $adapter->is_available() ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: the source plugin's human label. */
					esc_html__( '%s is present but its form storage cannot be read right now. The table was left unchanged.', '404ops-data-tables' ),
					esc_html( $adapter->label() )
				)
			);
		}

		$def = $adapter->form( $ref['form'] );

		// A CHILD table (a repeating group, dt#29) refreshes by itself.
		if ( null !== $ref['group'] ) {
			return $this->refresh_child( $table, $adapter, $def, $ref );
		}

		if ( null === $def ) {
			throw new ImportException(
				sprintf(
					/* translators: 1: form id, 2: the source plugin's human label. */
					esc_html__( 'The form this table was imported from (form "%1$s" in %2$s) no longer exists or has no entries. The table was left unchanged.', '404ops-data-tables' ),
					esc_html( $ref['form'] ),
					esc_html( $adapter->label() )
				)
			);
		}

		// THE CHANGED-FIELDS CASE. An appended field is adopted as new
		// columns; anything else is the named refusal, because positional
		// refresh against silently moved values would paste them under the
		// wrong headers.
		$def      = $this->with_entry_field( $adapter, $def );
		$children = $this->plan_children( $adapter, $def );
		$extended = $this->layout_extension( $table, $adapter, $def );

		$report = $this->importer->resync( $table, $this->rows_generator( $adapter, $def ), false, null, null, $extended );

		return array(
			'rows'     => $report->rows(),
			'children' => $this->write_children( $adapter, $def, $table->id(), $children ),
		);
	}

	/* ------------------------------------------------------------------ *
	 * Repeating groups as linked child tables (dt#29, origin #22 P11)     *
	 * ------------------------------------------------------------------ */

	/**
	 * The parent form with its ENTRY ID field placed FIRST, when the adapter
	 * has repeating groups for it: the shared value the child tables link
	 * back by. First (on the parent and every child alike) so that the
	 * common drift -- a field appended to the form, or a sub-field appended
	 * to a group -- stays the ordinary "appended at the end" adoption. A
	 * form without groups imports exactly as before; one that GAINS its
	 * first group after import takes the named changed-layout refusal
	 * (re-import), because the id column would move every existing value.
	 *
	 * @param array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>} $def
	 * @return array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>}
	 */
	private function with_entry_field( FormEntriesAdapter $adapter, array $def ): array {
		if ( ! $adapter instanceof RepeatingGroups || array() === $adapter->repeaters( $def['id'] ) ) {
			return $def;
		}
		foreach ( $def['fields'] as $field ) {
			if ( RepeatingGroups::ENTRY_KEY === $field['key'] ) {
				return $def;
			}
		}
		array_unshift( $def['fields'], self::entry_field() );

		return $def;
	}

	/** @return array{key:string,label:string,type:string} */
	private static function entry_field(): array {
		return array(
			'key'   => RepeatingGroups::ENTRY_KEY,
			'label' => RepeatingGroups::ENTRY_LABEL,
			// Declared text: the id is an identity to match by, never a quantity.
			'type'  => 'text',
		);
	}

	/**
	 * Each repeating group's child definition, with its existing table (if
	 * any) and its layout decision made -- all reads, BEFORE any write.
	 *
	 * @param array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>} $def The parent form (with its entry field).
	 * @return list<array{group:array{key:string,label:string,fields:list<array{key:string,label:string,type:string}>},def:array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>},existing:TableDef|null,extended:ColumnSet|null,columns:ColumnSet|null}>
	 * @throws ImportException Named, when a group's layout changed non-additively.
	 */
	private function plan_children( FormEntriesAdapter $adapter, array $def ): array {
		if ( ! $adapter instanceof RepeatingGroups ) {
			return array();
		}

		$plans = array();
		foreach ( $adapter->repeaters( $def['id'] ) as $group ) {
			$child_def = array(
				'id'     => $def['id'],
				'title'  => $def['title'],
				'fields' => array_merge( array( self::entry_field() ), $group['fields'] ),
			);
			$existing  = $this->tables->find_by_source( self::SOURCE_TYPE, self::source_ref( $adapter->id(), $def['id'], $group['key'] ) );
			$rows      = static function () use ( $adapter, $def, $group ): \Generator {
				return $adapter->repeater_rows( $def['id'], $group['key'] );
			};

			$extended = null;
			$columns  = null;
			if ( null !== $existing ) {
				$extended = $this->layout_extension( $existing, $adapter, $child_def, $rows );
			} else {
				$sample = array();
				foreach ( $rows() as $item ) {
					$sample[] = $item;
					if ( count( $sample ) >= FieldColumnMapper::SAMPLE_ROWS ) {
						break;
					}
				}
				$columns = FieldColumnMapper::columns( $child_def['fields'], $sample );
			}

			$plans[] = array(
				'group'    => $group,
				'def'      => $child_def,
				'existing' => $existing,
				'extended' => $extended,
				'columns'  => $columns,
			);
		}

		return $plans;
	}

	/**
	 * Writes the planned child tables, then links the parent to the first.
	 * A child failure after the parent landed is raised by name: the parent
	 * is refreshed, the child is not, and the message says which.
	 *
	 * @param array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>} $def
	 * @param list<array<string,mixed>>                                                                    $plans
	 * @return list<array{table_id:int,label:string,rows:int,created:bool,linked:bool}>
	 * @throws ImportException
	 */
	private function write_children( FormEntriesAdapter $adapter, array $def, int $parent_id, array $plans ): array {
		if ( ! $adapter instanceof RepeatingGroups ) {
			return array();
		}

		$out    = array();
		$linked = false;
		foreach ( $plans as $plan ) {
			$group = $plan['group'];
			$rows  = function () use ( $adapter, $def, $group ): \Generator {
				return $this->positional_rows( $adapter->repeater_rows( $def['id'], $group['key'] ), $def, $group );
			};

			try {
				if ( null !== $plan['existing'] ) {
					$report    = $this->importer->resync( $plan['existing'], $rows(), false, null, null, $plan['extended'] );
					$table_id  = $plan['existing']->id();
					$created   = false;
					$row_count = $report->rows();
				} elseif ( null !== $plan['columns'] ) {
					$name      = ( '' !== $def['title'] ? $def['title'] : $def['id'] ) . ' — ' . ( '' !== trim( $group['label'] ) ? trim( $group['label'] ) : $group['key'] );
					$result    = $this->importer->create_from_rows( $rows(), $name, self::SOURCE_TYPE, self::source_ref( $adapter->id(), $def['id'], $group['key'] ), false, 'mdy', $plan['columns'] );
					$table_id  = $result['table_id'];
					$created   = true;
					$row_count = $result['report']->rows();
					$this->hide_entry_column( $table_id );
				} else {
					continue;
				}
			} catch ( ImportException $error ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is built from esc_html()-escaped parts; the other arguments are the previous exception's int code and the exception itself.
				throw new ImportException(
					sprintf(
						/* translators: 1: repeating group label, 2: the failure. */
						esc_html__( 'The form\'s table was updated, but its repeating group "%1$s" could not be: %2$s', '404ops-data-tables' ),
						esc_html( $group['label'] ),
						esc_html( $error->getMessage() )
					),
					$error->getCode(),
					$error
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			$linked_here = false;
			if ( ! $linked ) {
				$linked_here = $this->link_parent( $parent_id, $table_id );
				$linked      = $linked_here;
			}

			$out[] = array(
				'table_id' => $table_id,
				'label'    => $group['label'],
				'rows'     => $row_count,
				'created'  => $created,
				'linked'   => $linked_here,
			);
		}

		return $out;
	}

	/**
	 * The parent's drawer link to its FIRST repeating group. The parent has
	 * ONE `child_link` (the existing model), so further groups are tables of
	 * their own sharing the same Entry ID column -- never a silent drop: the
	 * import result lists them. An admin-chosen link is never overwritten.
	 */
	private function link_parent( int $parent_id, int $child_id ): bool {
		$parent = $this->tables->find( $parent_id );
		$child  = $this->tables->find( $child_id );
		if ( null === $parent || null === $child ) {
			return false;
		}

		$stored = \Ops404DataTables\Frontend\ChildTables::setting( $parent );
		if ( $stored['table'] > 0 && $stored['table'] !== $child_id ) {
			return false;
		}

		$parent_column = self::entry_column_key( $parent );
		$child_column  = self::entry_column_key( $child );
		if ( '' === $parent_column || '' === $child_column ) {
			return false;
		}
		if ( $stored['table'] === $child_id ) {
			return true;
		}

		return $this->tables->update_settings(
			$parent_id,
			array_merge(
				$parent->settings(),
				array(
					'child_link' => array(
						'table'         => $child_id,
						'parent_column' => $parent_column,
						'child_column'  => $child_column,
					),
				)
			)
		);
	}

	private static function entry_column_key( TableDef $table ): string {
		foreach ( $table->columns() as $column ) {
			if ( RepeatingGroups::ENTRY_LABEL === $column->label() ) {
				return $column->key();
			}
		}

		return '';
	}

	/**
	 * The link column is a join key, not content: hidden at creation on the
	 * parent and on a child table (its drawer lists visible columns only),
	 * which the admin can undo in the Columns tab. Best effort; the link
	 * works hidden.
	 */
	private function hide_entry_column( int $table_id ): void {
		$table = $this->tables->find( $table_id );
		if ( null === $table ) {
			return;
		}
		$key = self::entry_column_key( $table );
		$col = '' === $key ? null : $table->columns()->get( $key );
		if ( null !== $col ) {
			$this->tables->update_columns( $table_id, $table->columns()->with( $col->with_visible( false ) ) );
		}
	}

	/**
	 * Refreshes a repeating group's own table.
	 *
	 * @param array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>}|null $def
	 * @param array{adapter:string,form:string,group:string|null}                                          $ref
	 * @return array{rows:int,children:list<mixed>}
	 * @throws ImportException
	 */
	private function refresh_child( TableDef $table, FormEntriesAdapter $adapter, ?array $def, array $ref ): array {
		if ( null === $def || ! $adapter instanceof RepeatingGroups ) {
			throw new ImportException( esc_html__( 'The form this table was imported from no longer exists or has no repeating groups. The table was left unchanged.', '404ops-data-tables' ) );
		}

		$wanted = null;
		foreach ( $adapter->repeaters( $ref['form'] ) as $group ) {
			if ( $group['key'] === $ref['group'] ) {
				$wanted = $group;
			}
		}
		if ( null === $wanted ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: repeating group key. */
					esc_html__( 'The repeating group "%s" is no longer in the form. The table was left unchanged.', '404ops-data-tables' ),
					esc_html( (string) $ref['group'] )
				)
			);
		}

		$child_def = array(
			'id'     => $def['id'],
			'title'  => $def['title'],
			'fields' => array_merge( array( self::entry_field() ), $wanted['fields'] ),
		);
		$rows      = static function () use ( $adapter, $def, $wanted ): \Generator {
			return $adapter->repeater_rows( $def['id'], $wanted['key'] );
		};
		$extended  = $this->layout_extension( $table, $adapter, $child_def, $rows );
		$report    = $this->importer->resync( $table, $this->positional_rows( $rows(), $child_def, null ), false, null, null, $extended );

		return array(
			'rows'     => $report->rows(),
			'children' => array(),
		);
	}

	/**
	 * Streams entries (or items) through the mapped column order, positional.
	 *
	 * @param iterable<array<string,string>>                                  $entries
	 * @param array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>} $def Whose fields give the column order -- for a child, pass its own def.
	 * @param array<string,mixed>|null                                        $group When given, the child def is built from it.
	 * @return \Generator<int,array<int,string>>
	 */
	private function positional_rows( iterable $entries, array $def, ?array $group ): \Generator {
		$fields = null !== $group ? array_merge( array( self::entry_field() ), $group['fields'] ) : $def['fields'];
		$keys   = array();
		foreach ( $fields as $field ) {
			$keys[] = $field['key'];
		}

		foreach ( $entries as $entry ) {
			$row = array();
			foreach ( $keys as $key ) {
				$row[] = $entry[ $key ] ?? '';
			}
			yield $row;
		}
	}

	/**
	 * @throws ImportException Naming the unknown source id.
	 */
	private function require_adapter( string $adapter_id ): FormEntriesAdapter {
		$adapter = $this->registry->find( $adapter_id );

		if ( null === $adapter ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: the source plugin's registered name. */
					esc_html__( 'The form source (%s) is not available on this site. The table was left unchanged.', '404ops-data-tables' ),
					esc_html( self::source_display_name( $adapter_id ) )
				)
			);
		}

		if ( ! $adapter->is_available() ) {
			throw new ImportException(
				sprintf(
					/* translators: %s: the source plugin's human label. */
					esc_html__( '%s is present but its form storage cannot be read right now. The table was left unchanged.', '404ops-data-tables' ),
					esc_html( $adapter->label() )
				)
			);
		}

		return $adapter;
	}

	/**
	 * @return array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>}
	 * @throws ImportException Naming the missing form, or its emptiness.
	 */
	private function require_form( FormEntriesAdapter $adapter, string $form_id ): array {
		$def = $adapter->form( $form_id );

		if ( null === $def ) {
			throw new ImportException(
				sprintf(
					/* translators: 1: form id, 2: the source plugin's human label. */
					esc_html__( 'That form ("%1$s") could not be found in %2$s, or it has no entries yet.', '404ops-data-tables' ),
					esc_html( $form_id ),
					esc_html( $adapter->label() )
				)
			);
		}

		if ( array() === $def['fields'] ) {
			throw new ImportException(
				sprintf(
					/* translators: 1: form id, 2: the source plugin's human label. */
					esc_html__( 'Form "%1$s" in %2$s has no importable fields, so there is nothing to build columns from.', '404ops-data-tables' ),
					esc_html( $form_id ),
					esc_html( $adapter->label() )
				)
			);
		}

		return $def;
	}

	/**
	 * @param array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>} $def
	 * @return \Ops404DataTables\Table\ColumnSet
	 * @throws ImportException When mapping yields no columns (a form whose
	 *   every field is blank-labelled is still importable -- columns() never
	 *   returns null for non-empty $fields -- so this guard is the
	 *   defensive-mismatch case, and says so).
	 */
	private function require_columns( FormEntriesAdapter $adapter, array $def ): \Ops404DataTables\Table\ColumnSet {
		$sample = array();

		foreach ( $adapter->entries( $def['id'] ) as $row ) {
			$sample[] = $row;

			if ( count( $sample ) >= FieldColumnMapper::SAMPLE_ROWS ) {
				break;
			}
		}

		$columns = FieldColumnMapper::columns( $def['fields'], $sample );

		if ( null === $columns ) {
			throw new ImportException(
				sprintf(
					/* translators: 1: form id, 2: the source plugin's human label. */
					esc_html__( 'Form "%1$s" in %2$s produced no columns to import.', '404ops-data-tables' ),
					esc_html( $def['id'] ),
					esc_html( $adapter->label() )
				)
			);
		}

		return $columns;
	}

	/**
	 * The P11 added-fields decision, taken against the form's CURRENT field
	 * list and the table's live columns:
	 *
	 * - unchanged layout -> null (resync as-is);
	 * - fields appended at the END, nothing removed -> the extended
	 *   ColumnSet (live defs + mapper-typed defs for the appended fields,
	 *   seq keys continued `c(N+1)..`), which `Importer::resync()` proves
	 *   against the LIVE columns inside ownership before it publishes;
	 * - anything else (a removal, a rename, a reorder, an insert before the
	 *   end) -> the named changed-fields refusal.
	 *
	 * The suffix proof is positional by construction: the current columns'
	 * labels must equal the first N of the form's expected labels (built
	 * with the same duplicate-label ordinals `FieldColumnMapper` mints), so
	 * existing values keep their positions and only genuinely NEW fields
	 * widen the row.
	 *
	 * @param array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>} $def
	 * @return ColumnSet|null
	 */
	private function layout_extension( TableDef $table, FormEntriesAdapter $adapter, array $def, ?\Closure $rows = null ): ?ColumnSet {
		$expected = self::expected_labels( $def['fields'] );

		$current = array();
		foreach ( $table->columns() as $column ) {
			$current[] = $column->label();
		}

		if ( $expected === $current ) {
			return null;
		}

		$live_count = count( $current );

		// A suffix append is the one adoptable shape: every live label keeps
		// its position, and every extra expected label sits after them.
		if ( $live_count > 0 && $live_count < count( $expected ) && array_slice( $expected, 0, $live_count ) === $current ) {
			$added_fields = array_slice( $def['fields'], $live_count );
			$sample       = $this->sample_entries( $adapter, $def['id'], $added_fields, $rows );

			$appended = FieldColumnMapper::columns( $added_fields, $sample );

			if ( null === $appended ) {
				throw new ImportException(
					sprintf(
						/* translators: 1: form id, 2: the source plugin's human label. */
						esc_html__( 'Form "%1$s" in %2$s produced no columns to import.', '404ops-data-tables' ),
						esc_html( $def['id'] ),
						esc_html( $adapter->label() )
					)
				);
			}

			// The mapper mints `c1..cM` for the fields it is given; the
			// extended set continues the LIVE numbering (past the highest
			// stored seq, skipping any key already taken) so the appended
			// storage keys never collide with an existing column's.
			$columns = array();
			$taken   = array();
			$seq     = 0;
			foreach ( $table->columns() as $column ) {
				$columns[]               = $column;
				$taken[ $column->key() ] = true;
				$n                       = (int) substr( $column->key(), 1 );
				if ( $n > $seq ) {
					$seq = $n;
				}
			}
			foreach ( $appended as $column ) {
				do {
					++$seq;
				} while ( isset( $taken[ 'c' . $seq ] ) );
				$columns[] = new ColumnDef( 'c' . $seq, $column->label(), $column->type() );
			}

			return new ColumnSet( $columns );
		}

		$this->require_unchanged_layout( $table, $def );

		return null; // require_unchanged_layout() always throws on a real diff.
	}

	/**
	 * One bounded pass over the entries, carrying ONLY the appended fields'
	 * keys, for `FieldColumnMapper`'s value inference -- the same
	 * sample-then-resync double read `require_columns()` established at
	 * import time.
	 *
	 * @param array<int,array{key:string,label:string,type:string}> $added_fields
	 * @return array<int,array<string,string>>
	 */
	private function sample_entries( FormEntriesAdapter $adapter, string $form_id, array $added_fields, ?\Closure $rows = null ): array {
		$keys = array();
		foreach ( $added_fields as $field ) {
			$keys[ $field['key'] ] = true;
		}

		$sample = array();
		foreach ( null !== $rows ? $rows() : $adapter->entries( $form_id ) as $entry ) {
			$row = array();
			foreach ( array_keys( $keys ) as $key ) {
				$row[ $key ] = $entry[ $key ] ?? '';
			}
			$sample[] = $row;

			if ( count( $sample ) >= FieldColumnMapper::SAMPLE_ROWS ) {
				break;
			}
		}

		return $sample;
	}

	/**
	 * The labels a form's fields map to, in field order, with the duplicate
	 *-label ordinals `FieldColumnMapper::columns()` mints -- the one shared
	 * notion of "the layout this table should have" for both the adoption
	 * diff and the named refusal.
	 *
	 * @param array<int,array{key:string,label:string,type:string}> $fields
	 * @return string[]
	 */
	private static function expected_labels( array $fields ): array {
		$expected = array();
		$seen     = array();

		foreach ( $fields as $field ) {
			$label = '' !== trim( $field['label'] ) ? trim( $field['label'] ) : sprintf( 'Field %s', $field['key'] );

			// Mirror FieldColumnMapper's duplicate-label ordinals so a form
			// that has ALWAYS had two "Email" fields compares equal to its
			// imported table rather than perpetually "changed".
			if ( isset( $seen[ $label ] ) ) {
				$seen[ $label ] += 1;
				$label           = sprintf( '%s (%d)', $label, $seen[ $label ] );
			} else {
				$seen[ $label ] = 1;
			}

			$expected[] = $label;
		}

		return $expected;
	}

	/**
	 * @param array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>} $def
	 */
	private function require_unchanged_layout( TableDef $table, array $def ): void {
		$expected = self::expected_labels( $def['fields'] );

		$current = array();
		foreach ( $table->columns() as $column ) {
			$current[] = $column->label();
		}

		if ( $expected === $current ) {
			return;
		}

		$added   = array_values( array_diff( $expected, $current ) );
		$removed = array_values( array_diff( $current, $expected ) );

		$parts = array();
		if ( array() !== $added ) {
			$parts[] = sprintf(
				/* translators: %s: comma-separated field labels. */
				esc_html__( 'added: %s', '404ops-data-tables' ),
				esc_html( implode( ', ', $added ) )
			);
		}
		if ( array() !== $removed ) {
			$parts[] = sprintf(
				/* translators: %s: comma-separated column labels. */
				esc_html__( 'removed: %s', '404ops-data-tables' ),
				esc_html( implode( ', ', $removed ) )
			);
		}

		throw new ImportException(
			sprintf(
				/* translators: %s: the added/removed field summary. */
				esc_html__( 'The form\'s fields changed since this table was imported (%s). The table was left unchanged -- re-import the form to adopt the new field layout.', '404ops-data-tables' ),
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $parts is two esc_html()-escaped fragments joined with a literal "; "; escaping again would double-encode them.
				implode( '; ', $parts )
			)
		);
	}

	/**
	 * Streams the form's entries through the mapped column order, positional
	 * -- exactly as wide as the ColumnSet, the shape `Importer`'s mapped
	 * path requires.
	 *
	 * @param array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>} $def
	 * @return \Generator<int,array<int,string>>
	 */
	private function rows_generator( FormEntriesAdapter $adapter, array $def ): \Generator {
		yield from $this->positional_rows( $adapter->entries( $def['id'] ), $def, null );
	}

	/** Separates a repeating group's key from its form id in a child table's source ref. */
	private const GROUP_MARK = '#rep:';

	private static function source_ref( string $adapter_id, string $form_id, ?string $group = null ): string {
		return $adapter_id . ':' . $form_id . ( null !== $group ? self::GROUP_MARK . $group : '' );
	}

	/**
	 * @return array{adapter:string,form:string,group:string|null}|null
	 */
	private static function parse_source_ref( string $source_ref ): ?array {
		$colon = strpos( $source_ref, ':' );

		if ( false === $colon ) {
			return null;
		}

		$adapter = substr( $source_ref, 0, $colon );
		$form    = substr( $source_ref, $colon + 1 );
		$group   = null;

		// dt#29: a repeating group's child table ("adapter:form#rep:key").
		$mark = strrpos( $form, self::GROUP_MARK );
		if ( false !== $mark ) {
			$group = substr( $form, $mark + strlen( self::GROUP_MARK ) );
			$form  = substr( $form, 0, $mark );
			if ( '' === $group ) {
				return null;
			}
		}

		if ( '' === $adapter || '' === $form ) {
			return null;
		}

		return array(
			'adapter' => $adapter,
			'form'    => $form,
			'group'   => $group,
		);
	}

	/**
	 * The name a deactivated source is called by in messages. Its label() is
	 * gone with the plugin, so shipped sources resolve to their human name
	 * and anything else to its raw id -- still a name, never a blank.
	 */
	private static function source_display_name( string $adapter_id ): string {
		$shipped = array(
			BuiltinFormEntriesSource::ID => __( 'the built-in form entries store', '404ops-data-tables' ),
			GravityFormsSource::ID       => __( 'Gravity Forms', '404ops-data-tables' ),
			FormidableFormsSource::ID    => __( 'Formidable Forms', '404ops-data-tables' ),
			ForminatorFormsSource::ID    => __( 'Forminator Forms', '404ops-data-tables' ),
		);

		return $shipped[ $adapter_id ] ?? $adapter_id;
	}
}
