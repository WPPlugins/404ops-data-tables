<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\FormEntries;

use Ops404DataTables\Database\Schema;
use Ops404DataTables\Support\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * The built-in form-entries store this plugin OWNS: `ops404_dt_form_entries`,
 * fed by the public capture action
 *
 *     do_action( 'ops404_dt_form_entry', $form_id, $fields_array );
 *
 * This is what makes dt#22 (P11) real on a site with no commercial form
 * plugin installed: ANY code that can name a form and hand over that form's
 * field values -- a one-line glue snippet hanging off Gravity Forms'
 * `gform_after_submission`, Formidable's `frm_after_create_entry`,
 * Forminator's `forminator_form_after_save_entry`, a hand-rolled contact
 * handler -- feeds this store, and the store's rows become an importable,
 * refreshable table source through `BuiltinFormEntriesSource`. The schema is
 * deliberately OURS, not anyone else's: no proprietary entry format is
 * reverse-engineered here, and no form plugin's hooks are called from this
 * file. The glue snippet belongs to whoever owns the form; this class only
 * promises to store what arrives.
 *
 * STORAGE SHAPE: one row per captured entry -- `form_id`, the captured
 * field-label list (`fields_json`, a JSON string array) and the captured
 * values (`entry_json`, a JSON object keyed by field label), plus
 * `created_at`. The field list is DENORMALIZED onto every row on purpose:
 * the labels an entry was captured with are part of that entry's meaning,
 * and a later capture that adds or drops a field must not rewrite history.
 * `BuiltinFormEntriesSource` reads the MOST RECENT row's field list as the
 * form's current field layout, so field drift between import and refresh is
 * exactly the named changed-schema treatment `FormEntriesImporter::refresh()`
 * hands out, not a silent column mismatch.
 *
 * CAPTURE-SIDE CONTRACT (`capture()`, the `ops404_dt_form_entry` listener):
 * this runs inside OTHER code's request flow -- a form submission must never
 * fatal because of us -- so it validates and refuses rather than throwing.
 * Bad calls get a `_doing_it_wrong()` naming the fix and a `false` return;
 * good calls return the new row id. A failed capture is silent by design at
 * the store level (the submitting visitor must not see our errors); glue
 * authors run with WP_DEBUG and will see the doing-it-wrong.
 *
 * @since 2.8.0
 */
final class EntryStore {

	public const ACTION = 'ops404_dt_form_entry';

	/**
	 * A form that legitimately captured more fields than this is pathological
	 * for a TABLE product; beyond the cap the entry is still stored, the
	 * excess fields are dropped, and the caller is told via
	 * `_doing_it_wrong()` -- an honest, bounded store instead of an unbounded
	 * one (see the interface's no-unbounded-query rule for the read-side
	 * counterpart).
	 */
	public const MAX_FIELDS = 64;

	/** Page size for every entries() read -- one bounded query per page. */
	public const CHUNK = 500;

	/** Bound on how many distinct forms `forms()` will surface at once. */
	public const MAX_FORMS = 200;

	/** Matches the store table's `form_id` VARCHAR(64): longer ids are refused, not truncated. */
	public const MAX_ID_LENGTH = 64;

	/**
	 * Items kept per repeating group per entry (dt#29). A group value is a
	 * LIST of label => value maps; beyond this the excess items are dropped
	 * with a `_doing_it_wrong()`, like the field cap.
	 */
	public const MAX_REPEAT_ITEMS = 100;

	/** Registers the capture listener. Unconditional -- form submissions are front-end requests. */
	public function register(): void {
		// `handle()` rather than `capture()` directly: action callbacks return
		// nothing (a returned int is a contract a future core refactor could
		// start surfacing), while capture()'s int is for its DIRECT callers --
		// tests and any glue that wants the stored row id.
		add_action( self::ACTION, array( $this, 'handle' ), 10, 2 );
		if ( 'yes' === get_option( \Ops404DataTables\Database\Schema::LEGACY_NAMES ) ) {
			add_action( 'csv_tables_form_entry', array( $this, 'handle' ), 10, 2 );
		}
	}

	/**
	 * The registered action callback. Returns nothing, per action-callback
	 * convention; see register().
	 *
	 * @param mixed $form_id
	 * @param mixed $fields_array
	 */
	public function handle( $form_id, $fields_array ): void {
		$this->capture( $form_id, $fields_array );
	}

