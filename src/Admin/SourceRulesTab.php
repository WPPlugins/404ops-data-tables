<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Edit\OverlayEdits;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\SourcePipeline;
use Ops404DataTables\Sync\FileRefreshService;
use Ops404DataTables\Table\OverlayPass;
use Ops404DataTables\Table\SourceOverlay;
use Ops404DataTables\Table\SourceTransforms;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The table editor's REFRESH RULES tab (dt#29): what happens to a re-readable
 * table's rows on every import and refresh.
 *
 *  1. LOCAL EDITS OVER THE SOURCE -- pick a key column and cell edits made in
 *     the data grid are kept by key and re-applied after every refresh
 *     (`Table\SourceOverlay`); conflicts and rows that left the source are
 *     listed here, each with "keep my edit" / "use the source".
 *  2. SOURCE TRANSFORMATIONS -- deterministic steps run over every source row
 *     before it lands (`Table\SourceTransforms`), with a PREVIEW before save:
 *     the first rows of the retained source file (or, for other sources, the
 *     stored rows, labelled as such), before and after.
 *  3. THE LAST REFRESH -- what the pipeline did: edits applied, retired, in
 *     conflict; merges re-applied or not.
 *
 * A STANDALONE tab (`TableEditorScreen::tabs()`): it renders outside the
 * editor's own form, and every form here posts to `admin-post.php` with this
 * tab's own nonce and the plugin capability -- never through
 * `TableEditorSaveHandler`, so an ordinary editor save can neither erase nor
 * forge the rules (they are dedicated-operation settings, written only by
 * `TableRepository::update_source_pipeline()`). Every handler redirects back
 * (PRG) with a one-shot notice. Offered only for tables whose source the
 * pipeline applies to (`SourcePipeline::supports()`).
 *
 * @since 3.28.0
 */
final class SourceRulesTab {

	public const SLUG   = 'source_rules';
	public const ACTION = 'ops404_dt_source_rules';
	public const NONCE  = 'ops404_dt_source_rules';

	/** Blank step rows offered below the saved ones. */
	private const BLANK_ROWS = 3;

	/** Rows shown in the preview. */
	private const PREVIEW_ROWS = 10;

	/** Pending local edits listed (the rest are counted). */
	private const LIST_PENDING = 200;

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( ?TableRepository $tables = null, ?RowRepository $rows = null ) {
		$this->tables = $tables ?? new TableRepository();
		$this->rows   = $rows ?? new RowRepository();
	}

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Whether the tab exists for this table.
	 */
	public static function applies( TableDef $table ): bool {
		return SourcePipeline::supports( $table );
	}

	/**
	 * @param array<string,string|int> $args Extra query args.
	 */
	public static function url( TableDef $table, array $args = array() ): string {
		return Menu::page_url(
			Menu::SLUG_EDIT,
			array(
				'table' => $table->id(),
				'tab'   => self::SLUG,
			) + $args
		);
	}

	/* ------------------------------------------------------------------ *
	 * Render                                                              *
	 * ------------------------------------------------------------------ */

	public function render( TableDef $table ): void {
		echo '<div data-testid="csv-tables-source-rules">';
		$this->notice( $table );
		echo '<p class="description">' . esc_html__( 'What happens to this table\'s rows every time its source is imported or refreshed.', '404ops-data-tables' ) . '</p>';

		$this->overlay_section( $table );
		$this->transforms_section( $table );
		$this->last_section( $table );
		echo '</div>';
	}

	private function notice( TableDef $table ): void {
		$key    = self::notice_key( $table );
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || ! is_string( $notice['message'] ?? null ) ) {
			return;
		}
		delete_transient( $key );

