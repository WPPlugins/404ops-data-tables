<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Ai\Authoring;
use Ops404DataTables\Ai\RecipeBook;
use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\DbConnector\LiveTables;
use Ops404DataTables\Frontend\Shortcode;
use Ops404DataTables\Join\JoinGuard;
use Ops404DataTables\Join\VirtualJoin;
use Ops404DataTables\QueryBuilder\QueryGuard;
use Ops404DataTables\QueryBuilder\SitePolicy;
use Ops404DataTables\Support\Nonce;
use Ops404DataTables\Sync\FileRefreshService;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Sync\SyncRunner;
use Ops404DataTables\Table\Folder;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The tables list -- this plugin's home screen.
 *
 * Every row action (duplicate, export CSV/XLSX, delete) is a plain `<a href>`
 * signed by `Support\Nonce::url()`, which is ID-SCOPED
 * (`ops404_dt_<action>_<id>`, never a page-wide action). `Admin\TableActions`
 * verifies exactly that scoping server-side; this class is the one place that
 * actually EMITS those links, so `TablesListTableTest` asserts two different
 * rows get two different, non-interchangeable nonces -- the UI-facing half of
 * the same property `TableActionsTest::test_a_nonce_signed_for_table_a_is_
 * rejected_against_table_b()` proves server-side.
 *
 * @since 0.1.0
 */
final class TablesListTable extends \WP_List_Table {

	private const PER_PAGE = 20;

	/** The list's folder filter query arg (dt#21); see Table\Folder::parse_filter(). */
	public const FOLDER_ARG = 'folder';

	/** The bulk action that moves the checked tables (TableActions::handle_folder_move()). */
	public const BULK_MOVE = 'move_to_folder';

	/** The bulk move's target-folder field. */
	public const MOVE_FIELD = 'move_folder';

	/** The checkbox name for the bulk selection. NOT `table`: TableActions reads that as one id. */
	public const IDS_FIELD = 'table_ids';

	private TableRepository $tables;

	/** @var array<string,int> Folder => count, '' for Unfiled; read once per render. */
	private array $folder_counts = array();

	/** Whether an AI connection exists, read once per list render. */
	private ?bool $ai = null;

