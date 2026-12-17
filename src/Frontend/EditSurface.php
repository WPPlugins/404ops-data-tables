<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Frontend;

use Ops404DataTables\Edit\EditPolicy;
use Ops404DataTables\Edit\SourceGate;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * The RENDER half of the public editing surface (P01): everything about
 * the editing UI a page's MARKUP may carry, computed here once per render
 * through EditPolicy -- never inferred client-side from data.
 *
 * What this class answers is purely "which affordances may exist"; whether
 * a write LANDS is Edit\EditPolicy + Frontend\EditController's boundary,
 * unchanged. A stale or forged copy of this markup can at worst show a
 * visitor controls whose requests the server refuses -- the same degrade-
 * not-die stance the usage beacon takes. That is also why, exactly like
 * the removed paging nonce documented in Renderer::wrapper_attributes(),
 * nothing here mints a credential: the config is derived from the request's
 * verified identity, and a page-served copy that outlives a session change
 * fails loudly at the boundary instead of silently succeeding.
 *
 * The entire server-side surface of the UI is two shapes:
 *
 *  1. ONE wrapper attribute, `data-edit`, carrying
 *     {enabled:true, actorKind:'editor'|'owner', writableColumns:[...]}.
 *     Emitted ONLY for a table that is edit-enabled, has at least one
 *     writable column, and whose current visitor EditPolicy would let
 *     write at all (an editor, or an own-row actor on a table with an
 *     ownership column). Anonymous visitors NEVER get one -- not even an
 *     enabled:false stub -- so an anonymous render is byte-identical to
 *     a pre-P01 render, the pinned degradation contract.
 *
 *  2. PER-ROW markers, only on rows the actor may touch, and only when
 *     the config exists at all: `data-rev` (the row's CURRENT
 *     edit_revision -- the CAS token assets/js/table.js must name back on
 *     every update/delete) and, for own-row actors, `data-own-row="1"`
 *     (the server's owns_row() answer; the ownership VALUE never reaches
 *     the markup, so the client can never learn or forge it).
 *
 * SERVER-MODE tables carry the same config, and their per-row identity
 * travels in two forms. The server-RENDERED first page bakes markers
 * exactly as above (its rows are whole RowRepository shapes). Every
 * FETCHED page (Frontend\PageController) is different: its `rows[].html`
 * must stay byte-identical for every actor, so the markers cannot be
 * baked -- instead the route answers ONE additive structured array,
 * `edit_rows`, keyed by row id, each entry this class's row_identity()
 * answer for the row. It is computed through the SAME EditPolicy path as
 * row_attributes() below -- one policy, two transports -- and the client
 * binds the fetched rows' affordances from it. A response without the
 * array (anonymous, editing off, nothing writable -- every answer
 * for_table() refuses) is unchanged on the wire, the same pinned
 * degradation contract the wrapper attribute follows.
 *
 * The SPREADSHEET grid (dt#17) needs nothing new either: on a paged table
 * it is PAGE-SCOPED (dt#29) -- assets/js/table.js grids exactly the rows of
 * the fetched page that carry an identity from this class (baked markers or
 * the `edit_rows` map), saves each through the same per-row CAS route, and
 * freezes paging/search/sort and the structural add/delete operations while
 * it is open. The authorization is this config's, unchanged.
 *
 * @since 1.10.0
 */
final class EditSurface {

	/** The actor kinds the config can name; mirrors EditPolicy's two writer kinds. */
	public const ACTOR_EDITOR = 'editor';
	public const ACTOR_OWNER  = 'owner';

	/** Hard cap on the writable-column list -- EditPolicy::MAX_CELLS's bound. */
	public const MAX_COLUMNS = 64;

	private string $actor;

	/** @var string[] Writable column keys, in the table's configured order. */
	private array $columns;

	/** @var array{kind:string,value:string}|null From EditPolicy::visitor_identity(), captured once per render. */
	private ?array $identity;

	/**
	 * @param string[]                                  $columns Writable column keys, in the table's configured order.
	 * @param array{kind:string,value:string}|null      $identity From EditPolicy::visitor_identity().
	 */
	private function __construct( string $actor, array $columns, ?array $identity ) {
		$this->actor    = $actor;
		$this->columns  = $columns;
		$this->identity = $identity;
	}

	/**
	 * The surface for THIS request, or null when the page may carry no
	 * editing affordance at all (edit disabled, nothing writable,
	 * anonymous, or a non-editor on a table with no ownership column --
	 * the last because such a visitor can never write).
	 */
	public static function for_table( TableDef $table ): ?self {
		if ( ! EditPolicy::enabled( $table ) ) {
			return null;
		}

		// THE edited-imported-row contract (P02), the same gate the write
		// surfaces ask: a table whose source this plugin re-reads renders
		// no editing affordance at all -- not even a dead one -- because
		// every write it could invite would be discarded by the next
		// refresh, possibly an hourly cron's.
		$source_gate = SourceGate::check( $table );
		if ( is_wp_error( $source_gate ) ) {
			return null;
		}

		$writable = EditPolicy::writable_columns( $table );
		if ( array() === $writable ) {
			return null;
		}

		$identity = EditPolicy::visitor_identity();
		if ( null === $identity ) {
			// Anonymous: refused pre-parse by the boundary, refused here
			// pre-markup. Never an editing affordance, not even a dead one.
			return null;
		}

		if ( EditPolicy::is_editor( $table, $identity ) ) {
			return new self( self::ACTOR_EDITOR, array_keys( $writable ), $identity );
		}

		// Not an editor: an own-row actor only when the table's ownership
		// column exists (EditPolicy::may_write()'s own create rule -- a
		// table with no ownership column has editor roles as its only
		// writers, which is what the Display tab's "None" option promises).
		if ( '' === EditPolicy::ownership_column_key( $table ) ) {
			return null;
		}

		return new self( self::ACTOR_OWNER, array_keys( $writable ), $identity );
	}

	public function actor(): string {
		return $this->actor;
	}

	/**
	 * @return string[]
	 */
	public function columns(): array {
		return $this->columns;
	}

	/**
	 * The `data-edit` wrapper attribute (with a leading space), or '' when
	 * inert -- the attribute is simply absent, never a false flag, so the
	 * degrade paths stay byte-identical to a pre-P01 render.
	 */
	public function wrapper_attribute(): string {
		$config = array(
			'enabled'         => true,
			'actorKind'       => $this->actor,
			'writableColumns' => $this->columns,
		);

		return ' data-edit="' . esc_attr( (string) wp_json_encode( $config ) ) . '"';
	}

	/**
	 * The per-row markers (with leading spaces), or '' for a row this
	 * actor may not touch. Editors mark every row; own-row actors mark
	 * only the rows EditPolicy says they own. A row without an
	 * edit_revision (a row shape that never selected the column) never
	 * marks -- there is no CAS token to hand the client, so there is no
	 * affordance. One policy path with row_identity(): this is its
	 * markup transport.
	 *
	 * @param array<string,mixed> $row A RowRepository row shape.
	 */
	public function row_attributes( TableDef $table, array $row ): string {
		$entry = $this->row_identity( $table, $row );
		if ( null === $entry ) {
			return '';
		}

		$out = ' data-rev="' . esc_attr( (string) $entry['rev'] ) . '"';
		if ( $entry['own'] ) {
			$out .= ' data-own-row="1"';
		}
		return $out;
	}

	/**
	 * The per-fetch identity of ONE row: {rev: the row's CURRENT
	 * edit_revision (the CAS token), own: whether this actor owns it}, or
	 * null when the actor may not touch the row at all. Editors get every
	 * row with a revision; own-row actors only the rows EditPolicy says
	 * they own -- the exact authorization row_attributes() bakes into
	 * markup, so Frontend\PageController can answer the same policy for
	 * fetched pages (whose markup must stay marker-free) without a second
	 * reading of "who may touch this row".
	 *
	 * @param array<string,mixed> $row A RowRepository row shape (edit_revision
	 *                                plus the FULL data map -- the shape
	 *                                EditPolicy::owns_row() reads).
	 * @return array{rev:int,own:bool}|null
	 */
	public function row_identity( TableDef $table, array $row ): ?array {
		if ( self::ACTOR_OWNER === $this->actor && ! EditPolicy::owns_row( $table, $row, $this->identity ) ) {
			return null;
		}

		$revision = $row['edit_revision'] ?? null;
		if ( ! is_int( $revision ) && ! ( is_string( $revision ) && ctype_digit( $revision ) ) ) {
			return null;
		}

		return array(
			'rev' => (int) $revision,
			'own' => self::ACTOR_OWNER === $this->actor,
		);
	}
}
