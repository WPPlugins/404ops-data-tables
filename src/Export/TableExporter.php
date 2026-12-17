<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Export;

use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Table\CellFormat;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Exports one table to CSV or XLSX.
 *
 * Exports DISPLAY values via `TypeCaster`, so what lands in the file is what
 * the visitor sees -- a currency column exports as `$1,234.50`, not `1234.50`.
 * And it exports EVERY column, including hidden ones: export is the user's data
 * escape hatch and it never withholds anything (product spec §10, "Your data is
 * never hostage").
 *
 * `stream()` is only ever reached from a `load-{$page_hook}` handler; its
 * Content-Disposition is verified by `bin/http-gate.sh` on a real logged-in
 * request, because a `wp eval-file` smoke test is structurally blind to
 * header-timing bugs.
 *
 * @since 0.1.0
 */
final class TableExporter {

	private TableRepository $tables;
	private RowRepository $rows;

	public function __construct( TableRepository $tables, RowRepository $rows ) {
		$this->tables = $tables;
		$this->rows   = $rows;
	}

	/**
	 * @return string[]
	 */
	public function header( TableDef $table ): array {
		$header = array();

		foreach ( $table->columns() as $col ) {
			$header[] = $col->label();
		}

		return $header;
	}

	/**
	 * @return \Generator<int,string[]>
	 */
	public function rows( TableDef $table ): \Generator {
		$caster  = $table->caster();
		$columns = $table->columns();

		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
			$out = array();

			foreach ( $columns as $col ) {
				// Exports are display-INDEPENDENT (dt#17 / P01): the
				// per-column display options are stripped here, so a
				// decimals/truncate presentation choice can never eat digits
				// out of the user's data escape hatch -- the file bytes are
				// exactly what this method always produced, whatever the
				// table's cells look like on screen. (The TYPED writers,
				// Export\JsonWriter and Export\TypedXlsxWriter, already go
				// through export_cell(), which never consulted display at
				// all.)
				$out[] = $caster->display( $col->with_format( new CellFormat() ), $row['data'][ $col->key() ] ?? '' );
			}

			yield $out;
		}
	}

	public function csv( int $table_id ): string {
		$table = $this->tables->find( $table_id );

		if ( null === $table ) {
			return '';
		}

		return CsvWriter::build( $this->header( $table ), $this->rows( $table ) );
	}

	public function xlsx( int $table_id ): string {
		$table = $this->tables->find( $table_id );

		if ( null === $table ) {
			return '';
		}

		return XlsxWriter::build( $table->name(), $this->header( $table ), $this->rows( $table ) );
	}

	public function stream( int $table_id, string $format ): void {
		$table = $this->tables->find( $table_id );

		if ( null === $table ) {
			return;
		}

		$types = array(
			'pdf'        => 'application/pdf',
			'docx'       => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'json'       => 'application/json',
			'typed-xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		);
		if ( isset( $types[ $format ] ) ) {
			if ( 'pdf' === $format && ! Report::pdf_accepts_columns( $table, $table->columns()->count() ) ) {
				wp_die( esc_html__( 'This table is too wide for a PDF page. Choose Excel to export every column.', '404ops-data-tables' ) );
			}
			nocache_headers();
			header( 'Content-Type: ' . $types[ $format ] );
			header( 'Content-Disposition: attachment; filename="' . $this->filename( $table, $format ) . '"' );
			$this->write_document( $table, $format, static function ( string $bytes ): void {
				echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Serialized attachment.
			} );
			return;
		}

		if ( 'xlsx' === $format ) {
			XlsxWriter::stream( $this->filename( $table, 'xlsx' ), $table->name(), $this->header( $table ), $this->rows( $table ) );

			return;
		}

		CsvWriter::stream( $this->filename( $table, 'csv' ), $this->header( $table ), $this->rows( $table ) );
	}

	/** Write the admin's full table, using the same typed cells for each format. */
	private function write_document( TableDef $table, string $format, callable $sink ): void {
		$columns = iterator_to_array( $table->columns(), false );
		$json = null;
		$document = null;
		if ( 'json' === $format ) {
			$meta = array( 'id' => $table->id(), 'name' => $table->name(), 'generation' => (string) $table->active_batch_id(), 'schema_version' => \Ops404DataTables\Database\Schema::SCHEMA_VERSION );
			$json = new JsonWriter( $table->columns()->to_array(), $meta );
			$sink( $json->open() );
		} else {
			$document = match ( $format ) {
				'pdf' => Report::pdf_writer( $table, $columns ),
				'docx' => Report::docx_writer( $table, $columns ),
				'typed-xlsx' => new TypedXlsxWriter( $table->name(), $columns ),
			};
			if ( $document instanceof TypedXlsxWriter ) {
				$groups = Report::xlsx_grouping( $table, $columns );
				if ( null !== $groups ) {
					$document->set_grouping( $groups );
				}
			}
			$document->start( $sink, $this->header( $table ) );
		}
		$caster = $table->caster();
		foreach ( $this->rows->stream( $table->id(), $table->active_batch_id() ) as $row ) {
			$cells = array();
			foreach ( $columns as $column ) {
				$cells[ $column->key() ] = $caster->export_cell( $column, $row['data'][ $column->key() ] ?? '' );
			}
			if ( null !== $json ) {
				$sink( $json->row( $cells ) );
			} else {
				$document->row( array_values( $cells ) );
			}
		}
		if ( null !== $json ) {
			$sink( $json->close() );
		} else {
			$document->finish();
		}
	}

	public function filename( TableDef $table, string $format ): string {
		$slug = '' === $table->slug() ? 'table' : $table->slug();

		return sanitize_file_name( $slug . '.' . ( 'typed-xlsx' === $format ? 'xlsx' : ( in_array( $format, array( 'pdf', 'docx', 'json', 'xlsx' ), true ) ? $format : 'csv' ) ) );
	}
}
