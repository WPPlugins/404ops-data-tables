<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Ajax\DetailPreviewController;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Frontend\ChildTables;
use Ops404DataTables\Frontend\DetailDestinations;
use Ops404DataTables\Frontend\DetailTemplate;
use Ops404DataTables\Frontend\DetailTitle;
use Ops404DataTables\Frontend\FilterGrammar;
use Ops404DataTables\Frontend\ManagedView;
use Ops404DataTables\Support\Settings;
use Ops404DataTables\Table\FixedLayout;
use Ops404DataTables\Table\PageLength;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Display settings. Each control maps to a `data-*` attribute
 * `Frontend\Renderer::wrapper_attributes()` emits and `assets/js/table.js`
 * reads (both Task 8/9, not yet built as of this task) -- that pairing is the
 * consumer that will keep every one of these live. `date_order` is the one
 * control with a consumer that already exists today: `TableDef::caster()`.
 * See this task's report for the full control-consumer map.
 *
 * @since 0.1.0
 */
final class DisplayTab {

	public const PRESETS = array( 'clean', 'minimal', 'striped', 'bordered', 'compact', 'contrast' );

	private TableRepository $tables;

	public function __construct( TableRepository $tables ) {
		$this->tables = $tables;
	}

	public function render( TableDef $table ): void {
		$s = $table->settings();

		echo '<table class="form-table" data-testid="csv-tables-display">';

		echo '<tr><th scope="row">' . esc_html__( 'Style preset', '404ops-data-tables' ) . '</th><td><select name="settings[preset]">';
		foreach ( self::PRESETS as $preset ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $preset ), selected( $preset, $s['preset'], false ), esc_html( ucfirst( $preset ) ) );
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Accent colour', '404ops-data-tables' ) . '</th><td>';
		echo '<input type="color" name="settings[accent]" value="' . esc_attr( '' === $s['accent'] ? '#2563eb' : $s['accent'] ) . '" />';
		echo '<p class="description">' . esc_html__( 'Leave unchanged to inherit your theme.', '404ops-data-tables' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Rows per page', '404ops-data-tables' ) . '</th><td><select name="settings[page_size]">';
		// The opening size (dt#29): the standard sizes plus the table's own
		// custom and current sizes, so an imported or custom opening size
		// survives a re-save instead of snapping to the first option.
		foreach ( PageLength::opening_options( (int) $s['page_size'], $s[ PageLength::SIZES_SETTING ] ?? array() ) as $size ) {
			printf(
				'<option value="%d"%s>%s</option>',
				absint( $size ),
				selected( $size, (int) $s['page_size'], false ),
				0 === $size ? esc_html__( 'Show all', '404ops-data-tables' ) : esc_html( (string) $size )
			);
		}
		echo '</select>';
		echo '<p><label><input type="checkbox" name="settings[public_server_paging]" value="1"' . checked( true === ( $s['public_server_paging'] ?? false ), true, false ) . ' /> ';
		echo esc_html__( 'Enable public server-side paging', '404ops-data-tables' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'Anyone with the table endpoint can read its public rows and linked detail data, even if the page containing the table is private. After saving, select Prepare table in Query preview. Rebuild there when the table changes.', '404ops-data-tables' ) . '</p>';
		// The visitor rows-per-page chooser (dt#3): one switch, and the
		// sizes it offers (dt#29) -- a closed int list (Table\PageLength);
		// the size chosen above stays the start and is always offered.
		echo '<p><label><input type="checkbox" name="settings[' . esc_attr( PageLength::SETTING ) . ']" value="1"' . checked( PageLength::enabled( $s[ PageLength::SETTING ] ?? null ), true, false ) . ' /> ';
		echo esc_html__( 'Let visitors change the rows per page', '404ops-data-tables' ) . '</label></p>';
		$this->page_length_sizes( $s[ PageLength::SIZES_SETTING ] ?? array() );
		echo '<p class="description">' . esc_html__( 'Adds a “Rows per page” menu above the table offering the sizes ticked here. The table still starts at the size chosen above, which is always offered. A table paged by the server never offers All or more than 100 rows. The menu appears only when the table has more rows than the smallest choice, and a visitor’s choice is remembered in their own browser.', '404ops-data-tables' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Global search', '404ops-data-tables' ) . '</th><td>';
		echo '<label><input type="checkbox" name="settings[global_search]" value="1"' . checked( (bool) $s['global_search'], true, false ) . ' /> ';
		echo esc_html__( 'Show a search box above the table', '404ops-data-tables' ) . '</label></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Fuzzy search', '404ops-data-tables' ) . '</th><td>';
		echo '<label><input type="checkbox" name="settings[fuzzy_search]" value="1"' . checked( ! empty( $s['fuzzy_search'] ), true, false ) . ' /> ';
		echo esc_html__( 'Tolerate typos in the search box', '404ops-data-tables' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'When a search term has no exact match, rows containing it with small gaps or missing letters still match. Needs the global search box turned on.', '404ops-data-tables' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Filter builder', '404ops-data-tables' ) . '</th><td>';
		echo '<label><input type="checkbox" name="settings[filter_builder]" value="1"' . checked( ! empty( $s['filter_builder'] ), true, false ) . ' /> ';
		echo esc_html__( 'Let visitors combine column filters', '404ops-data-tables' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Adds a toggleable panel above the table where visitors build conditions and combine them with ALL or ANY.', '404ops-data-tables' ) . '</p></td></tr>';

		$this->preset_editor( $table, is_array( $s['filter_presets'] ?? null ) ? $s['filter_presets'] : array() );

		$this->saved_views_editor( $table );
		$this->private_views_toggle( $table );

		$this->editing_section( $table, $s );

		$this->child_link_section( $table );

		echo '<tr><th scope="row">' . esc_html__( 'Visitor export buttons', '404ops-data-tables' ) . '</th><td>';
		foreach ( array(
			'csv'   => __( 'CSV', '404ops-data-tables' ),
			'copy'  => __( 'Copy', '404ops-data-tables' ),
			'print' => __( 'Print', '404ops-data-tables' ),
		) as $key => $label ) {
			echo '<label><input type="checkbox" name="settings[exports][' . esc_attr( $key ) . ']" value="1"' . checked( ! empty( $s['exports'][ $key ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label> ';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Responsive mode', '404ops-data-tables' ) . '</th><td>';
		foreach ( array(
			'scroll'   => __( 'Horizontal scroll', '404ops-data-tables' ),
			'collapse' => __( 'Collapse to rows', '404ops-data-tables' ),
			'priority' => __( 'Priority columns', '404ops-data-tables' ),
		) as $mode => $label ) {
			echo '<label><input type="radio" name="settings[responsive]" value="' . esc_attr( $mode ) . '"' . checked( $mode, $s['responsive'], false ) . ' /> ' . esc_html( $label ) . '</label><br />';
		}
		echo '</td></tr>';

		$this->fixed_layout_section( $table );

		echo '<tr><th scope="row">' . esc_html__( 'Group rows by', '404ops-data-tables' ) . '</th><td><select name="settings[group_by]">';
		echo '<option value="">' . esc_html__( 'None', '404ops-data-tables' ) . '</option>';
		foreach ( $table->columns() as $col ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $col->key() ), selected( $col->key(), $s['group_by'], false ), esc_html( $col->label() ) );
		}
		echo '</select></td></tr>';

		$this->structure_section( $table, $s );

		echo '<tr><th scope="row">' . esc_html__( 'Date order', '404ops-data-tables' ) . '</th><td><select name="settings[date_order]">';
		foreach ( array(
			'mdy' => __( 'Month/Day/Year (US)', '404ops-data-tables' ),
			'dmy' => __( 'Day/Month/Year', '404ops-data-tables' ),
			'ymd' => __( 'Year-Month-Day (ISO)', '404ops-data-tables' ),
		) as $order => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $order ), selected( $order, $s['date_order'], false ), esc_html( $label ) );
		}
		echo '</select><p class="description">' . esc_html__( 'How ambiguous dates like 3/4/24 are read.', '404ops-data-tables' ) . '</p></td></tr>';

		echo '</table>';
	}

	/**
	 * The visitor menu's sizes (dt#29): one checkbox per standard size and a
	 * short text field for custom ones, inside a fieldset whose legend names
	 * the group. Rendered checked from the table's CURRENT menu (the
	 * standard sizes when none were chosen), and the custom field shows the
	 * custom sizes that were kept -- so after a save the admin sees exactly
	 * what the closed sanitizer stored, out-of-bounds numbers included (they
	 * are simply absent). No name here can carry markup: the field is
	 * parsed for digits only (`Table\PageLength::sanitize_post_sizes()`).
	 *
	 * @param mixed $stored The stored `page_length_sizes` value.
	 */
	private function page_length_sizes( $stored ): void {
		$menu = PageLength::menu( $stored );
		$name = 'settings[' . PageLength::SIZES_SETTING . ']';

		echo '<fieldset class="ops404-dt-page-length-sizes" data-testid="csv-tables-page-length-sizes"><legend>' . esc_html__( 'Sizes visitors can choose', '404ops-data-tables' ) . '</legend>';
		foreach ( PageLength::SIZES as $size ) {
			printf(
				'<label><input type="checkbox" name="%1$s[standard][]" value="%2$d"%3$s /> %4$s</label> ',
				esc_attr( $name ),
				absint( $size ),
				checked( in_array( $size, $menu, true ), true, false ),
				0 === $size ? esc_html__( 'All', '404ops-data-tables' ) : esc_html( (string) $size )
			);
		}
		printf(
			'<br /><label>%1$s <input type="text" class="small-text" name="%2$s[custom]" value="%3$s" maxlength="%4$d" inputmode="numeric" placeholder="%5$s" /></label>',
			esc_html__( 'Other sizes', '404ops-data-tables' ),
			esc_attr( $name ),
			esc_attr( implode( ', ', PageLength::custom( $stored ) ) ),
			absint( PageLength::MAX_CUSTOM_CHARS ),
			esc_attr__( 'e.g. 15, 30', '404ops-data-tables' )
		);
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: largest size, 2: most sizes offered. */
				__( 'Whole numbers from 1 to %1$d, separated by commas; at most %2$d sizes in all. Anything else is ignored. With nothing ticked or typed, the standard sizes are offered.', '404ops-data-tables' ),
				PageLength::MAX_SIZE,
				PageLength::MAX_CHOICES
			)
		) . '</p></fieldset>';
	}

	/**
	 * The fixed header / fixed columns controls (dt#21 / P10): keep the
	 * header row in view while the body scrolls, and pin up to three leading
	 * columns while the table scrolls sideways. Three controls, one stored
	 * key (`Table\FixedLayout`), every one with a visible label so its
	 * accessible name is its text, and a plain-language note on what the
	 * feature does and does not do -- the header sticks to the table's own
	 * scroll box (a CSS fact: a sticky header inside a scrolling box cannot
	 * also stick to the page), and there is no cloned second header, so
	 * screen readers and keyboards see exactly one.
	 */
	private function fixed_layout_section( TableDef $table ): void {
		$layout = $table->fixed_layout();

		echo '<tr><th scope="row">' . esc_html__( 'Fixed header and columns', '404ops-data-tables' ) . '</th><td>';
		echo '<p><label><input type="checkbox" name="settings[fixed_layout][header]" value="1"' . checked( $layout->header(), true, false ) . ' /> ';
		echo esc_html__( 'Keep the header row in view while the table scrolls', '404ops-data-tables' ) . '</label></p>';

		echo '<p><label>' . esc_html__( 'Pinned left columns', '404ops-data-tables' ) . ' <select name="settings[fixed_layout][cols]">';
		for ( $count = 0; $count <= FixedLayout::MAX_COLS; $count++ ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				absint( $count ),
				selected( $count, $layout->cols(), false ),
				0 === $count ? esc_html__( 'None', '404ops-data-tables' ) : esc_html( (string) $count )
			);
		}
		echo '</select></label></p>';

		echo '<p><label>' . esc_html__( 'Scroll box height (pixels)', '404ops-data-tables' ) . ' ';
		printf(
			'<input type="number" name="settings[fixed_layout][max_height]" value="%1$d" min="%2$d" max="%3$d" step="10" class="small-text" />',
			absint( $layout->max_height() ),
			absint( FixedLayout::MIN_HEIGHT ),
			absint( FixedLayout::MAX_HEIGHT )
		);
		echo '</label></p>';

		echo '<p class="description">' . esc_html__( 'The fixed header sticks to the table’s own scroll box, so the table scrolls inside the height above. Visitors can scroll the box with the keyboard. Pinned columns are the first visible columns, and at least one column always stays free to scroll. On narrow screens in Collapse mode the table stacks and nothing is pinned.', '404ops-data-tables' ) . '</p>';

		$this->fixed_layout_more( $layout );
		echo '</td></tr>';
	}

	/**
	 * dt#29's controls on the same key: the page-level header (with its
	 * offset for a theme's own sticky header), the end-edge pins, and the
	 * pinned footer -- each with a visible label, and a note on how they
	 * combine.
	 */
	private function fixed_layout_more( FixedLayout $layout ): void {
		echo '<p><label><input type="checkbox" name="settings[fixed_layout][page_header]" value="1"' . checked( $layout->page_header(), true, false ) . ' /> ';
		echo esc_html__( 'Keep the header row in view while the page scrolls (instead of the scroll box)', '404ops-data-tables' ) . '</label></p>';

		echo '<p><label>' . esc_html__( 'Space to leave above it for a sticky site header (pixels)', '404ops-data-tables' ) . ' ';
		printf(
			'<input type="number" name="settings[fixed_layout][page_offset]" value="%1$d" min="0" max="%2$d" step="1" class="small-text" />',
			absint( $layout->page_offset() ),
			absint( FixedLayout::MAX_PAGE_OFFSET )
		);
		echo '</label></p>';

		echo '<p><label>' . esc_html__( 'Pinned right columns', '404ops-data-tables' ) . ' <select name="settings[fixed_layout][end_cols]">';
		for ( $count = 0; $count <= FixedLayout::MAX_END_COLS; $count++ ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				absint( $count ),
				selected( $count, $layout->end_cols(), false ),
				0 === $count ? esc_html__( 'None', '404ops-data-tables' ) : esc_html( (string) $count )
			);
		}
		echo '</select></label></p>';

		echo '<p><label><input type="checkbox" name="settings[fixed_layout][footer]" value="1"' . checked( $layout->footer(), true, false ) . ' /> ';
		echo esc_html__( 'Keep the footer row (label and sums) in view', '404ops-data-tables' ) . '</label></p>';

		echo '<p class="description">' . esc_html__( 'The page-level header sticks below the WordPress toolbar plus the space above; it is used only when the scroll box header is off. Pinned right columns are the last visible columns (on the left in right-to-left languages). The footer row sticks to the bottom of the scroll box, or of the window when the scroll box header is off; it needs a footer label or sums (Footer row, below).', '404ops-data-tables' ) . '</p>';
	}

	/**
	 * The front-end editing configuration (dt#5 foundation): the per-table
	 * switch, the writable-column whitelist, the ownership column, and the
	 * roles that may edit any row.
	 *
	 * Everything here is SETTINGS ONLY -- this slice deliberately renders no
	 * visitor-facing editing UI (the P01-surface slices build that on top of
	 * the authorization model these settings feed). The four controls are
	 * the entire admin surface of the model:
	 *
	 * - `edit_enabled` (default off) is the gate the write route enforces
	 *   before it parses anything.
	 * - `edit_columns` is the WRITABLE whitelist, distinct from READABLE
	 *   (readable follows column visibility; a writable-but-hidden column
	 *   is a legal, deliberate choice -- a status flag, say).
	 * - `edit_own_column` designates the OWNERSHIP column: never writable
	 *   through any public payload, stamped by the server from the actor's
	 *   verified identity. The menu offers every column (a hidden user-id
	 *   or email column is the natural choice); the save handler drops it
	 *   from the writable whitelist so the two settings cannot disagree.
	 * - `edit_roles` (dt#17 completion / P06 !101) names the EDITOR roles:
	 *   members of these roles may write ANY row; everyone else needs to
	 *   OWN the row they touch (an email ownership cell proved through the
	 *   front-end email-verification flow, or a matching user id). Default
	 *   pinned in Settings::table_defaults(): administrator.
	 *
	 * @param TableDef              $table    The table being edited.
	 * @param array<string,mixed>   $s        The table's settings.
	 */
	private function editing_section( TableDef $table, array $s ): void {
		$own = \Ops404DataTables\Edit\EditPolicy::ownership_column_key( $table );

		echo '<tr><th scope="row">' . esc_html__( 'Front-end editing', '404ops-data-tables' ) . '</th><td>';
		echo '<label><input type="checkbox" name="settings[edit_enabled]" value="1"' . checked( ! empty( $s['edit_enabled'] ), true, false ) . ' /> ';
		echo esc_html__( 'Let visitors edit rows through the write API', '404ops-data-tables' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off by default. When on, signed-in visitors can edit only the columns ticked below, and only rows they own — unless their role is allowed to edit every row.', '404ops-data-tables' ) . '</p>';

		$editable = is_array( $s['edit_columns'] ?? null ) ? $s['edit_columns'] : array();
		echo '<p><strong>' . esc_html__( 'Columns visitors may edit', '404ops-data-tables' ) . '</strong></p>';
		if ( 0 === $table->columns()->count() ) {
			echo '<p class="description">' . esc_html__( 'This table has no columns yet.', '404ops-data-tables' ) . '</p>';
		} else {
			foreach ( $table->columns() as $col ) {
				printf(
					'<label><input type="checkbox" name="settings[edit_columns][%1$s]" value="1"%2$s /> %3$s</label> ',
					esc_attr( $col->key() ),
					checked( in_array( $col->key(), $editable, true ) && $col->key() !== $own, true, false ),
					esc_html( $col->label() . ( $col->is_visible() ? '' : ' (' . __( 'hidden', '404ops-data-tables' ) . ')' ) )
				);
			}
		}

		echo '<p><label><strong>' . esc_html__( 'Ownership column', '404ops-data-tables' ) . '</strong> <select name="settings[edit_own_column]">';
		printf( '<option value=""%s>%s</option>', selected( '', $own, false ), esc_html__( 'None (only allowed roles can edit)', '404ops-data-tables' ) );
		foreach ( $table->columns() as $col ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $col->key() ), selected( $col->key(), $own, false ), esc_html( $col->label() . ( $col->is_visible() ? '' : ' (' . __( 'hidden', '404ops-data-tables' ) . ')' ) ) );
		}
		echo '</select></label></p>';
		echo '<p class="description">' . esc_html__( 'A column holding the row owner’s user ID or email address. Visitors can edit only rows whose owner matches them, and this column is never editable through the write API — the server fills it in when they add a row.', '404ops-data-tables' ) . '</p>';

		// dt#17 completion (P06 !101): the edit_roles multi-select. Roles
		// named here may edit ANY row; a visitor with a verified email edits
		// only the rows whose ownership cell matches them. Default pinned in
		// Settings::table_defaults(): administrator. Checkboxes, not a
		// <select multiple>: the save handler's "an absent role array falls
		// back to the pinned default" rule reads identically either way, and
		// checkboxes state every current answer in the markup itself.
		$allowed_roles = is_array( $s['edit_roles'] ?? null ) ? array_map( 'strval', $s['edit_roles'] ) : array();
		echo '<p><strong>' . esc_html__( 'Roles that may edit any row', '404ops-data-tables' ) . '</strong></p>';
		echo '<p data-testid="csv-tables-edit-roles">';
		foreach ( self::role_options() as $role_key => $role_label ) {
			printf(
				'<label><input type="checkbox" name="settings[edit_roles][%1$s]" value="1"%2$s /> %3$s</label> ',
				esc_attr( $role_key ),
				checked( in_array( $role_key, $allowed_roles, true ), true, false ),
				esc_html( $role_label )
			);
		}
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Users whose role is ticked here may create, edit and delete ANY row of this table from its public pages, subject to the editable columns above. Visitors without those roles can edit only the rows they own — a row whose ownership column holds their verified email address (they can prove that address on the table’s email-verification form). Leave at least one role ticked.', '404ops-data-tables' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * The parent-child link (dt#8 / P08): which OTHER table's rows render
	 * inside this table's row detail drawer, and the column pair whose
	 * VALUES join them.
	 *
	 * Three fields, saved as one `child_link` triple the save handler
	 * validates against the real columns of BOTH tables: the child table,
	 * this table's key column, and the child table's match column. The
	 * child-column menu is grouped per candidate table (optgroups), so an
	 * admin can pick a valid pair without JavaScript deciding what the
	 * second menu may contain; a submission whose pair does not validate
	 * against the chosen child is refused wholesale (stored as no link),
	 * the same atomic rule every other menu on this tab applies.
	 *
	 * A link that was valid when it saved can break LATER -- the child
	 * table deleted, a named column removed from either side, the child
	 * published under Pro's separately-managed view. The stored triple is
	 * kept (it is the admin's repair context, not garbage), the front end
	 * degrades to rendering no section at all, and THIS screen names the
	 * breakage on both sides -- parent by name, child by name, or by id
	 * when the child row itself is gone.
	 *
	 * @param TableDef $table The table being edited.
	 */
	private function child_link_section( TableDef $table ): void {
		$stored = ChildTables::setting( $table );

		echo '<tr><th scope="row">' . esc_html__( 'Linked child table', '404ops-data-tables' ) . '</th><td data-testid="csv-tables-child-link">';
		echo '<p class="description">' . esc_html__( 'Show rows from another table inside this table’s row detail drawer: choose the child table and the column pair whose values match. A child row appears under every parent whose key cell equals that row’s match cell. Rows still obey the child table’s own visibility settings.', '404ops-data-tables' ) . '</p>';

		$this->child_link_warning( $table, $stored );

		$candidates = array();
		foreach ( $this->tables->all( TableRepository::MAX_LIMIT ) as $candidate ) {
			// The parent is never its own child, and a separately managed
			// (published or private-source) table is refused at save as
			// well: offering it here would only end in a refused triple.
			if ( $candidate->id() === $table->id() || ManagedView::applies( $candidate ) ) {
				continue;
			}
			$candidates[ $candidate->id() ] = $candidate;
		}

		echo '<p><label><strong>' . esc_html__( 'Child table', '404ops-data-tables' ) . '</strong> ';
		echo '<select name="settings[child_link][table]" data-testid="csv-tables-child-link-table">';
		printf( '<option value="0"%s>%s</option>', selected( 0, $stored['table'], false ), esc_html__( 'None', '404ops-data-tables' ) );
		foreach ( $candidates as $candidate ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', esc_attr( (string) $candidate->id() ), selected( $candidate->id(), $stored['table'], false ), esc_html( $candidate->name() ) );
		}
		echo '</select></label></p>';

		echo '<p><label><strong>' . esc_html__( 'This table’s key column', '404ops-data-tables' ) . '</strong> ';
		echo '<select name="settings[child_link][parent_column]" data-testid="csv-tables-child-link-parent">';
		echo '<option value=""></option>';
		foreach ( $table->columns() as $col ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $col->key() ), selected( $col->key(), $stored['parent_column'], false ), esc_html( $col->label() ) );
		}
		echo '</select></label></p>';

		// Grouped by candidate table: the value is a column KEY, and the
		// save handler re-validates it against the CHOSEN child's real
		// columns, so a group's menu is authoritative only together with
		// that group's table in the select above.
		echo '<p><label><strong>' . esc_html__( 'Child match column', '404ops-data-tables' ) . '</strong> ';
		echo '<select name="settings[child_link][child_column]" data-testid="csv-tables-child-link-child">';
		echo '<option value=""></option>';
		foreach ( $candidates as $candidate ) {
			if ( 0 === $candidate->columns()->count() ) {
				continue;
			}
			printf( '<optgroup label="%s">', esc_attr( $candidate->name() ) );
			foreach ( $candidate->columns() as $col ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $col->key() ), selected( $col->key(), $stored['child_column'], false ), esc_html( $col->label() ) );
			}
			echo '</optgroup>';
		}
		echo '</select></label></p>';
		echo '<p class="description">' . esc_html__( 'A link that no longer matches — a deleted child table, a removed column — renders nothing on your site; this screen says so above.', '404ops-data-tables' ) . '</p>';

		$this->child_detail_section( $table );

		echo '</td></tr>';
	}

	/**
	 * The detail destination, heading template and trigger controls (dt#8
	 * remainder / P08) -- the rest of the row-detail story, saved under the
	 * ONE `child_detail` key beside the `child_link` triple above:
	 *
	 * - WHERE the detail opens: inline expansion (today's behaviour, the
	 *   default), a modal dialog (the same content in an accessible
	 *   overlay), or both -- inline plus an "Open the full view" link to
	 *   the dedicated `?ops404_dt_detail={table}:{row}` page render
	 *   (Frontend\DetailPageController). The page render exists only for
	 *   the `both` choice; every other destination answers it 404.
	 * - WHAT the detail is titled: a one-line {placeholder} template whose
	 *   placeholders name this table's VISIBLE columns and whose substituted
	 *   VALUES are escaped at render -- escape-only, no HTML-in-template
	 *   (this estate's security posture). The save handler refuses a
	 *   template naming an unknown or hidden column by storing ''.
	 * - HOW the disclosure is offered: a custom toggle label ('' keeps the
	 *   translated "Show linked rows") and whether the toggle shows on
	 *   every row or only rows whose detail actually carries a child
	 *   section -- decided server-side from the child set the render already
	 *   read, never guessed client-side.
	 *
	 * The controls render whether or not a link is configured (a saved
	 * choice must survive the link being removed and re-added); with no
	 * live link they reach the front end only for a table with a detail
	 * body template (Renderer::wrapper_attributes()' data-detail-template
	 * branch), and then without the has_children trigger mode.
	 *
	 * @param TableDef $table The table being edited.
	 */
	private function child_detail_section( TableDef $table ): void {
		$defaults = Settings::table_defaults()['child_detail'];
		$stored   = $table->setting( 'child_detail' );
		$detail   = is_array( $stored ) ? array_merge( $defaults, $stored ) : $defaults;
		// The three menu/label reads go through the SAME normalized readers
		// the front end uses, so a corrupted store renders the defaults here
		// too -- the editor always shows what the front end would do.
		$destination   = DetailDestinations::destination( $table );
		$trigger_when  = DetailDestinations::trigger_when( $table );
		$trigger_label = DetailDestinations::trigger_label( $table );

		echo '<hr />';
		echo '<p><strong>' . esc_html__( 'Where the detail opens', '404ops-data-tables' ) . '</strong> ';
		echo '<select name="settings[child_detail][destination]" data-testid="csv-tables-detail-destination">';
		foreach ( array(
			DetailDestinations::INLINE => __( 'Inline, under the row', '404ops-data-tables' ),
			DetailDestinations::MODAL  => __( 'In a popup dialog', '404ops-data-tables' ),
			DetailDestinations::BOTH   => __( 'Inline, plus a full-page view', '404ops-data-tables' ),
		) as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $value, $destination, false ), esc_html( $label ) );
		}
		echo '</select></p>';
		echo '<p class="description">' . esc_html__( '“Inline, plus a full-page view” also adds an “Open the full view” link inside the expansion, leading to the row’s detail on its own page. That page is marked noindex.', '404ops-data-tables' ) . '</p>';

		printf(
			'<p><label><strong>%1$s</strong> <input type="text" name="settings[child_detail][title]" value="%2$s" maxlength="%3$d" data-testid="csv-tables-detail-title" placeholder="%4$s" class="regular-text" /></label></p>',
			esc_html__( 'Detail heading', '404ops-data-tables' ),
			esc_attr( is_string( $detail['title'] ) ? $detail['title'] : '' ),
			absint( DetailTitle::MAX_LENGTH ),
			esc_attr__( 'e.g. Order {c1} — {c2}', '404ops-data-tables' )
		);
		echo '<p class="description">' . esc_html__( 'Shown above the linked rows, in the popup dialog, and on the full-page view. Use this table’s visible column keys in braces — {c1} — and the row’s own values fill them in. A heading with an unknown column in braces is not saved; substituted values are always escaped, so the heading is plain text, never HTML.', '404ops-data-tables' ) . '</p>';

		printf(
			'<p><label><strong>%1$s</strong> <input type="text" name="settings[child_detail][trigger_label]" value="%2$s" maxlength="%3$d" data-testid="csv-tables-detail-trigger-label" /></label></p>',
			esc_html__( 'Toggle label', '404ops-data-tables' ),
			esc_attr( $trigger_label ),
			absint( DetailDestinations::MAX_TRIGGER_LABEL )
		);
		echo '<p class="description">' . esc_html__( 'The detail toggle’s label for screen readers. Leave blank to use “Show linked rows” (or “Show details” on a table with no linked child table).', '404ops-data-tables' ) . '</p>';

		echo '<p><strong>' . esc_html__( 'Show the toggle', '404ops-data-tables' ) . '</strong> ';
		echo '<select name="settings[child_detail][trigger_when]" data-testid="csv-tables-detail-trigger-when">';
		foreach ( array(
			DetailDestinations::TRIGGER_ALWAYS       => __( 'On every row', '404ops-data-tables' ),
			DetailDestinations::TRIGGER_HAS_CHILDREN => __( 'Only on rows with linked children', '404ops-data-tables' ),
		) as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $value, $trigger_when, false ), esc_html( $label ) );
		}
		echo '</select></p>';
		echo '<p class="description">' . esc_html__( '“Only on rows with linked children” checks the child table once per rendered page and hides the toggle from rows that have none.', '404ops-data-tables' ) . '</p>';

		$this->detail_body_section( $table );
	}

	/**
	 * The detail BODY template editor (rich detail templates, first slice):
	 * a textarea, one insert chip per column plus `{children}`, and a live
	 * preview of one chosen row. docs/detail-templates.md is the contract;
	 * what the admin needs to know at the field is here in the copy.
	 *
	 * Nothing on this screen substitutes a value. The preview asks the server
	 * (Ajax\DetailPreviewController), which runs the SAME renderer a
	 * visitor's detail does, so the pane cannot drift from the page. A
	 * broken placeholder is flagged in text (aria-describedby on the field,
	 * never colour alone) -- both here, from the STORED template on open
	 * (a column deleted since it saved), and live, from the preview's own
	 * answer.
	 *
	 * @param TableDef $table The table being edited.
	 */
	private function detail_body_section( TableDef $table ): void {
		$body     = DetailTemplate::body( $table );
		$problems = DetailTemplate::problems( $body, $table );
		$invalid  = DetailTemplate::describe( $problems );
		$flash    = DetailTemplate::take_flash( $table->id() );
		$resolved = ChildTables::link( $table, $this->tables );
		$link     = null !== $resolved;
		$controls = new DetailTemplateControls();

		echo '<hr />';
		echo '<div class="o4dt-tpl-editor" data-testid="csv-tables-detail-template"'
			. ' data-table="' . esc_attr( (string) $table->id() ) . '"'
			. ' data-nonce="' . esc_attr( wp_create_nonce( DetailPreviewController::NONCE ) ) . '"'
			. ' data-loading="' . esc_attr__( 'Loading the preview…', '404ops-data-tables' ) . '"'
			. ' data-failed="' . esc_attr__( 'The preview could not load. Your template is unchanged.', '404ops-data-tables' ) . '"'
			. ' data-invalid-prefix="' . esc_attr__( 'Placeholders this template cannot use:', '404ops-data-tables' ) . '">';

		echo '<p><label for="o4dt-tpl-body"><strong>' . esc_html__( 'Detail body', '404ops-data-tables' ) . '</strong></label></p>';

		if ( null !== $flash ) {
			if ( array() !== $flash['keys'] ) {
				\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
					'error',
					'<p>' . esc_html(
						sprintf(
							/* translators: %s: the offending placeholders, each with its reason, comma separated, e.g. {c9} (not a column of this table). */
							__( 'The detail body was not saved because of %s. Every other change was saved.', '404ops-data-tables' ),
							implode( ', ', $flash['keys'] )
						)
					) . '</p>',
					'csv-tables-detail-body-refused'
				);
			}
			if ( array() !== $flash['variants'] ) {
				\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
					'error',
					'<p>' . esc_html__( 'These detail variants were not saved (every other change was):', '404ops-data-tables' ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $flash['variants'] ) ) . '</li></ul>',
					'csv-tables-detail-variant-refused'
				);
			}
			if ( $flash['truncated'] ) {
				\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
					'warning',
					'<p>' . esc_html(
						sprintf(
							/* translators: %s: the byte limit, already formatted. */
							__( 'The detail body was longer than %s bytes and was shortened to fit. Check its ending.', '404ops-data-tables' ),
							number_format_i18n( DetailTemplate::MAX_BODY )
						)
					) . '</p>',
					'csv-tables-detail-body-truncated'
				);
			}
		}

		printf(
			'<textarea id="o4dt-tpl-body" name="settings[child_detail][body]" rows="8" maxlength="%1$d" class="large-text code" data-testid="csv-tables-detail-body" aria-describedby="o4dt-tpl-help o4dt-tpl-invalid"%2$s>%3$s</textarea>',
			absint( DetailTemplate::MAX_BODY ),
			array() === $invalid ? '' : ' aria-invalid="true"',
			esc_textarea( $body )
		);

		printf(
			'<p id="o4dt-tpl-invalid" class="o4dt-tpl-invalid" data-testid="csv-tables-detail-invalid"%1$s>%2$s</p>',
			array() === $invalid ? ' hidden' : '',
			array() === $invalid ? '' : esc_html( __( 'Placeholders this template cannot use:', '404ops-data-tables' ) . ' ' . implode( ', ', $invalid ) . ' — ' . __( 'each shows nothing to visitors until you fix it.', '404ops-data-tables' ) )
		);

		echo '<p class="o4dt-tpl-chips" role="group" aria-label="' . esc_attr__( 'Insert a column placeholder', '404ops-data-tables' ) . '">';
		foreach ( $table->columns() as $column ) {
			$chip = $column->label() . ' → {' . $column->key() . '}';
			if ( ! $column->is_visible() ) {
				$chip .= ' ' . __( '(hidden in table, shown in detail)', '404ops-data-tables' );
			}
			printf(
				'<button type="button" class="button button-small" data-testid="csv-tables-detail-chip" data-token="%1$s">%2$s</button> ',
				esc_attr( '{' . $column->key() . '}' ),
				esc_html( $chip )
			);
		}
		printf(
			'<button type="button" class="button button-small" data-testid="csv-tables-detail-chip" data-token="{children}">%s</button>',
			esc_html__( 'Linked rows → {children}', '404ops-data-tables' )
		);
		echo '</p>';

		$controls->tokens( $table, $resolved );

		echo '<div id="o4dt-tpl-help" class="description">';
		echo '<p>' . esc_html__( 'Write what a row’s detail shows. {c1} inserts the cell with its type applied (URL columns become links, Image columns become images, Email columns become protected links); {c1|text} inserts it as plain text. {children} places the linked rows (otherwise they follow your template). Each value fills in once and is never read as a placeholder itself.', '404ops-data-tables' ) . '</p>';
		echo '<p>' . esc_html__( 'More forms: {c1:label} inserts the column’s label. {?c1}…{/?c1} shows what is between only when c1 has a value, and {!c1}…{/!c1} only when it is empty; sections may nest, but each must close inside the tag it opened in.', '404ops-data-tables' ) . '</p>';
		if ( $link ) {
			echo '<p>' . esc_html__( 'Linked rows: {children.count} is how many the detail lists; {children.sum:c4}, {children.avg:c4}, {children.min:c4} and {children.max:c4} total a number or currency column of the linked table (exactly, over the rows listed); {?children}…{/?children} shows only when there are linked rows, {!children}…{/!children} only when there are none.', '404ops-data-tables' ) . '</p>';
		}
		echo '<p>' . esc_html__( 'HTML is limited to structural tags; links and images come from URL/Image columns. The tags are div, p, span, strong, em, br, hr, h3, h4, lists, and table cells, with the layout classes o4dt-tpl-cols-2, o4dt-tpl-cols-3, o4dt-tpl-card, o4dt-tpl-lead and o4dt-tpl-muted. There are no scripts, styles or shortcodes. Put placeholders between tags, never inside one.', '404ops-data-tables' ) . '</p>';
		echo '<p>' . esc_html__( 'Hidden columns are available here too: naming one is your decision to show it in the detail. A merged or covered cell still shows its own stored value. Rows you hide from visitors never show a detail at all.', '404ops-data-tables' ) . '</p>';
		if ( ! $link ) {
			echo '<p>' . esc_html__( 'This table has no linked child table, so each row gets a “Show details” toggle that opens your template — inline, in the popup or on the full-page view, as chosen above — and {children} shows nothing. The “Only on rows with linked children” setting does not apply.', '404ops-data-tables' ) . '</p>';
		}
		echo '</div>';

		$controls->variants( $table );
		$controls->builder( $table, $resolved );

		$this->preview_controls( $table );

		echo '</div>';
	}

	/**
	 * The preview row picker and the pane the preview lands in. The picker
	 * lists the table's first rows in batch order and defaults to the first
	 * one a visitor could see; a hidden row is listed, labelled as hidden, and
	 * answers with a notice instead of its data.
	 *
	 * @param TableDef $table The table being edited.
	 */
	private function preview_controls( TableDef $table ): void {
		$hidden   = $table->hidden_rows();
		$rows     = ( new RowRepository() )->page( $table->id(), $table->active_batch_id(), 50, 0 );
		$first_id = 0;
		$lead     = $table->columns()->visible();
		$lead_key = null;
		foreach ( $lead as $column ) {
			$lead_key = $column->key();
			break;
		}
		if ( null === $lead_key ) {
			foreach ( $table->columns() as $column ) {
				$lead_key = $column->key();
				break;
			}
		}

		// The default is the first row a visitor could see, decided here --
		// where the hidden set is known -- and never by the browser.
		foreach ( $rows as $row ) {
			if ( ! $hidden->contains( (int) $row['id'] ) ) {
				$first_id = (int) $row['id'];
				break;
			}
		}

		echo '<p><label><strong>' . esc_html__( 'Preview with row', '404ops-data-tables' ) . '</strong> ';
		echo '<select data-testid="csv-tables-detail-preview-row"' . ( array() === $rows ? ' disabled' : '' ) . '>';
		foreach ( $rows as $position => $row ) {
			$is_hidden = $hidden->contains( (int) $row['id'] );
			$cell      = null === $lead_key ? '' : trim( (string) ( $row['data'][ $lead_key ] ?? '' ) );
			$label     = sprintf(
				/* translators: 1: the row's position, 2: the row's first cell, shortened. */
				__( 'Row %1$d: %2$s', '404ops-data-tables' ),
				$position + 1,
				mb_strimwidth( $cell, 0, 40, '…' )
			);
			if ( $is_hidden ) {
				$label .= ' ' . __( '(hidden from visitors)', '404ops-data-tables' );
			}
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				absint( $row['id'] ),
				selected( (int) $row['id'], $first_id, false ),
				esc_html( $label )
			);
		}
		echo '</select></label></p>';
		echo '<p class="description">' . esc_html__( 'Lists the first 50 rows. The preview is rendered by the same code your visitors’ detail uses; it saves nothing.', '404ops-data-tables' ) . '</p>';

		// data-default-row repeats the server's choice for the script and the tests.
		echo '<div class="o4dt-tpl-preview o4dt-wrap" role="region" aria-live="polite" aria-label="' . esc_attr__( 'Detail preview', '404ops-data-tables' ) . '" data-testid="csv-tables-detail-preview" data-default-row="' . esc_attr( (string) $first_id ) . '"></div>';
	}

	/**
	 * The broken-link flag: rendered ONLY for a stored link that no longer
	 * resolves, and naming both sides -- the parent by name, the child by
	 * name, or by its id when the child table row itself is gone. A missing
	 * child table, a managed child and a missing column are different
	 * repairs, so the reason is stated, not implied.
	 *
	 * @param TableDef                                                                                       $table The parent table being edited.
	 * @param array{table:int,parent_column:string,child_column:string}                                      $stored The stored link triple.
	 */
	private function child_link_warning( TableDef $table, array $stored ): void {
		if ( $stored['table'] < 1 ) {
			return;
		}

		// The same live resolution the front end gates on -- if this
		// answers, the front end renders no section at all, which is exactly
		// what the admin is being told about.
		if ( null !== ChildTables::link( $table, $this->tables ) ) {
			return;
		}

		$child       = $this->tables->find( $stored['table'] );
		$child_label = null === $child
			? '#' . (string) $stored['table']
			: $child->name();

		if ( null === $child ) {
			// translators: 1: this table's name, 2: the missing child table's id.
			$message = sprintf( __( 'This table (“%1$s”) links to table %2$s as its child table, but that table no longer exists. Your visitors see no linked rows until the link is repaired or removed.', '404ops-data-tables' ), $table->name(), '#' . (string) $stored['table'] );
		} elseif ( ManagedView::applies( $child ) ) {
			// translators: 1: this table's name, 2: the child table's name.
			$message = sprintf( __( 'This table (“%1$s”) links to “%2$s” as its child table, but that table is published separately, so its rows cannot be shown here. Remove the link or unpublish that table.', '404ops-data-tables' ), $table->name(), $child_label );
		} else {
			// translators: 1: this table's name, 2: the child table's name, 3: parent key column, 4: child match column.
			$message = sprintf( __( 'This table (“%1$s”) links to “%2$s” as its child table, but the link’s columns no longer exist (key column “%3$s”, match column “%4$s”). Choose new columns or remove the link.', '404ops-data-tables' ), $table->name(), $child_label, $stored['parent_column'], $stored['child_column'] );
		}

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'warning', '<p>' . esc_html( $message ) . '</p>', 'csv-tables-child-link-broken' );
	}

	/**
	 * The display STRUCTURE section (the merged-cells slice): column groups
	 * with a shared spanning header, the second header line of per-column
	 * subtitles, the footer row (label + number/currency sums), and the one
	 * merge column whose identical adjacent values render as body rowspans.
	 *
	 * Everything here saves through `Table\Structure`'s sanitizers, which
	 * drop anything that does not resolve against the table's REAL columns
	 * -- the same atomic-silence rule every other control on this tab
	 * follows -- and all four settings are display-only: exports stay the
	 * flat table regardless of what is configured here.
	 *
	 * @param array<string,mixed> $s The table's settings.
	 */
	private function structure_section( TableDef $table, array $s ): void {
		$defaults = Settings::table_defaults();
		$visible  = $table->columns()->visible();

		echo '<tr><th scope="row">' . esc_html__( 'Column groups', '404ops-data-tables' ) . '</th><td data-testid="csv-tables-column-groups">';
		echo '<p class="description">' . esc_html__( 'Give neighboring columns one shared spanning header — e.g. “Q1” over three months. Two or more columns per group; groups on one header row may not overlap.', '404ops-data-tables' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Groups can stack up to three header rows: put “2025” on row 2 over the “Q1” and “Q2” groups on row 1. A higher group may hold whole lower groups, never half of one.', '404ops-data-tables' ) . '</p>';

		if ( 0 === $visible->count() ) {
			echo '<p class="description">' . esc_html__( 'This table has no visible columns yet.', '404ops-data-tables' ) . '</p></td></tr>';
			$groups = array();
		} else {
			$groups = is_array( $s['column_groups'] ?? null ) ? array_values( $s['column_groups'] ) : $defaults['column_groups'];
			$blocks = range( 0, min( \Ops404DataTables\Table\Structure::MAX_GROUPS * \Ops404DataTables\Table\Structure::MAX_LEVELS, max( \Ops404DataTables\Table\Structure::MAX_GROUPS, count( $groups ) + 2 ) ) - 1 );
			foreach ( $blocks as $index ) {
				$stored  = is_array( $groups[ $index ] ?? null ) ? $groups[ $index ] : array();
				$label   = is_string( $stored['label'] ?? null ) ? $stored['label'] : '';
				$members = is_array( $stored['columns'] ?? null ) ? array_map( 'strval', $stored['columns'] ) : array();
				printf( '<details class="o4dt-group-block" data-testid="csv-tables-group-block"><summary>%s</summary>', '' === $label ? esc_html__( 'Add a column group', '404ops-data-tables' ) : esc_html( $label ) );
				printf(
					'<p><label>%1$s <input type="text" name="settings[column_groups][%2$d][label]" value="%3$s" maxlength="%4$d" /></label>',
					esc_html__( 'Shared header', '404ops-data-tables' ),
					absint( $index ),
					esc_attr( $label ),
					absint( \Ops404DataTables\Table\Structure::MAX_LABEL_CHARS )
				);
				$level = isset( $stored['level'] ) && is_int( $stored['level'] ) ? $stored['level'] : 1;
				printf( ' <label>%1$s <select name="settings[column_groups][%2$d][level]">', esc_html__( 'Header row', '404ops-data-tables' ), absint( $index ) );
				for ( $row = 1; $row <= \Ops404DataTables\Table\Structure::MAX_LEVELS; $row++ ) {
					printf(
						'<option value="%1$d"%2$s>%3$s</option>',
						absint( $row ),
						selected( $row, $level, false ),
						esc_html(
							1 === $row
								? __( '1 — just above the column headings', '404ops-data-tables' )
								: sprintf( /* translators: 1: header row number, counted upward from the column headings, 2: the row below it. */ __( '%1$d — above row %2$d', '404ops-data-tables' ), $row, $row - 1 )
						)
					);
				}
				echo '</select></label>';
				if ( $index < count( $groups ) ) {
					printf( ' <label><input type="checkbox" name="settings[column_groups][%d][remove]" value="1" /> %s</label>', absint( $index ), esc_html__( 'Delete this group', '404ops-data-tables' ) );
				}
				echo '</p><p>';
				foreach ( $visible as $col ) {
					printf(
						'<label><input type="checkbox" name="settings[column_groups][%1$d][columns][%2$s]" value="1"%3$s /> %4$s</label> ',
						absint( $index ),
						esc_attr( $col->key() ),
						checked( in_array( $col->key(), $members, true ), true, false ),
						esc_html( $col->label() )
					);
				}
				echo '</p></details>';
			}
			echo '</td></tr>';
		}

		$subheader = is_array( $s['subheader'] ?? null ) ? $s['subheader'] : $defaults['subheader'];
		echo '<tr><th scope="row">' . esc_html__( 'Second header line', '404ops-data-tables' ) . '</th><td data-testid="csv-tables-subheader">';
		echo '<p class="description">' . esc_html__( 'A second header row of short subtitles under the column headings — units, ranges, footnotes.', '404ops-data-tables' ) . '</p><p>';
		foreach ( $visible as $col ) {
			$text = is_string( $subheader[ $col->key() ] ?? null ) ? $subheader[ $col->key() ] : '';
			printf(
				'<label>%1$s <input type="text" name="settings[subheader][%2$s]" value="%3$s" maxlength="%4$d" class="small-text" aria-label="%5$s" /></label><br />',
				esc_html( $col->label() ),
				esc_attr( $col->key() ),
				esc_attr( $text ),
				absint( \Ops404DataTables\Table\Structure::MAX_SUBHEADER_CHARS ),
				esc_attr( sprintf( /* translators: 1: column label. */ __( 'Subtitle for %1$s', '404ops-data-tables' ), $col->label() ) )
			);
		}
		echo '</p></td></tr>';

		$footer = is_array( $s['footer'] ?? null ) ? $s['footer'] : $defaults['footer'];
		$label  = is_string( $footer['label'] ?? null ) ? $footer['label'] : $defaults['footer']['label'];
		$sums   = ! empty( $footer['sums'] );
		echo '<tr><th scope="row">' . esc_html__( 'Footer row', '404ops-data-tables' ) . '</th><td data-testid="csv-tables-footer">';
		printf(
			'<p><label>%1$s <input type="text" name="settings[footer][label]" value="%2$s" maxlength="%3$d" /></label></p>',
			esc_html__( 'Footer label', '404ops-data-tables' ),
			esc_attr( $label ),
			absint( \Ops404DataTables\Table\Structure::MAX_LABEL_CHARS )
		);
		echo '<label><input type="checkbox" name="settings[footer][sums]" value="1"' . checked( $sums, true, false ) . ' /> ';
		echo esc_html__( 'Show column sums for number and currency columns', '404ops-data-tables' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Sums are computed from real data, never the other cells of the footer. In whole-table mode they cover every row; in server-side mode they follow the visitor’s current filters, and the footer says which.', '404ops-data-tables' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Merge identical cells', '404ops-data-tables' ) . '</th><td data-testid="csv-tables-merge"><select name="settings[merge_rows]">';
		printf( '<option value=""%s>%s</option>', selected( '', $s['merge_rows'], false ), esc_html__( 'None', '404ops-data-tables' ) );
		foreach ( $visible as $col ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $col->key() ), selected( $col->key(), $s['merge_rows'], false ), esc_html( $col->label() ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Identical values that sit next to each other in this column display as one tall cell. Sorting, filtering and searching keep working on every row underneath. Does not combine with linked child rows.', '404ops-data-tables' ) . '</p></td></tr>';
	}

	/**
	 * The role multi-select's options: every registered role, keyed by the
	 * role SLUG EditPolicy::is_editor() intersects against, labelled with the
	 * role's translated display name. Computed here, once per render, rather
	 * than inlined, so the save handler validates against exactly the same
	 * key set this menu offered (both call the WP core source of truth,
	 * wp_roles()).
	 *
	 * @return array<string,string> Role slug => display name.
	 */
	public static function role_options(): array {
		$roles = wp_roles();
		// wp_roles() can be null before WP's roles API is up (early plugin
		// load, some test tiers). The menu simply renders nothing rather
		// than fatally -- the save handler independently keeps the pinned
		// default when nothing valid arrives.
		// @phpstan-ignore-next-line identical.alwaysFalse, booleanOr.alwaysFalse, function.alreadyNarrowedType (the WordPress stubs type wp_roles() as non-null WP_Roles with a non-nullable ->roles; the runtime answers -- and this plugin's own unit-tier doubles are -- broader than the stubs promise)
		if ( null === $roles || ! is_array( $roles->roles ) ) {
			return array();
		}

		$options = array();
		foreach ( $roles->roles as $key => $role ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			// @phpstan-ignore-next-line function.alreadyNarrowedType (same stance as above: real role arrays are broader than the stubs' shape)
			$label           = is_array( $role ) && isset( $role['name'] ) && is_string( $role['name'] ) ? $role['name'] : $key;
			$options[ $key ] = translate_user_role( $label );
		}

		return $options;
	}

	/**
	 * Saved filter sets (dt#7 completion): admin-defined named presets that
	 * render as one-click chips above the table for visitors.
	 *
	 * The form is deliberately plain PHP -- the same server-rendered shape
	 * every other control on this tab uses -- and it saves through
	 * `Frontend\FilterGrammar::sanitize_presets()`, the SAME grammar the
	 * server-mode page route enforces, so a preset that saves is by
	 * construction a preset the visitor-facing filter path accepts. The op
	 * menus offered here are per column TYPE FAMILY (the grammar's client
	 * operators), which is why "is empty" / "is not empty" / "does not
	 * contain" -- operators with no typed server-side comparison -- are not
	 * presettable: a preset must behave identically whether the table is
	 * served whole (client mode) or page by page (server mode).
	 *
	 * Each block offers a bounded THREE condition rows; blank or removed
	 * rows are dropped on save, so the visitor never sees a half-built
	 * preset. Up to FilterGrammar::MAX_PRESETS stored sets plus this one
	 * blank "add" block.
	 *
	 * @param TableDef $table The table being edited.
	 * @param array<int|string,mixed> $presets Stored presets (settings JSON, defensively typed).
	 */
	private function preset_editor( TableDef $table, array $presets ): void {
		$visible = array();
		foreach ( $table->columns()->visible() as $column ) {
			$visible[ $column->key() ] = $column;
		}

		echo '<tr><th scope="row">' . esc_html__( 'Saved filter sets', '404ops-data-tables' ) . '</th><td>';
		echo '<p class="description">' . esc_html__( 'Named condition sets shown to visitors as one-click buttons above the table. Values compare the same way the filter builder compares them, in every render mode.', '404ops-data-tables' ) . '</p>';

		if ( array() === $visible ) {
			echo '<p class="description">' . esc_html__( 'This table has no visible columns to filter yet.', '404ops-data-tables' ) . '</p></td></tr>';
			return;
		}

		$blocks = array();
		foreach ( array_slice( array_values( $presets ), 0, FilterGrammar::MAX_PRESETS ) as $index => $preset ) {
			$blocks[] = array( (string) $index, is_array( $preset ) ? $preset : array() );
		}
		$blocks[] = array( 'new', array() );

		foreach ( $blocks as list( $key, $preset ) ) {
			$name       = is_string( $preset['name'] ?? null ) ? $preset['name'] : '';
			$combine    = FilterGrammar::COMBINE_ANY === ( $preset['combine'] ?? '' ) ? FilterGrammar::COMBINE_ANY : FilterGrammar::COMBINE_ALL;
			$conditions = isset( $preset['conditions'] ) && is_array( $preset['conditions'] ) ? array_slice( array_values( $preset['conditions'] ), 0, 3 ) : array();

			echo '<details class="o4dt-preset-block" data-testid="csv-tables-preset-block">';
			echo '<summary>' . ( '' === $name ? esc_html__( 'Add a filter set', '404ops-data-tables' ) : esc_html( $name ) ) . '</summary>';

			printf(
				'<p><label>%1$s <input type="text" name="settings[filter_presets][%2$s][name]" value="%3$s" maxlength="%4$d" /></label> ',
				esc_html__( 'Name', '404ops-data-tables' ),
				esc_attr( $key ),
				esc_attr( $name ),
				absint( FilterGrammar::MAX_PRESET_NAME )
			);
			printf( '<label>%1$s <select name="settings[filter_presets][%2$s][combine]">', esc_html__( 'Conditions must match', '404ops-data-tables' ), esc_attr( $key ) );
			printf( '<option value="all"%s>%s</option>', selected( FilterGrammar::COMBINE_ALL, $combine, false ), esc_html__( 'All', '404ops-data-tables' ) );
			printf( '<option value="any"%s>%s</option>', selected( FilterGrammar::COMBINE_ANY, $combine, false ), esc_html__( 'Any', '404ops-data-tables' ) );
			echo '</select></label> ';

			if ( 'new' !== $key ) {
				printf( '<label><input type="checkbox" name="settings[filter_presets][%s][remove]" value="1" /> %s</label>', esc_attr( $key ), esc_html__( 'Delete this filter set', '404ops-data-tables' ) );
			}
			echo '</p>';

			for ( $row = 0; $row < 3; ++$row ) {
				$condition  = is_array( $conditions[ $row ] ?? null ) ? $conditions[ $row ] : array();
				$column_key = is_string( $condition['column'] ?? null ) && isset( $visible[ $condition['column'] ] ) ? $condition['column'] : (string) array_key_first( $visible );
				$op         = is_string( $condition['op'] ?? null ) ? $condition['op'] : '';
				$value      = is_string( $condition['value'] ?? null ) ? $condition['value'] : '';

				printf( '<p class="o4dt-preset-condition" data-testid="csv-tables-preset-condition">' );
				printf( '<select name="settings[filter_presets][%s][conditions][%d][column]" aria-label="%s">', esc_attr( $key ), absint( $row ), esc_attr__( 'Column', '404ops-data-tables' ) );
				foreach ( $visible as $column ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( $column->key() ), selected( $column->key(), $column_key, false ), esc_html( $column->label() ) );
				}
				echo '</select> ';

				// The op menu is the column's TYPE FAMILY's menu -- the same
				// grammar list the route validates against.
				printf( '<select name="settings[filter_presets][%s][conditions][%d][op]" aria-label="%s">', esc_attr( $key ), absint( $row ), esc_attr__( 'Operator', '404ops-data-tables' ) );
				foreach ( FilterGrammar::client_operators( $visible[ $column_key ]->type() ) as $menu_op ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( $menu_op ), selected( $menu_op, $op, false ), esc_html( self::operator_label( $menu_op ) ) );
				}
				echo '</select> ';

				printf(
					'<input type="text" name="settings[filter_presets][%1$s][conditions][%2$d][value]" value="%3$s" maxlength="%4$d" aria-label="%5$s" placeholder="%6$s" /> ',
					esc_attr( $key ),
					absint( $row ),
					esc_attr( $value ),
					absint( FilterGrammar::MAX_VALUE_CHARS ),
					esc_attr__( 'Value', '404ops-data-tables' ),
					esc_attr__( 'Leave blank to drop this condition', '404ops-data-tables' )
				);
				printf( '<label><input type="checkbox" name="settings[filter_presets][%s][conditions][%d][remove]" value="1" /> %s</label>', esc_attr( $key ), absint( $row ), esc_html__( 'Remove', '404ops-data-tables' ) );
				echo '</p>';
			}

			echo '</details>';
		}

		echo '</td></tr>';
	}

	/**
	 * The visitor-facing label for a grammar operator -- the SAME wording the
	 * front-end builder's menus use (assets/js/table.js reads the translated
	 * twins from Frontend\Assets::frontend_strings()), so an admin building a
	 * preset sees the same vocabulary a visitor sees in the panel.
	 */
	private static function operator_label( string $op ): string {
		$labels = array(
			'contains'   => __( 'contains', '404ops-data-tables' ),
			'equals'     => __( 'equals', '404ops-data-tables' ),
			'startsWith' => __( 'starts with', '404ops-data-tables' ),
			'eq'         => __( '=', '404ops-data-tables' ),
			'gt'         => __( '>', '404ops-data-tables' ),
			'gte'        => __( '>=', '404ops-data-tables' ),
			'lt'         => __( '<', '404ops-data-tables' ),
			'lte'        => __( '<=', '404ops-data-tables' ),
		);

		return $labels[ $op ] ?? $op;
	}

	/**
	 * Per-user private saved views (dt#29, see `Frontend\PrivateViews`): one
	 * per-table opt-in, default off. On, a logged-in visitor gets "Save this
	 * view" beside the view selector and their own views in it -- stored per
	 * user, never in the page's markup, validated by the same grammar as the
	 * views above, and never able to show a row or column the table hides.
	 */
	private function private_views_toggle( TableDef $table ): void {
		echo '<tr><th scope="row">' . esc_html__( 'Visitors\' own views', '404ops-data-tables' ) . '</th><td>';
		echo '<label><input type="checkbox" name="settings[' . esc_attr( \Ops404DataTables\Frontend\PrivateViews::SETTING ) . ']" value="1"' . checked( \Ops404DataTables\Frontend\PrivateViews::enabled( $table ), true, false ) . ' data-testid="csv-tables-private-views" /> ';
		echo esc_html__( 'Let logged-in visitors save their own views of this table', '404ops-data-tables' ) . '</label>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %d: the most views one person can save per table. */
				__( 'Each logged-in visitor can save up to %d named views (filters, sorting, shown columns and search) that only they see. A view can only use columns visitors can already see, and it never shows a row this table hides.', '404ops-data-tables' ),
				\Ops404DataTables\Frontend\PrivateViews::MAX_PER_TABLE
			)
		) . '</p></td></tr>';
	}

	/**
	 * Saved views (dt#19's boundary): admin-authored, table-global NAMED
	 * query views -- a grammar-validated condition set, a sort, and a column
	 * visibility subset -- that visitors get as ONE selector above the table.
	 *
	 * The form is deliberately plain PHP, the preset editor's shape one
	 * superset: each stored view renders as a details block (rename by
	 * editing the name field, delete by ticking the remove checkbox -- the
	 * save IS the rename and the revocation), plus one blank "add" block.
	 * Saving runs through `Frontend\SavedViews::sanitize_for()`, whose
	 * condition sets pass `FilterGrammar::conditions_node()` -- the SAME
	 * validation the visitor-facing page route enforces at request time --
	 * and which bounds the list (Frontend\SavedViews::MAX_VIEWS), keeps
	 * names unique per table, and stores nothing a view that does nothing.
	 *
	 * A view that was valid when it saved can break LATER -- a column it
	 * names is removed or hidden, or re-typed so its operator left the menu.
	 * The stored view is kept (it is the admin's repair context), the public
	 * selector SKIPS it, and THIS screen names the breakage per view.
	 *
	 * @param TableDef $table The table being edited.
	 */
	private function saved_views_editor( TableDef $table ): void {
		$visible = array();
		foreach ( $table->columns()->visible() as $column ) {
			$visible[ $column->key() ] = $column;
		}

		echo '<tr><th scope="row">' . esc_html__( 'Saved views', '404ops-data-tables' ) . '</th><td data-testid="csv-tables-saved-views">';
		echo '<p class="description">' . esc_html__( 'Named combinations of filters, sorting and shown columns, offered to visitors as one selector above the table. A view applies exactly the filters the filter builder applies.', '404ops-data-tables' ) . '</p>';

		$views = \Ops404DataTables\Frontend\SavedViews::stored( $table );

		// The honest flag: every stored view that no longer resolves against
		// the table's CURRENT columns, named by view and by column -- the
		// same repair-context stance the linked-child warning takes.
		foreach ( \Ops404DataTables\Frontend\SavedViews::broken_views( $table ) as $name => $reason ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'warning',
				'<p><strong>' . esc_html( sprintf( /* translators: 1: the view's name. */ __( 'Saved view “%1$s” cannot be shown to visitors:', '404ops-data-tables' ), $name ) ) . '</strong> ' . esc_html( $reason ) . '</p>',
				'csv-tables-view-broken'
			);
		}

		if ( array() === $visible ) {
			if ( array() !== $views ) {
				echo '<p class="description">' . esc_html__( 'This table has no visible columns, so no view can be shown to visitors.', '404ops-data-tables' ) . '</p>';
			} else {
				echo '<p class="description">' . esc_html__( 'This table has no visible columns to build a view from yet.', '404ops-data-tables' ) . '</p>';
			}
			echo '</td></tr>';
			return;
		}

		// The 'new' block carries the stored shape's blanks, so every block
		// below reads the exact same typed fields -- the defensive boundary
		// is SavedViews::stored(), not this form loop.
		$blank = array(
			'name'       => '',
			'combine'    => FilterGrammar::COMBINE_ALL,
			'conditions' => array(),
			'sorts'      => array(),
			'columns'    => array(),
		);

		$blocks = array();
		foreach ( array_slice( $views, 0, \Ops404DataTables\Frontend\SavedViews::MAX_VIEWS ) as $index => $view ) {
			$blocks[] = array( (string) $index, $view );
		}
		if ( count( $views ) < \Ops404DataTables\Frontend\SavedViews::MAX_VIEWS ) {
			$blocks[] = array( 'new', $blank );
		}

		foreach ( $blocks as list( $key, $view ) ) {
			$name       = $view['name'];
			$combine    = FilterGrammar::COMBINE_ANY === $view['combine'] ? FilterGrammar::COMBINE_ANY : FilterGrammar::COMBINE_ALL;
			$conditions = array_slice( $view['conditions'], 0, 3 );
			$sorts      = array_slice( $view['sorts'], 0, 2 );
			$shown      = $view['columns'];

			echo '<details class="o4dt-view-block" data-testid="csv-tables-view-block">';
			echo '<summary>' . ( '' === $name ? esc_html__( 'Add a view', '404ops-data-tables' ) : esc_html( $name ) ) . '</summary>';

			printf(
				'<p><label>%1$s <input type="text" name="settings[saved_views][%2$s][name]" value="%3$s" maxlength="%4$d" /></label> ',
				esc_html__( 'Name', '404ops-data-tables' ),
				esc_attr( $key ),
				esc_attr( $name ),
				absint( \Ops404DataTables\Frontend\SavedViews::MAX_NAME )
			);
			printf( '<label>%1$s <select name="settings[saved_views][%2$s][combine]">', esc_html__( 'Conditions must match', '404ops-data-tables' ), esc_attr( $key ) );
			printf( '<option value="all"%s>%s</option>', selected( FilterGrammar::COMBINE_ALL, $combine, false ), esc_html__( 'All', '404ops-data-tables' ) );
			printf( '<option value="any"%s>%s</option>', selected( FilterGrammar::COMBINE_ANY, $combine, false ), esc_html__( 'Any', '404ops-data-tables' ) );
			echo '</select></label> ';

			if ( 'new' !== $key ) {
				printf( '<label><input type="checkbox" name="settings[saved_views][%s][remove]" value="1" /> %s</label>', esc_attr( $key ), esc_html__( 'Delete this view', '404ops-data-tables' ) );
			}
			echo '</p>';

			// Two sort rows: column (visible columns only) + direction. The
			// sanitizer keeps at most SavedViews::MAX_SORTS -- the page
			// route's own bound -- and refuses columns that are not sortable.
			for ( $row = 0; $row < 2; ++$row ) {
				$sort      = is_array( $sorts[ $row ] ?? null ) ? $sorts[ $row ] : array();
				$sort_key  = is_string( $sort['column'] ?? null ) && isset( $visible[ $sort['column'] ] ) && $visible[ $sort['column'] ]->is_sortable() ? $sort['column'] : '';
				$direction = ( $sort['direction'] ?? '' ) === 'desc' ? 'desc' : 'asc';

				printf( '<p class="o4dt-view-sort" data-testid="csv-tables-view-sort">' );
				printf( '<select name="settings[saved_views][%s][sorts][%d][column]" aria-label="%s">', esc_attr( $key ), absint( $row ), esc_attr__( 'Sort column', '404ops-data-tables' ) );
				echo '<option value=""></option>';
				foreach ( $visible as $column ) {
					if ( ! $column->is_sortable() ) {
						continue;
					}
					printf( '<option value="%s"%s>%s</option>', esc_attr( $column->key() ), selected( $column->key(), $sort_key, false ), esc_html( $column->label() ) );
				}
				echo '</select> ';
				printf( '<select name="settings[saved_views][%s][sorts][%d][direction]" aria-label="%s">', esc_attr( $key ), absint( $row ), esc_attr__( 'Sort direction', '404ops-data-tables' ) );
				printf( '<option value="asc"%s>%s</option>', selected( 'asc', $direction, false ), esc_html__( 'ascending', '404ops-data-tables' ) );
				printf( '<option value="desc"%s>%s</option>', selected( 'desc', $direction, false ), esc_html__( 'descending', '404ops-data-tables' ) );
				echo '</select></p>';
			}

			// Three condition rows, the preset editor's own shape: blank or
			// removed rows drop on save, so a visitor never sees a half-built
			// view. The op menu is the column family's grammar menu.
			for ( $row = 0; $row < 3; ++$row ) {
				$condition  = is_array( $conditions[ $row ] ?? null ) ? $conditions[ $row ] : array();
				$column_key = is_string( $condition['column'] ?? null ) && isset( $visible[ $condition['column'] ] ) ? $condition['column'] : (string) array_key_first( $visible );
				$op         = is_string( $condition['op'] ?? null ) ? $condition['op'] : '';
				$value      = is_string( $condition['value'] ?? null ) ? $condition['value'] : '';

				printf( '<p class="o4dt-view-condition" data-testid="csv-tables-view-condition">' );
				printf( '<select name="settings[saved_views][%s][conditions][%d][column]" aria-label="%s">', esc_attr( $key ), absint( $row ), esc_attr__( 'Column', '404ops-data-tables' ) );
				foreach ( $visible as $column ) {
					// data-column-type is assets/js/editor.js's hook: picking a
					// column repopulates the row's operator menu from the
					// column's TYPE FAMILY (the same grammar menus the save
					// validates against) without a page round trip.
					printf(
						'<option value="%s"%s data-column-type="%s">%s</option>',
						esc_attr( $column->key() ),
						selected( $column->key(), $column_key, false ),
						esc_attr( $column->type() ),
						esc_html( $column->label() )
					);
				}
				echo '</select> ';

				printf( '<select name="settings[saved_views][%s][conditions][%d][op]" aria-label="%s">', esc_attr( $key ), absint( $row ), esc_attr__( 'Operator', '404ops-data-tables' ) );
				foreach ( FilterGrammar::client_operators( $visible[ $column_key ]->type() ) as $menu_op ) {
					printf( '<option value="%s"%s>%s</option>', esc_attr( $menu_op ), selected( $menu_op, $op, false ), esc_html( self::operator_label( $menu_op ) ) );
				}
				echo '</select> ';

				printf(
					'<input type="text" name="settings[saved_views][%1$s][conditions][%2$d][value]" value="%3$s" maxlength="%4$d" aria-label="%5$s" placeholder="%6$s" /> ',
					esc_attr( $key ),
					absint( $row ),
					esc_attr( $value ),
					absint( FilterGrammar::MAX_VALUE_CHARS ),
					esc_attr__( 'Value', '404ops-data-tables' ),
					esc_attr__( 'Leave blank to drop this condition', '404ops-data-tables' )
				);
				printf( '<label><input type="checkbox" name="settings[saved_views][%s][conditions][%d][remove]" value="1" /> %s</label>', esc_attr( $key ), absint( $row ), esc_html__( 'Remove', '404ops-data-tables' ) );
				echo '</p>';
			}

			// The shown-column subset: unticked-everything (or all ticked)
			// stores as "show every visible column" -- the view then narrows
			// nothing and says so nowhere, because there is nothing to say.
			echo '<p><strong>' . esc_html__( 'Columns visitors see with this view', '404ops-data-tables' ) . '</strong></p><p class="o4dt-view-columns">';
			foreach ( $visible as $column ) {
				printf(
					'<label><input type="checkbox" name="settings[saved_views][%1$s][columns][%2$s]" value="1"%3$s /> %4$s</label> ',
					esc_attr( $key ),
					esc_attr( $column->key() ),
					checked( array() === $shown || in_array( $column->key(), $shown, true ), true, false ),
					esc_html( $column->label() )
				);
			}
			echo '</p>';

			echo '</details>';
		}

		echo '</td></tr>';
	}
}
