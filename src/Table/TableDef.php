<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Table;

use Ops404DataTables\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One table's definition, hydrated from a `ops404_dt_tables` row.
 *
 * `fingerprint()` mixes the table ID, its revision, and its column fingerprint.
 * The ID is in there deliberately and must stay: a sibling plugin bound its AI
 * approval tokens to a content-only fingerprint, so two different empty targets
 * hashed identically and a token proposed against one could be replayed against
 * the other. That was a live, exploitable finding. Two DIFFERENT empty tables
 * must never fingerprint alike.
 *
 * @since 0.1.0
 */
final class TableDef {

	private int $id;
	private string $name;
	private string $slug;
	private string $source_type;
	private string $source_ref;
	private ColumnSet $columns;
	/** @var array<string,mixed> */
	private array $settings;
	private int $active_batch_id;
	private int $row_count;
	private int $revision;
	private string $sync_schedule;
	private string $sync_new_cols;
	private ?string $next_sync_at;
	/** Memoized normalizations of two settings read once per ROW by the renderer (a TableDef is immutable). */
	private ?CellSpans $cell_spans_memo     = null;
	private ?HiddenRows $hidden_rows_memo   = null;
	private ?FixedLayout $fixed_layout_memo = null;

	/** @var array<string,int>|null */
	private ?array $fixed_end_positions_memo = null;
	/** @var array<string,int>|null */
	private ?array $fixed_positions_memo = null;
	private ?string $last_sync_at;
	private string $last_status;
	private string $last_error;
	private int $next_col_seq;
	private bool $is_template;
	/** The admin-only folder label (dt#21); '' is Unfiled. See Table\Folder. */
	private string $folder;

	/**
	 * @param array<string,mixed> $settings
	 */
	public function __construct(
		int $id,
		string $name,
		string $slug,
		string $source_type,
		string $source_ref,
		ColumnSet $columns,
		array $settings,
		int $active_batch_id,
		int $row_count,
		int $revision,
		string $sync_schedule,
		string $sync_new_cols,
		?string $next_sync_at,
		?string $last_sync_at,
		string $last_status,
		string $last_error,
		int $next_col_seq,
		bool $is_template,
		string $folder = ''
	) {
		$this->id              = $id;
		$this->name            = $name;
		$this->slug            = $slug;
		$this->source_type     = $source_type;
		$this->source_ref      = $source_ref;
		$this->columns         = $columns;
		$this->settings        = array_merge( Settings::table_defaults(), $settings );
		$this->settings['public_server_paging'] = Settings::public_server_paging( $settings );
		$this->active_batch_id = $active_batch_id;
		$this->row_count       = $row_count;
		$this->revision        = $revision;
		$this->sync_schedule   = $sync_schedule;
		$this->sync_new_cols   = $sync_new_cols;
		$this->next_sync_at    = $next_sync_at;
		$this->last_sync_at    = $last_sync_at;
		$this->last_status     = $last_status;
		$this->last_error      = $last_error;
		$this->next_col_seq    = $next_col_seq;
		$this->is_template     = $is_template;
		$this->folder          = $folder;
	}

