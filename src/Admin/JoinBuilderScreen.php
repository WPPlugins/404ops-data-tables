<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Join\JoinBuilder;
use Ops404DataTables\Join\JoinEligibility;
use Ops404DataTables\Join\JoinException;
use Ops404DataTables\Join\JoinGuard;
use Ops404DataTables\Join\JoinKey;
use Ops404DataTables\Join\JoinMessages;
use Ops404DataTables\Join\JoinSpec;
use Ops404DataTables\Join\VirtualJoin;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

// WordPress.Security.EscapeOutput.ExceptionNotEscaped (applies to the scoped disable/enable pairs below): JoinException builds its own message from a fixed reason code and integer/enum context (never a cell value, a key or any request text) and is escaped at output by Join\JoinMessages consumers; the second constructor argument is a bounded context array, never output.

/**
 * "Join tables" (dt#19 P03, first slice): build a NEW table from two tables
 * already imported here, by key equality -- inner or left.
 *
 * WHAT THIS SCREEN IS NOT. It is not a visual SQL builder and it does not
 * query a source database: it joins snapshots that are ALREADY imported,
 * into another snapshot. P03's "query builder against the source without
 * downloading the database" criterion remains open (docs/table-joins.md).
 *
 * SERVER-RENDERED, NO JAVASCRIPT. Choosing the two tables is a GET form (it
 * only changes what is rendered, so it needs no nonce); that page then
 * renders the key selects and the per-side column checklists for exactly
 * those two tables, and its POST builds. Everything a person can send is an
 * id or a column KEY: table ids, key column keys, a join type, ticked column
 * keys with a label each. There is no SQL, no expression field and no
 * typed identifier anywhere -- the server proves every id and key against
 * the LIVE tables (Join\JoinValidator) and a forged value that is not one
 * of them is refused by name.
 *
 * THE LISTS HERE ARE A CONVENIENCE, NOT THE BOUNDARY. The selects offer only
 * eligible tables and only visible text/number key columns and visible
 * columns, but the boundary is `JoinValidator`, which re-proves all of it on
 * the POST: a hidden column key posted by hand is refused as an invalid
 * column, never copied.
 *
 * `process()` decides the outcome and RETURNS it; `handle()` (the
 * `load-{$page_hook}` callback) only unslashes, checks capability and nonce,
 * stores the report for the redirect target and redirects. That split is
 * what makes the decision testable without a request that ends in `exit`.
 *
 * SINCE 3.28.0 (dt#29) the same form also offers: right and full outer
 * joins, up to two more key pairs (a multi-column key), "the right table may
 * repeat keys" (1:N / M:N, bounded by the output cap), a join as an input
 * (join-of-join) and -- only where something serves live tables
 * (`VirtualJoin::available()`, re-asked by the builder on the POST) -- a
 * VIRTUAL join computed at view time instead of stored.
 *
 * Created only under `Menu::CAPABILITY`, and the new table inherits nothing
 * from either source: its visibility and publication are its own (a brand
 * new table is unpublished, exactly like an import).
 *
 * @since 3.14.0
 */
final class JoinBuilderScreen {

	public const NONCE  = 'ops404_dt_join';
	public const ACTION = 'ops404_dt_join_action';

	/** Posted arrays this screen will look at, bounded so a forged request cannot make the handler walk a huge one. */
	private const MAX_POSTED_COLUMNS = 200;

	private TableRepository $tables;
	private JoinBuilder $builder;

