<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

defined( 'ABSPATH' ) || exit;

/**
 * The IvyForms adapter: reads an IvyForms install's own entries through its
 * repository layer and offers them as a `FormEntriesAdapter` source.
 *
 * GUARDED, EVERY CALL: the probe is the exact set of IvyForms classes this
 * adapter constructs and calls -- the four `Services\InstallActions\DB\*\*
 * Table` name providers and the three `Repository\**` concrete repositories
 * (verified present, by those names, in the free plugin's PSR-4 tree, 1.4.1
 * trunk). `is_present()` is the whole IvyForms conditional: the registry
 * seeds this adapter only while it answers true, and every method re-probes
 * it before its first IvyForms call -- the Formidable discipline verbatim
 * (`FormidableFormsSource`'s docblock carries the full rationale). The
 * repositories CONSTRUCT cheap (`AbstractRepository::__construct()` takes
 * the table name and reads the global `$wpdb`), so the adapter builds its
 * own instances per read instead of reaching into the plugin's DI container
 * -- no container version drift, and no half-initialised plugin state.
 *
 * PUBLIC API ONLY, READ-ONLY, ALWAYS -- every call below is a read the free
 * plugin's own screens are built on (each signature pinned against the
 * current free source, 1.4.1 trunk, file named where it comes from):
 *
 * - `FormRepository::search( array( 'page' => 1, 'perPage' => N+1,
 *   'orderBy' => 'id', 'order' => 'asc', 'filters' => array( 'published'
 *   => 1 ) ) )` -- the paged form lister with the repository layer's OWN
 *   published filter and `VisibleFormIdsQueryFilter` visibility semantics
 *   applied (`addFilterClauses()`); `getIdNamePairs()` was rejected because
 *   it bypasses both, listing drafts and licence-hidden forms alike.
 * - `FormRepository::exists( $id )` / `::getById( $id )` (a `Form` entity,
 *   `getName()` for the title).
 * - `FieldRepository::getFieldsById( $form_id )` -- the form's fields as
 *   `ARRAY_A` rows in builder order (`position ASC`), children included.
 * - `EntryRepository::search( array( 'page' => n, 'perPage' => PAGE_SIZE,
 *   'orderBy' => 'id', 'order' => 'asc', 'filters' => array( 'formId' =>
 *   $id ) ) )` -- bounded paging, oldest first (`buildEntrySelectQuery()`
 *   selects `DISTINCT e.*` -- one row per ENTRY despite the entry-fields
 *   join), each page `meta.total`-bounded. Lite keeps no drafts, so every
 *   listed entry is a completed one (`Entry::DEFAULT_STATUS` is 'unread';
 *   there is no partial-save concept to filter).
 * - `EntryRepository::getEntryFields( $page_rows )` -- the page's raw
 *   `entry_fields` rows (`entryId`, `fieldId`, `fieldValue`), one query
 *   per page.
 * - For DATE and TIME fields only, the value formatting the plugin's own
 *   entry display performs: `DateHelper::timestampToDate()` /
 *   `TimeHelper::timestampToTime()` on numeric epoch strings -- the exact
 *   two calls `EntryFieldValueManager::formatFieldValue()` makes, so a
 *   date column receives `Y-m-d` (not a raw epoch the type detector would
 *   read as a number). Both helpers are probed where used; if one is
 *   somehow absent the stored string passes through verbatim. Every other
 *   type's stored value is already the display string the write path
 *   flattened it into (checkboxes comma-joined, name parts space-joined).
 *
 * No CRUD -- `add/update/destroy` exist on every repository and none is
 * called -- and no direct SQL against `ivyforms_*` tables from this file.
 * The repositories throw `QueryExecutionException` on a failed read; that
 * propagates (its message is the plugin's own generic string, never SQL),
 * and `Importer::resync()`'s batch model turns a mid-refresh failure into
 * "previous batch stays live", the same named-failure path every other
 * source refresh rides.
 *
 * FIELD -> COLUMN MAPPING:
 *
 * - A field's `key` here is its numeric field ID as a string -- IvyForms
 *   has no slug keys anywhere (submission payloads and `entry_fields`
 *   both key on the integer), so the id is the only stable key there is.
 *   Injective by construction, and stable across label renames.
 * - ONLY PARENT fields become columns (`parentId` empty): a compound
 *   name/address field stores its joined prose under the parent's own
 *   `entry_fields` row while each child also stores its part, so listing
 *   children would duplicate every value. The parent row IS the display
 *   value, space-joined by IvyForms' own writer.
 * - `label` passes the builder's label through (blank falls back to
 *   "Field {id}"); `type` passes the field's own type word verbatim
 *   (`email`, `number`, `date`, `time`, `website`, `rating`, ...) for
 *   `FieldColumnMapper` to translate.
 * - Skipped at the source: security types (`recaptcha`, `turnstile`,
 *   `hcaptcha` -- anti-bot noise, never data) and layout types (`html`,
 *   `section`, `page` -- no entry values). Everything else with storage,
 *   Pro types included, becomes a column.
 *
 * @since 2.9.0
 */
