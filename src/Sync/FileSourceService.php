<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\CsvReader;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\OdsReader;
use Ops404DataTables\Import\SheetLayoutReader;
use Ops404DataTables\Import\SheetMerges;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\CellSpans;
use Ops404DataTables\Import\XlsReader;
use Ops404DataTables\Import\XlsxReader;

/** Internal application service. Admin callers own capability/nonce enforcement. */
final class FileSourceService {

	private const SNIFF_BYTES = 65536;

	private Importer $importer;
	private SourceFileStore $store;

	public function __construct( Importer $importer, ?SourceFileStore $store = null ) {
		$this->importer = $importer;
		$this->store    = $store ?? new SourceFileStore();
	}

	/**
	 * Dispatch on the upload's extension, exactly like the old
	 * `ImportScreen::reader_for()` did: .xlsx through the Excel reader,
	 * .ods/.xls through their own readers (dt#23, P12), .csv/.txt through
	 * CSV. The retained copy carries the same extension the import read it
	 * as.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 */
	public function create_for_upload( string $path, string $original_name, bool $first_row_is_header, string $name ): array {
		$ext = strtolower( (string) pathinfo( $original_name, PATHINFO_EXTENSION ) );

		if ( 'xlsx' === $ext ) {
			return $this->create_xlsx( $path, $original_name, $first_row_is_header, $name );
		}

		if ( 'xls' === $ext ) {
			return $this->create_xls( $path, $original_name, $first_row_is_header, $name );
		}

		if ( 'ods' === $ext ) {
			return $this->create_ods( $path, $original_name, $first_row_is_header, $name );
		}

		if ( 'csv' !== $ext && 'txt' !== $ext ) {
			throw new ImportException(
				esc_html__( 'Only .csv, .txt, .xlsx, .xls and .ods files can be imported.', '404ops-data-tables' )
			);
		}

		return $this->create_csv( $path, $original_name, $first_row_is_header, $name );
	}

	/**
	 * Imports a CSV upload and RETAINS a private copy of it, so the new
	 * table is refreshable from day one. The delimiter detection reuses the
	 * same bounded sniff the old import path used -- and stores the result,
	 * so a refresh reproduces the original parse instead of re-guessing it
	 * (a delimiter that flips between imports would silently reshape every
	 * row).
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 */
	public function create_csv( string $path, string $original_name, bool $first_row_is_header, string $name ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local uploaded-file path (from wp_handle_upload()), not a remote URL; wp_remote_get() does not apply.
		$sample = (string) file_get_contents( $path, false, null, 0, self::SNIFF_BYTES );
		$reader = CsvReader::autodetect( $sample );

		$retained = $this->store->retain( $path, $original_name, 'csv' );
		$ref      = FileSourceRef::for_csv( $retained, $first_row_is_header, $reader->delimiter() );

		try {
			return $this->importer->create_from_rows( $reader->rows( $path ), $name, Sources::CSV, $ref->to_json(), $first_row_is_header );
		} catch ( ImportException $error ) {
			$this->store->discard( $ref->rel() );
			throw $error;
		}
	}

	/**
	 * The XLSX counterpart. Sheet 0, exactly like the old `ImportScreen::
	 * reader_for()` path -- the retained copy is the same bytes that were
	 * just imported, so the refresh reads the same sheet.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 */
	public function create_xlsx( string $path, string $original_name, bool $first_row_is_header, string $name ): array {
		if ( ! XlsxReader::is_supported() ) {
			throw new ImportException(
				esc_html__( 'Excel import needs the PHP zip and xml extensions, which are not enabled on this server. CSV import still works.', '404ops-data-tables' )
			);
		}

		$retained = $this->store->retain( $path, $original_name, 'xlsx' );
		$ref      = FileSourceRef::for_xlsx( $retained, $first_row_is_header );

		try {
			return $this->import_sheet( new XlsxReader(), $path, $name, Sources::XLSX, $ref->to_json(), $first_row_is_header );
		} catch ( ImportException $error ) {
			$this->store->discard( $ref->rel() );
			throw $error;
		}
	}

