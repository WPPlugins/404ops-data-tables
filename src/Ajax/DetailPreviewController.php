<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Ajax;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\QueryException;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Frontend\ChildTables;
use Ops404DataTables\Frontend\DetailTemplate;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The detail-template editor's live preview (rich detail templates, first
 * slice): the admin's CURRENT, unsaved textarea and one chosen row, rendered
 * by the SAME server-side path a visitor's detail uses.
 *
 * NO SECOND COPY OF THE GRAMMAR. The browser never substitutes anything: it
 * posts the text, this action runs DetailTemplate::sanitize() (the save
 * gate) and DetailTemplate::compose() (the renderer every destination
 * shares), and the browser shows what came back. A preview that could
 * disagree with the page is worse than none, and the only way to make that
 * impossible is to have one implementation.
 *
 * A HIDDEN ROW IS NEVER PREVIEWED. The hidden-row contract (Table\HiddenRows)
 * is that the detail of a row a table hides is unreachable everywhere a
 * visitor could read; a preview is where an admin would be most tempted to
 * "just look", and the admin already has the grid for that. The answer for a
 * hidden row is a notice and NOTHING of its data, so the preview cannot
 * become the place a hidden row's values are rendered through a template. A
 * row outside the table or its live batch is refused outright.
 *
 * Registered on `wp_ajax_` ONLY, nonce first, capability second -- the
 * GridController / AiAuthoringController convention. Read-only: it writes
 * nothing, not even the draft.
 *
 * @since 3.14.0
 */
final class DetailPreviewController {