final class IvyFormsSource implements FormEntriesAdapter {

	public const ID = 'ivyforms';

	/** Bound on how many forms one list_forms() call surfaces -- reported when hit. */
	public const MAX_FORMS = 200;

	/** Entry page size for EntryRepository::search() -- one bounded IvyForms query per page. */
	public const PAGE_SIZE = 250;

	/** Field types that never carry an entry value; skipped at the source. */
	private const NON_VALUE_TYPES = array( 'recaptcha', 'turnstile', 'hcaptcha', 'html', 'section', 'page' );

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return __( 'IvyForms', '404ops-data-tables' );
	}

	public function is_available(): bool {
		return self::is_present();
	}

	/**
	 * The exact IvyForms classes this adapter constructs and calls, probed
	 * with literal `class_exists()` checks: the availability probe is "all
	 * of these exist" -- one missing class is a half-loaded IvyForms and is
	 * treated as absent, never as something to half-read.
	 */
	public static function is_present(): bool {
		return class_exists( '\IvyForms\Services\InstallActions\DB\Form\FormsTable' )
			&& class_exists( '\IvyForms\Services\InstallActions\DB\Field\FieldsTable' )
			&& class_exists( '\IvyForms\Services\InstallActions\DB\Entry\EntriesTable' )
			&& class_exists( '\IvyForms\Services\InstallActions\DB\EntryField\EntryFieldsTable' )
			&& class_exists( '\IvyForms\Repository\Form\FormRepository' )
			&& class_exists( '\IvyForms\Repository\Field\FieldRepository' )
			&& class_exists( '\IvyForms\Repository\Entry\EntryRepository' );
	}

	/**
	 * @return array{forms: array<int,array{id:string,title:string,entries:int}>, truncated: bool}
	 */
	public function list_forms(): array {
		// The classes this method itself calls, probed literally at the
		// read site (not hoisted into `is_present()`): a half-deactivation
		// between two calls must degrade THIS read, and the literal check
		// is what lets the analyser vouch for the guarded calls -- the
		// GFAPI guards' and Formidable probes' exact discipline.
		if ( ! class_exists( '\IvyForms\Services\InstallActions\DB\Form\FormsTable' ) || ! class_exists( '\IvyForms\Repository\Form\FormRepository' ) || ! class_exists( '\IvyForms\Services\InstallActions\DB\Entry\EntriesTable' ) || ! class_exists( '\IvyForms\Repository\Entry\EntryRepository' ) ) {
			return array(
				'forms'     => array(),
				'truncated' => false,
			);
		}

		$found = self::forms_page( 1, self::MAX_FORMS + 1 );
		$forms = is_array( $found['rows'] ) ? array_values( $found['rows'] ) : array();

		$truncated = count( $forms ) > self::MAX_FORMS;
		$forms     = array_slice( $forms, 0, self::MAX_FORMS );

		$ids = array();
		foreach ( $forms as $form ) {
			$id = self::form_id_of( $form );
			if ( null !== $id ) {
				$ids[] = $id;
			}
		}
		$counts = self::entry_counts( $ids );

		$out = array();
		foreach ( $forms as $form ) {
			$id = self::form_id_of( $form );

			if ( null === $id ) {
				continue;
			}

			$out[] = array(
				'id'      => (string) $id,
				'title'   => self::form_title_of( $form ),
				'entries' => $counts[ $id ] ?? -1,
			);
		}

		return array(
			'forms'     => $out,
			'truncated' => $truncated,
		);
	}

	/**
	 * @return array{id:string,title:string,fields:array<int,array{key:string,label:string,type:string}>}|null
	 */
	public function form( string $form_id ): ?array {
		$numeric = self::numeric_form_id( $form_id );

		if ( null === $numeric || ! class_exists( '\IvyForms\Services\InstallActions\DB\Form\FormsTable' ) || ! class_exists( '\IvyForms\Repository\Form\FormRepository' ) || ! class_exists( '\IvyForms\Services\InstallActions\DB\Field\FieldsTable' ) || ! class_exists( '\IvyForms\Repository\Field\FieldRepository' ) ) {
			return null;
		}

		/**
		 * @var mixed $form
		 */
		$form = ( new \IvyForms\Repository\Form\FormRepository( \IvyForms\Services\InstallActions\DB\Form\FormsTable::getTableName() ) )->getById( $numeric );

		if ( ! is_object( $form ) ) {
			return null;
		}

		$fields = array();
		foreach ( self::column_fields( $numeric ) as $mapped ) {
			$fields[] = array(
				'key'   => $mapped['key'],
				'label' => $mapped['label'],
				'type'  => $mapped['type'],
			);
		}

		return array(
			'id'     => (string) $numeric,
			'title'  => self::entity_title( $form ),
			'fields' => $fields,
		);
	}

	/**
	 * @return \Generator<int,array<string,string>>
	 */
	public function entries( string $form_id ): \Generator {
		$numeric = self::numeric_form_id( $form_id );

		if ( null === $numeric || ! class_exists( '\IvyForms\Services\InstallActions\DB\Field\FieldsTable' ) || ! class_exists( '\IvyForms\Repository\Field\FieldRepository' ) || ! class_exists( '\IvyForms\Services\InstallActions\DB\Entry\EntriesTable' ) || ! class_exists( '\IvyForms\Repository\Entry\EntryRepository' ) ) {
			return;
		}

		// Field keys exactly as `form()` reported them: the columns are the
		// same parent fields in the same builder order, so a row is keyed
		// consistently with the snapshot the import/refresh just read.
		$fields = self::column_fields( $numeric );

		if ( array() === $fields ) {
			return;
		}

		// The declared type of each column's field, keyed by field id: the
		// date/time display rewrite is keyed on the FIELD's type word, the
		// same keying `EntryFieldValueManager::formatFieldValue()` uses.
		$types = array();
		foreach ( $fields as $field ) {
			$types[ (int) $field['key'] ] = $field['type'];
		}

		$page = 1;

		for ( ;; ) {
			/**
			 * @var mixed $page_rows
			 */
			$page_rows = ( new \IvyForms\Repository\Entry\EntryRepository( \IvyForms\Services\InstallActions\DB\Entry\EntriesTable::getTableName() ) )->search(
				array(
					'page'    => $page,
					'perPage' => self::PAGE_SIZE,
					'orderBy' => 'id',
					'order'   => 'asc',
					'filters' => array( 'formId' => $numeric ),
				)
			);
			$page_rows = is_array( $page_rows ) ? ( $page_rows['data'] ?? null ) : null;
			$page_rows = is_array( $page_rows ) ? array_values( $page_rows ) : array();

			if ( array() === $page_rows ) {
				return;
			}

			$values = self::page_values( $page_rows, $types );

			foreach ( $page_rows as $entry ) {
				$row = $this->entry_row( $fields, $values, $entry );

				if ( array() !== $row ) {
					yield $row;
				}
			}

			if ( count( $page_rows ) < self::PAGE_SIZE ) {
				return;
			}

			++$page;
		}
	}

	/**
	 * One stored entry -> one row keyed by field key. Unreadable entry
	 * shapes yield nothing (the interface's skip-don't-garbage rule).
	 *
	 * @param array<int,array{key:string,label:string,type:string}>            $fields
	 * @param array<int,array<int,string>>                                     $values entry id => field id => display string
	 * @param mixed                                                            $entry
	 * @return array<string,string>
	 */
	private function entry_row( array $fields, array $values, $entry ): array {
		$entry_id = self::prop( $entry, 'id' );
		$entry_id = null !== $entry_id && is_scalar( $entry_id ) ? (int) $entry_id : 0;

		if ( $entry_id <= 0 || ! isset( $values[ $entry_id ] ) ) {
			return array();
		}

		$row = array();
		foreach ( $fields as $field ) {
			$row[ $field['key'] ] = $values[ $entry_id ][ (int) $field['key'] ] ?? '';
		}

		return $row;
	}

	/**
	 * One page's entry-field values, keyed entry id => field id => display
	 * string, read through the repository's own batched reader with the
	 * plugin's date/time display formatting applied where it applies.
	 *
	 * @param array<int,mixed>          $page_rows
	 * @param array<int,string>         $types field id => declared type word
	 * @return array<int,array<int,string>>
	 */
	private static function page_values( array $page_rows, array $types ): array {
		if ( ! class_exists( '\IvyForms\Services\InstallActions\DB\Entry\EntriesTable' ) || ! class_exists( '\IvyForms\Repository\Entry\EntryRepository' ) ) {
			return array();
		}

		/**
		 * @var mixed $raw
		 */
		$raw = ( new \IvyForms\Repository\Entry\EntryRepository( \IvyForms\Services\InstallActions\DB\Entry\EntriesTable::getTableName() ) )->getEntryFields( $page_rows );
		$raw = is_array( $raw ) ? $raw : array();

		$values = array();
		foreach ( $raw as $entry_field ) {
			if ( ! is_array( $entry_field ) ) {
				continue;
			}

			$entry_id = isset( $entry_field['entryId'] ) && is_scalar( $entry_field['entryId'] ) ? (int) $entry_field['entryId'] : 0;
			$field_id = isset( $entry_field['fieldId'] ) && is_scalar( $entry_field['fieldId'] ) ? (int) $entry_field['fieldId'] : 0;
			$value    = isset( $entry_field['fieldValue'] ) && is_scalar( $entry_field['fieldValue'] ) ? (string) $entry_field['fieldValue'] : '';

			if ( $entry_id <= 0 || $field_id <= 0 ) {
				continue;
			}

			$values[ $entry_id ][ $field_id ] = self::display_value( $types[ $field_id ] ?? '', $value );
		}

		return $values;
	}

	/**
	 * The two value rewrites `EntryFieldValueManager::formatFieldValue()`
	 * itself performs (time epoch -> clock string, date epoch -> `Y-m-d`
	 * in the site's timezone), through the same helper classes, keyed on
	 * the FIELD's declared type. Absent helpers degrade to the stored
	 * string; every other type's value is already the display string the
	 * write path flattened it into.
	 *
	 * @param string $type
	 * @param string $value
	 */
	private static function display_value( string $type, string $value ): string {
		if ( '' === $type || ! is_numeric( $value ) ) {
			return $value;
		}

		if ( 'date' === $type && class_exists( '\IvyForms\Common\Helpers\DateHelper' ) ) {
			$formatted = \IvyForms\Common\Helpers\DateHelper::timestampToDate( (int) $value );

			return is_string( $formatted ) ? $formatted : $value;
		}

		if ( 'time' === $type && class_exists( '\IvyForms\Common\Helpers\TimeHelper' ) ) {
			$formatted = \IvyForms\Common\Helpers\TimeHelper::timestampToTime( (int) $value );

			return is_string( $formatted ) ? $formatted : $value;
		}

		return $value;
	}

	/**
	 * The form's VALUE fields as columns: parents only (a compound parent's
	 * row already carries the joined display value; children would
	 * duplicate it), builder order, security and layout types skipped.
	 *
	 * @return array<int,array{key:string,label:string,type:string}>
	 */
	private static function column_fields( int $form_id ): array {
		if ( ! class_exists( '\IvyForms\Services\InstallActions\DB\Field\FieldsTable' ) || ! class_exists( '\IvyForms\Repository\Field\FieldRepository' ) ) {
			return array();
		}

		/**
		 * @var mixed $rows
		 */
		$rows = ( new \IvyForms\Repository\Field\FieldRepository( \IvyForms\Services\InstallActions\DB\Field\FieldsTable::getTableName() ) )->getFieldsById( $form_id );
		$rows = is_array( $rows ) ? array_values( $rows ) : array();

		$fields = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$parent = $row['parentId'] ?? null;
			if ( null !== $parent && '' !== $parent && 0 !== (int) $parent ) {
				continue;
			}

			$type = isset( $row['type'] ) && is_scalar( $row['type'] ) ? strtolower( trim( (string) $row['type'] ) ) : '';

			if ( '' === $type || in_array( $type, self::NON_VALUE_TYPES, true ) ) {
				continue;
			}

			$id = isset( $row['id'] ) && is_scalar( $row['id'] ) ? (int) $row['id'] : 0;

			if ( $id <= 0 ) {
				continue;
			}

			$label = isset( $row['label'] ) && is_scalar( $row['label'] ) ? trim( (string) $row['label'] ) : '';

			$fields[] = array(
				'key'   => (string) $id,
				'label' => '' !== $label ? $label : sprintf( 'Field %d', $id ),
				'type'  => $type,
			);
		}

		return $fields;
	}

	/**
	 * One published-forms page through the repository's own paged lister,
	 * its published filter and visibility semantics applied.
	 *
	 * @return array{rows:mixed,total:int}
	 */
	private static function forms_page( int $page, int $per_page ): array {
		if ( ! class_exists( '\IvyForms\Services\InstallActions\DB\Form\FormsTable' ) || ! class_exists( '\IvyForms\Repository\Form\FormRepository' ) ) {
			return array(
				'rows'  => array(),
				'total' => 0,
			);
		}

		/**
		 * @var mixed $found
		 */
		$found = ( new \IvyForms\Repository\Form\FormRepository( \IvyForms\Services\InstallActions\DB\Form\FormsTable::getTableName() ) )->search(
			array(
				'page'      => $page,
				'perPage'   => $per_page,
				'orderBy'   => 'id',
				'order'     => 'asc',
				'filters'   => array( 'published' => 1 ),
				'dateRange' => null,
			)
		);
		$found = is_array( $found ) ? $found : array();

		return array(
			'rows'  => $found['data'] ?? array(),
			'total' => isset( $found['meta']['total'] ) && is_scalar( $found['meta']['total'] ) ? (int) $found['meta']['total'] : 0,
		);
	}

	/**
	 * Per-form completed-entry counts in ONE repository query, so a
	 * 200-form listing stays one read of storage. -1 when the read cannot
	 * answer (the screen renders "--", it never invents a zero).
	 *
	 * @param array<int,int> $form_ids
	 * @return array<int,int>
	 */
	private static function entry_counts( array $form_ids ): array {
		if ( array() === $form_ids || ! class_exists( '\IvyForms\Services\InstallActions\DB\Entry\EntriesTable' ) || ! class_exists( '\IvyForms\Repository\Entry\EntryRepository' ) ) {
			return array();
		}

		/**
		 * @var mixed $counts
		 */
		$counts = ( new \IvyForms\Repository\Entry\EntryRepository( \IvyForms\Services\InstallActions\DB\Entry\EntriesTable::getTableName() ) )->getEntryCountByFormIds( $form_ids );
		$counts = is_array( $counts ) ? $counts : array();

		$out = array();
		foreach ( $counts as $form_id => $count ) {
			if ( is_scalar( $count ) ) {
				$out[ (int) $form_id ] = (int) $count;
			}
		}

		return $out;
	}

	private static function numeric_form_id( string $form_id ): ?int {
		return ctype_digit( $form_id ) && (int) $form_id > 0 ? (int) $form_id : null;
	}

	/**
	 * @param mixed $form
	 */
	private static function form_id_of( $form ): ?int {
		if ( is_object( $form ) && method_exists( $form, 'getId' ) ) {
			$id = $form->getId();

			return is_scalar( $id ) && (int) $id > 0 ? (int) $id : null;
		}

		$id = self::prop( $form, 'id' );

		return null !== $id && is_scalar( $id ) && (int) $id > 0 ? (int) $id : null;
	}

	/**
	 * @param mixed $form
	 */
	private static function form_title_of( $form ): string {
		return self::entity_title( $form );
	}

	/**
	 * A search row or a `Form` entity -- either carries the form's name,
	 * the entity through its own getter, the stdClass row through its
	 * column.
	 *
	 * @param mixed $form
	 */
	private static function entity_title( $form ): string {
		if ( is_object( $form ) && method_exists( $form, 'getName' ) ) {
			$name = $form->getName();

			if ( is_scalar( $name ) && '' !== trim( (string) $name ) ) {
				return (string) $name;
			}
		}

		$name = self::prop( $form, 'name' );

		if ( null !== $name && is_scalar( $name ) && '' !== trim( (string) $name ) ) {
			return (string) $name;
		}

		$id = self::form_id_of( $form );

		return null !== $id ? sprintf( 'Form %d', $id ) : '';
	}

	/**
	 * A search row arrives as an object; a value reader row as an array.
	 * This reads either shape without pretending to know which.
	 *
	 * @param mixed  $carrier
	 * @return mixed
	 */
	private static function prop( $carrier, string $name ) {
		if ( is_array( $carrier ) ) {
			return $carrier[ $name ] ?? null;
		}

		if ( is_object( $carrier ) ) {
			return $carrier->$name ?? null;
		}

		return null;
	}
}