	/**
	 * Sheet 0 of a spreadsheet upload, with its merged ranges preserved
	 * (dt#23). One pipeline for every format that has merges -- .xlsx, .ods
	 * and .xls alike: the reader's layout is planned, the row stream filled,
	 * the spans stored and the outcome reported, without this method knowing
	 * which format it holds.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 * @throws ImportException When the rows themselves cannot be imported.
	 */
	private function import_sheet( SheetLayoutReader $reader, string $path, string $name, string $source, string $ref_json, bool $header ): array {
		$plan   = self::merge_plan( $reader, $path, $header );
		$result = $this->importer->create_from_rows(
			SheetMerges::fill( $reader->rows( $path ), $plan['merges'] ),
			$name,
			$source,
			$ref_json,
			$header
		);
		$this->store_merges( $result, $plan, $header );

		return $result;
	}

	/**
	 * The workbook's merged ranges, planned against the table's width (the
	 * header row's cell count). A workbook whose layout cannot be read plans
	 * nothing: merges are an enhancement and must never fail an import the
	 * rows themselves would have passed. That outcome is flagged
	 * (`unreadable`) so the report can say the merges were not kept -- a
	 * malformed .xls MERGEDCELLS record lands here, and silence would be the
	 * one wrong answer.
	 *
	 * @return array{merges:list<array{row:int,col:int,h:int,w:int}>,refused:int,streamed?:int,unreadable?:bool,header?:list<array{col:int,w:int}>}
	 */
	public static function merge_plan( SheetLayoutReader $reader, string $path, bool $header ): array {
		$none = array(
			'merges'   => array(),
			'refused'  => 0,
			'streamed' => 0,
			'header'   => array(),
		);

		try {
			$layout = $reader->layout( $path );
			if ( array() === $layout['merges'] && 0 === $layout['dropped'] ) {
				return $none;
			}
			foreach ( $reader->rows( $path ) as $first ) {
				return SheetMerges::plan( $layout, $header, count( $first ) );
			}
		} catch ( ImportException $error ) {
			return array( 'unreadable' => true ) + $none;
		}

		return $none;
	}