	public const ACTION = 'ops404_dt_detail_preview';
	public const NONCE  = 'ops404_dt_detail_preview';

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( ?TableRepository $tables = null, ?RowRepository $rows = null ) {
		$this->tables = $tables ?? new TableRepository();
		$this->rows   = $rows ?? new RowRepository();
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ), 10 );
	}

	public function handle(): void {
		check_ajax_referer( self::NONCE );

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You do not have permission to do that.', '404ops-data-tables' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- check_ajax_referer() ran above; the ids are absint()ed and the body is a template that DetailTemplate::sanitize() cleans before anything renders it, and is never echoed unescaped.
		$table_id = isset( $_POST['table'] ) ? absint( wp_unslash( $_POST['table'] ) ) : 0;
		$row_id   = isset( $_POST['row'] ) ? absint( wp_unslash( $_POST['row'] ) ) : 0;
		$body     = isset( $_POST['body'] ) && is_string( $_POST['body'] ) ? wp_unslash( $_POST['body'] ) : '';
		// The unsaved variant slots, gated by the SAME sanitize_variants() the save runs.
		$variants = isset( $_POST['variants'] ) && is_array( $_POST['variants'] ) ? wp_unslash( $_POST['variants'] ) : array();
		// phpcs:enable

		try {
			$payload = $this->preview( $table_id, $row_id, $body, $variants );
		} catch ( QueryException $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), $error->http_status() );
		}

		wp_send_json_success( $payload );
	}

	/**
	 * The whole answer, as data (public for the test tier; handle() only adds
	 * the nonce, the capability and the JSON envelope).
	 *
	 * `status` is one of: `ok` (html is the kses'd render -- '' for an empty
	 * template), `invalid` (the template names unknown keys, listed in
	 * `invalid`; nothing rendered), `hidden` (the chosen row is hidden from
	 * visitors; nothing of it rendered), `empty` (the table has no visible
	 * row to preview).
	 *
	 * `problems` describes every refusal in a sentence each -- the default
	 * body's tokens and each variant the save would refuse -- and `variant`
	 * says WHICH body rendered for this row (0 = the default, N = variant
	 * N), with `applied` the sentence the pane shows for it. A refused
	 * variant takes no part in the choice, exactly as it would not be saved.
	 *
	 * @param int          $table_id The table being edited.
	 * @param int          $row_id   The chosen row, or 0 for the first visible one.
	 * @param string       $body     The textarea's current text.
	 * @param array<mixed> $variants The variant slots' current values (as the form posts them).
	 * @return array{status:string,row:int,html:string,invalid:list<string>,message:string,problems:list<string>,variant:int,applied:string}
	 * @throws QueryException 404 for a table that is gone or a row that is not this table's live row.
	 */
	public function preview( int $table_id, int $row_id, string $body, array $variants = array() ): array {
		$table = $this->tables->find( $table_id );
		if ( null === $table ) {
			throw new QueryException( 'detail_preview_table_missing', esc_html__( 'This table no longer exists.', '404ops-data-tables' ), 404 );
		}

		$row = 0 === $row_id ? $this->first_visible_row( $table ) : $this->rows->find( $row_id );

		if ( 0 !== $row_id ) {
			// Scoped to THIS table's live batch, like every row read the
			// front end does: a row id from another table, or stranded in a
			// superseded batch, is simply not a row here.
			if ( null === $row || (int) $row['table_id'] !== $table->id() || (int) $row['batch_id'] !== $table->active_batch_id() ) {
				throw new QueryException( 'detail_preview_row_missing', esc_html__( 'That row is not in this table.', '404ops-data-tables' ), 404 );
			}
			if ( $table->hidden_rows()->contains( (int) $row['id'] ) ) {
				return $this->answer( 'hidden', (int) $row['id'], '', array(), __( 'This row is hidden from visitors, so its detail is never shown. Pick another row to preview.', '404ops-data-tables' ) );
			}
		}

		if ( null === $row ) {
			return $this->answer( 'empty', 0, '', array(), __( 'This table has no visible rows to preview.', '404ops-data-tables' ) );
		}

		$problems = DetailTemplate::problems( $body, $table );
		$clean    = DetailTemplate::sanitize( $body, $table );
		$checked  = DetailTemplate::sanitize_variants( $variants, $table );
		$refusals = array_merge( DetailTemplate::describe( $problems ), $checked['problems'] );
		if ( null === $clean ) {
			return $this->answer( 'invalid', (int) $row['id'], '', array_map( 'strval', array_keys( $problems ) ), __( 'The template uses a placeholder this table cannot fill, so it would not be saved.', '404ops-data-tables' ), $refusals );
		}
		if ( '' === $clean ) {
			return $this->answer( 'ok', (int) $row['id'], '', array(), __( 'No template: the detail shows what it does today.', '404ops-data-tables' ), $refusals );
		}

		$children = '';
		if ( null !== ChildTables::link( $table, $this->tables ) ) {
			// The child section a visitor would get for this row, editing
			// affordances held back (a preview has none to offer).
			$children = ( new ChildTables() )->section( $table, $row, $this->tables, false );
		}

		// The SAME choice every destination makes (DetailTemplate::select()),
		// over the unsaved default and the variants the save would keep.
		$chosen = DetailTemplate::select_from( $clean, $checked['variants'], $table, $row );
		if ( 0 === $chosen['index'] ) {
			$applied = array() === $checked['variants'] ? '' : __( 'Showing the default body: no variant matches this row.', '404ops-data-tables' );
		} else {
			$variant = $checked['variants'][ $chosen['index'] - 1 ] ?? array(
				'column' => '',
				'value'  => '',
				'body'   => '',
			);
			$column  = $table->columns()->get( $variant['column'] );
			$subject = DetailTemplate::LOCALE === $variant['column'] ? __( 'the site language', '404ops-data-tables' ) : ( null === $column ? $variant['column'] : $column->label() );
			$applied = sprintf(
				/* translators: 1: the variant's number, 2: what it matches on (a column label or "site language"), 3: the value it matches. */
				__( 'Showing variant %1$d: %2$s is “%3$s”.', '404ops-data-tables' ),
				$chosen['index'],
				$subject,
				$variant['value']
			);
		}

		// The same wp_kses_post() pass the drawer and the page apply to the
		// same markup.
		return $this->answer( 'ok', (int) $row['id'], wp_kses_post( DetailTemplate::compose( $chosen['body'], $table, $row, $children ) ), array(), '', $refusals, $chosen['index'], $applied );
	}

	/**
	 * The first row a visitor could see -- the batch's first row outside the
	 * hidden set -- so the default preview never lands on a hidden row.
	 *
	 * @return array<string,mixed>|null
	 */
	private function first_visible_row( TableDef $table ): ?array {
		$page = $this->rows->page( $table->id(), $table->active_batch_id(), 1, 0, $table->hidden_rows()->ids() );

		return $page[0] ?? null;
	}

	/**
	 * @param list<string> $invalid  The default body's offending tokens.
	 * @param list<string> $problems Every refusal, described.
	 * @return array{status:string,row:int,html:string,invalid:list<string>,message:string,problems:list<string>,variant:int,applied:string}
	 */
	private function answer( string $status, int $row, string $html, array $invalid, string $message, array $problems = array(), int $variant = 0, string $applied = '' ): array {
		return array(
			'status'   => $status,
			'row'      => $row,
			'html'     => $html,
			'invalid'  => $invalid,
			'message'  => $message,
			'problems' => $problems,
			'variant'  => $variant,
			'applied'  => $applied,
		);
	}
}