	public function __construct( TableRepository $tables, JoinBuilder $builder ) {
		$this->tables  = $tables;
		$this->builder = $builder;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'attach' ), 11 );
		add_action( 'ops404_data_tables_render_screen', array( $this, 'maybe_render' ), 10 );
	}

	public function attach(): void {
		add_action( 'load-' . Menu::hook_for( Menu::SLUG_JOINS ), array( $this, 'handle' ) );
	}

	public function maybe_render( string $slug ): void {
		if ( Menu::SLUG_JOINS === $slug ) {
			$this->render();
		}
	}

	/**
	 * The `load-{$page_hook}` callback: POST only, capability, nonce, then
	 * `process()`, then a redirect that carries no text (the outcome rides a
	 * per-user transient the next render reads once).
	 */
	public function handle(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing on this screen's own marker, before the nonce proof below.
		if ( ! isset( $_POST[ self::ACTION ] ) ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		check_admin_referer( self::NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_admin_referer() above verified the nonce; the raw array is validated field by field, as ids and column keys only, in process().
		$post = wp_unslash( $_POST );
		self::store_report( $this->process( $post ) );

		if ( wp_safe_redirect( Menu::page_url( Menu::SLUG_JOINS, array( 'join_done' => 1 ) ) ) ) {
			exit;
		}
	}

	/**
	 * Builds the join a POST asked for, or says exactly why not.
	 *
	 * @param array<mixed> $post The unslashed request.
	 * @return array{ok:bool,message:string,table_id:int,name:string,stats:array<string,int>}
	 */
	public function process( array $post ): array {
		try {
			$name = isset( $post['join_name'] ) && is_string( $post['join_name'] ) ? sanitize_text_field( $post['join_name'] ) : '';
			$more = array();
			for ( $n = 2; $n <= JoinSpec::MAX_KEYS; $n++ ) {
				$more[] = array(
					'left'  => $post[ 'join_left_key_' . $n ] ?? '',
					'right' => $post[ 'join_right_key_' . $n ] ?? '',
				);
			}
			$request = array(
				'left_id'     => $post['join_left_id'] ?? null,
				'right_id'    => $post['join_right_id'] ?? null,
				'left_key'    => $post['join_left_key'] ?? null,
				'right_key'   => $post['join_right_key'] ?? null,
				'type'        => $post['join_type'] ?? null,
				'columns'     => self::posted_columns( $post ),
				'more_keys'   => $more,
				'cardinality' => isset( $post['join_cardinality'] ) ? $post['join_cardinality'] : JoinSpec::ONE,
				'mode'        => isset( $post['join_mode'] ) ? $post['join_mode'] : JoinSpec::MATERIAL,
			);

			$built = $this->builder->create( $request, $name );
		} catch ( JoinException $error ) {
			return array(
				'ok'       => false,
				'message'  => JoinMessages::text( $error ),
				'table_id' => 0,
				'name'     => '',
				'stats'    => array(),
			);
		}

		$table = $this->tables->find( $built['table_id'] );

		return array(
			'ok'       => true,
			'message'  => '',
			'table_id' => $built['table_id'],
			'name'     => null === $table ? '' : $table->name(),
			'stats'    => $built['stats']->to_array(),
		);
	}

	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the exception carries a fixed reason code, never request text; see the note at the top of this file.
	/**
	 * The posted per-side column ticks and labels as the validator's
	 * `{side,key,label}` triples -- WITHOUT filtering: a key that is not a
	 * visible column must reach the validator so it is refused, not silently
	 * dropped. Only the SIZE is bounded here (the validator bounds it again),
	 * so a forged request cannot make this walk an enormous array.
	 *
	 * @param array<mixed> $post
	 * @return array<int,mixed>
	 * @throws JoinException
	 */
	private static function posted_columns( array $post ): array {
		$out = array();
		foreach ( array( JoinSpec::SIDE_LEFT, JoinSpec::SIDE_RIGHT ) as $side ) {
			$ticked = $post[ 'join_' . $side . '_cols' ] ?? array();
			$labels = $post[ 'join_' . $side . '_label' ] ?? array();
			if ( ! is_array( $ticked ) || ! is_array( $labels ) ) {
				throw new JoinException( JoinException::COLUMN_INVALID, array( 'detail' => 'shape' ) );
			}
			if ( count( $ticked ) > self::MAX_POSTED_COLUMNS ) {
				throw new JoinException( JoinException::TOO_MANY_COLUMNS, array( 'max' => JoinSpec::MAX_COLUMNS ) );
			}
			foreach ( $ticked as $key ) {
				$label = is_string( $key ) && isset( $labels[ $key ] ) ? $labels[ $key ] : '';
				$out[] = array(
					'side'  => $side,
					'key'   => $key,
					'label' => is_string( $label ) ? sanitize_text_field( $label ) : $label,
				);
			}
		}

		return $out;
	}
	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * @param array{ok:bool,message:string,table_id:int,name:string,stats:array<string,int>} $report
	 */
	private static function store_report( array $report ): void {
		set_transient( self::report_key(), $report, HOUR_IN_SECONDS );
	}

	private static function report_key(): string {
		return 'ops404_data_tables_join_report_' . get_current_user_id();
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		echo '<div class="wrap o4o-wrap" data-testid="csv-tables-joins">';
		\Ops404\DataTables\Vendor\Ops404\Ui\Render::header(
			__( 'Join tables', '404ops-data-tables' ),
			__( 'Combine two tables you have already imported (or an earlier join) into a NEW table, matching rows where one or more key columns are equal. A stored join is built once, kept like any other table, and rebuilt by hand; a virtual join (with the Pro add-on) is computed each time it is viewed. This is not a database query builder -- it reads tables stored here, never your source database.', '404ops-data-tables' )
		);
		Menu::page_nav( Menu::SLUG_JOINS );

		$this->render_report();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation state: which two tables to show columns for.
		$left_id  = isset( $_GET['join_left_table'] ) ? absint( wp_unslash( $_GET['join_left_table'] ) ) : 0;
		$right_id = isset( $_GET['join_right_table'] ) ? absint( wp_unslash( $_GET['join_right_table'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$eligible = $this->eligible_tables();

		$this->render_privacy_note();
		$this->render_choose_form( $eligible, $left_id, $right_id );

		$left  = $left_id > 0 ? ( $eligible[ $left_id ] ?? null ) : null;
		$right = $right_id > 0 ? ( $eligible[ $right_id ] ?? null ) : null;
		if ( $left_id > 0 || $right_id > 0 ) {
			if ( null === $left || null === $right || $left_id === $right_id ) {
				\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'warning', esc_html__( 'Choose two different tables from the lists. Private, live, managed, template and virtual-join tables cannot be joined.', '404ops-data-tables' ) );
			} else {
				$this->render_build_form( $left, $right );
			}
		}

		$this->render_existing();
		echo '</div>';
	}

	private function render_report(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only render of this screen's own PRG redirect target; the report itself comes from a per-user transient, never from the URL.
		$done = isset( $_GET['join_done'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! $done ) {
			return;
		}

		$report = get_transient( self::report_key() );
		delete_transient( self::report_key() );
		if ( ! is_array( $report ) || ! isset( $report['ok'] ) ) {
			return;
		}

		if ( true !== $report['ok'] ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'error', esc_html( is_string( $report['message'] ?? null ) ? $report['message'] : '' ) );
			return;
		}

		$stats = isset( $report['stats'] ) && is_array( $report['stats'] ) ? $report['stats'] : array();
		$name  = isset( $report['name'] ) && is_string( $report['name'] ) ? $report['name'] : '';
		$id    = isset( $report['table_id'] ) ? absint( $report['table_id'] ) : 0;

		echo '<div data-testid="csv-tables-join-report">';
		echo '<h2>' . esc_html__( 'Join built', '404ops-data-tables' ) . '</h2>';
		echo '<table class="widefat striped" style="max-width:36em"><tbody>';
		$lines = array(
			__( 'Left rows read', '404ops-data-tables' )  => $stats['left_rows'] ?? 0,
			__( 'Right rows read', '404ops-data-tables' ) => $stats['right_rows'] ?? 0,
			__( 'Rows in the result', '404ops-data-tables' ) => $stats['out_rows'] ?? 0,
			__( 'Left rows with no match', '404ops-data-tables' ) => $stats['unmatched_left'] ?? 0,
			__( 'Left rows with a blank key (skipped)', '404ops-data-tables' ) => $stats['blank_left'] ?? 0,
			__( 'Left rows with an unusable key (skipped)', '404ops-data-tables' ) => $stats['unusable_left'] ?? 0,
			__( 'Right rows with a blank or unusable key (skipped)', '404ops-data-tables' ) => (int) ( $stats['blank_right'] ?? 0 ) + (int) ( $stats['unusable_right'] ?? 0 ),
			__( 'Right rows with no match (kept by a right or full join)', '404ops-data-tables' ) => $stats['unmatched_right'] ?? 0,
		);
		foreach ( $lines as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( number_format_i18n( (int) $value ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'A left row whose match is hidden from visitors in the right table counts as "no match": the join never sees hidden rows.', '404ops-data-tables' ) . '</p>';
		if ( $id > 0 ) {
			echo '<p><a href="' . esc_url( Menu::page_url( Menu::SLUG_EDIT, array( 'table' => $id ) ) ) . '" data-testid="csv-tables-join-open">' . esc_html( '' !== $name ? $name : __( 'Open the new table', '404ops-data-tables' ) ) . '</a></p>';
		}
		echo '</div>';
	}

	private function render_privacy_note(): void {
		echo '<div data-testid="csv-tables-join-privacy" class="o4dt-join-note">';
		echo '<p>' . esc_html__( 'Privacy: rows you have hidden from visitors are left out before matching, and hidden columns are never listed or copied. The result copies values, so if you later hide a row or column in either source, the join goes unavailable to visitors until you rebuild it.', '404ops-data-tables' ) . '</p>';
		echo '<p>' . esc_html__( 'By default the right-hand key must be unique (one row per value) or the build stops and names the rows to fix. Tick "the right table may repeat keys" to allow one-to-many and many-to-many matches; the result is then limited only by the row cap, and the build stops rather than cut it short.', '404ops-data-tables' ) . '</p>';
		echo '<p>' . esc_html__( 'A join can use another stored join as a source (up to three joins deep). If that join becomes unavailable to visitors, so does every join built on it.', '404ops-data-tables' ) . '</p>';
		echo '</div>';
	}

	/**
	 * @param array<int,TableDef> $eligible
	 */
	private function render_choose_form( array $eligible, int $left_id, int $right_id ): void {
		echo '<h2>' . esc_html__( '1. Choose the two tables', '404ops-data-tables' ) . '</h2>';
		if ( count( $eligible ) < 2 ) {
			echo '<p>' . esc_html__( 'You need at least two tables that can be joined. Import another table first.', '404ops-data-tables' ) . '</p>';
			return;
		}

		echo '<form method="get" data-testid="csv-tables-join-choose-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Menu::SLUG_JOINS ) . '" />';
		echo '<table class="form-table" role="presentation">';
		foreach ( array(
			'join_left_table'  => array( __( 'Left table', '404ops-data-tables' ), $left_id ),
			'join_right_table' => array( __( 'Right table (the lookup)', '404ops-data-tables' ), $right_id ),
		) as $field => $meta ) {
			echo '<tr><th scope="row"><label for="' . esc_attr( $field ) . '">' . esc_html( $meta[0] ) . '</label></th><td><select id="' . esc_attr( $field ) . '" name="' . esc_attr( $field ) . '">';
			echo '<option value="0">' . esc_html__( '— choose —', '404ops-data-tables' ) . '</option>';
			foreach ( $eligible as $table ) {
				printf(
					'<option value="%d"%s>%s</option>',
					(int) $table->id(),
					selected( $meta[1], $table->id(), false ),
					/* translators: 1: table name, 2: table id. */
					esc_html( sprintf( __( '%1$s (#%2$d)', '404ops-data-tables' ), $table->name(), $table->id() ) )
				);
			}
			echo '</select></td></tr>';
		}
		echo '</table>';
		echo '<p><button type="submit" class="button" data-testid="csv-tables-join-choose">' . esc_html__( 'Choose columns', '404ops-data-tables' ) . '</button></p>';
		echo '</form>';
	}

	private function render_build_form( TableDef $left, TableDef $right ): void {
		echo '<h2>' . esc_html__( '2. Choose the keys and columns', '404ops-data-tables' ) . '</h2>';
		echo '<form method="post" data-testid="csv-tables-join-build-form">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="' . esc_attr( self::ACTION ) . '" value="build" />';
		echo '<input type="hidden" name="join_left_id" value="' . esc_attr( (string) $left->id() ) . '" />';
		echo '<input type="hidden" name="join_right_id" value="' . esc_attr( (string) $right->id() ) . '" />';

		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="join_name">' . esc_html__( 'Name of the new table', '404ops-data-tables' ) . '</label></th><td>';
		printf(
			'<input type="text" id="join_name" name="join_name" class="regular-text" maxlength="191" value="%s" />',
			/* translators: 1: left table name, 2: right table name. */
			esc_attr( sprintf( __( '%1$s + %2$s', '404ops-data-tables' ), $left->name(), $right->name() ) )
		);
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="join_type">' . esc_html__( 'Join type', '404ops-data-tables' ) . '</label></th><td><select id="join_type" name="join_type">';
		echo '<option value="' . esc_attr( JoinSpec::INNER ) . '">' . esc_html__( 'Inner: keep only left rows that have a match', '404ops-data-tables' ) . '</option>';
		echo '<option value="' . esc_attr( JoinSpec::LEFT ) . '">' . esc_html__( 'Left: keep every left row (blank where there is no match)', '404ops-data-tables' ) . '</option>';
		echo '<option value="' . esc_attr( JoinSpec::RIGHT ) . '">' . esc_html__( 'Right: keep every right row (blank where there is no match)', '404ops-data-tables' ) . '</option>';
		echo '<option value="' . esc_attr( JoinSpec::FULL ) . '">' . esc_html__( 'Full: keep every row of both tables', '404ops-data-tables' ) . '</option>';
		echo '</select></td></tr>';

		foreach ( array(
			JoinSpec::SIDE_LEFT  => array( $left, __( 'Left key', '404ops-data-tables' ) ),
			JoinSpec::SIDE_RIGHT => array( $right, __( 'Right key', '404ops-data-tables' ) ),
		) as $side => $meta ) {
			$this->render_key_select( 'join_' . $side . '_key', $meta[1], $meta[0], false );
		}
		for ( $n = 2; $n <= JoinSpec::MAX_KEYS; $n++ ) {
			/* translators: %d: key pair number (2 or 3). */
			$this->render_key_select( 'join_left_key_' . $n, sprintf( __( 'Left key %d (optional)', '404ops-data-tables' ), $n ), $left, true );
			/* translators: %d: key pair number (2 or 3). */
			$this->render_key_select( 'join_right_key_' . $n, sprintf( __( 'Right key %d (optional)', '404ops-data-tables' ), $n ), $right, true );
		}
		echo '<tr><th scope="row">' . esc_html__( 'Repeated right keys', '404ops-data-tables' ) . '</th><td><label><input type="checkbox" name="join_cardinality" value="' . esc_attr( JoinSpec::MANY ) . '" data-testid="csv-tables-join-many" /> ' . esc_html__( 'The right table may repeat keys (one-to-many or many-to-many): a left row is repeated once per matching right row.', '404ops-data-tables' ) . '</label></td></tr>';
		if ( VirtualJoin::available() ) {
			echo '<tr><th scope="row">' . esc_html__( 'Storage', '404ops-data-tables' ) . '</th><td><fieldset>';
			echo '<label><input type="radio" name="join_mode" value="' . esc_attr( JoinSpec::MATERIAL ) . '" checked="checked" data-testid="csv-tables-join-mode-stored" /> ' . esc_html__( 'Stored: build the rows now; rebuild by hand.', '404ops-data-tables' ) . '</label><br />';
			echo '<label><input type="radio" name="join_mode" value="' . esc_attr( JoinSpec::VIRTUAL ) . '" data-testid="csv-tables-join-mode-virtual" /> ' . sprintf(
				/* translators: %s: the maximum number of result rows. */
				esc_html__( 'Virtual: store no rows; compute the join each time a visitor views it (at most %s rows), so it is always current.', '404ops-data-tables' ),
				esc_html( number_format_i18n( VirtualJoin::MAX_ROWS ) )
			) . '</label>';
			echo '</fieldset></td></tr>';
		}
		echo '</table>';
		echo '<p class="description">' . esc_html__( 'Each key pair must be the same kind of column, text or number. Text keys match ignoring case and surrounding spaces, but not accents. With more than one key pair, every pair must match. Blank keys never match, not even each other.', '404ops-data-tables' ) . '</p>';

		foreach ( array(
			JoinSpec::SIDE_LEFT  => array( $left, __( 'Columns from the left table', '404ops-data-tables' ) ),
			JoinSpec::SIDE_RIGHT => array( $right, __( 'Columns from the right table', '404ops-data-tables' ) ),
		) as $side => $meta ) {
			echo '<fieldset><legend><strong>' . esc_html( $meta[1] ) . '</strong></legend>';
			echo '<table class="widefat striped" style="max-width:44em"><thead><tr><th scope="col">' . esc_html__( 'Include', '404ops-data-tables' ) . '</th><th scope="col">' . esc_html__( 'Column', '404ops-data-tables' ) . '</th><th scope="col">' . esc_html__( 'Label in the result', '404ops-data-tables' ) . '</th></tr></thead><tbody>';
			foreach ( $meta[0]->columns()->visible() as $column ) {
				$this->render_column_row( $side, $column );
			}
			echo '</tbody></table></fieldset>';
		}
		echo '<p class="description">' . sprintf(
			/* translators: %d: the maximum number of result columns. */
			esc_html__( 'At most %d columns in total. Only visible columns are offered. Values are copied as stored; type and currency are copied from the source column.', '404ops-data-tables' ),
			(int) JoinSpec::MAX_COLUMNS
		) . '</p>';

		echo '<p><button type="submit" class="button button-primary" data-testid="csv-tables-join-build">' . esc_html__( 'Build join', '404ops-data-tables' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * One key select: the table's visible text and number columns, with a
	 * "none" choice for an optional extra pair.
	 */
	private function render_key_select( string $field, string $label, TableDef $table, bool $optional ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $field ) . '" name="' . esc_attr( $field ) . '">';
		if ( $optional ) {
			echo '<option value="">' . esc_html__( '— none —', '404ops-data-tables' ) . '</option>';
		}
		foreach ( $table->columns()->visible() as $column ) {
			if ( null === JoinKey::kind_of( $column->type() ) ) {
				continue;
			}
			printf(
				'<option value="%s">%s</option>',
				esc_attr( $column->key() ),
				esc_html( $column->label() . ' (' . $column->type() . ')' )
			);
		}
		echo '</select></td></tr>';
	}

	private function render_column_row( string $side, ColumnDef $column ): void {
		$id = 'join_' . $side . '_cols_' . $column->key();
		echo '<tr><td><input type="checkbox" id="' . esc_attr( $id ) . '" name="join_' . esc_attr( $side ) . '_cols[]" value="' . esc_attr( $column->key() ) . '" checked="checked" /></td>';
		echo '<td><label for="' . esc_attr( $id ) . '">' . esc_html( $column->label() ) . '</label></td>';
		echo '<td><input type="text" name="join_' . esc_attr( $side ) . '_label[' . esc_attr( $column->key() ) . ']" maxlength="' . (int) JoinSpec::MAX_LABEL . '" value="' . esc_attr( $column->label() ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s: source column label. */ __( 'Label for %s', '404ops-data-tables' ), $column->label() ) ) . '" /></td></tr>';
	}

	/**
	 * The joins already built, with their condition.
	 */
	private function render_existing(): void {
		$joins = array();
		foreach ( $this->tables->all( TableRepository::MAX_LIMIT ) as $table ) {
			if ( Sources::JOIN === $table->source_type() ) {
				$joins[] = $table;
			}
		}
		if ( array() === $joins ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Existing joins', '404ops-data-tables' ) . '</h2>';
		echo '<table class="widefat striped" data-testid="csv-tables-join-list"><thead><tr><th scope="col">' . esc_html__( 'Table', '404ops-data-tables' ) . '</th><th scope="col">' . esc_html__( 'Condition', '404ops-data-tables' ) . '</th><th scope="col">' . esc_html__( 'Rows', '404ops-data-tables' ) . '</th></tr></thead><tbody>';
		foreach ( $joins as $table ) {
			$state = JoinGuard::state(
				$table,
				function ( int $id ): ?TableDef {
					return $this->tables->find( $id );
				}
			);
			$rows  = VirtualJoin::applies( $table ) ? __( 'computed when viewed', '404ops-data-tables' ) : number_format_i18n( $table->row_count() );
			echo '<tr><td><a href="' . esc_url( Menu::page_url( Menu::SLUG_EDIT, array( 'table' => $table->id() ) ) ) . '">' . esc_html( $table->name() ) . '</a></td><td>' . esc_html( self::state_label( $state ) ) . '</td><td>' . esc_html( $rows ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Rebuild a join from the "Rebuild join" link under its name on the All Tables screen. Row ids are new after a rebuild, so hidden rows and per-cell styles set on the join table itself do not carry over.', '404ops-data-tables' ) . '</p>';
	}

	public static function state_label( string $state ): string {
		switch ( $state ) {
			case JoinGuard::STATE_STALE:
				return __( 'Stale: a source table changed since it was built. It still shows what it showed; rebuild to update it.', '404ops-data-tables' );
			case JoinGuard::STATE_DARK:
				return __( 'Unavailable to visitors: a source table\'s hidden rows or columns changed, or a source is gone. Rebuild to restore it.', '404ops-data-tables' );
			case JoinGuard::STATE_BROKEN:
				return __( 'Unavailable to visitors: the join definition is missing or unreadable.', '404ops-data-tables' );
			default:
				return __( 'Up to date', '404ops-data-tables' );
		}
	}

	/**
	 * @return array<int,TableDef> id => table, newest first, joinable tables only.
	 */
	private function eligible_tables(): array {
		$out = array();
		foreach ( $this->tables->all( TableRepository::MAX_LIMIT ) as $table ) {
			if ( null === JoinEligibility::refusal( $table ) ) {
				$out[ $table->id() ] = $table;
			}
		}

		return $out;
	}
}
