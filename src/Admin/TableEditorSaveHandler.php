<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Frontend\DetailDestinations;
use Ops404DataTables\Frontend\DetailTemplate;
use Ops404DataTables\Frontend\DetailTitle;
use Ops404DataTables\Frontend\FilterGrammar;
use Ops404DataTables\Frontend\SavedViews;
use Ops404DataTables\Support\Settings;
use Ops404DataTables\Sync\AutoRefresh;
use Ops404DataTables\Sync\FileRefreshService;
use Ops404DataTables\Sync\RefreshSchedules;
use Ops404DataTables\Sync\Schedules;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Sync\SyncRunner;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\CellFormat;
use Ops404DataTables\Table\CellRules;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\FixedLayout;
use Ops404DataTables\Table\Folder;
use Ops404DataTables\Table\PageLength;
use Ops404DataTables\Table\Structure;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Saves the editor's Columns and Display tabs.
 *
 * Runs at `load-{$page_hook}` and finishes with a redirect (POST/Redirect/GET).
 * Never in render(): by then `admin-header.php` has emitted output and the
 * redirect silently fails.
 *
 * Column KEYS are read from the submission but never generated from it -- a key
 * that does not already exist on the table is dropped. That keeps a crafted
 * submission from inventing a column that no cell references, and keeps the
 * key/label distinction intact through a rename.
 *
 * @since 0.1.0
 */
final class TableEditorSaveHandler {

	private TableRepository $tables;
	/** @var array<int,bool> Failed writes during this editor action, including add-ons. */
	private array $failed_settings_writes = array();

	/**
	 * What the last settings parse refused or shortened in the detail body
	 * template: the offending tokens (empty when the body was sound), the
	 * same tokens described ("{c9} (not a column of this table)"), whether
	 * a body was over the byte bound, and one sentence per refused variant.
	 * handle() turns a non-empty answer into the editor's next-render notice.
	 *
	 * @var array{keys:list<string>,reasons:list<string>,truncated:bool,variants:list<string>}
	 */
	private array $detail_body_rejected = array(
		'keys'      => array(),
		'reasons'   => array(),
		'truncated' => false,
		'variants'  => array(),
	);

	public function __construct( TableRepository $tables ) {
		$this->tables = $tables;
	}

	/**
	 * @return array{keys:list<string>,reasons:list<string>,truncated:bool,variants:list<string>}
	 */
	public function rejected_detail_body(): array {
		return $this->detail_body_rejected;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_settings_write_failed', array( $this, 'settings_write_failed' ) );
	}

	/** Older add-ons may ignore a failed repository write before our redirect. */
	public function settings_write_failed( int $table_id ): void {
		if ( doing_action( 'load-' . Menu::edit_screen_hook() ) ) {
			$this->failed_settings_writes[ $table_id ] = true;
		}
	}

	public function attach(): void {
		// Menu::edit_screen_hook(), NOT a reconstructed 'SLUG_page_SLUG_EDIT'
		// string -- see that method's docblock for why the obvious pattern
		// silently leaves this hook with nothing listening.
		add_action( 'load-' . Menu::edit_screen_hook(), array( $this, 'handle' ) );
	}