	/**
	 * Stores one captured entry. See the class docblock for the refuse-not-
	 * throw policy.
	 *
	 * @param mixed $form_id      The form's id as the GLUE names it -- a
	 *   short string or numeric id ('contact', 'gf-5', 5). Cast to string.
	 * @param mixed $fields_array Map of FIELD LABEL (or key) => value for one
	 *   submission. Non-scalar values are stored blank -- except a LIST of
	 *   label => value maps, which is a REPEATING GROUP (dt#29): kept as
	 *   items (at most MAX_REPEAT_ITEMS, each at most MAX_FIELDS sub-fields)
	 *   and imported as a linked child table. Int keys become "Field N"
	 *   labels; beyond MAX_FIELDS labels the excess is dropped.
	 * @return int The stored row id, 0 when the capture was refused.
	 */
	public function capture( $form_id, $fields_array ): int {
		$form_id = is_scalar( $form_id ) ? trim( (string) $form_id ) : '';

		if ( '' === $form_id || mb_strlen( $form_id ) > self::MAX_ID_LENGTH ) {
			self::wrong(
				sprintf(
					/* translators: 1: hook name, 2: maximum id length. */
					__( 'A form entry was rejected because the form id was empty or longer than %2$d characters. Pass a short, stable form id as the first argument to %1$s.', '404ops-data-tables' ),
					self::ACTION,
					self::MAX_ID_LENGTH
				)
			);
			return 0;
		}

		if ( ! is_array( $fields_array ) || array() === $fields_array ) {
			self::wrong(
				sprintf(
					/* translators: %s: hook name. */
					__( 'A form entry was rejected because the second argument was not a non-empty array of field values. Pass the submitted fields as label => value pairs to %s.', '404ops-data-tables' ),
					self::ACTION
				)
			);
			return 0;
		}

		$labels = array();
		$values = array();
		$groups = array();
		$seq    = 0;

		foreach ( $fields_array as $key => $value ) {
			if ( $seq >= self::MAX_FIELDS ) {
				self::wrong(
					sprintf(
						/* translators: 1: hook name, 2: maximum field count, 3: dropped count. */
						__( 'A form entry carried more than %2$d fields; the entry was stored with the first %2$d and %3$d field(s) were dropped. Reduce the form\'s field count before sending it to %1$s.', '404ops-data-tables' ),
						self::ACTION,
						self::MAX_FIELDS,
						count( $fields_array ) - self::MAX_FIELDS
					)
				);
				break;
			}

			// Array keys are always int|string, so the cast cannot lose data;
			// an EMPTY (or whitespace) label gets a positional one, because a
			// blank column header imports as a dead column.
			$label = trim( (string) $key );

			if ( '' === $label ) {
				++$seq;
				$label = sprintf( 'Field %d', $seq );
			}

			$group = self::repeating_group( $value );
			if ( null !== $group ) {
				$labels[]         = array(
					'label'  => $label,
					'fields' => $group['fields'],
				);
				$groups[ $label ] = $group['items'];
				++$seq;
				continue;
			}

			$labels[] = $label;
			$values[] = is_scalar( $value ) ? (string) $value : '';
			++$seq;
		}

		$entry = array();
		$at    = 0;
		foreach ( $labels as $label ) {
			if ( is_array( $label ) ) {
				$entry[ $label['label'] ] = $groups[ $label['label'] ];
				continue;
			}
			$entry[ $label ] = $values[ $at++ ];
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own-table write: the table name is a fixed Schema identifier ($wpdb->prefix plus a constant), never request data, values go through placeholders; a write has nothing to cache.
		$result = $wpdb->insert(
			Schema::form_entries_table(),
			array(
				'form_id'     => $form_id,
				'fields_json' => (string) wp_json_encode( $labels ),
				'entry_json'  => (string) wp_json_encode( (object) $entry ),
				'created_at'  => Clock::now_mysql(),
			),
			array( '%s', '%s', '%s', '%s' )
		);

		return false === $result ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Every distinct form that has captured at least one entry, most recently
	 * captured first, bounded, with each form's CURRENT field layout (the
	 * latest row's field list) and its stored entry count.
	 *
	 * @return array{forms: array<int,array{form_id:string,labels:array<int,string>,entries:int}>, truncated: bool}
	 */
	public function forms(): array {
		global $wpdb;

		$table = Schema::form_entries_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is a fixed Schema identifier; the LIMIT is this class's own constant through a placeholder, and $sql is that prepare() product. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		$sql  = $wpdb->prepare(
			"SELECT counts.entries AS entries, latest.form_id AS form_id, latest.fields_json AS labels
				FROM (
					SELECT form_id, MAX(id) AS max_id, COUNT(*) AS entries
					FROM {$table}
					GROUP BY form_id
				) AS counts
				INNER JOIN {$table} latest ON latest.id = counts.max_id
				ORDER BY counts.max_id DESC
				LIMIT %d",
			self::MAX_FORMS + 1
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable

		if ( ! is_array( $rows ) ) {
			return array(
				'forms'     => array(),
				'truncated' => false,
			);
		}

		$truncated = count( $rows ) > self::MAX_FORMS;
		$rows      = array_slice( $rows, 0, self::MAX_FORMS );

		$forms = array();
		foreach ( $rows as $row ) {
			$forms[] = array(
				'form_id' => (string) $row['form_id'],
				'labels'  => self::decode_labels( (string) $row['labels'] ),
				'entries' => (int) $row['entries'],
			);
		}

		return array(
			'forms'     => $forms,
			'truncated' => $truncated,
		);
	}

	/**
	 * One form's current field layout -- the LATEST captured row's label
	 * list -- or null when the form has never captured anything.
	 *
	 * @return array<int,string>|null
	 */
	public function form_labels( string $form_id ): ?array {
		global $wpdb;

		$table = Schema::form_entries_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is a fixed Schema identifier; the id goes through a placeholder and $sql is that prepare() product. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		$sql  = $wpdb->prepare( "SELECT fields_json FROM {$table} WHERE form_id = %s ORDER BY id DESC LIMIT 1", $form_id );
		$json = $wpdb->get_var( $sql );
		// phpcs:enable

		if ( ! is_string( $json ) || '' === $json ) {
			return null;
		}

		$labels = self::decode_labels( $json );

		return array() === $labels ? null : $labels;
	}

	/**
	 * Streams one form's stored entries, oldest first, CHUNK-sized pages --
	 * one bounded query per page, the whole set drained. Rows that cannot be
	 * decoded (direct DB tampering; the store's own writes always encode
	 * validly) are skipped, matching `FormEntriesAdapter::entries()`'s
	 * contract. `$with_ids` adds each entry's id under
	 * `RepeatingGroups::ENTRY_KEY` (dt#29).
	 *
	 * @return \Generator<int,array<string,string>>
	 */
	public function entries( string $form_id, bool $with_ids = false ): \Generator {
		global $wpdb;

		$table   = Schema::form_entries_table();
		$last_id = 0;

		for ( ;; ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is a fixed Schema identifier; both runtime values go through placeholders and $sql is that prepare() product. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
			$sql  = $wpdb->prepare( "SELECT id, entry_json FROM {$table} WHERE form_id = %s AND id > %d ORDER BY id ASC LIMIT %d", $form_id, $last_id, self::CHUNK );
			$rows = $wpdb->get_results( $sql, ARRAY_A );
			// phpcs:enable

			if ( ! is_array( $rows ) || array() === $rows ) {
				return;
			}

			foreach ( $rows as $row ) {
				$last_id = max( $last_id, (int) $row['id'] );

				$decoded = json_decode( (string) $row['entry_json'], true );

				if ( ! is_array( $decoded ) ) {
					continue;
				}

				$values = array();
				foreach ( $decoded as $label => $value ) {
					// A stored array is a repeating group (dt#29): its items
					// are repeater_rows(), never a cell of the entry.
					if ( is_array( $value ) ) {
						continue;
					}
					$values[ (string) $label ] = is_scalar( $value ) ? (string) $value : '';
				}
				// dt#29: the entry's identity, for the repeating groups'
				// child tables (`RepeatingGroups::ENTRY_KEY`) -- asked for by
				// the adapter, never mixed into a plain read of the store.
				if ( $with_ids ) {
					$values[ RepeatingGroups::ENTRY_KEY ] = (string) $row['id'];
				}

				yield $values;
			}

			if ( count( $rows ) < self::CHUNK ) {
				return;
			}
		}
	}

	/**
	 * One form's current REPEATING GROUPS (dt#29) -- the latest captured
	 * row's group objects, in form order -- each with its sub-field labels.
	 *
	 * @return list<array{label:string,fields:list<string>}>
	 */
	public function repeater_layout( string $form_id ): array {
		global $wpdb;

		$table = Schema::form_entries_table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is a fixed Schema identifier; the id goes through a placeholder and $sql is that prepare() product. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
		$sql  = $wpdb->prepare( "SELECT fields_json FROM {$table} WHERE form_id = %s ORDER BY id DESC LIMIT 1", $form_id );
		$json = $wpdb->get_var( $sql );
		// phpcs:enable

		$decoded = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$out = array();
		foreach ( array_values( $decoded ) as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['label'] ?? null ) || ! is_array( $entry['fields'] ?? null ) ) {
				continue;
			}
			$fields = array();
			foreach ( $entry['fields'] as $field ) {
				if ( is_scalar( $field ) && '' !== trim( (string) $field ) ) {
					$fields[] = (string) $field;
				}
			}
			if ( array() !== $fields ) {
				$out[] = array(
					'label'  => $entry['label'],
					'fields' => array_slice( $fields, 0, self::MAX_FIELDS ),
				);
			}
		}

		return $out;
	}