	public function __construct( TableRepository $tables ) {
		$this->tables = $tables;

		parent::__construct(
			array(
				'singular' => 'table',
				'plural'   => 'tables',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Adds this plugin's own class to WordPress's list-table classes.
	 *
	 * `assets/css/admin.css` needs something to hang its column widths off.
	 * It was written against `.csv-tables-list`, which is broken in
	 * two independent ways: no element in this plugin has ever carried that
	 * class, and a CSS class selector cannot begin with a digit, so
	 * `.csv-tables-list` is not a valid selector and every browser
	 * discards the whole rule at parse time. Either fault alone made those
	 * rules dead; together they meant nothing about them could be observed.
	 *
	 * `ops404-dt-tables` starts with a letter and is emitted right here, so
	 * both faults close at once. WP's own classes are kept -- `column_default()`
	 * and `single_row_columns()` depend on the `widefat`/`striped` treatment,
	 * and the ui-kit restyles `.widefat` inside `.o4o-wrap` on purpose.
	 *
	 * @return string[]
	 */
	public function get_table_classes() {
		return array_merge( parent::get_table_classes(), array( 'ops404-dt-tables' ) );
	}

	public function prepare_items(): void {
		$columns  = $this->get_columns();
		$hidden   = array();
		$sortable = array();

		$this->_column_headers = array( $columns, $hidden, $sortable );

		$current_page = $this->get_pagenum();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a GET search box on a read-only list screen; nothing is mutated by reading it.
		$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';

		$folder = self::current_folder();

		$this->folder_counts = $this->tables->folder_counts();

		$total = $this->tables->count( $search, $folder );
		$rows  = $this->tables->all( self::PER_PAGE, ( $current_page - 1 ) * self::PER_PAGE, $search, $folder );

		$this->items = array_map( array( $this, 'to_row' ), $rows );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
				'total_pages' => (int) ceil( $total / self::PER_PAGE ),
			)
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function to_row( TableDef $table ): array {
		return array(
			// A JOIN table's condition (dt#19 P03 join slice): ok, stale (an
			// input's data moved -- still serving what it served), dark or
			// broken (an input's privacy moved, an input is gone, or the
			// definition is unreadable -- NOT served to visitors). Empty for
			// every other table: no lookup is made for them.
			'join_state'  => Sources::JOIN === $table->source_type() ? JoinGuard::state(
				$table,
				function ( int $id ): ?TableDef {
					return $this->tables->find( $id );
				}
			) : '',
			// A SITE QUERY's condition (dt#19 P03 query builder slice): ok,
			// or why visitors are refused it (QueryGuard). Empty otherwise.
			'query_state' => Sources::SITE_QUERY === $table->source_type() ? QueryGuard::state( $table, SitePolicy::current() ) : '',
			'id'          => $table->id(),
			'name'        => $table->name(),
			'folder'      => $table->folder(),
			'source_type' => $table->source_type(),
			// dt#19 P03 live slice: a live query-through table's Rows cell
			// and Source label read differently (nothing is stored, so its
			// stored row count of 0 would read as an empty table).
			'live'        => LiveTables::applies( $table ),
			'virtual'     => VirtualJoin::applies( $table ),
			'row_count'   => $table->row_count(),
			'last_status' => $table->last_status(),
			// dt#18 (P02): whether this row may offer "Refresh source".
			// Computed once per row here, where the TableDef is in hand --
			// the checks (descriptor parses, retained copy exists, or the
			// PHP registration lives) are cheap at twenty rows a page.
			'refreshable' => FileRefreshService::can_refresh( $table ),
			// dt#9 saved cleaning recipes a refresh left to review. Only said
			// while an AI connection exists: without one the recipes cannot
			// run, and the link would land on a grid with no recipes panel.
			'recipes'     => $this->ai_available() ? RecipeBook::pending_count( $table ) : 0,
		);
	}

	private function ai_available(): bool {
		if ( null === $this->ai ) {
			$this->ai = Authoring::available();
		}

		return $this->ai;
	}

	/**
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'cb'          => '<input type="checkbox" />',
			'name'        => __( 'Name', '404ops-data-tables' ),
			'folder'      => __( 'Folder', '404ops-data-tables' ),
			'shortcode'   => __( 'Shortcode', '404ops-data-tables' ),
			'source_type' => __( 'Source', '404ops-data-tables' ),
			'row_count'   => __( 'Rows', '404ops-data-tables' ),
			'last_status' => __( 'Status', '404ops-data-tables' ),
		);
	}

	/**
	 * @param array<string,mixed> $item
	 * @return string Pre-escaped HTML; WP_List_Table::single_row_columns() echoes it directly.
	 */
	public function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'folder':
				$folder = (string) ( $item['folder'] ?? '' );
				if ( '' === $folder ) {
					return esc_html__( '—', '404ops-data-tables' );
				}
				// A link to the same list filtered to this folder: the
				// cheapest way to "open" a folder from any row.
				return '<a href="' . esc_url( Menu::page_url( Menu::SLUG, array( self::FOLDER_ARG => rawurlencode( Folder::filter_value( $folder ) ) ) ) ) . '">' . esc_html( $folder ) . '</a>';
			case 'shortcode':
				// The embed string, on the screen a user actually lands on,
				// for every table at once. Before this column the shortcode
				// appeared nowhere in the admin at all: readme.txt told the
				// user to embed with `[ops404_dt_table]` and then left them to
				// work out the numeric id from the editor's own URL.
				//
				// <code>, per the design language's one hard rule -- this is
				// a literal string a machine parses, which is precisely what
				// monospace is reserved for. Built through
				// Shortcode::embed_code() so the tag has one definition.
				return '<code>' . esc_html( Shortcode::embed_code( (int) ( $item['id'] ?? 0 ) ) ) . '</code>';
			case 'row_count':
				if ( ! empty( $item['live'] ) || ! empty( $item['virtual'] ) ) {
					// A live table's rows live at the source; the stored
					// count is 0 by construction and showing it would read
					// as "this table is empty". The dash is the same shape
					// the Status column uses for "never synced".
					return esc_html__( '—', '404ops-data-tables' );
				}
				return esc_html( number_format_i18n( (int) ( $item['row_count'] ?? 0 ) ) );
			case 'source_type':
				$type = (string) ( $item['source_type'] ?? '' );
				// A live query-through table is the same source_type as a
				// snapshot (db_mysql) but a different fact; the label says
				// which. There is no Refresh action for a live source and
				// never was a row here to refresh: `FileRefreshService::
				// can_refresh()` answers false for db_mysql, so no link is
				// drawn -- the data IS current.
				if ( ! empty( $item['live'] ) ) {
					return esc_html__( 'MySQL database (live)', '404ops-data-tables' );
				}
				if ( ! empty( $item['virtual'] ) ) {
					return esc_html__( 'Virtual join (computed when viewed)', '404ops-data-tables' );
				}
				// Sources::labels() rather than a local map: this column
				// silently rendered 'tablepress' as "Tablepress" because the
				// old three-entry map predated that source type and the
				// ucfirst() fallback quietly covered for it. One vocabulary,
				// one place to add to.
				$label = esc_html( Sources::labels()[ $type ] ?? ucfirst( $type ) );
				if ( Sources::JOIN === $type ) {
					$label .= self::join_badge( (string) ( $item['join_state'] ?? '' ) );
				}
				if ( Sources::SITE_QUERY === $type && QueryGuard::STATE_OK !== ( $item['query_state'] ?? QueryGuard::STATE_OK ) ) {
					$label .= ' <span class="o4dt-join-badge o4dt-join-dark" data-testid="csv-tables-site-query-dark">' . esc_html__( 'Unavailable to visitors', '404ops-data-tables' ) . '</span>';
				}
				return $label;
			case 'last_status':
				$status = (string) ( $item['last_status'] ?? '' );

				// An em dash for a table that has NEVER synced, which is not
				// the same as one whose last run did not finish -- so the
				// empty check stays here rather than folding into
				// status_label()'s default, which means the latter.
				$label = '' === $status
					? esc_html__( '—', '404ops-data-tables' )
					: esc_html( SyncLogRepository::status_label( $status ) );

				// A refresh added or changed rows since the table's AI
				// cleaning recipes last ran. A pointer to the recipes list,
				// never an action: nothing re-applies by itself.
				$recipes = (int) ( $item['recipes'] ?? 0 );
				if ( $recipes > 0 ) {
					$label .= sprintf(
						'<br /><a href="%s" data-testid="csv-tables-ai-recipes-review-%d">%s</a>',
						esc_url(
							Menu::page_url(
								Menu::SLUG_EDIT,
								array(
									'table'      => (int) ( $item['id'] ?? 0 ),
									'ai_recipes' => 1,
								)
							)
						),
						(int) ( $item['id'] ?? 0 ),
						esc_html(
							sprintf(
								/* translators: %d: number of saved AI cleaning recipes waiting for review. */
								_n( '%d recipe to review after refresh', '%d recipes to review after refresh', $recipes, '404ops-data-tables' ),
								$recipes
							)
						)
					);
				}

				return $label;
			default:
				return '';
		}
	}

	/**
	 * The primary column: the table's name, linked to its editor, plus the
	 * signed row actions. WP_List_Table::single_row_columns() echoes this
	 * return value directly, so everything in it must already be escaped.
	 *
	 * @param array<string,mixed> $item
	 */
	protected function column_name( $item ): string {
		$id  = (int) ( $item['id'] ?? 0 );
		$out = '<strong><a href="' . esc_url( Menu::page_url( Menu::SLUG_EDIT, array( 'table' => $id ) ) ) . '" data-testid="csv-tables-edit-' . (int) $id . '">' . esc_html( (string) ( $item['name'] ?? '' ) ) . '</a></strong>';

		return $out . $this->row_actions( $this->row_action_links( $id, (string) ( $item['source_type'] ?? '' ), ! empty( $item['refreshable'] ), ! empty( $item['virtual'] ) ) );
	}

	/**
	 * @return array<string,string> Pre-escaped HTML fragments -- row_actions()
	 *                               (WP_List_Table) echoes each one verbatim.
	 */
	private function row_action_links( int $id, string $source_type = '', bool $refreshable = false, bool $virtual = false ): array {
		$base = Menu::page_url( Menu::SLUG );

		$actions = array();

		// dt#18 (P02). Offered only where it can work, exactly like the sync
		// link below: `can_refresh()` re-reads the stored source descriptor
		// AND stats the retained copy, so a pre-retention CSV table or a
		// deleted store file renders no link rather than a button whose only
		// possible outcome is the failure notice.
		if ( $refreshable ) {
			$actions['refresh'] = sprintf(
				'<a href="%s" data-testid="csv-tables-refresh-%d">%s</a>',
				esc_url( Nonce::url( $base, 'refresh', $id ) ),
				$id,
				esc_html__( 'Refresh source', '404ops-data-tables' )
			);
		}

		// "Rebuild join" (dt#19 P03 join slice): only a join table has inputs to
		// re-join. Manual; a failure keeps the previous result.
		// A VIRTUAL join (since 3.28.0) stores no rows: nothing to rebuild.
		if ( Sources::JOIN === $source_type && ! $virtual ) {
			$actions['rebuild_join'] = sprintf(
				'<a href="%s" data-testid="csv-tables-rebuild-join-%d">%s</a>',
				esc_url( Nonce::url( $base, 'rebuild_join', $id ) ),
				$id,
				esc_html__( 'Rebuild join', '404ops-data-tables' )
			);
		}

		// Offered only where it can work. A "Sync now" on a table imported
		// from an uploaded file has nothing to fetch -- the upload was read
		// once and dropped -- so the link would exist purely to report that
		// it cannot do anything.
		if ( in_array( $source_type, SyncRunner::syncable_source_types(), true ) ) {
			$actions['sync'] = sprintf(
				'<a href="%s" data-testid="csv-tables-sync-%d">%s</a>',
				esc_url( Nonce::url( $base, 'sync', $id ) ),
				$id,
				esc_html__( 'Sync now', '404ops-data-tables' )
			);
		}

		foreach ( array(
			'pdf' => __( 'Export PDF', '404ops-data-tables' ),
			'docx' => __( 'Export Word', '404ops-data-tables' ),
			'json' => __( 'Export JSON', '404ops-data-tables' ),
			'typed-xlsx' => __( 'Export typed Excel', '404ops-data-tables' ),
		) as $format => $label ) {
			$actions[ 'export_' . $format ] = sprintf( '<a href="%s">%s</a>', esc_url( Nonce::url( $base, 'export', $id, array( 'format' => $format ) ) ), esc_html( $label ) );
		}

		return $actions + array(
			'duplicate'   => sprintf(
				'<a href="%s" data-testid="csv-tables-duplicate-%d">%s</a>',
				esc_url( Nonce::url( $base, 'duplicate', $id ) ),
				$id,
				esc_html__( 'Duplicate', '404ops-data-tables' )
			),
			'export_csv'  => sprintf(
				'<a href="%s" data-testid="csv-tables-export-csv-%d">%s</a>',
				esc_url( Nonce::url( $base, 'export', $id, array( 'format' => 'csv' ) ) ),
				$id,
				esc_html__( 'Export CSV', '404ops-data-tables' )
			),
			'export_xlsx' => sprintf(
				'<a href="%s" data-testid="csv-tables-export-xlsx-%d">%s</a>',
				esc_url( Nonce::url( $base, 'export', $id, array( 'format' => 'xlsx' ) ) ),
				$id,
				esc_html__( 'Export XLSX', '404ops-data-tables' )
			),
			// Points at the READ-ONLY confirmation view, not at the delete
			// itself. It used to link straight to `action=delete` and hang a
			// `window.confirm()` off an inline onclick, which is wrong twice
			// over.
			//
			// The visible half: a native confirm() is the browser's dialog,
			// not the product's, it cannot say WHICH table is about to go or
			// how many rows go with it, and a browser that has suppressed
			// dialogs for the tab (the "prevent this page from creating more
			// dialogs" checkbox) removes the guard silently -- the click then
			// deletes with no prompt at all, and the page cannot detect that
			// it happened.
			//
			// The half that matters more: `onclick` is the ONLY thing that
			// stood between a plain `<a href>` and permanent deletion. Anything
			// that follows a link without running its handler -- a prefetcher,
			// a link scanner, "open all in tabs", a browser extension warming
			// the page -- reached a fully nonce-signed destructive URL. The
			// nonce is doing its job there; it proves the request came from
			// this admin's session, which a prefetch of a link on the page
			// they are looking at genuinely did. Linking to a confirmation
			// view instead means the only signed URL the list hands out is one
			// that reads.
			'delete'      => sprintf(
				'<a href="%s" class="submitdelete" data-testid="csv-tables-delete-%d">%s</a>',
				esc_url( Nonce::url( $base, 'confirm_delete', $id ) ),
				$id,
				esc_html__( 'Delete', '404ops-data-tables' )
			),
		);
	}

	/**
	 * The badge after a join's source label. Text, not colour alone: a
	 * screen reader and a printout say "Stale" / "Unavailable" too.
	 */
	private static function join_badge( string $state ): string {
		if ( JoinGuard::STATE_STALE === $state ) {
			return ' <span class="o4dt-join-badge o4dt-join-stale" data-testid="csv-tables-join-stale">' . esc_html__( 'Stale', '404ops-data-tables' ) . '</span>';
		}
		if ( JoinGuard::STATE_DARK === $state || JoinGuard::STATE_BROKEN === $state ) {
			return ' <span class="o4dt-join-badge o4dt-join-dark" data-testid="csv-tables-join-dark">' . esc_html__( 'Unavailable to visitors', '404ops-data-tables' ) . '</span>';
		}

		return '';
	}

	/**
	 * The selection checkbox. Named `table_ids[]`, never `table[]`:
	 * `TableActions::handle()` reads `table` with absint(), and absint() of
	 * a non-empty array is 1 -- a row action against table 1.
	 *
	 * @param array<string,mixed> $item
	 */
	protected function column_cb( $item ): string {
		$id = (int) ( $item['id'] ?? 0 );

		return sprintf(
			'<label class="screen-reader-text" for="ops404-dt-select-%1$d">%2$s</label><input type="checkbox" id="ops404-dt-select-%1$d" name="%3$s[]" value="%1$d" data-testid="csv-tables-select-%1$d" />',
			$id,
			esc_html(
				sprintf(
					/* translators: %s: table name. */
					__( 'Select %s', '404ops-data-tables' ),
					(string) ( $item['name'] ?? '' )
				)
			),
			esc_attr( self::IDS_FIELD )
		);
	}

	/**
	 * @return array<string,string>
	 */
	protected function get_bulk_actions() {
		return array( self::BULK_MOVE => __( 'Move to folder', '404ops-data-tables' ) );
	}

	/**
	 * The folder filter and the bulk move's target field, above the list
	 * only. Both live inside the screen's one GET form, so the filter rides
	 * along on search and paging (WP_List_Table builds its pagination links
	 * from the current URL) and a bulk move returns to the same view.
	 *
	 * @param string $which 'top' or 'bottom'.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		$current = self::current_folder();
		$named   = Folder::sorted( $this->folder_counts );
		$total   = array_sum( $this->folder_counts );

		echo '<div class="alignleft actions" data-testid="csv-tables-folder-tools">';

		echo '<label for="ops404-dt-move-folder">' . esc_html__( 'Move to folder:', '404ops-data-tables' ) . '</label> ';
		printf(
			'<input type="text" id="ops404-dt-move-folder" name="%1$s" list="ops404-dt-folder-list" maxlength="%2$d" class="ops404-dt-move-folder" aria-describedby="ops404-dt-move-folder-help" data-testid="csv-tables-move-folder" /> ',
			esc_attr( self::MOVE_FIELD ),
			(int) Folder::MAX_CHARS
		);
		echo '<span id="ops404-dt-move-folder-help" class="screen-reader-text">' . esc_html__( 'Choose Move to folder in the bulk actions, then Apply. Leave the folder empty to move the selected tables to Unfiled.', '404ops-data-tables' ) . '</span>';
		self::folder_datalist( array_keys( $named ) );

		echo '<label for="ops404-dt-folder-filter" class="screen-reader-text">' . esc_html__( 'Filter by folder', '404ops-data-tables' ) . '</label>';
		echo '<select id="ops404-dt-folder-filter" name="' . esc_attr( self::FOLDER_ARG ) . '" data-testid="csv-tables-folder-filter">';
		printf(
			'<option value=""%s>%s</option>',
			selected( null === $current, true, false ),
			esc_html(
				sprintf(
					/* translators: %s: number of tables, already formatted for the site's locale. */
					__( 'All folders (%s)', '404ops-data-tables' ),
					number_format_i18n( $total )
				)
			)
		);
		printf(
			'<option value="%s"%s>%s</option>',
			esc_attr( Folder::FILTER_UNFILED ),
			selected( '' === $current, true, false ),
			esc_html(
				sprintf(
					/* translators: %s: number of tables, already formatted for the site's locale. */
					__( 'Unfiled (%s)', '404ops-data-tables' ),
					number_format_i18n( (int) ( $this->folder_counts[''] ?? 0 ) )
				)
			)
		);
		foreach ( $named as $label => $count ) {
			$label = (string) $label;
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( Folder::filter_value( $label ) ),
				selected( $current, $label, false ),
				esc_html( sprintf( '%s (%s)', $label, number_format_i18n( $count ) ) )
			);
		}
		echo '</select> ';
		submit_button( __( 'Filter', '404ops-data-tables' ), '', 'filter_action', false, array( 'data-testid' => 'csv-tables-folder-filter-submit' ) );

		echo '</div>';
	}

	/**
	 * The folder filter on this request: NULL = every table, '' = Unfiled,
	 * else a folder label (Table\Folder::parse_filter()).
	 */
	public static function current_folder(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view filter on a GET list screen; nothing is mutated by reading it.
		$raw = isset( $_REQUEST[ self::FOLDER_ARG ] ) && is_string( $_REQUEST[ self::FOLDER_ARG ] ) ? sanitize_text_field( wp_unslash( $_REQUEST[ self::FOLDER_ARG ] ) ) : '';

		return Folder::parse_filter( $raw );
	}

	/**
	 * The existing folders as suggestions for a folder text field. One id,
	 * shared by the editor's field and the bulk move's: only one of them is
	 * ever on a page.
	 *
	 * @param array<int|string,int|string> $labels
	 */
	public static function folder_datalist( array $labels ): void {
		echo '<datalist id="ops404-dt-folder-list">';
		foreach ( $labels as $label ) {
			echo '<option value="' . esc_attr( (string) $label ) . '"></option>';
		}
		echo '</datalist>';
	}

	public function no_items(): void {
		esc_html_e( 'No tables yet.', '404ops-data-tables' );
	}
}