	public function handle(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		check_admin_referer( TableEditorScreen::NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() ran immediately above.
		$table_id = isset( $_POST['table'] ) ? absint( wp_unslash( $_POST['table'] ) ) : 0;
		$table    = $this->tables->find( $table_id );

		if ( null === $table ) {
			return;
		}

		$outcome = $this->save_name( $table );
		$folder  = $this->save_folder( $table );
		if ( 'saved' !== $folder && 'saved' === $outcome ) {
			$outcome = $folder;
		}

		// Every write below reports whether it landed, and a single failure
		// downgrades the outcome to `save_failed`. It replaces 'saved' but
		// never 'name_empty': that code already tells the user their name was
		// rejected while the rest went through, and overwriting it with a
		// blanket failure would be less true, not more.
		// Tracked separately, and deliberately NOT `$stored = $stored && ...`:
		// that short-circuits, so a failed columns write would skip the
		// settings write entirely. Both are attempted; both are reported.
		$columns_stored  = true;
		$settings_stored = true;
		$source_stored   = true;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( isset( $_POST['columns'] ) ) {
			$columns_stored = $this->tables->update_columns( $table_id, $this->columns_from_post( $table ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( isset( $_POST['settings'] ) ) {
			$settings_stored = $this->tables->update_settings( $table_id, $this->settings_from_post( $table ), true );
			// A refused or shortened detail body is never silent (the title's
			// path is; this one is not): leave the editor a note for its next
			// render, naming the tokens.
			DetailTemplate::flash( $table_id, $this->detail_body_rejected['reasons'], $this->detail_body_rejected['truncated'], $this->detail_body_rejected['variants'] );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( isset( $_POST['sync_schedule'] ) || isset( $_POST['source_url'] ) ) {
			$source_stored = $this->save_source( $table );
		}

		// dt#18 follow-up: the auto-refresh schedule is its own save, never
		// folded into save_source() -- the two change for different reasons
		// (an admin editing a form here; a clock moving in the cron run), and
		// a source promotion (pasting a URL) must be able to retire the
		// schedule without also being a schedule edit. Runs AFTER save_source
		// so the kind gate below reads the source the table will actually
		// have once this same POST has landed.
		$auto_stored = true;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( isset( $_POST['auto_refresh'] ) ) {
			$auto_stored = $this->save_auto_refresh( $table );
		}

		$earlier_settings_failed = isset( $this->failed_settings_writes[ $table_id ] );
		unset( $this->failed_settings_writes[ $table_id ] );
		$stored = $columns_stored && $settings_stored && $source_stored && $auto_stored && ! $earlier_settings_failed;

		// The revision bump is deliberately NOT part of $stored. It is a cache
		// key, not the user's data: a failed bump means a stale table is
		// served for a while, which is worth neither telling them their save
		// failed (it did not) nor staying silent about (nothing else would
		// ever report it).
		if ( 0 === $this->tables->bump_revision( $table_id ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a stale cache key has no admin surface of its own; the save itself succeeded and is reported as such.
			error_log( sprintf( '404ops Data Tables: table %d saved but its revision could not be bumped; cached output may be stale.', $table_id ) );
		}

		if ( ! $stored && 'saved' === $outcome ) {
			$outcome = 'save_failed';
		}

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- this is NOT Symfony's redirect(). It is this class's own private helper, which builds an admin URL from a fixed page slug plus the query args passed here; the destination is never caller- or user-supplied. The rule matches on method name alone.
		$this->redirect( $table_id, $outcome );
	}

	/**
	 * Applies the editor's "Table name" field, and reports which outcome code
	 * the redirect should carry.
	 *
	 * Public and returning its own outcome rather than redirecting inline so
	 * the empty-name rule is provable without dispatching a whole admin
	 * request.
	 *
	 * The empty case is a REJECTION, not a store. `<input required>` in
	 * `TableEditorScreen::identity_fields()` already stops a browser
	 * submitting a blank one, but `required` is a client-side courtesy that
	 * any non-browser POST simply ignores, and a table with an empty name is
	 * not a cosmetic problem: it renders as an unclickable blank row on the
	 * tables list (`TablesListTable::column_name()` links the name and
	 * nothing else), and as an empty `<caption>` on the front end, which is
	 * the only thing a screen-reader user gets told the table is. Keeping the
	 * previous name and saying so is the only outcome that leaves the user
	 * with a usable table.
	 *
	 * A name identical to the stored one is not written at all -- there is
	 * nothing to change, and skipping it keeps `updated_at` honest.
	 *
	 * @return string The `Admin\Notices` code for this submission's outcome.
	 */
	public function save_name( TableDef $table ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() has already run check_admin_referer(); this method is also called directly by tests.
		if ( ! isset( $_POST['table_name'] ) ) {
			return 'saved';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller, as above.
		$name = sanitize_text_field( wp_unslash( (string) $_POST['table_name'] ) );

		// No separate trim(): `sanitize_text_field()` already collapses
		// whitespace and trims (`_sanitize_text_fields()` ends with
		// `trim( $filtered )`), which is what makes a name of nothing but
		// spaces arrive here as '' and fail the same test a genuinely empty
		// one does -- as it must, since the two are indistinguishable
		// everywhere the name is displayed. An explicit trim() on the next
		// line would be a no-op, and a no-op that looks load-bearing is worse
		// than no line at all.
		if ( '' === $name ) {
			return 'name_empty';
		}

		if ( $name !== $table->name() && ! $this->tables->rename( $table->id(), $name ) ) {
			return 'save_failed';
		}

		return 'saved';
	}

	/**
	 * Applies the editor's "Folder" field (dt#21) and reports its outcome
	 * code, the way save_name() does. An over-long label or a NEW folder past
	 * `Folder::MAX_FOLDERS` keeps the previous folder and says so
	 * (`folder_invalid` / `folder_limit`); it never stores a shortened label.
	 * An unchanged folder is not written.
	 *
	 * @return string The `Admin\Notices` code for this field's outcome.
	 */
	public function save_folder( TableDef $table ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() has already run check_admin_referer(); this method is also called directly by tests.
		if ( ! isset( $_POST['table_folder'] ) || ! is_string( $_POST['table_folder'] ) ) {
			return 'saved';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller, as above.
		$folder = Folder::normalize( sanitize_text_field( wp_unslash( $_POST['table_folder'] ) ) );
		if ( null === $folder ) {
			return 'folder_invalid';
		}
		if ( $folder === $table->folder() ) {
			return 'saved';
		}
		if ( ! Folder::admits( $folder, array_map( 'strval', array_keys( $this->tables->folder_counts() ) ) ) ) {
			return 'folder_limit';
		}

		return 0 === $this->tables->move_to_folder( array( $table->id() ), $folder )['failed'] ? 'saved' : 'save_failed';
	}

	public function columns_from_post( TableDef $table ): ColumnSet {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- callers verify; this method is also called directly by tests. wp_unslash() here only unslashes the raw array; every leaf value read out of it below is individually sanitized (sanitize_key()/sanitize_text_field()), which phpcs cannot see across the foreach.
		$raw = isset( $_POST['columns'] ) && is_array( $_POST['columns'] ) ? wp_unslash( $_POST['columns'] ) : array();

		return $this->columns_from_array( $raw, $table );
	}

	/**
	 * The columns parser behind {@see self::columns_from_post()}, keyed on an
	 * already-unslashed array instead of $_POST so the authenticated
	 * automation REST surface (`Rest\AutomationController`) runs the editor's
	 * EXACT column whitelist -- the same key-ownership drop, the same type
	 * normalization, the same CellFormat/CellRules sanitizers -- rather than
	 * a parallel copy of it. The POST shape arrives via wp_unslash() above;
	 * REST JSON bodies arrive already unslashed, so neither caller
	 * double-unslashes.
	 *
	 * @param array<mixed> $raw The columns entries, shaped exactly like the editor form's.
	 */
	public function columns_from_array( array $raw, TableDef $table ): ColumnSet {
		$existing = $table->columns();
		$columns  = array();

		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$key = isset( $entry['key'] ) ? sanitize_key( (string) $entry['key'] ) : '';

			// A key the table does not already have is not a column we own.
			if ( '' === $key || null === $existing->get( $key ) ) {
				continue;
			}

			$type       = isset( $entry['type'] ) ? sanitize_key( (string) $entry['type'] ) : ColumnType::TEXT;
			$normalized = ColumnType::is_valid( $type ) ? $type : ColumnType::TEXT;
			// The display-format options (dt#17 / P01) save through the SAME
			// whitelist the render seam reads: CellFormat::sanitize_for()
			// keeps only options this column's type can express, each an
			// exact enum member, and drops everything else -- an invalid or
			// unknown option is refused at save in the sense that matters,
			// never stored, so it can never reach a rendered cell.
			$format = isset( $entry['format'] ) && is_array( $entry['format'] )
				? CellFormat::from_array( CellFormat::sanitize_for( $entry['format'], $normalized ), $normalized )
				: null;

			// The conditional-formatting rules (P01) save through the SAME
			// pure whitelist shape: CellRules::sanitize_for() keeps only
			// rules whose operator this column's type offers, whose style is
			// a palette member, and whose compared value is bounded and
			// type-appropriate -- everything else is dropped, never stored.
			// The condition field is the column CARRYING the rule: rules ride
			// their own column's entry, and the key check above has already
			// dropped any entry whose key is not a real column, so a rule can
			// never attach to a phantom column. The compared value is free
			// text, so it is text-sanitized leaf-by-leaf here (the filter
			// presets' rule) before the pure validator sees it; the
			// table's date order disambiguates a d/m/y threshold.
			$raw_rules = isset( $entry['rules'] ) && is_array( $entry['rules'] ) ? $entry['rules'] : array();
			foreach ( $raw_rules as $rule_index => $rule_entry ) {
				if ( is_array( $rule_entry ) && isset( $rule_entry['value'] ) && is_string( $rule_entry['value'] ) ) {
					$raw_rules[ $rule_index ]['value'] = sanitize_text_field( $rule_entry['value'] );
				}
			}
			$rules = CellRules::from_array(
				CellRules::sanitize_for( $raw_rules, $normalized, $existing->get( $key )->currency(), (string) $table->setting( 'date_order' ) ),
				$normalized,
				$existing->get( $key )->currency()
			);

			// The per-cell style overrides (P01 per-cell slice) are NOT form
			// fields: they are authored cell-by-cell in the data grid and
			// stored inside the column's definition, so a Columns-tab save
			// carries the STORED map through VERBATIM -- a submission
			// naming `styles` is ignored outright, which means the form
			// path can preserve styles but never create or alter one, and
			// re-saving a column (rename, retype, new rule) can never wipe
			// an admin's hand-painted cells. The retype case is deliberate:
			// unlike rules (whose operators are type-scoped), a preset
			// paints whatever cell it was painted on, so it survives the
			// column changing type.
			$styles = $existing->get( $key )->styles();

			$columns[] = new ColumnDef(
				$key,
				isset( $entry['label'] ) ? sanitize_text_field( (string) $entry['label'] ) : $existing->get( $key )->label(),
				$normalized,
				isset( $entry['currency'] ) ? sanitize_text_field( (string) $entry['currency'] ) : $existing->get( $key )->currency(),
				! empty( $entry['visible'] ),
				! empty( $entry['sortable'] ),
				! empty( $entry['filterable'] ),
				isset( $entry['filter'] ) ? sanitize_key( (string) $entry['filter'] ) : 'auto',
				isset( $entry['priority'] ) ? (int) $entry['priority'] : 2,
				isset( $entry['width'] ) ? sanitize_text_field( (string) $entry['width'] ) : '',
				$format,
				$rules,
				$styles
			);
		}

		return array() === $columns ? $existing : new ColumnSet( $columns );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function settings_from_post( TableDef $table ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- callers verify; this method is also called directly by tests. wp_unslash() here only unslashes the raw array; every leaf value read out of it below is individually sanitized (sanitize_key()/sanitize_hex_color()/int cast/allowlist), which phpcs cannot see past this one line.
		$raw = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array();

		return $this->settings_from_array( $raw, $table );
	}

	/**
	 * The settings parser behind {@see self::settings_from_post()}, keyed on
	 * an already-unslashed array instead of $_POST so the authenticated
	 * automation REST surface (`Rest\AutomationController`) saves table
	 * settings through the editor's EXACT validation -- every enum, bound,
	 * column-resolution and structure sanitizer this POST handler runs --
	 * with no second settings grammar anywhere in the plugin.
	 *
	 * @param array<mixed> $raw The settings array, shaped exactly like the editor form's.
	 * @return array<string,mixed>
	 */
	public function settings_from_array( array $raw, TableDef $table ): array {
		$settings = $table->settings();

		$preset             = isset( $raw['preset'] ) ? sanitize_key( (string) $raw['preset'] ) : '';
		$settings['preset'] = in_array( $preset, DisplayTab::PRESETS, true ) ? $preset : 'clean';
		$settings['accent'] = isset( $raw['accent'] ) ? (string) sanitize_hex_color( (string) $raw['accent'] ) : '';

		$settings['public_server_paging'] = Settings::public_server_paging( $raw );
		$settings['page_size']            = isset( $raw['page_size'] ) ? max( 0, (int) $raw['page_size'] ) : 25;

		// The visitor rows-per-page chooser (dt#3): one closed boolean,
		// unchecked-checkbox-is-absent like global_search below. The menu
		// itself is derived from page_size at render (Table\PageLength), so
		// nothing a visitor can pick is ever stored.
		$settings[ PageLength::SETTING ] = PageLength::sanitize_post( $raw[ PageLength::SETTING ] ?? null );
		// The admin's chosen menu (dt#29): ticked standard sizes plus the
		// digits of the custom field, re-validated into a closed int list.
		$settings[ PageLength::SIZES_SETTING ] = PageLength::sanitize_post_sizes( $raw[ PageLength::SIZES_SETTING ] ?? null );

		$responsive             = isset( $raw['responsive'] ) ? sanitize_key( (string) $raw['responsive'] ) : '';
		$settings['responsive'] = in_array( $responsive, array( 'scroll', 'collapse', 'priority' ), true ) ? $responsive : 'priority';

		// The fixed header / fixed columns layout (dt#21 / P10): one closed
		// three-field key, re-normalized by Table\FixedLayout (bounded
		// columns and height, digits only, an unchecked box is absent).
		$settings[ FixedLayout::SETTING ] = FixedLayout::sanitize_post( $raw[ FixedLayout::SETTING ] ?? null );

		$order                  = isset( $raw['date_order'] ) ? sanitize_key( (string) $raw['date_order'] ) : '';
		$settings['date_order'] = in_array( $order, array( 'mdy', 'dmy', 'ymd' ), true ) ? $order : $settings['date_order'];

		$settings['global_search'] = ! empty( $raw['global_search'] );

		// Fuzzy search and the combined-conditions filter builder, both
		// default-off per-table booleans (Settings::table_defaults()). Same
		// unchecked-checkbox-is-absent rule as global_search directly above.
		$settings['fuzzy_search']   = ! empty( $raw['fuzzy_search'] );
		$settings['filter_builder'] = ! empty( $raw['filter_builder'] );

		// Saved filter sets (dt#7 completion) save through the SHARED grammar
		// the visitor-facing filter paths enforce -- the route accepts a preset
		// exactly when this sanitizer kept it, so the two sides cannot drift.
		$settings['filter_presets'] = FilterGrammar::sanitize_presets( $table, isset( $raw['filter_presets'] ) ? $raw['filter_presets'] : array() );

		// Saved views (dt#19's boundary) save through the SAME grammar one
		// level deeper: SavedViews::sanitize_for() validates every view's
		// condition set with FilterGrammar::conditions_node() -- the route's
		// own validation -- and bounds/names/subsets the rest, so a view in
		// the store is by construction a query the visitor-facing path
		// accepts. The selector only ever re-programs state the visitor could
		// have built by hand, and the route re-validates every request, so a
		// saved view can never smuggle an unvalidated query.
		$settings['saved_views'] = SavedViews::sanitize_for( $table, isset( $raw['saved_views'] ) ? $raw['saved_views'] : array() );

		// Per-user private views (dt#29): one opt-in boolean, unchecked-is-
		// absent like the toggles above. The views themselves live per user
		// (Frontend\PrivateViews), never in the table's settings.
		$settings[ \Ops404DataTables\Frontend\PrivateViews::SETTING ] = ! empty( $raw[ \Ops404DataTables\Frontend\PrivateViews::SETTING ] );

		// Front-end editing (dt#5 foundation), same unchecked-checkbox rule
		// as fuzzy_search above: edit_enabled is set explicitly so unchecking
		// it actually turns the surface off. The writable whitelist keeps
		// only keys the table really has (a stale key from a deleted column
		// can never be writable), and the ownership column -- when one is
		// designated -- is REMOVED from it here as well as by EditPolicy at
		// request time, so the stored settings can never disagree with the
		// model even before the model runs.
		$own_key = \Ops404DataTables\Edit\EditPolicy::OWN_COLUMN_SETTING;

		$settings['edit_enabled'] = ! empty( $raw['edit_enabled'] );

		$own                  = isset( $raw['edit_own_column'] ) ? sanitize_key( (string) $raw['edit_own_column'] ) : '';
		$settings[ $own_key ] = ( '' === $own || null === $table->columns()->get( $own ) ) ? '' : $own;

		$edit_columns = array();
		if ( isset( $raw['edit_columns'] ) && is_array( $raw['edit_columns'] ) ) {
			foreach ( array_keys( $raw['edit_columns'] ) as $key ) {
				$key = sanitize_key( (string) $key );
				if ( '' !== $key && null !== $table->columns()->get( $key ) ) {
					$edit_columns[] = $key;
				}
			}
		}
		$settings['edit_columns'] = array_slice(
			array_values(
				array_unique(
					array_diff( $edit_columns, array( $settings[ $own_key ] ) )
				)
			),
			0,
			\Ops404DataTables\Edit\EditPolicy::MAX_CELLS
		);

		// The editor-roles multi-select (dt#17 completion / P06 !101), keyed
		// like edit_columns above (settings[edit_roles][{role}] = 1), so an
		// unticked-everything submission and an old form that never carried
		// the field look identical: both arrive without the key, and both
		// resolve to the PINNED default (Settings::table_defaults()'s
		// `administrator`), not to an empty list. An empty `edit_roles`
		// would mean "no role may edit any row" -- a state that silently
		// locks every editor out of every row whenever ownership is not in
		// play, which no checkbox labelled "Roles that may edit any row"
		// should be able to do by accident. Each kept key must be a role
		// the site really registers (a stale key from a deleted role can
		// never authorize anyone -- the same rule the writable whitelist
		// applies to deleted columns), and the stored list is bounded and
		// de-duplicated like every other list on this tab.
		$edit_roles = array();
		if ( isset( $raw['edit_roles'] ) && is_array( $raw['edit_roles'] ) ) {
			$roles_api = wp_roles();
			foreach ( array_keys( $raw['edit_roles'] ) as $role_key ) {
				$role_key = sanitize_key( (string) $role_key );
				// @phpstan-ignore-next-line notIdentical.alwaysTrue (the WordPress stubs type wp_roles() as non-null; the null guard is real defence for the tiers where the roles API is not up, mirroring DisplayTab::role_options())
				if ( '' !== $role_key && null !== $roles_api && null !== $roles_api->get_role( $role_key ) ) {
					$edit_roles[] = $role_key;
				}
			}
		}
		if ( array() === $edit_roles ) {
			$edit_roles = Settings::table_defaults()['edit_roles'];
		}
		$settings['edit_roles'] = array_slice( array_values( array_unique( $edit_roles ) ), 0, Settings::MAX_EDIT_ROLES );

		$group_by             = isset( $raw['group_by'] ) ? sanitize_key( (string) $raw['group_by'] ) : '';
		$settings['group_by'] = null === $table->columns()->get( $group_by ) ? '' : $group_by;

		/*
		 * The display STRUCTURE settings (the merged-cells slice), validated
		 * through Table\Structure's sanitizers: every submitted group,
		 * subtitle, footer field and merge column must resolve against the
		 * table's REAL columns, and anything that does not -- unknown keys,
		 * overlapping or non-adjacent groups, a two-column group claiming a
		 * deleted column -- is dropped rather than stored, the same
		 * atomic-silence rule every other setting on this tab applies. The
		 * form's per-block "remove" checkbox drops that block first, so an
		 * unticked-everything resave and an old form that never carried the
		 * fields cannot invent structure.
		 */
		$raw_groups = isset( $raw['column_groups'] ) && is_array( $raw['column_groups'] ) ? $raw['column_groups'] : array();
		$kept       = array();
		foreach ( $raw_groups as $index => $block ) {
			if ( ! is_array( $block ) || ! empty( $block['remove'] ) ) {
				continue;
			}
			$kept[] = $block;
		}
		$settings['column_groups'] = Structure::sanitize_groups( $kept, $table->columns() );

		$settings['subheader'] = Structure::sanitize_subheader(
			isset( $raw['subheader'] ) && is_array( $raw['subheader'] ) ? $raw['subheader'] : array(),
			$table->columns()
		);

		$settings['footer'] = Structure::sanitize_footer(
			isset( $raw['footer'] ) && is_array( $raw['footer'] ) ? $raw['footer'] : array()
		);

		$merge                  = isset( $raw['merge_rows'] ) ? sanitize_key( (string) $raw['merge_rows'] ) : '';
		$settings['merge_rows'] = '' === $merge ? '' : Structure::sanitize_merge( $merge, $table->columns() );

		// The parent-child link (dt#8 / P08), validated as ONE triple: the
		// child table must exist and not be this table, and BOTH named
		// columns must exist on their own side -- a link is the pair of
		// columns AND the child table, so a submission naming any part that
		// does not resolve stores no link at all, exactly the atomic rule
		// group_by above applies to its one column. Anything broken later
		// (a deleted child table, a removed column) is not this method's
		// concern: the stored triple survives, the front end degrades, and
		// the Display tab names the breakage.
		$raw_link      = isset( $raw['child_link'] ) && is_array( $raw['child_link'] ) ? $raw['child_link'] : array();
		$child_id      = isset( $raw_link['table'] ) ? absint( $raw_link['table'] ) : 0;
		$parent_column = isset( $raw_link['parent_column'] ) ? sanitize_key( (string) $raw_link['parent_column'] ) : '';
		$child_column  = isset( $raw_link['child_column'] ) ? sanitize_key( (string) $raw_link['child_column'] ) : '';
		$child         = $child_id > 0 && $child_id !== $table->id() ? $this->tables->find( $child_id ) : null;
		$valid_pair    = null !== $child && null !== $table->columns()->get( $parent_column ) && null !== $child->columns()->get( $child_column );

		$settings['child_link'] = array(
			'table'         => $valid_pair ? $child_id : 0,
			'parent_column' => $valid_pair ? $parent_column : '',
			'child_column'  => $valid_pair ? $child_column : '',
		);

		// The detail destination + heading + trigger controls (dt#8
		// remainder / P08), validated field by field under the same
		// atomic-silence rule as child_link above: a value this plugin did
		// not offer stores as the field's default, never as an error and
		// never as whatever the submission carried.
		//
		// - destination: a curated, closed enum (inline | modal | both).
		// - title: the detail heading template. Text-sanitized, hard-bounded,
		//   and placeholder-validated -- every {key} must name a VISIBLE
		//   column of THIS table, so a heading can never become the side door
		//   a hidden column's value would be. An invalid template stores as
		//   '' (no heading), the same whole-field refusal child_link applies.
		// - trigger_label: text-sanitized, hard-bounded; '' keeps the
		//   translated default strings.
		// - trigger_when: a curated, closed enum (always | has_children).
		$raw_detail        = isset( $raw['child_detail'] ) && is_array( $raw['child_detail'] ) ? $raw['child_detail'] : array();
		$raw_destination   = isset( $raw_detail['destination'] ) && is_string( $raw_detail['destination'] ) ? $raw_detail['destination'] : '';
		$raw_title         = isset( $raw_detail['title'] ) && is_string( $raw_detail['title'] ) ? sanitize_text_field( $raw_detail['title'] ) : '';
		$raw_trigger_label = isset( $raw_detail['trigger_label'] ) && is_string( $raw_detail['trigger_label'] ) ? sanitize_text_field( $raw_detail['trigger_label'] ) : '';
		$raw_trigger_when  = isset( $raw_detail['trigger_when'] ) && is_string( $raw_detail['trigger_when'] ) ? $raw_detail['trigger_when'] : '';

		// - body (rich detail templates): cleaned by DetailTemplate::sanitize()
		//   -- the private structural-tag allowlist, class tokens held to the
		//   o4dt-tpl set, balanced, byte-bounded -- and REFUSED whole (stored
		//   '') when it names a key that is not a column of this table. Unlike
		//   the title above, a refusal is NEVER silent: the offending tokens
		//   are remembered (rejected_detail_body()) and handle() leaves them
		//   for the editor's next render. The raw string is deliberately not
		//   run through sanitize_text_field(): a body is multi-line markup,
		//   and the allowlist is its sanitizer.
		//   Aggregates (`{children.sum:c4}`) are validated against the child
		//   table THIS save links (the triple above), so a link and a
		//   template that uses it can be set in one save.
		// - variants (per-row template overrides chosen by a column's value):
		//   DetailTemplate::sanitize_variants() -- each slot through the SAME
		//   body gate; a refused slot is dropped and named, never silent.
		$link_child = $valid_pair ? $child : null;
		$raw_body   = isset( $raw_detail['body'] ) && is_string( $raw_detail['body'] ) ? $raw_detail['body'] : '';
		$body       = DetailTemplate::sanitize( $raw_body, $table, $link_child );
		$variants   = DetailTemplate::sanitize_variants( $raw_detail['variants'] ?? array(), $table, $link_child );

		$this->detail_body_rejected = array(
			'keys'      => null === $body ? DetailTemplate::invalid( $raw_body, $table, $link_child ) : array(),
			'reasons'   => null === $body ? DetailTemplate::describe( DetailTemplate::problems( $raw_body, $table, $link_child ) ) : array(),
			'truncated' => DetailTemplate::exceeds_bound( $raw_body ) || $variants['truncated'],
			'variants'  => $variants['problems'],
		);

		$settings['child_detail'] = array(
			'destination'   => in_array( $raw_destination, DetailDestinations::DESTINATIONS, true ) ? $raw_destination : DetailDestinations::INLINE,
			'title'         => DetailTitle::is_valid( $raw_title, $table ) ? mb_substr( $raw_title, 0, DetailTitle::MAX_LENGTH ) : '',
			'trigger_label' => mb_substr( $raw_trigger_label, 0, DetailDestinations::MAX_TRIGGER_LABEL ),
			'trigger_when'  => in_array( $raw_trigger_when, DetailDestinations::TRIGGER_MODES, true ) ? $raw_trigger_when : DetailDestinations::TRIGGER_ALWAYS,
			'body'          => $body ?? '',
			'variants'      => $variants['variants'],
		);

		// An unchecked checkbox is absent from $_POST entirely, so every export
		// flag is set explicitly rather than read conditionally -- otherwise
		// unchecking one silently keeps its old value.
		$exports             = isset( $raw['exports'] ) && is_array( $raw['exports'] ) ? $raw['exports'] : array();
		$settings['exports'] = array(
			'csv'   => ! empty( $exports['csv'] ),
			'copy'  => ! empty( $exports['copy'] ),
			'print' => ! empty( $exports['print'] ),
		);

		return array_merge( Settings::table_defaults(), $settings );
	}

	/**
	 * Deviation from task-7-brief.md's reference body (documented in
	 * task-7-report.md): the pinned handle() called
	 * `wp_safe_redirect(...); exit;` unconditionally. Same fix as
	 * `TableActions::redirect()` and `ImportScreen::redirect_error()`
	 * (documented in task-6-report.md): `wp_safe_redirect()`'s own docblock
	 * documents exactly this conditional form so a redirect-then-exit path
	 * can be exercised in-process -- via the `wp_redirect` filter -- rather
	 * than either killing the whole PHPUnit run or relying on an incidental
	 * headers-already-sent warning to abort first. Behaviourally identical on
	 * a real request: `wp_redirect()` only ever returns false when a filter
	 * vetoes it or the location is empty, neither of which happens outside a
	 * test.
	 */
	private function redirect( int $table_id, string $outcome = 'saved' ): void {
		$url = Menu::page_url(
			Menu::SLUG_EDIT,
			array(
				'table'      => $table_id,
				'tab'        => TableEditorScreen::current_tab(),
				Notices::ARG => $outcome,
			)
		);

		if ( wp_safe_redirect( $url ) ) {
			exit;
		}
	}

	/**
	 * The Source tab's fields: where the data comes from, and how often.
	 *
	 * `TableRepository::update_source()` has existed, with tests, since the
	 * first migration and had NO caller anywhere in the plugin -- which is why
	 * every table on every install was stuck on `sync_schedule = 'manual'`
	 * whatever the schema allowed. This is that caller.
	 *
	 * SETTING A URL CHANGES THE SOURCE TYPE. A table imported from a CSV file
	 * is `source_type = 'csv'` with a filename in `source_ref` that can never
	 * be re-read. Pasting a URL onto it is the admin saying "fetch it from
	 * here now", so it becomes a `url` table -- keeping its id, its shortcode,
	 * its columns and every display setting. Without this promotion the field
	 * would save and the table would still never sync, which is precisely the
	 * class of silent no-op this round of work exists to remove.
	 *
	 * A TablePress table is never re-pointed: its `source_ref` is a TablePress
	 * id, the tab does not offer a URL field for it, and quietly converting
	 * somebody's mirrored table because a stray field arrived in the POST
	 * would be the worst kind of surprise.
	 */
	private function save_source( TableDef $table ): bool {
		// JSON source changes use JsonImportController's preview/snapshot-checked API.
		// An old or forged ordinary CSV form must never convert a JSON descriptor.
		// A JOIN table's source is its definition (`join_spec`), changed only by
		// the join builder: a Source-tab POST must never re-point it at a URL.
		// A SITE QUERY's source is its definition + privacy fingerprint,
		// written only by Sync\SiteQuerySourceService, for the same reason.
		if ( in_array( $table->source_type(), array( Sources::JSON, Sources::JSON_URL, Sources::PRIVATE_JSON, Sources::JOIN, Sources::SITE_QUERY ), true ) ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() has already run check_admin_referer(); this method is also called directly by tests.
		$schedule = isset( $_POST['sync_schedule'] ) ? Schedules::sanitize( sanitize_key( wp_unslash( $_POST['sync_schedule'] ) ) ) : $table->sync_schedule();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller, as above.
		$new_cols = isset( $_POST['sync_new_cols'] ) && 'ignore' === sanitize_key( wp_unslash( $_POST['sync_new_cols'] ) ) ? 'ignore' : 'add';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified by the caller, as above; the value is sanitized right here via esc_url_raw(), phpcs just cannot see the intervening trim()/cast in that chain.
		$url = isset( $_POST['source_url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['source_url'] ) ) ) : '';

		$type = $table->source_type();
		$ref  = $table->source_ref();

		if ( Sources::TABLEPRESS !== $type ) {
			if ( '' !== $url ) {
				$type = Sources::URL;
				$ref  = $url;
			} elseif ( Sources::URL === $type ) {
				// The URL was cleared. Falling back to `manual` rather than
				// leaving a `url` table with an empty ref, which would fail
				// every scheduled run forever with "no source URL".
				$type = Sources::MANUAL;
				$ref  = '';
			}
		}

		// A schedule on a table that cannot be re-read is refused rather than
		// stored, because storing it would put "Every hour" on screen next to
		// a table that will never sync.
		if ( ! in_array( $type, SyncRunner::syncable_source_types(), true ) ) {
			$schedule = Schedules::MANUAL;
		}

		// `next_sync_at` is computed here, not in the repository: this is
		// where the schedule CHANGES, and a table switched from manual to
		// hourly with a null next_sync_at would never appear in
		// `due_for_sync()` -- the feature would save correctly and still
		// never run.
		$next = Schedules::next_run( $schedule );

		// A source that just stopped being refreshable takes its auto-refresh
		// schedule with it. Pasting a URL onto a CSV table promotes the table
		// to `url`; leaving an hourly auto-refresh stored underneath would be
		// a schedule no scan will ever run and no screen will ever show --
		// the ghost state this codebase refuses to keep. The runner's
		// selection-time gate makes such a ghost inert regardless; retiring
		// it here keeps the stored settings saying what is true. Only a
		// preset actually stored triggers the write, so the ordinary
		// every-save path performs no second settings write at all.
		$auto_reset = true;
		if ( ! in_array( $type, FileRefreshService::refreshable_source_types(), true ) && RefreshSchedules::is_valid( (string) $table->setting( AutoRefresh::KEY_SCHEDULE ) ) ) {
			$auto_reset = $this->tables->patch_auto_refresh(
				$table->id(),
				array(
					AutoRefresh::KEY_SCHEDULE => RefreshSchedules::OFF,
					AutoRefresh::KEY_NEXT_AT  => null,
				)
			);
		}

		return $this->tables->update_source( $table->id(), $type, $ref, $schedule, $new_cols )
			&& $this->tables->schedule_next( $table->id(), $next )
			&& $auto_reset;
	}

	/**
	 * The Source tab's auto-refresh fields: the schedule select and the
	 * optional max-attempts guard.
	 *
	 * Saved through the narrow `patch_auto_refresh()` writer rather than
	 * `update_settings()`: this POST carries only the schedule, and the
	 * write must not clobber a concurrent editor's unrelated settings (or
	 * resurrect a managed view) on its way past. Saving IS the reset: the
	 * next due moment is computed from NOW and the failure streak clears,
	 * because an admin who just re-stored a schedule has said "start trying
	 * from here" -- the same convention `save_source()` applies to
	 * `next_sync_at`.
	 *
	 * THE KIND GATE IS THE STORE'S GATE. A schedule is stored only when the
	 * table's CURRENT source type is one `FileRefreshService::
	 * refreshable_source_types()` can re-read -- the same gate the control
	 * is rendered behind and the cron scan selects behind -- so a hand
	 * crafted POST cannot put an hourly schedule on a table with nothing to
	 * re-read. The gate reads the table as it stands NOW (the caller passes
	 * the pre-save row; `handle()` runs this after `save_source()` has
	 * landed a same-POST promotion, so a table that just became a `url`
	 * table stores off, never a ghost hourly schedule).
	 */
	private function save_auto_refresh( TableDef $table ): bool {
		$current = $this->tables->find( $table->id() );

		if ( null === $current ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() has already run check_admin_referer(); this method is also called directly by tests.
		$schedule = RefreshSchedules::sanitize( isset( $_POST['auto_refresh'] ) ? sanitize_key( wp_unslash( (string) $_POST['auto_refresh'] ) ) : '' );

		if ( ! in_array( $current->source_type(), FileRefreshService::refreshable_source_types(), true ) ) {
			// Not refreshable, not schedulable: off, whatever the form said.
			// The control is not rendered for such tables, so this is the
			// hand-crafted-POST case and it degrades to the default.
			$schedule = RefreshSchedules::OFF;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller, as above.
		$max = isset( $_POST['auto_refresh_max_attempts'] ) ? absint( wp_unslash( $_POST['auto_refresh_max_attempts'] ) ) : 0;
		$max = min( $max, AutoRefresh::MAX_ATTEMPTS_CAP );

		return $this->tables->patch_auto_refresh(
			$table->id(),
			array(
				AutoRefresh::KEY_SCHEDULE     => $schedule,
				AutoRefresh::KEY_MAX_ATTEMPTS => $max,
				AutoRefresh::KEY_NEXT_AT      => RefreshSchedules::next_run( $schedule ),
				AutoRefresh::KEY_FAILURES     => 0,
			)
		);
	}
}