	/**
	 * Streams one repeating group's items across a form's entries (dt#29),
	 * oldest entry first, CHUNK-sized pages: each item a sub-label => value
	 * map plus the entry's id under `RepeatingGroups::ENTRY_KEY`.
	 *
	 * @return \Generator<int,array<string,string>>
	 */
	public function repeater_rows( string $form_id, string $group_label ): \Generator {
		global $wpdb;

		$table   = Schema::form_entries_table();
		$last_id = 0;

		for ( ;; ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is a fixed Schema identifier; both runtime values go through placeholders and $sql is that prepare() product. The DirectDB sniff cannot follow that: the interpolated part is the identifier or closed fragment named here, never a request value.
			$sql  = $wpdb->prepare( "SELECT id, entry_json FROM {$table} WHERE form_id = %s AND id > %d ORDER BY id ASC LIMIT %d", $form_id, $last_id, self::CHUNK );
			$rows = $wpdb->get_results( $sql, ARRAY_A );
			// phpcs:enable

			if ( ! is_array( $rows ) || array() === $rows ) {
				return;
			}

			foreach ( $rows as $row ) {
				$last_id = max( $last_id, (int) $row['id'] );
				$decoded = json_decode( (string) $row['entry_json'], true );
				$items   = is_array( $decoded ) && is_array( $decoded[ $group_label ] ?? null ) ? $decoded[ $group_label ] : array();

				foreach ( array_values( $items ) as $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					$out = array();
					foreach ( $item as $label => $value ) {
						$out[ (string) $label ] = is_scalar( $value ) ? (string) $value : '';
					}
					$out[ RepeatingGroups::ENTRY_KEY ] = (string) $row['id'];

					yield $out;
				}
			}

			if ( count( $rows ) < self::CHUNK ) {
				return;
			}
		}
	}

