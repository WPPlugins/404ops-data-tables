<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Import\TypeDetector;
use Ops404DataTables\Import\XmlReader;
use Ops404DataTables\Table\ColumnSet;

/** Internal application service. Admin callers own capability/nonce enforcement. */
final class XmlSourceService {

	private Importer $importer;
	private SourceFileStore $store;

	public function __construct( Importer $importer, ?SourceFileStore $store = null ) {
		$this->importer = $importer;
		$this->store    = $store ?? new SourceFileStore();
	}

	/**
	 * Imports an uploaded XML file and RETAINS a private copy of it, so the
	 * new table is refreshable from day one. On any failure the retained
	 * copy is discarded again -- an import that never published must not
	 * leave bytes behind.
	 *
	 * @return array{table_id:int,report:\Ops404DataTables\Import\Report}
	 */
	public function create_from_upload( string $path, string $original_name, string $record_path, string $name ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_filesize -- A caller-owned local upload path, not a remote URL; this is a bounded pre-check before reading.
		$size = filesize( $path );
		if ( false === $size || $size > XmlReader::MAX_BYTES ) {
			throw new ImportException(
				esc_html(
					sprintf(
					/* translators: %d: maximum XML file size in bytes. */
						__( 'The XML file is larger than %d bytes, which is over the import limit.', '404ops-data-tables' ),
						XmlReader::MAX_BYTES
					)
				)
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local uploaded-file path (from wp_handle_upload()), not a remote URL; wp_remote_get() does not apply.
		$raw = file_get_contents( $path );

		if ( false === $raw ) {
			throw new ImportException( esc_html__( 'The XML file could not be read. Nothing was imported.', '404ops-data-tables' ) );
		}

		$validated_path = XmlReader::validate_path( $record_path );
		$records        = XmlReader::records( $raw, $validated_path );
		$names          = XmlReader::columns_for( $records );
		$sample         = array();
		foreach ( array_slice( $records, 0, TypeDetector::SAMPLE_ROWS + 1 ) as $record ) {
			$sample[] = XmlReader::project( $record, $names );
		}

		// TypeDetector rides the existing detection pass: header row here is
		// the XML column-name list, and the sample below it is the projected
		// records -- exactly the shape create_from_rows() itself samples.
		$columns = Importer::build_columns( $names, array_slice( $sample, 0, TypeDetector::SAMPLE_ROWS ), 1, 'mdy' );

		$mapping = array();
		$seq     = 0;
		foreach ( $columns as $column ) {
			$mapping[ $column->key() ] = $names[ $seq ];
			++$seq;
		}

		$retained = $this->store->retain( $path, $original_name, 'xml' );
		$ref      = FileSourceRef::for_xml( $retained, $validated_path, $mapping );

		$rows = $this->rows( $records, $names );

		try {
			return $this->importer->create_from_rows( $rows, $name, Sources::XML, $ref->to_json(), false, 'mdy', $columns );
		} catch ( ImportException $error ) {
			$this->store->discard( $ref->rel() );
			throw $error;
		}
	}

	/**
	 * The projected generator create_from_rows() consumes. Records are
	 * already in memory (the document is capped well below that), so this is
	 * a lazy view, not a second parse.
	 *
	 * @param array<int,array<string,string>> $records
	 * @param string[]                        $names
	 * @return \Generator<int,string[]>
	 */
	private function rows( array $records, array $names ): \Generator {
		foreach ( $records as $record ) {
			yield XmlReader::project( $record, $names );
		}
	}

	/**
	 * Refresh-side reload: re-reads the RETAINED copy through the same
	 * bounded parse, and projects onto the table's CURRENT columns by the
	 * key => name map recorded at import time (so a renamed column heading
	 * does not silently blank the refresh out). The caller verifies the
	 * stored copy's hash against the descriptor BEFORE calling this, and the
	 * replacement itself goes through the
	 * shared `Importer::resync()` chunked replace path, which leaves the
	 * previous batch live on any failure.
	 *
	 * The parse is capped, so a garbled or over-cap file fails BEFORE a
	 * single row is written.
	 *
	 * @param array<string,string> $mapping Column key => XML column name.
	 *
	 * @return array{columns:ColumnSet,rows:array<int,string[]>}
	 */
	public function reload( string $rel, string $record_path, ColumnSet $columns, array $mapping ): array {
		$raw     = $this->store->read_bounded( $rel, XmlReader::MAX_BYTES );
		$records = XmlReader::records( $raw, $record_path );
		$rows    = array();
		foreach ( $records as $record ) {
			$rows[] = XmlReader::project_mapped( $record, $mapping, $columns );
		}

		return array(
			'columns' => $columns,
			'rows'    => $rows,
		);
	}
}
