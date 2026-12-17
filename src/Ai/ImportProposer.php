<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Ai;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\ColumnDef;
use Ops404DataTables\Table\ColumnSet;
use Ops404DataTables\Table\ColumnType;

defined( 'ABSPATH' ) || exit;

/**
 * dt#9 surface 1 -- "paste anything, get a typed table": an admin pastes
 * unstructured tabular text (CSV-ish, TSV, a table clipped off a web page)
 * on the Add New flow; the shared AI proposes columns and rows; THIS class
 * validates the proposal exactly as a manual import would have, stores it
 * server-side, and shows the admin a bounded preview. Nothing is written
 * until `accept()` runs, and accept goes through the SAME pipeline a manual
 * import uses -- `Importer::create_from_rows()` with an explicit mapped
 * ColumnSet -- so the AI can never produce a table state a manual import
 * could not have produced.
 *
 * WHAT THE PROMPT CARRIES: the pasted data and nothing else. No site name,
 * no admin email, no table inventory -- the paste is the whole user message.
 * Both parts of every request are asserted against exactly that in the
 * integration suite (the fake provider records the Request it saw).
 *
 * THE PROPOSAL'S LIFETIME is a 15-minute per-user transient holding the
 * validated columns and rows. The browser only ever holds a token. Accept
 * re-reads storage, re-checks the token and the shape invariants, imports
 * once, and deletes the proposal -- a stale or replayed token reads as
 * "expired", with nothing else revealed. This is why the preview the admin
 * approved IS the data the import writes: no client round-trip of rows that
 * could drift between preview and accept.
 *
 * BOUNDS (the AI path never widens what a manual import may do):
 *  - paste at most MAX_PASTE_BYTES (larger is refused, cap named);
 *  - at most MAX_COLUMNS columns and MAX_ROWS rows (more rows are CAPPED
 *    with an explicit note, never silently dropped -- the preview shows the
 *    exact rows accept will write);
 *  - the reply itself is refused outright if it claims far more than the
 *    row bound (a runaway reply is a bug to report, not data to trim).
 *
 * @since 3.4.0
 */
final class ImportProposer {

	/** Largest paste accepted, in bytes. */
	public const MAX_PASTE_BYTES = 65536;

	/** Hard column bound for a proposal. */
	public const MAX_COLUMNS = 24;

	/** Hard row bound for a proposal (and therefore for the created table). */
	public const MAX_ROWS = 200;

	/** A reply claiming more rows than this is refused outright. */
	public const MAX_SCAN_ROWS = 1000;

	/** How many rows the preview shows; the rest are counted, not hidden. */
	public const PREVIEW_ROWS = 25;

	/** Proposal lifetime, in seconds. */
	public const TTL = 15 * MINUTE_IN_SECONDS;

	/** Per-user transient key (.'_' . user id). */
	public const TRANSIENT = 'ops404_dt_ai_import';

	/**
	 * The fixed system contract. Asks for exactly the JSON shape
	 * `validate()` enforces, names the allowed column types (the same
	 * closed world `ColumnType` defines -- the AI gets no way to invent a
	 * type the manual pipeline could not have produced), and gives the one
	 * honest escape hatch for non-tabular paste.
	 */
	public const SYSTEM = <<<'SYSTEM'
You convert pasted, unstructured tabular data into a JSON table proposal.
Respond with ONLY a JSON object -- no prose, no markdown fences -- of exactly this shape:

{"name": "<short table name>", "columns": [{"label": "<column label>", "type": "<column type>"}], "rows": [["<value>", "<value>"]]}

Rules:
- "type" for each column must be exactly one of: text, number, currency, date, time, url, image, email.
- "rows" is an array of arrays; every row must contain exactly one string value per column, in column order.
- Every value must come from the pasted data. Never invent, complete, or repair values.
- Use "" for a cell the pasted data leaves blank.
- If the pasted text contains no tabular data at all, respond with {"error": "not_tabular"}.
SYSTEM;