		\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice( 'ok' === ( $notice['type'] ?? '' ) ? 'success' : 'error', '<p>' . esc_html( $notice['message'] ) . '</p>', 'csv-tables-source-rules-notice' );
	}

	private function form_open( TableDef $table, string $op, string $testid ): void {
		printf( '<form method="post" action="%1$s" data-testid="%2$s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $testid ) );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="table" value="' . esc_attr( (string) $table->id() ) . '" />';
		echo '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />';
		wp_nonce_field( self::NONCE, 'rules_nonce' );
	}

	private function overlay_section( TableDef $table ): void {
		$overlay = SourceOverlay::from_array( $table->setting( SourceOverlay::SETTING ) );

		echo '<h2>' . esc_html__( 'Local edits over the source', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'A refresh replaces every row. Pick a key column — one whose value names the same row in every version of the source, like an SKU, an ID or an email — and cell edits made in the Data tab are kept by that key and put back after every refresh. If the source changed a cell you edited, the source value shows and your edit waits here for you to decide; nothing is dropped or overwritten silently. Rows still come from the source: add or delete them there.', '404ops-data-tables' ) . '</p>';

		$this->form_open( $table, $overlay->is_active() ? 'overlay_key' : 'overlay_on', 'csv-tables-overlay-form' );
		echo '<p><label for="ops404-dt-overlay-key">' . esc_html__( 'Key column', '404ops-data-tables' ) . '</label> <select id="ops404-dt-overlay-key" name="key" data-testid="csv-tables-overlay-key">';
		foreach ( $table->columns() as $col ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $col->key() ), selected( $col->key(), $overlay->key_column(), false ), esc_html( $col->label() ) );
		}
		echo '</select> ';
		if ( $overlay->is_active() ) {
			echo '<button type="submit" class="button" data-testid="csv-tables-overlay-change">' . esc_html__( 'Change key column', '404ops-data-tables' ) . '</button>';
		} else {
			echo '<button type="submit" class="button button-primary" data-testid="csv-tables-overlay-on">' . esc_html__( 'Keep local edits by this key', '404ops-data-tables' ) . '</button>';
		}
		echo '</p>';
		if ( $overlay->is_active() && $overlay->count() > 0 ) {
			echo '<p><label><input type="checkbox" name="discard" value="1" data-testid="csv-tables-overlay-change-discard" /> ' . esc_html(
				sprintf(
					/* translators: %d: number of local edits. */
					_n( 'Discard the %d local edit kept by the current key (required to change the key).', 'Discard the %d local edits kept by the current key (required to change the key).', $overlay->count(), '404ops-data-tables' ),
					$overlay->count()
				)
			) . '</label></p>';
		}
		echo '</form>';

		if ( ! $overlay->is_active() ) {
			return;
		}

		$column = $table->columns()->get( $overlay->key_column() );
		echo '<p data-testid="csv-tables-overlay-status">' . esc_html(
			sprintf(
				/* translators: 1: key column label, 2: number of local edits kept. */
				_n( 'On: edits are kept by "%1$s". %2$d local edit is kept.', 'On: edits are kept by "%1$s". %2$d local edits are kept.', $overlay->count(), '404ops-data-tables' ),
				null !== $column ? $column->label() : $overlay->key_column(),
				$overlay->count()
			)
		) . '</p>';

		$this->pending_list( $table, $overlay );

		$this->form_open( $table, 'overlay_off', 'csv-tables-overlay-off-form' );
		echo '<p>';
		if ( $overlay->count() > 0 ) {
			echo '<label><input type="checkbox" name="discard" value="1" data-testid="csv-tables-overlay-off-discard" /> ' . esc_html__( 'Discard every local edit (required to turn this off while edits are kept; the next refresh then shows the source values)', '404ops-data-tables' ) . '</label><br />';
		}
		echo '<button type="submit" class="button" data-testid="csv-tables-overlay-off">' . esc_html__( 'Turn off local edits', '404ops-data-tables' ) . '</button></p>';
		echo '</form>';
	}

	private function pending_list( TableDef $table, SourceOverlay $overlay ): void {
		$pending = $overlay->pending();
		if ( array() === $pending ) {
			return;
		}

		echo '<h3>' . esc_html__( 'Edits waiting for review', '404ops-data-tables' ) . '</h3>';
		echo '<table class="widefat striped o4o-table" data-testid="csv-tables-overlay-pending"><thead><tr>';
		foreach ( array( __( 'Key', '404ops-data-tables' ), __( 'Column', '404ops-data-tables' ), __( 'Source value you edited', '404ops-data-tables' ), __( 'Your value', '404ops-data-tables' ), __( 'Source value now', '404ops-data-tables' ), __( 'Decide', '404ops-data-tables' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( array_slice( $pending, 0, self::LIST_PENDING ) as $entry ) {
			$column   = $table->columns()->get( $entry['col'] );
			$conflict = SourceOverlay::STATE_CONFLICT === $entry['st'];
			echo '<tr>';
			echo '<td><code>' . esc_html( $entry['key'] ) . '</code></td>';
			echo '<td>' . esc_html( null !== $column ? $column->label() : $entry['col'] ) . '</td>';
			echo '<td>' . esc_html( $entry['b'] ) . '</td>';
			echo '<td>' . esc_html( $entry['v'] ) . '</td>';
			echo '<td>' . ( $conflict ? esc_html( $entry['s'] ) : '<em>' . esc_html__( 'This row is no longer in the source (or the column was removed).', '404ops-data-tables' ) . '</em>' ) . '</td>';
			echo '<td>';
			$this->form_open( $table, 'resolve', 'csv-tables-overlay-resolve' );
			echo '<input type="hidden" name="key" value="' . esc_attr( $entry['key'] ) . '" />';
			echo '<input type="hidden" name="col" value="' . esc_attr( $entry['col'] ) . '" />';
			if ( $conflict ) {
				echo '<button type="submit" class="button" name="choice" value="keep" data-testid="csv-tables-overlay-keep">' . esc_html__( 'Keep my edit', '404ops-data-tables' ) . '</button> ';
				echo '<button type="submit" class="button" name="choice" value="source" data-testid="csv-tables-overlay-use-source">' . esc_html__( 'Use the source', '404ops-data-tables' ) . '</button>';
			} else {
				echo '<button type="submit" class="button" name="choice" value="source" data-testid="csv-tables-overlay-discard">' . esc_html__( 'Discard my edit', '404ops-data-tables' ) . '</button>';
			}
			echo '</form></td></tr>';
		}
		echo '</tbody></table>';

		if ( count( $pending ) > self::LIST_PENDING ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %d: number of further edits waiting for review. */
					_n( '%d more edit waits for review; resolve these first.', '%d more edits wait for review; resolve these first.', count( $pending ) - self::LIST_PENDING, '404ops-data-tables' ),
					count( $pending ) - self::LIST_PENDING
				)
			) . '</p>';
		}
	}

	private function transforms_section( TableDef $table ): void {
		$saved   = SourceTransforms::from_array( $table->setting( SourceTransforms::SETTING ) );
		$preview = get_transient( self::preview_key( $table ) );
		$steps   = is_array( $preview ) ? SourceTransforms::from_array( $preview )->to_array() : $saved->to_array();

		echo '<h2>' . esc_html__( 'Source transformations', '404ops-data-tables' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Steps run over every source row, in order, before it lands — on every import and refresh. They only ever rewrite cells of this table\'s own columns; a value a step does not understand is left as it is.', '404ops-data-tables' ) . '</p>';

		foreach ( $saved->broken( $table->columns() ) as $index => $key ) {
			\Ops404\DataTables\Vendor\Ops404\Ui\Render::notice(
				'warning',
				'<p>' . esc_html(
					sprintf(
						/* translators: 1: 1-based step number, 2: column key. */
						__( 'Step %1$d names a column this table no longer has (%2$s), so it is skipped. Fix or remove it.', '404ops-data-tables' ),
						$index,
						$key
					)
				) . '</p>',
				'csv-tables-transform-broken'
			);
		}

		$this->form_open( $table, 'transforms', 'csv-tables-transforms-form' );
		echo '<table class="widefat o4o-table" data-testid="csv-tables-transform-steps"><thead><tr>';
		foreach ( array( __( 'Step', '404ops-data-tables' ), __( 'Column', '404ops-data-tables' ), __( 'Settings', '404ops-data-tables' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$rows = min( SourceTransforms::MAX_STEPS, count( $steps ) + self::BLANK_ROWS );
		for ( $i = 0; $i < $rows; $i++ ) {
			$this->step_row( $table, $i, $steps[ $i ] ?? array() );
		}
		echo '</tbody></table>';
		echo '<p><button type="submit" class="button" name="choice" value="preview" data-testid="csv-tables-transforms-preview">' . esc_html__( 'Preview', '404ops-data-tables' ) . '</button> ';
		echo '<button type="submit" class="button button-primary" name="choice" value="save" data-testid="csv-tables-transforms-save">' . esc_html__( 'Save steps', '404ops-data-tables' ) . '</button></p>';
		echo '</form>';

		if ( is_array( $preview ) ) {
			$this->preview_table( $table, SourceTransforms::from_array( $preview ) );
		}
	}

	/**
	 * @param array<string,string|bool> $step
	 */
	private function step_row( TableDef $table, int $i, array $step ): void {
		$ops  = array(
			''                           => __( '— none —', '404ops-data-tables' ),
			SourceTransforms::OP_TRIM    => __( 'Trim spaces', '404ops-data-tables' ),
			SourceTransforms::OP_CASE    => __( 'Change case', '404ops-data-tables' ),
			SourceTransforms::OP_REPLACE => __( 'Find and replace (exact text)', '404ops-data-tables' ),
			SourceTransforms::OP_NUMBER  => __( 'Normalise numbers', '404ops-data-tables' ),
			SourceTransforms::OP_DATE    => __( 'Normalise dates to YYYY-MM-DD', '404ops-data-tables' ),
			SourceTransforms::OP_SPLIT   => __( 'Split into another column', '404ops-data-tables' ),
			SourceTransforms::OP_JOIN    => __( 'Join another column in', '404ops-data-tables' ),
			SourceTransforms::OP_FILL    => __( 'Fill blanks', '404ops-data-tables' ),
		);
		$name = static function ( string $field ) use ( $i ): string {
			return 'steps[' . $i . '][' . $field . ']';
		};
		$val  = static function ( string $field ) use ( $step ): string {
			return isset( $step[ $field ] ) && ! is_bool( $step[ $field ] ) ? (string) $step[ $field ] : '';
		};
		$on   = static function ( string $field ) use ( $step ): bool {
			return ! empty( $step[ $field ] );
		};

		echo '<tr data-testid="csv-tables-transform-step">';
		printf( '<td><select name="%1$s" aria-label="%2$s">', esc_attr( $name( 'op' ) ), esc_attr( sprintf( /* translators: %d: step number. */ __( 'Step %d operation', '404ops-data-tables' ), $i + 1 ) ) );
		foreach ( $ops as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $value, $val( 'op' ), false ), esc_html( $label ) );
		}
		echo '</select></td>';

		printf( '<td><select name="%1$s" aria-label="%2$s"><option value="">%3$s</option>', esc_attr( $name( 'col' ) ), esc_attr( sprintf( /* translators: %d: step number. */ __( 'Step %d column', '404ops-data-tables' ), $i + 1 ) ), esc_html__( '(every column — trim and replace only)', '404ops-data-tables' ) );
		foreach ( $table->columns() as $col ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $col->key() ), selected( $col->key(), $val( 'col' ), false ), esc_html( $col->label() ) );
		}
		echo '</select></td><td>';

		printf( '<label>%1$s <select name="%2$s">', esc_html__( 'Case', '404ops-data-tables' ), esc_attr( $name( 'mode' ) ) );
		foreach ( array(
			'upper'    => __( 'UPPER', '404ops-data-tables' ),
			'lower'    => __( 'lower', '404ops-data-tables' ),
			'title'    => __( 'Title Case', '404ops-data-tables' ),
			'sentence' => __( 'Sentence case', '404ops-data-tables' ),
		) as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $value, $val( 'mode' ), false ), esc_html( $label ) );
		}
		echo '</select></label> ';
		printf( '<label>%1$s <input type="text" class="small-text" name="%2$s" value="%3$s" maxlength="%4$d" /></label> ', esc_html__( 'Find', '404ops-data-tables' ), esc_attr( $name( 'find' ) ), esc_attr( $val( 'find' ) ), absint( SourceTransforms::MAX_TEXT ) );
		printf( '<label>%1$s <input type="text" class="small-text" name="%2$s" value="%3$s" maxlength="%4$d" /></label> ', esc_html__( 'Replace with / fill with', '404ops-data-tables' ), esc_attr( $name( 'with' ) ), esc_attr( $val( 'with' ) ), absint( SourceTransforms::MAX_TEXT ) );
		printf( '<label><input type="checkbox" name="%1$s" value="1"%2$s /> %3$s</label> ', esc_attr( $name( 'whole' ) ), checked( $on( 'whole' ), true, false ), esc_html__( 'Whole cell only', '404ops-data-tables' ) );
		printf( '<label><input type="checkbox" name="%1$s" value="1"%2$s /> %3$s</label> ', esc_attr( $name( 'ci' ) ), checked( $on( 'ci' ), true, false ), esc_html__( 'Ignore case', '404ops-data-tables' ) );
		printf( '<label><input type="checkbox" name="%1$s" value="1"%2$s /> %3$s</label><br />', esc_attr( $name( 'collapse' ) ), checked( $on( 'collapse' ), true, false ), esc_html__( 'Also collapse inner spaces', '404ops-data-tables' ) );

		printf( '<label>%1$s <select name="%2$s">', esc_html__( 'Decimal mark', '404ops-data-tables' ), esc_attr( $name( 'decimal' ) ) );
		foreach ( array(
			'.' => __( '1,234.56', '404ops-data-tables' ),
			',' => __( '1.234,56', '404ops-data-tables' ),
		) as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $value, $val( 'decimal' ), false ), esc_html( $label ) );
		}
		echo '</select></label> ';
		printf( '<label>%1$s <select name="%2$s">', esc_html__( 'Dates are written', '404ops-data-tables' ), esc_attr( $name( 'order' ) ) );
		foreach ( array(
			'dmy' => __( 'day/month/year', '404ops-data-tables' ),
			'mdy' => __( 'month/day/year', '404ops-data-tables' ),
			'ymd' => __( 'year/month/day', '404ops-data-tables' ),
		) as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $value, $val( 'order' ), false ), esc_html( $label ) );
		}
		echo '</select></label><br />';
		printf( '<label>%1$s <select name="%2$s"><option value="">%3$s</option>', esc_html__( 'Other column (split into / join from)', '404ops-data-tables' ), esc_attr( $name( 'other' ) ), esc_html__( '— none —', '404ops-data-tables' ) );
		foreach ( $table->columns() as $col ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $col->key() ), selected( $col->key(), $val( 'other' ), false ), esc_html( $col->label() ) );
		}
		echo '</select></label> ';
		printf( '<label>%1$s <input type="text" class="small-text" name="%2$s" value="%3$s" maxlength="%4$d" /></label> ', esc_html__( 'Separator', '404ops-data-tables' ), esc_attr( $name( 'sep' ) ), esc_attr( $val( 'sep' ) ), absint( SourceTransforms::MAX_SEPARATOR ) );
		printf( '<label><input type="checkbox" name="%1$s" value="1"%2$s /> %3$s</label>', esc_attr( $name( 'clear' ) ), checked( $on( 'clear' ), true, false ), esc_html__( 'Empty the other column after joining', '404ops-data-tables' ) );
		echo '</td></tr>';
	}

	private function preview_table( TableDef $table, SourceTransforms $steps ): void {
		$sample = ( new FileRefreshService( $this->tables, $this->rows, new Importer( $this->tables, $this->rows ) ) )->sample( $table, self::PREVIEW_ROWS );
		$from   = __( 'The first rows of the source file as it is now, before and after these steps.', '404ops-data-tables' );
		if ( null === $sample ) {
			$sample = array();
			foreach ( $this->rows->page( $table->id(), $table->active_batch_id(), self::PREVIEW_ROWS, 0 ) as $row ) {
				$sample[] = $row['data'];
			}
			$from = __( 'The first rows as stored now — they already include the steps saved at the last refresh — before and after these steps. The source itself is read at the next refresh.', '404ops-data-tables' );
		}

		echo '<div data-testid="csv-tables-transform-preview"><h3>' . esc_html__( 'Preview', '404ops-data-tables' ) . '</h3>';
		echo '<p class="description">' . esc_html( $from ) . ' ' . esc_html__( 'Changed cells are marked. Nothing is saved until you save the steps.', '404ops-data-tables' ) . '</p>';
		echo '<div style="overflow-x:auto"><table class="widefat striped o4o-table"><thead><tr>';
		foreach ( $table->columns() as $col ) {
			echo '<th scope="col">' . esc_html( $col->label() ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $sample as $before ) {
			$after = $steps->apply( $before );
			echo '<tr>';
			foreach ( $table->columns() as $col ) {
				$old = (string) ( $before[ $col->key() ] ?? '' );
				$new = (string) ( $after[ $col->key() ] ?? '' );
				echo $old === $new
					? '<td>' . esc_html( $new ) . '</td>'
					: '<td><del>' . esc_html( $old ) . '</del><br /><mark>' . esc_html( $new ) . '</mark></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';

		$this->form_open( $table, 'transforms_commit', 'csv-tables-transforms-commit-form' );
		echo '<p><button type="submit" class="button button-primary" name="choice" value="save" data-testid="csv-tables-transforms-commit">' . esc_html__( 'Save these steps', '404ops-data-tables' ) . '</button> ';
		echo '<button type="submit" class="button" name="choice" value="discard" data-testid="csv-tables-transforms-discard-preview">' . esc_html__( 'Discard the preview', '404ops-data-tables' ) . '</button></p></form></div>';
	}

	private function last_section( TableDef $table ): void {
		$last = $table->setting( SourcePipeline::LAST );
		if ( ! is_array( $last ) || ! is_string( $last['at'] ?? null ) ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Last refresh', '404ops-data-tables' ) . '</h2>';
		echo '<ul data-testid="csv-tables-source-rules-last">';
		echo '<li>' . esc_html( sprintf( /* translators: %s: date and time. */ __( 'Ran at %s.', '404ops-data-tables' ), $last['at'] ) ) . '</li>';
		if ( isset( $last['applied'] ) ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: 1: applied, 2: retired, 3: conflicts, 4: rows gone. */
					__( 'Local edits: %1$d re-applied, %2$d retired (the source now agrees), %3$d in conflict, %4$d on rows no longer in the source.', '404ops-data-tables' ),
					(int) $last['applied'],
					(int) ( $last['retired'] ?? 0 ),
					(int) ( $last['conflicts'] ?? 0 ),
					(int) ( $last['orphans'] ?? 0 )
				)
			) . '</li>';
		}
		echo '<li>' . esc_html(
			sprintf(
				/* translators: 1: merges re-applied, 2: merges that could not be. */
				__( 'Merged cells: %1$d re-applied, %2$d could not be.', '404ops-data-tables' ),
				(int) ( $last['merges_kept'] ?? 0 ),
				(int) ( $last['merges_dropped'] ?? 0 )
			)
		) . '</li>';
		echo '</ul>';
	}

	/* ------------------------------------------------------------------ *
	 * Handle (admin-post)                                                 *
	 * ------------------------------------------------------------------ */

	public function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ), 403 );
		}

		check_admin_referer( self::NONCE, 'rules_nonce' );

		$table = $this->tables->find( isset( $_POST['table'] ) ? absint( wp_unslash( $_POST['table'] ) ) : 0 );
		if ( null === $table || ! self::applies( $table ) ) {
			wp_die( esc_html__( 'That table no longer exists, or its source takes no refresh rules.', '404ops-data-tables' ), 404 );
		}

		$op     = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$choice = isset( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';

		switch ( $op ) {
			case 'overlay_on':
			case 'overlay_key':
				$result = $this->overlay_on( $table );
				break;
			case 'overlay_off':
				$result = $this->overlay_off( $table );
				break;
			case 'resolve':
				$result = $this->resolve( $table, $choice );
				break;
			case 'transforms':
				$result = 'preview' === $choice ? $this->transforms_preview( $table ) : $this->transforms_save( $table, self::posted_steps() );
				break;
			case 'transforms_commit':
				$stored = get_transient( self::preview_key( $table ) );
				delete_transient( self::preview_key( $table ) );
				$result = 'save' === $choice && is_array( $stored ) ? $this->transforms_save( $table, $stored ) : array( 'ok', __( 'Preview discarded. The saved steps are unchanged.', '404ops-data-tables' ) );
				break;
			default:
				$result = array( 'error', __( 'Unknown action.', '404ops-data-tables' ) );
		}

		set_transient(
			self::notice_key( $table ),
			array(
				'type'    => $result[0],
				'message' => $result[1],
			),
			MINUTE_IN_SECONDS * 5
		);

		// nosemgrep: php.symfony.security.audit.symfony-non-literal-redirect.symfony-non-literal-redirect -- NOT Symfony's redirect(); self::url() builds an admin URL from a fixed page slug and the table's integer id.
		if ( wp_safe_redirect( self::url( $table ) ) ) {
			exit;
		}
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private function overlay_on( TableDef $table ): array {
		$key     = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified the nonce.
		$discard = isset( $_POST['discard'] ) && '1' === sanitize_key( wp_unslash( $_POST['discard'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified the nonce.
		$column  = $table->columns()->get( $key );
		if ( null === $column ) {
			return array( 'error', __( 'Pick one of this table\'s columns as the key.', '404ops-data-tables' ) );
		}

		$current = SourceOverlay::from_array( $table->setting( SourceOverlay::SETTING ) );
		if ( $current->is_active() && $current->key_column() === $key ) {
			return array( 'ok', __( 'Local edits are already kept by that column.', '404ops-data-tables' ) );
		}
		if ( $current->count() > 0 && ! $discard ) {
			return array( 'error', __( 'Local edits are kept by the current key column. Tick "Discard" to change the key: edits kept by one column cannot be matched by another.', '404ops-data-tables' ) );
		}

		// The key must already identify every row: unique and non-blank,
		// checked over the stored rows exactly as a refresh checks the source.
		$pass = new OverlayPass( SourceOverlay::keyed( $key ) );
		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
			$pass->row( $row['data'] );
			$error = $pass->error();
			if ( null !== $error ) {
				return array( 'error', html_entity_decode( wp_strip_all_tags( SourcePipeline::key_error( $table, SourceOverlay::keyed( $key ), $error )->getMessage() ), ENT_QUOTES ) );
			}
		}

		$stored = $this->tables->update_source_pipeline(
			$table->id(),
			static function () use ( $key ): array {
				return array( SourceOverlay::SETTING => SourceOverlay::keyed( $key )->to_array() );
			}
		);

		return $stored
			? array(
				'ok',
				sprintf(
					/* translators: %s: column label. */
					__( 'Local edits are now kept by "%s". Edit cells in the Data tab; they are re-applied after every refresh.', '404ops-data-tables' ),
					$column->label()
				),
			)
			: array( 'error', __( 'That change could not be saved. Reload the page and try again.', '404ops-data-tables' ) );
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private function overlay_off( TableDef $table ): array {
		$discard = isset( $_POST['discard'] ) && '1' === sanitize_key( wp_unslash( $_POST['discard'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified the nonce.
		$current = SourceOverlay::from_array( $table->setting( SourceOverlay::SETTING ) );
		if ( $current->count() > 0 && ! $discard ) {
			return array( 'error', __( 'Local edits are still kept. Tick "Discard every local edit" to turn this off.', '404ops-data-tables' ) );
		}

		$stored = $this->tables->update_source_pipeline(
			$table->id(),
			static function (): array {
				return array( SourceOverlay::SETTING => SourceOverlay::off()->to_array() );
			}
		);

		return $stored
			? array( 'ok', __( 'Local edits are off. The table refuses cell edits again, and the next refresh shows the source as it is.', '404ops-data-tables' ) )
			: array( 'error', __( 'That change could not be saved. Reload the page and try again.', '404ops-data-tables' ) );
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private function resolve( TableDef $table, string $choice ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- handle() verified the nonce. The key is matched EXACTLY against stored overlay keys (a sanitizer would change the value it must match) and is never output unescaped; it is bounded below.
		$key = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? mb_substr( wp_unslash( $_POST['key'] ), 0, SourceOverlay::MAX_KEY ) : '';
		$col = isset( $_POST['col'] ) ? sanitize_key( wp_unslash( $_POST['col'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() verified the nonce.

		$result = ( new OverlayEdits( $this->tables, $this->rows ) )->resolve( $table, $key, $col, 'keep' === $choice );
		if ( true !== $result ) {
			return array( 'error', $result->get_error_message() );
		}

		return array( 'ok', 'keep' === $choice ? __( 'Your edit is back in the table, and will be re-applied after refreshes against the current source value.', '404ops-data-tables' ) : __( 'The local edit was discarded; the cell shows the source value.', '404ops-data-tables' ) );
	}

	/**
	 * Only recognized scalar fields are unslashed. Every field is validated by
	 * `SourceTransforms::sanitize()`; the literal text fields (find, replace,
	 * separator) keep their spacing because they are matched literally
	 * -- markup is removed before they reach the transformation engine.
	 *
	 * @return array<int,mixed>
	 */
	private static function posted_steps(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- handle() verified the nonce. Only allowlisted strings reach wp_unslash() and the field-specific sanitizer below.
		$raw = isset( $_POST['steps'] ) && is_array( $_POST['steps'] ) ? array_slice( $_POST['steps'], 0, SourceTransforms::MAX_STEPS + 1 ) : array();

		$out = array();
		foreach ( $raw as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}
			$clean = array();
			foreach ( $step as $field => $value ) {
				if ( ! in_array( $field, array( 'op', 'col', 'collapse', 'mode', 'find', 'with', 'whole', 'ci', 'decimal', 'order', 'other', 'sep', 'clear' ), true ) || ! is_string( $value ) ) {
					continue;
				}
				$text = wp_unslash( $value );
				$clean[ $field ] = in_array( $field, array( 'find', 'with', 'sep' ), true ) ? self::literal_text( $text ) : sanitize_text_field( $text );
			}
			$out[] = $clean;
		}

		return $out;
	}

	/** WordPress strips tags and their script/style contents. Keep intentional delimiter spaces. */
	private static function literal_text( string $value ): string {
		$value = wp_kses_no_null( wp_check_invalid_utf8( $value ) );
		if ( ! preg_match( '/^([ \t]*)(.*?)([ \t]*)$/sD', $value, $parts ) ) {
			return '';
		}
		return $parts[1] . wp_strip_all_tags( $parts[2] ) . $parts[3];
	}

	/**
	 * @return array{0:string,1:string}
	 */
	private function transforms_preview( TableDef $table ): array {
		$result = SourceTransforms::sanitize( self::posted_steps(), $table->columns() );
		if ( array() !== $result['errors'] ) {
			return array( 'error', self::errors_sentence( $result['errors'] ) );
		}

		set_transient( self::preview_key( $table ), $result['transforms']->to_array(), HOUR_IN_SECONDS );

		return array( 'ok', __( 'Preview below. Nothing is saved until you save the steps.', '404ops-data-tables' ) );
	}

	/**
	 * @param array<int,mixed> $steps
	 * @return array{0:string,1:string}
	 */
	private function transforms_save( TableDef $table, array $steps ): array {
		$result = SourceTransforms::sanitize( $steps, $table->columns() );
		if ( array() !== $result['errors'] ) {
			return array( 'error', self::errors_sentence( $result['errors'] ) );
		}

		delete_transient( self::preview_key( $table ) );
		$transforms = $result['transforms'];
		$stored     = $this->tables->update_source_pipeline(
			$table->id(),
			static function () use ( $transforms ): array {
				return array( SourceTransforms::SETTING => $transforms->to_array() );
			}
		);

		if ( ! $stored ) {
			return array( 'error', __( 'The steps could not be saved. Reload the page and try again.', '404ops-data-tables' ) );
		}

		return array(
			'ok',
			$transforms->is_empty()
				? __( 'No steps are saved: the source lands as it is.', '404ops-data-tables' )
				: sprintf(
					/* translators: %d: number of steps. */
					_n( '%d step saved. It runs at the next import or refresh.', '%d steps saved. They run at the next import or refresh.', $transforms->count(), '404ops-data-tables' ),
					$transforms->count()
				),
		);
	}

	/**
	 * @param list<array{step:int,code:string}> $errors
	 */
	private static function errors_sentence( array $errors ): string {
		$reasons = array(
			SourceTransforms::ERROR_TOO_MANY       => sprintf( /* translators: %d: the most steps a table keeps. */ __( 'a table keeps at most %d steps', '404ops-data-tables' ), SourceTransforms::MAX_STEPS ),
			SourceTransforms::ERROR_UNKNOWN_OP     => __( 'that is not a step this plugin knows', '404ops-data-tables' ),
			SourceTransforms::ERROR_COLUMN_MISSING => __( 'it names a column this table does not have', '404ops-data-tables' ),
			SourceTransforms::ERROR_COLUMN_NEEDED  => __( 'pick the column it works on', '404ops-data-tables' ),
			SourceTransforms::ERROR_FIND_EMPTY     => __( 'say what text to find', '404ops-data-tables' ),
			SourceTransforms::ERROR_TEXT_LONG      => sprintf( /* translators: %d: characters. */ __( 'its text is longer than %d characters', '404ops-data-tables' ), SourceTransforms::MAX_TEXT ),
			SourceTransforms::ERROR_SEPARATOR      => sprintf( /* translators: %d: characters. */ __( 'a split needs a separator of 1 to %d characters', '404ops-data-tables' ), SourceTransforms::MAX_SEPARATOR ),
			SourceTransforms::ERROR_SAME_COLUMN    => __( 'the other column must be a different column', '404ops-data-tables' ),
			SourceTransforms::ERROR_BAD_OPTION     => __( 'one of its settings is not a choice it offers', '404ops-data-tables' ),
		);

		$parts = array();
		foreach ( $errors as $error ) {
			$parts[] = sprintf(
				/* translators: 1: 1-based step number, 2: the reason. */
				__( 'step %1$d: %2$s', '404ops-data-tables' ),
				$error['step'],
				$reasons[ $error['code'] ] ?? $error['code']
			);
		}

		return sprintf(
			/* translators: %s: semicolon-separated list of problems. */
			__( 'Nothing was saved — %s.', '404ops-data-tables' ),
			implode( '; ', $parts )
		);
	}

	private static function preview_key( TableDef $table ): string {
		return 'ops404_dt_rules_preview_' . get_current_user_id() . '_' . $table->id();
	}

	private static function notice_key( TableDef $table ): string {
		return 'ops404_dt_rules_notice_' . get_current_user_id() . '_' . $table->id();
	}
}