	/**
	 * @param array<string,mixed> $row
	 */
	public static function from_row( array $row ): self {
		$settings = json_decode( isset( $row['settings_json'] ) ? (string) $row['settings_json'] : '{}', true );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(string) ( $row['name'] ?? '' ),
			(string) ( $row['slug'] ?? '' ),
			(string) ( $row['source_type'] ?? 'manual' ),
			(string) ( $row['source_ref'] ?? '' ),
			ColumnSet::from_json( isset( $row['columns_json'] ) ? (string) $row['columns_json'] : '[]' ),
			is_array( $settings ) ? $settings : array(),
			(int) ( $row['active_batch_id'] ?? 0 ),
			(int) ( $row['row_count'] ?? 0 ),
			(int) ( $row['revision'] ?? 0 ),
			(string) ( $row['sync_schedule'] ?? 'manual' ),
			(string) ( $row['sync_new_cols'] ?? 'add' ),
			isset( $row['next_sync_at'] ) ? (string) $row['next_sync_at'] : null,
			isset( $row['last_sync_at'] ) ? (string) $row['last_sync_at'] : null,
			(string) ( $row['last_status'] ?? '' ),
			(string) ( $row['last_error'] ?? '' ),
			(int) ( $row['next_col_seq'] ?? 1 ),
			(bool) ( $row['is_template'] ?? false ),
			(string) ( $row['folder'] ?? '' )
		);
	}

	public function id(): int {
		return $this->id;
	}

	public function name(): string {
		return $this->name;
	}

	public function slug(): string {
		return $this->slug;
	}

	public function source_type(): string {
		return $this->source_type;
	}

	public function source_ref(): string {
		return $this->source_ref;
	}

	public function columns(): ColumnSet {
		return $this->columns;
	}

	/** @return array<string,mixed> */
	public function settings(): array {
		return $this->settings;
	}

	/** @return mixed */
	public function setting( string $key ) {
		return $this->settings[ $key ] ?? null;
	}

	/**
	 * The rows hidden from visitors (dt#23 / P12), normalized on every read
	 * -- a stored value of the wrong shape is an empty set, never a fatal.
	 */
	public function hidden_rows(): HiddenRows {
		if ( null === $this->hidden_rows_memo ) {
			$this->hidden_rows_memo = HiddenRows::from_array( $this->setting( HiddenRows::SETTING ) );
		}

		return $this->hidden_rows_memo;
	}

	/**
	 * The merged-column map (dt#23 / P12 slice 2), normalized on every read.
	 */
	public function cell_spans(): CellSpans {
		if ( null === $this->cell_spans_memo ) {
			$this->cell_spans_memo = CellSpans::from_array( $this->setting( CellSpans::SETTING ) );
		}

		return $this->cell_spans_memo;
	}

	/**
	 * The fixed header / fixed columns layout (dt#21 / P10), normalized on
	 * every read -- a stored value of the wrong shape is the inactive layout.
	 */
	public function fixed_layout(): FixedLayout {
		if ( null === $this->fixed_layout_memo ) {
			$this->fixed_layout_memo = FixedLayout::from_array( $this->setting( FixedLayout::SETTING ) );
		}

		return $this->fixed_layout_memo;
	}

	/**
	 * Column key => 1-based pin position, for the columns that stick. Read
	 * once per CELL by the renderer, so it is computed once per table.
	 *
	 * @return array<string,int>
	 */
	public function fixed_positions(): array {
		if ( null === $this->fixed_positions_memo ) {
			$this->fixed_positions_memo = array_flip( array_map( 'strval', $this->fixed_layout()->fixed_keys( $this->columns ) ) );
			foreach ( $this->fixed_positions_memo as $key => $index ) {
				$this->fixed_positions_memo[ $key ] = $index + 1;
			}
		}

		return $this->fixed_positions_memo;
	}

	/**
	 * Column key => 1-based END pin position (1 = the column at the end
	 * edge), for the trailing columns that stick (dt#29). Computed once per
	 * table, like `fixed_positions()`.
	 *
	 * @return array<string,int>
	 */
	public function fixed_end_positions(): array {
		if ( null === $this->fixed_end_positions_memo ) {
			$this->fixed_end_positions_memo = array();
			foreach ( $this->fixed_layout()->end_keys( $this->columns ) as $index => $key ) {
				$this->fixed_end_positions_memo[ (string) $key ] = $index + 1;
			}
		}

		return $this->fixed_end_positions_memo;
	}

	public function active_batch_id(): int {
		return $this->active_batch_id;
	}

	public function row_count(): int {
		return $this->row_count;
	}

	public function revision(): int {
		return $this->revision;
	}

	public function sync_schedule(): string {
		return $this->sync_schedule;
	}

	public function sync_new_cols(): string {
		return $this->sync_new_cols;
	}

	public function next_sync_at(): ?string {
		return $this->next_sync_at;
	}

	public function last_sync_at(): ?string {
		return $this->last_sync_at;
	}

	public function last_status(): string {
		return $this->last_status;
	}

	public function last_error(): string {
		return $this->last_error;
	}

	public function next_col_seq(): int {
		return $this->next_col_seq;
	}

	public function is_template(): bool {
		return $this->is_template;
	}

	/** The table's folder label, '' for Unfiled. Admin organisation only (Table\Folder). */
	public function folder(): string {
		return $this->folder;
	}

	public function caster(): TypeCaster {
		return new TypeCaster( (string) ( $this->settings['date_order'] ?? 'mdy' ) );
	}

	/**
	 * Identity + content. See this class's own docblock for why the ID is in
	 * the digest and must stay there.
	 */
	public function fingerprint(): string {
		return hash( 'sha256', 'tbl1:' . $this->id . ':' . $this->revision . ':' . $this->columns->fingerprint() );
	}
}