	/**
	 * Builds the proposal from pasted text.
	 *
	 * @param string        $paste   The raw pasted text.
	 * @param string        $name    Admin-supplied table name (may be empty).
	 * @param callable(string,string,int):(string|\WP_Error)|null $completion Test seam; defaults to the WordPress AI connector.
	 * @return array<string,mixed> The preview payload (token, name, columns,
	 *                row_count, preview_rows, rejected, capped, preview_truncated).
	 * @throws ImportException On every refusal -- bad input, no connection,
	 *                malformed or invalid AI reply. Nothing is stored on a refusal.
	 */
	public function propose( string $paste, string $name, ?callable $completion = null ): array {
		if ( '' === trim( $paste ) ) {
			throw new ImportException( esc_html__( 'Paste some data first — the AI has nothing to shape into a table.', '404ops-data-tables' ) );
		}

		if ( strlen( $paste ) > self::MAX_PASTE_BYTES ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: 1: paste size in KB, 2: maximum paste size in KB. */
						__( 'That paste is %1$s KB; at most %2$s KB can be proposed at once. Split the data and import it in parts.', '404ops-data-tables' ),
						number_format_i18n( (int) ceil( strlen( $paste ) / 1024 ) ),
						number_format_i18n( (int) ( self::MAX_PASTE_BYTES / 1024 ) )
					)
				)
			);
		}

		if ( ! mb_check_encoding( $paste, 'UTF-8' ) || false !== strpos( $paste, "\0" ) ) {
			throw new ImportException( esc_html__( 'Paste valid UTF-8 text.', '404ops-data-tables' ) );
		}

		// Sanitize each field separately so TSV delimiters and empty cells survive.
		$paste = implode( "\n", array_map( static function ( string $line ): string {
			return implode( "\t", array_map( 'sanitize_text_field', explode( "\t", $line ) ) );
		}, explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $paste ) ) ) );
		if ( '' === trim( $paste ) ) {
			throw new ImportException( esc_html__( 'Paste some table data first.', '404ops-data-tables' ) );
		}

		// THE WHOLE user message is the paste, framed so the model cannot
		// confuse instruction from data. No site secrets ride along.
		$user = "Convert the pasted data below into the JSON table proposal described.\n"
			. "=== PASTED DATA ===\n" . $paste . "\n=== END PASTED DATA ===";

		$reply = JsonReply::take( $completion, self::SYSTEM, $user, 8000 );

		if ( isset( $reply['error'] ) ) {
			throw new ImportException( esc_html( (string) $reply['error'] ) );
		}

		$data = $reply['data'] ?? array();

		$payload = $this->validate( $data, $name );

		$token = wp_generate_password( 24, false, false );

		set_transient(
			self::TRANSIENT . '_' . get_current_user_id(),
			array(
				'token'   => $token,
				'payload' => $payload,
			),
			self::TTL
		);

		return $this->preview( $payload, $token );
	}

	/**
	 * Turns a proposal into a real table through the manual import
	 * pipeline. One-shot: the stored proposal is deleted whether the import
	 * succeeds or fails, so an accepted proposal can never be applied twice.
	 *
	 * @param string        $token    The token propose() returned.
	 * @param Importer|null $importer Test seam; default is the real pipeline.
	 * @return array{table_id:int,row_count:int,issue_count:int,redirect:string}
	 * @throws ImportException On expired/unknown token, failed re-validation,
	 *                or an import that wrote nothing.
	 */
	public function accept( string $token, ?Importer $importer = null ): array {
		$stored = get_transient( self::TRANSIENT . '_' . get_current_user_id() );

		$this->forget();

		if ( ! is_array( $stored ) || ! isset( $stored['token'], $stored['payload'] ) || ! is_array( $stored['payload'] ) ) {
			throw new ImportException( esc_html__( 'This proposal has expired. Paste the data and propose the table again.', '404ops-data-tables' ) );
		}

		if ( ! is_string( $stored['token'] ) || ! hash_equals( $stored['token'], $token ) ) {
			throw new ImportException( esc_html__( 'This proposal has expired. Paste the data and propose the table again.', '404ops-data-tables' ) );
		}

		// Defence in depth: propose() validated this payload before storing
		// it, and nothing else writes this transient -- but accept() never
		// trusts storage it did not just build, and the check is cheap at
		// these bounds.
		$payload = $this->validate( $stored['payload'], '' );

		$importer = $importer ?? new Importer( new TableRepository(), new \Ops404DataTables\Data\RowRepository() );

		$rows = $payload['rows'];

		$generator = ( static function ( array $rows ) {
			foreach ( $rows as $row ) {
				yield $row;
			}
		} )( $rows );

		// The mapped-import contract: explicit columns, no header row. The
		// same TypeDetector-validated ColumnSet shape every mapped source
		// uses; the same per-row width checks and batch write underneath.
		$result = $importer->create_from_rows(
			$generator,
			$payload['name'],
			Sources::MANUAL,
			'',
			false,
			'mdy',
			self::column_set( $payload['columns'] )
		);

		return array(
			'table_id'    => $result['table_id'],
			'row_count'   => $result['report']->rows(),
			'issue_count' => $result['report']->error_count(),
			'redirect'    => \Ops404DataTables\Admin\Menu::page_url(
				\Ops404DataTables\Admin\Menu::SLUG_EDIT,
				\Ops404DataTables\Admin\ImportScreen::redirect_args_for( $result )
			),
		);
	}

	/** Deletes the stored proposal, if any. */
	public function forget(): void {
		delete_transient( self::TRANSIENT . '_' . get_current_user_id() );
	}

	/**
	 * The bounded preview payload the admin reviews. `preview_rows` is the
	 * FIRST PREVIEW_ROWS rows of exactly what accept() will write; the
	 * remainder is counted in row_count and named by preview_truncated.
	 *
	 * @param array<string,mixed> $payload A validated payload.
	 * @param string              $token   The accept token to echo.
	 * @return array<string,mixed>
	 */
	public function preview( array $payload, string $token ): array {
		$rows = $payload['rows'];

		return array(
			'token'             => $token,
			'name'              => $payload['name'],
			'columns'           => $payload['columns'],
			'row_count'         => count( $rows ),
			'preview_rows'      => array_slice( $rows, 0, self::PREVIEW_ROWS ),
			'preview_truncated' => count( $rows ) > self::PREVIEW_ROWS,
			'rejected'          => $payload['rejected'],
			'capped'            => (bool) $payload['capped'],
		);
	}

	/**
	 * The validation matrix. Everything the manual pipeline would refuse,
	 * this refuses; everything it would repair with a report note, this
	 * refuses WITH the reason listed in the preview. Unknown column types
	 * are refused outright: `ColumnType` is a closed world and the AI does
	 * not get to widen it.
	 *
	 * @param mixed  $data The decoded AI reply (or stored payload on accept).
	 * @param string $name Fallback table name from the admin form.
	 * @return array{name:string,columns:array<int,array<string,string>>,rows:array<int,array<int,string>>,rejected:array<int,array{line:int,reason:string}>,capped:bool}
	 * @throws ImportException
	 */
	public function validate( $data, string $name ): array {
		if ( ! is_array( $data ) ) {
			throw new ImportException( esc_html__( 'The AI reply was not the expected data object, so nothing was proposed. Try again.', '404ops-data-tables' ) );
		}

		// The model's one honest refusal.
		if ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
			throw new ImportException( esc_html__( 'The pasted text does not look like tabular data, so the AI proposed nothing. Check the paste and try again.', '404ops-data-tables' ) );
		}

		$raw_columns = $data['columns'] ?? null;
		$raw_rows    = $data['rows'] ?? null;

		if ( ! is_array( $raw_columns ) || array() === $raw_columns || ! is_array( $raw_rows ) || array() === $raw_rows ) {
			throw new ImportException( esc_html__( 'The AI reply had no columns or no rows, so nothing was proposed. Try again.', '404ops-data-tables' ) );
		}

		if ( count( $raw_columns ) > self::MAX_COLUMNS ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: 1: proposed column count, 2: maximum column count. */
						__( 'The proposal has %1$d columns; at most %2$d can be created. Narrow the paste and try again.', '404ops-data-tables' ),
						count( $raw_columns ),
						self::MAX_COLUMNS
					)
				)
			);
		}

		if ( count( $raw_rows ) > self::MAX_SCAN_ROWS ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: 1: proposed row count, 2: maximum row count. */
						__( 'The proposal claims %1$d rows, far beyond the %2$d-row bound for AI imports. Split the paste and try again.', '404ops-data-tables' ),
						count( $raw_rows ),
						self::MAX_ROWS
					)
				)
			);
		}

		// Columns: labels sanitized (empty falls back to the manual
		// pipeline's own "Column N" convention), types checked against the
		// closed whitelist.
		$columns = array();
		$width   = 0;

		foreach ( array_values( $raw_columns ) as $index => $raw_column ) {
			if ( ! is_array( $raw_column ) ) {
				throw new ImportException(
					esc_html(
						sprintf(
						/* translators: %d: column position. */
							__( 'The AI reply did not describe column %d as an object, so nothing was proposed. Try again.', '404ops-data-tables' ),
							$index + 1
						)
					)
				);
			}

			$label = isset( $raw_column['label'] ) && is_scalar( $raw_column['label'] )
				? sanitize_text_field( (string) $raw_column['label'] )
				: '';
			$label = '' !== $label ? $label : sprintf( 'Column %d', $index + 1 );

			$type = isset( $raw_column['type'] ) && is_string( $raw_column['type'] ) ? $raw_column['type'] : '';

			if ( ! ColumnType::is_valid( $type ) ) {
				throw new ImportException(
					esc_html(
						sprintf(
						/* translators: 1: column label, 2: the invalid type the AI proposed. */
							__( 'The AI proposed an unsupported type (%2$s) for column "%1$s". Only text, number, currency, date, time, url, image and email exist. Nothing was proposed.', '404ops-data-tables' ),
							$label,
							'' === $type ? __( 'none', '404ops-data-tables' ) : sanitize_text_field( $type )
						)
					)
				);
			}

			$currency = isset( $raw_column['currency'] ) && is_string( $raw_column['currency'] )
				? sanitize_text_field( $raw_column['currency'] )
				: 'USD';

			$key = 'c' . ( $index + 1 );

			$columns[] = array(
				'key'      => $key,
				'label'    => $label,
				'type'     => $type,
				'currency' => $currency,
			);
			++$width;
		}

		// Rows: every value must be a scalar (cast to string and sanitized
		// exactly like the admin grid sanitizes a cell), every row exactly
		// one value per column. A wrong-width row is refused WITH its line
		// number -- the same repair-plus-report behaviour the manual import
		// reports, decided before anything is previewed.
		$rows     = array();
		$rejected = array();
		$capped   = false;

		foreach ( array_values( $raw_rows ) as $index => $raw_row ) {
			$line = $index + 1;

			if ( count( $rows ) >= self::MAX_ROWS ) {
				$capped = true;
				break;
			}

			if ( ! is_array( $raw_row ) ) {
				$rejected[] = array(
					'line'   => $line,
					'reason' => __( 'not a list of values', '404ops-data-tables' ),
				);
				continue;
			}

			if ( count( $raw_row ) !== $width ) {
				$rejected[] = array(
					'line'   => $line,
					/* translators: 1: expected value count, 2: actual value count. */
					'reason' => sprintf( __( 'expected %1$d values, found %2$d', '404ops-data-tables' ), $width, count( $raw_row ) ),
				);
				continue;
			}

			$row = array();
			foreach ( $raw_row as $value ) {
				$row[] = sanitize_textarea_field( is_scalar( $value ) ? (string) $value : '' );
			}
			$rows[] = $row;
		}

		if ( array() === $rows ) {
			throw new ImportException( esc_html__( 'Every proposed row was rejected as malformed, so nothing was proposed. Check the paste and try again.', '404ops-data-tables' ) );
		}

		$table_name = isset( $data['name'] ) && is_scalar( $data['name'] )
			? sanitize_text_field( (string) $data['name'] )
			: '';
		$table_name = '' !== $table_name ? $table_name : ( '' !== $name ? $name : __( 'Pasted table', '404ops-data-tables' ) );

		return array(
			'name'     => $table_name,
			'columns'  => $columns,
			'rows'     => $rows,
			'rejected' => $rejected,
			'capped'   => $capped,
		);
	}

	/**
	 * The stored payload back as a ColumnSet -- the same object shape the
	 * mapped manual import path builds.
	 *
	 * @param array<int,array<string,string>> $columns The stored/validated column list.
	 */
	public static function column_set( array $columns ): ColumnSet {
		$defs = array();
		foreach ( $columns as $column ) {
			$defs[] = new ColumnDef( $column['key'], $column['label'], $column['type'], $column['currency'] );
		}

		return new ColumnSet( $defs );
	}
}
