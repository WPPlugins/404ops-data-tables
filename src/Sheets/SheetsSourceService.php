<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Sheets;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\Report;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Import orchestration for the private Google Sheets source: creates
 * tables from a stored `SheetsSourceRef` and re-reads that same
 * spreadsheet on refresh -- the refresh itself living in
 * `Sync\FileRefreshService`, exactly as the WordPress-content source's
 * does.
 *
 * SNAPSHOT SEMANTICS (named, like the MySQL connector's): create and
 * refresh both copy the sheet's current cells in; nothing queries Google
 * at render time. The sheet is only ever READ -- the credential's scope is
 * `spreadsheets.readonly`, so writing back is not merely unimplemented,
 * the token cannot express it.
 *
 * MAPPING. The grid arrives as verbatim strings (the values API has no
 * types). With the header box checked, row 1 is the column labels and the
 * importer types the columns from the data beneath them through
 * `TypeDetector`; without it, the data starts immediately and the importer
 * generates column names. Rows are padded to the header's width with
 * blanks before the import sees them -- the values API omits trailing
 * empty cells per row, so a short row here is a NORMAL shape, not the
 * anomaly the importer's row-width report exists for. An answer with no
 * values at all (an empty tab, or a range whose cells are all blank) is
 * refused with that sentence, at create and at refresh alike: a
 * zero-column table is not a thing this import can produce honestly.
 *
 * EVERY FAILURE LEAVES THE TABLE UNTOUCHED. The sheet is fetched and
 * mapped BEFORE `Importer::resync()` is called, and resync promotes a new
 * batch only after the whole replacement is written: a deleted
 * spreadsheet, a revoked share or an over-cap sheet fails the fetch,
 * records the failure, and the previous data stays live.
 *
 * @since 2.9.0
 */
final class SheetsSourceService {

	private Importer $importer;
	private CredentialsStore $credentials;
	private SheetsValuesClient $client;

	public function __construct( Importer $importer, ?CredentialsStore $credentials = null, ?SheetsValuesClient $client = null ) {
		$this->importer    = $importer;
		$this->credentials = $credentials ?? new CredentialsStore();
		$this->client      = $client ?? new SheetsValuesClient();
	}

	/**
	 * The stored credential's email, for the import form: the form tells
	 * the admin which address to share the spreadsheet with, which is the
	 * one step Google cannot do for them.
	 */
	public function shared_with(): string {
		$stored = $this->credentials->describe();

		return null === $stored ? '' : $stored['email'];
	}

	public function credentials_stored(): bool {
		return $this->credentials->has();
	}

	/**
	 * Creates the table: fetches the sheet once, types its columns, and
	 * stores the descriptor as the table's source_ref so a refresh re-reads
	 * the SAME spreadsheet and range.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 * @throws SheetsException  When no credentials are stored or the fetch fails.
	 * @throws ImportException  When the ref is invalid or the import is refused.
	 */
	public function create( string $spreadsheet_id, string $range, bool $first_row_is_header, string $name ): array {
		$ref     = SheetsSourceRef::from_parts( $spreadsheet_id, $range, $first_row_is_header );
		$account = $this->credentials->reveal();
		$grid    = $this->client->values( $account, $ref->spreadsheet_id(), $ref->range() );

		return $this->importer->create_from_rows(
			$this->generator( $this->normalized( $grid, $first_row_is_header ) ),
			'' !== trim( $name ) ? trim( $name ) : Sources::labels()[ Sources::SHEETS ],
			$ref->source_type(),
			$ref->to_json(),
			$first_row_is_header
		);
	}

	/**
	 * Re-reads the stored descriptor's spreadsheet through the CURRENTLY
	 * stored credentials and replaces the table's content through the
	 * import's own resync path.
	 *
	 * The credentials read at refresh time are whatever the site stores
	 * NOW -- re-pasting a key file (or storing a DIFFERENT service
	 * account's) is honoured by the next refresh, because the permission
	 * that matters is Google's at fetch time, not the account's identity
	 * at import time. What a refresh never does is widen the shape: the
	 * same spreadsheet id and range are re-read, unchanged.
	 *
	 * @return Report The import's own report for the replacement batch.
	 * @throws SheetsException When the credentials are gone or the fetch
	 *                         fails (deleted sheet, revoked share, over-cap).
	 * @throws ImportException When the stored ref is unreadable (the table
	 *                         is untouched in every case).
	 */
	public function refresh( TableDef $table ): Report {
		$ref     = SheetsSourceRef::from_json( $table->source_ref() );
		$account = $this->credentials->reveal();
		$grid    = $this->client->values( $account, $ref->spreadsheet_id(), $ref->range() );
		$header  = $ref->first_row_is_header();

		return $this->importer->resync( $table, $this->generator( $this->normalized( $grid, $header ) ), $header );
	}

	/**
	 * Pads rows to a common width so the values API's per-row omission of
	 * trailing cells does not read as ragged data downstream.
	 *
	 * With a header, the FIRST row is the width: a data row shorter than it
	 * is padded with blanks (the API omitted trailing empties), and a
	 * longer one is left alone -- an unlabeled extra column is a real
	 * anomaly the importer reports, exactly as it does for a CSV.
	 *
	 * Without a header, the width is the widest row after trailing-empty
	 * trimming; fully-empty trailing columns are dropped, which is what
	 * "empty trailing cells trimmed" means when the grid must be a
	 * rectangle for the generated columns to line up.
	 *
	 * @param array<int,array<int,string>> $grid
	 * @return array<int,array<int,string>>
	 */
	private function normalized( array $grid, bool $first_row_is_header ): array {
		// An empty answer -- no rows, or only rows whose cells are all blank
		// (the client's trailing trim reduces those to nothing) -- is stated
		// plainly rather than imported as a zero-column table. At create time
		// that means "nothing was selected"; at refresh time it means the
		// sheet was emptied or the range no longer matches, and refusing
		// keeps the previous data live exactly like every other failure.
		$blank = true;
		foreach ( $grid as $row ) {
			if ( array() !== $row ) {
				$blank = false;
				break;
			}
		}

		if ( array() === $grid || $blank || ( $first_row_is_header && array() === $grid[0] ) ) {
			throw new ImportException(
				esc_html__( 'Google returned no values for that spreadsheet and range: the tab is empty, or the range names cells that hold nothing. Check the tab/range, and check the sheet still has data.', '404ops-data-tables' )
			);
		}

		if ( $first_row_is_header ) {
			$width = count( $grid[0] );

			foreach ( $grid as $index => $row ) {
				$grid[ $index ] = $this->padded( $row, $width );
			}

			return $grid;
		}

		$last_used = -1;
		foreach ( $grid as $row ) {
			foreach ( $row as $col => $cell ) {
				if ( '' !== $cell ) {
					$last_used = max( $last_used, $col );
				}
			}
		}

		$width = $last_used + 1;

		foreach ( $grid as $index => $row ) {
			$grid[ $index ] = $this->padded( $row, $width );
		}

		return $grid;
	}

	/**
	 * @param string[] $row
	 * @return string[]
	 */
	private function padded( array $row, int $width ): array {
		$length = count( $row );

		while ( $length < $width ) {
			$row[] = '';
			++$length;
		}

		return $row;
	}

	/**
	 * @param array<int,array<int,string>> $rows
	 * @return \Generator<int,array<int,string>>
	 */
	private function generator( array $rows ): \Generator {
		foreach ( $rows as $row ) {
			yield $row;
		}
	}
}
