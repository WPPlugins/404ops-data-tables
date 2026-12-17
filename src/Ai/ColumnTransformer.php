<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Ai;

use Ops404DataTables\Admin\Menu;
use Ops404DataTables\Data\BatchWriter;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\ColumnType;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * dt#9 surface 2 -- "Transform with AI..." on an existing TEXT column: the
 * admin describes a transform in plain language ("split into first and last
 * name", "normalize these phone numbers", "categorize"), the AI proposes the
 * transformed values, the admin reviews old -> new per row, and accept
 * writes through the row CAS path -- the same
 * `RowRepository::update_row()` compare-and-swap the public editing surface
 * uses, scoped to the table's live batch and pinned to the `edit_revision`
 * each row had when it was proposed.
 *
 * THE CAS IS THE WHOLE SAFETY STORY for the gap between preview and apply.
 * Every sampled row's `edit_revision` is captured at propose time. If an
 * admin (or a sync, or anything else) touched that row in between, its
 * revision has moved, the CAS write answers 'stale' for it, and the apply
 * reports the split -- stored / stale / missing -- instead of clobbering.
 * A transform proposal is a proposal about rows THAT WERE; the rows that
 * ARE decide.
 *
 * BOUNDS AND BLINDNESS, deliberately:
 *  - at most MAX_ROWS rows are sampled (a column longer than that is
 *    previewed as a bounded sample, with the sample size and the total both
 *    shown -- this slice does not silently extend a transform past what the
 *    admin reviewed). A longer column is worked through in BATCHES (dt#29):
 *    propose() takes an `$offset` (a multiple of MAX_ROWS) and answers the
 *    batch's row range and the next batch's offset. Every batch is its own
 *    propose (one provider call, on an explicit click), its own preview and
 *    its own explicit apply through the same CAS -- the admin asks for the
 *    next batch only after applying this one, and nothing
 *    ever advances by itself;
 *  - blank cells are never sent and never rewritten -- a transform edits
 *    values the admin saw, and "categorize this column" must not invent a
 *    category for an empty cell;
 *  - the prompt carries the instruction, the column's label, and that
 *    column's values -- no other columns, no other tables, no site secrets.
 *
 * Only TEXT columns are transformable. A phone-number clean-up of a NUMBER
 * column is a type error the type system already models; the button does
 * not offer it and the endpoint refuses it even if a request is crafted.
 *
 * @since 3.4.0
 */
final class ColumnTransformer {

	/** Rows sampled (and rewritten) per proposal. */
	public const MAX_ROWS = 100;

	/** How many old -> new pairs the preview shows. */
	public const PREVIEW_ROWS = 20;

	/** Longest instruction accepted, in characters. */
	public const MAX_INSTRUCTION = 300;

	/** Proposal lifetime, in seconds. */
	public const TTL = 15 * MINUTE_IN_SECONDS;

	/** Per-user transient key (.'_' . user id). */
	public const TRANSIENT = 'ops404_dt_ai_transform';

	/**
	 * The fixed system contract. Demands a positional, same-length list and
	 * forbids invention -- the two failure modes that would turn a
	 * "normalize phones" ask into silent data corruption.
	 */
	public const SYSTEM = <<<'SYSTEM'
You rewrite the values of one spreadsheet column according to a short instruction.
Respond with ONLY a JSON object -- no prose, no markdown fences -- of exactly this shape:

{"values": ["<rewritten value>", "<rewritten value>"]}

Rules:
- "values" must contain exactly the same number of values as the numbered input list, in the same order: output value i is the rewrite of input value i.
- Each output is derived from its input and the instruction alone. Never invent facts the input does not contain.
- If the instruction cannot be applied to the values at all, respond with {"error": "impossible"}.
SYSTEM;

	private TableRepository $tables;
	private RowRepository $rows;

	/** @var callable(string,string,int):(string|\WP_Error)|null */
	private $completion;

	/**
	 * @param callable(string,string,int):(string|\WP_Error)|null $completion Test seam; defaults to the WordPress AI connector.
	 */
	public function __construct( TableRepository $tables, RowRepository $rows, ?callable $completion = null ) {
		$this->tables     = $tables;
		$this->rows       = $rows;
		$this->completion = $completion;
	}

	/**
	 * Proposes transformed values for one text column.
	 *
	 * @param TableDef $table       The table being edited.
	 * @param string   $column_key  The column to transform.
	 * @param string   $instruction Plain-language instruction from the admin.
	 * @param int      $offset      The batch window's first row (0-based, a
	 *                              multiple of MAX_ROWS); 0 is the first
	 *                              batch. The payload adds window_first /
	 *                              window_last (1-based row positions) and
	 *                              next_offset (0 when this is the last batch).
	 * @return array<string,mixed> The preview payload (token, column, sample
	 *                old/new pairs, sampled/total counts, preview_truncated).
	 * @throws ImportException On every refusal. Nothing is stored on a refusal.
	 */
	public function propose( TableDef $table, string $column_key, string $instruction, int $offset = 0 ): array {
		if ( Sources::PRIVATE_JSON === $table->source_type() ) {
			// The same refusal GridController makes for every write op: the
			// next refresh would replace a transformed cell, so the grid
			// never offers the edit in the first place.
			throw new ImportException( esc_html__( 'This table mirrors an API. Edit the source system, then refresh; local edits would be replaced by the next refresh.', '404ops-data-tables' ) );
		}

		$column = $table->columns()->get( $column_key );

		if ( null === $column ) {
			throw new ImportException( esc_html__( 'That column does not exist on this table.', '404ops-data-tables' ) );
		}

		if ( ColumnType::TEXT !== $column->type() ) {
			throw new ImportException( esc_html__( 'Only text columns can be transformed with AI.', '404ops-data-tables' ) );
		}

		$instruction = sanitize_text_field( $instruction );

		if ( '' === $instruction ) {
			throw new ImportException( esc_html__( 'Describe the transform in plain language first.', '404ops-data-tables' ) );
		}

		if ( mb_strlen( $instruction ) > self::MAX_INSTRUCTION ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %d: maximum instruction length in characters. */
						__( 'Keep the instruction under %d characters.', '404ops-data-tables' ),
						self::MAX_INSTRUCTION
					)
				)
			);
		}

		$total = $this->rows->count( $table->id(), $table->active_batch_id() );

		if ( $offset < 0 || 0 !== $offset % self::MAX_ROWS || ( $offset > 0 && $offset >= $total ) ) {
			throw new ImportException( esc_html__( 'That batch of rows does not exist any more. Preview the transform again from the first rows.', '404ops-data-tables' ) );
		}

		// Blank cells never enter the prompt and never leave the row: a
		// transform edits values the admin was shown, and an empty cell has
		// no value to faithfully rewrite. A batch whose cells are ALL blank
		// is skipped to the next one that has values (database reads only --
		// the provider is asked about nothing it would not rewrite).
		$pairs = array();
		while ( true ) {
			$sampled = $this->rows->page( $table->id(), $table->active_batch_id(), self::MAX_ROWS, $offset );
			foreach ( $sampled as $row ) {
				$old = (string) ( $row['data'][ $column_key ] ?? '' );
				if ( '' === trim( $old ) ) {
					continue;
				}
				$pairs[] = array(
					'row_id'          => (int) $row['id'],
					'expect_revision' => (int) $row['edit_revision'],
					'old'             => $old,
				);
			}
			if ( array() !== $pairs || $offset + self::MAX_ROWS >= $total ) {
				break;
			}
			$offset += self::MAX_ROWS;
		}

		if ( array() === $pairs ) {
			throw new ImportException( esc_html__( 'That column has no values to transform.', '404ops-data-tables' ) );
		}

		$window_last = min( $total, $offset + self::MAX_ROWS );

		// THE user message: the instruction, the column's label, and the
		// column's values, numbered positionally. No other columns, no site
		// details.
		$lines = array(
			'Instruction: ' . $instruction,
			'Column: ' . $column->label(),
			'Rewrite each numbered value below.',
			'=== VALUES ===',
		);
		foreach ( $pairs as $index => $pair ) {
			$lines[] = ( $index + 1 ) . '. ' . $pair['old'];
		}
		$lines[] = '=== END VALUES ===';

		$reply = JsonReply::take( $this->completion, self::SYSTEM, implode( "\n", $lines ), 8000 );

		// Two distinct failure layers: take()'s own 'error' is plumbing (no
		// JSON object came back); a decoded object carrying 'error' is the
		// model's one honest refusal, with 'impossible' as the contract's
		// reserved value.
		if ( isset( $reply['error'] ) ) {
			throw new ImportException( esc_html( (string) $reply['error'] ) );
		}

		$data = $reply['data'] ?? array();

		if ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
			throw new ImportException(
				'impossible' === $data['error']
					? esc_html__( 'The AI could not apply that instruction to this column. Nothing was changed.', '404ops-data-tables' )
					: esc_html( $data['error'] )
			);
		}

		$values = $data['values'] ?? null;

		if ( ! is_array( $values ) || count( $values ) !== count( $pairs ) ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: 1: values returned, 2: values expected. */
						__( 'The AI returned %1$d values for %2$d rows. Nothing was changed.', '404ops-data-tables' ),
						is_array( $values ) ? count( $values ) : 0,
						count( $pairs )
					)
				)
			);
		}

		$cells = array();
		foreach ( $pairs as $index => $pair ) {
			$new = sanitize_textarea_field( is_scalar( $values[ $index ] ) ? (string) $values[ $index ] : '' );

			$cells[] = array(
				'row_id'          => $pair['row_id'],
				'expect_revision' => $pair['expect_revision'],
				'old'             => $pair['old'],
				'new'             => $new,
			);
		}

		$token = wp_generate_password( 24, false, false );

		set_transient(
			self::TRANSIENT . '_' . get_current_user_id(),
			array(
				'token'      => $token,
				'table_id'   => $table->id(),
				'column_key' => $column_key,
				'cells'      => $cells,
			),
			self::TTL
		);

		return array(
			'token'             => $token,
			'column_key'        => $column_key,
			'column_label'      => $column->label(),
			'instruction'       => $instruction,
			'total_rows'        => $total,
			'sampled_rows'      => count( $cells ),
			'preview_truncated' => count( $cells ) > self::PREVIEW_ROWS,
			'preview_rows'      => array_slice( $cells, 0, self::PREVIEW_ROWS ),
			'window_first'      => $offset + 1,
			'window_last'       => $window_last,
			'next_offset'       => $window_last < $total ? $offset + self::MAX_ROWS : 0,
		);
	}

	/**
	 * Applies a proposal through the row CAS path. One-shot, like the
	 * import accept: the proposal is deleted before the writes start, so a
	 * retry is always a fresh propose, never a blind replay.
	 *
	 * @param string $token The token propose() returned.
	 * @return array{stored:int,stale:int,missing:int,error:int}
	 * @throws ImportException On expired/unknown token, or if the table or
	 *                column the proposal was made against no longer exists.
	 */
	public function accept( string $token ): array {
		$stored = get_transient( self::TRANSIENT . '_' . get_current_user_id() );

		$this->forget();

		if ( ! is_array( $stored ) || ! isset( $stored['token'], $stored['table_id'], $stored['column_key'], $stored['cells'] ) ) {
			throw new ImportException( esc_html__( 'This proposal has expired. Preview the transform again.', '404ops-data-tables' ) );
		}

		if ( ! is_string( $stored['token'] ) || ! hash_equals( $stored['token'], $token ) ) {
			throw new ImportException( esc_html__( 'This proposal has expired. Preview the transform again.', '404ops-data-tables' ) );
		}

		$table = $this->tables->find( (int) $stored['table_id'] );

		if ( null === $table || null === $table->columns()->get( (string) $stored['column_key'] ) ) {
			throw new ImportException( esc_html__( 'The table or column this proposal was made against has changed. Preview the transform again.', '404ops-data-tables' ) );
		}

		$column_key = (string) $stored['column_key'];
		$columns    = $table->columns();
		$caster     = $table->caster();

		$counts = array(
			'stored'  => 0,
			'stale'   => 0,
			'missing' => 0,
			'error'   => 0,
		);

		foreach ( (array) $stored['cells'] as $cell ) {
			if ( ! is_array( $cell ) || ! isset( $cell['row_id'], $cell['expect_revision'], $cell['new'] ) ) {
				++$counts['error'];
				continue;
			}

			$row = $this->rows->find( (int) $cell['row_id'] );

			if ( null === $row || $row['table_id'] !== $table->id() ) {
				++$counts['missing'];
				continue;
			}

			$data                = $row['data'];
			$data[ $column_key ] = (string) $cell['new'];

			$outcome = $this->rows->update_row(
				(int) $cell['row_id'],
				$data,
				BatchWriter::search_blob( $data, $columns, $caster ),
				(int) $cell['expect_revision']
			);

			// 'stale' is a FEATURE here, reported, not retried: the row
			// changed since the admin previewed it, and re-applying a
			// transform against a value nobody previewed is exactly the
			// clobber the CAS exists to prevent.
			if ( isset( $counts[ $outcome ] ) ) {
				++$counts[ $outcome ];
			} else {
				++$counts['error'];
			}
		}

		if ( $counts['stored'] > 0 ) {
			// Same post-write bookkeeping GridController does after its
			// cell writes, so fingerprint-bound caches and the row count
			// see a transform exactly as they see a manual edit.
			$this->tables->bump_revision( $table->id() );
			$this->tables->set_active_batch( $table->id(), $table->active_batch_id(), $this->rows->count( $table->id(), $table->active_batch_id() ) );
		}

		return $counts;
	}

	/** Deletes the stored proposal, if any. */
	public function forget(): void {
		delete_transient( self::TRANSIENT . '_' . get_current_user_id() );
	}
}