	/**
	 * Stores the planned merges against the written rows' ids and says what
	 * happened in the import report -- kept, and refused (imported exactly as
	 * before: the lead keeps its value, the rest blank).
	 *
	 * @param array{table_id:int,report:\Ops404DataTables\Import\Report} $result
	 * @param array{merges:list<array{row:int,col:int,h:int,w:int}>,refused:int,streamed?:int,unreadable?:bool,header?:list<array{col:int,w:int}>} $plan
	 */
	private function store_merges( array $result, array $plan, bool $header ): void {
		$report = $result['report'];

		if ( $plan['unreadable'] ?? false ) {
			$report->add_note( __( 'The workbook\'s merged ranges could not be read, so none were kept as merges. The table is otherwise complete: each merged cell shows its value in its top-left cell and the cells it covered are blank.', '404ops-data-tables' ) );
		}

		if ( array() !== $plan['merges'] ) {
			$tables = new TableRepository();
			$table  = $tables->find( $result['table_id'] );
			$spans  = array();
			if ( null !== $table ) {
				$ids = array();
				foreach ( ( new RowRepository() )->stream( $table->id(), $table->active_batch_id() ) as $row ) {
					$ids[] = (int) $row['id'];
				}
				$keys = $table->columns()->keys();
				// Merges attach BY POSITION. Every streamed row is written (a ragged
				// row is padded and reported, not skipped), but if the written count
				// ever differs from the streamed count, a position could land on the
				// wrong row: store nothing and say so rather than guess.
				if ( count( $ids ) === ( $plan['streamed'] ?? 0 ) - ( $header ? 1 : 0 ) ) {
					$spans = SheetMerges::spans( $plan['merges'], $header, $ids, $keys );
				} else {
					$report->add_note( __( 'The workbook had merged ranges, but the imported rows could not be lined up with the worksheet exactly, so the merges were not stored.', '404ops-data-tables' ) );
					$plan['merges'] = array();
				}
			}

			if ( array() === $plan['merges'] ) {
				$spans = array();
			} elseif ( null !== $table && array() !== $spans && $tables->update_cell_spans( $table->id(), CellSpans::from_array( $spans ) ) ) {
				$report->add_note(
					sprintf(
						/* translators: %d: number of merged ranges. */
						_n(
							'%d merged range from the workbook was kept: it is drawn merged, and every row it covers holds its value so sorting, filtering and exports stay exact per row.',
							'%d merged ranges from the workbook were kept: each is drawn merged, and every row they cover holds its value so sorting, filtering and exports stay exact per row.',
							count( $plan['merges'] ),
							'404ops-data-tables'
						),
						count( $plan['merges'] )
					)
				);
			} else {
				$report->add_note( __( 'The workbook had merged ranges, but they could not be stored. The table is otherwise complete; merged cells show their value with the cells beside or below them filled or empty.', '404ops-data-tables' ) );
			}
		}

		// dt#29 (origin #23 P12): header-row merges become column groups,
		// on the upload only (display settings are the admin's after that,
		// so a refresh never rewrites them).
		$heads = $plan['header'] ?? array();
		if ( array() !== $heads ) {
			$tables = new TableRepository();
			$table  = $tables->find( $result['table_id'] );
			if ( null !== $table ) {
				$labels = array();
				foreach ( $table->columns() as $col ) {
					$labels[] = $col->label();
				}
				$groups = \Ops404DataTables\Table\Structure::sanitize_groups( SheetMerges::header_groups( $heads, $table->columns()->keys(), $labels ), $table->columns() );
				if ( array() !== $groups && $tables->update_settings( $table->id(), array_merge( $table->settings(), array( 'column_groups' => $groups ) ) ) ) {
					$report->add_note(
						sprintf(
							/* translators: %d: number of merged header cells. */
							_n( '%d merged header cell became a column group: its label spans the columns it covered (Display tab, Column groups).', '%d merged header cells became column groups: each label spans the columns it covered (Display tab, Column groups).', count( $groups ), '404ops-data-tables' ),
							count( $groups )
						)
					);
				}
			}
		}

		if ( $plan['refused'] > 0 ) {
			$report->add_note(
				sprintf(
					/* translators: %d: number of merged ranges not kept. */
					__( '%d merged range(s) in the workbook were not kept as merges: a range in or across the header row, past the table\'s columns, overlapping another, spanning a blank row, or past the size limits. Each one imported as before: its top-left cell keeps its value and the cells it covered are blank.', '404ops-data-tables' ),
					$plan['refused']
				)
			);
		}
	}

	/**
	 * The legacy .xls counterpart (dt#23, P12): BIFF 8 through the hand-rolled
	 * OLE + BIFF parser, sheet 0, same retention and the same merged-cell
	 * pipeline as .xlsx (MERGEDCELLS records). BIFF 5 and
	 * earlier, encryption and corruption are refused by the reader, before
	 * the retained copy is kept -- and if the import itself fails after
	 * retention, the copy is discarded.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 */
	public function create_xls( string $path, string $original_name, bool $first_row_is_header, string $name ): array {
		$retained = $this->store->retain( $path, $original_name, 'xls' );
		$ref      = FileSourceRef::for_xls( $retained, $first_row_is_header );

		try {
			return $this->import_sheet( new XlsReader(), $path, $name, Sources::XLS, $ref->to_json(), $first_row_is_header );
		} catch ( ImportException $error ) {
			$this->store->discard( $ref->rel() );
			throw $error;
		}
	}

	/**
	 * The OpenDocument counterpart (dt#23, P12): content.xml through the
	 * canonical-safe XML guard, sheet 0, same retention and the same
	 * merged-cell pipeline as .xlsx (spanned table cells).
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 */
	public function create_ods( string $path, string $original_name, bool $first_row_is_header, string $name ): array {
		if ( ! OdsReader::is_supported() ) {
			throw new ImportException(
				esc_html__( 'OpenDocument import needs the PHP zip and xml extensions, which are not enabled on this server. CSV import still works.', '404ops-data-tables' )
			);
		}

		$retained = $this->store->retain( $path, $original_name, 'ods' );
		$ref      = FileSourceRef::for_ods( $retained, $first_row_is_header );

		try {
			return $this->import_sheet( new OdsReader(), $path, $name, Sources::ODS, $ref->to_json(), $first_row_is_header );
		} catch ( ImportException $error ) {
			$this->store->discard( $ref->rel() );
			throw $error;
		}
	}
}