	/**
	 * A REPEATING GROUP value (dt#29): a non-empty list whose every item is
	 * a label => value map. Answers the bounded items (each a sub-label =>
	 * string map) and the sub-field labels in first-seen order, or null for
	 * anything else (which stores blank, as it always did).
	 *
	 * @param mixed $value
	 * @return array{fields:list<string>,items:list<array<string,string>>}|null
	 */
	private static function repeating_group( $value ): ?array {
		if ( ! is_array( $value ) || array() === $value || ! array_is_list( $value ) ) {
			return null;
		}
		foreach ( $value as $item ) {
			if ( ! is_array( $item ) || array_is_list( $item ) ) {
				return null;
			}
		}

		if ( count( $value ) > self::MAX_REPEAT_ITEMS ) {
			self::wrong(
				sprintf(
					/* translators: 1: hook name, 2: maximum items kept. */
					__( 'A repeating field carried more than %2$d items; the entry was stored with the first %2$d. Send fewer items to %1$s.', '404ops-data-tables' ),
					self::ACTION,
					self::MAX_REPEAT_ITEMS
				)
			);
		}

		$fields = array();
		$items  = array();
		foreach ( array_slice( $value, 0, self::MAX_REPEAT_ITEMS ) as $item ) {
			$clean = array();
			foreach ( $item as $key => $sub ) {
				$label = trim( (string) $key );
				if ( '' === $label || RepeatingGroups::ENTRY_KEY === $label ) {
					continue;
				}
				if ( ! isset( $fields[ $label ] ) ) {
					if ( count( $fields ) >= self::MAX_FIELDS ) {
						continue;
					}
					$fields[ $label ] = true;
				}
				$clean[ $label ] = is_scalar( $sub ) ? (string) $sub : '';
			}
			$items[] = $clean;
		}

		return array(
			'fields' => array_map( 'strval', array_keys( $fields ) ),
			'items'  => $items,
		);
	}

	/**
	 * Deletes every stored entry for one form. Used by tests; kept public
	 * because "forget this form's captured entries" is a legitimate store
	 * operation for future admin UI. Never touches the source plugin's own
	 * storage -- there is no source plugin here.
	 */
	public function forget( string $form_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed Schema table, prepared predicate; bounded by the form id.
		$wpdb->delete( Schema::form_entries_table(), array( 'form_id' => $form_id ), array( '%s' ) );
	}

	/**
	 * @return array<int,string>
	 */
	private static function decode_labels( string $json ): array {
		$decoded = json_decode( $json, true );

		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$labels = array();
		foreach ( array_values( $decoded ) as $label ) {
			if ( is_scalar( $label ) && '' !== trim( (string) $label ) ) {
				$labels[] = (string) $label;
			}
		}

		return $labels;
	}

	private static function wrong( string $message ): void {
		_doing_it_wrong(
			'ops404_dt_form_entry',
			esc_html( $message ),
			'2.8.0'
		);
	}
}
