<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\DelimiterDetector;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\XmlReader;

/**
 * Closed, versioned descriptor of a RETAINED source file -- the private copy
 * `SourceFileStore` keeps so a file-based table can be refreshed.
 *
 * This is the `source_ref` payload for `csv`, `xlsx`, `ods`, `xls` and `xml`
 * tables created from 2.6.0 on. It deliberately stores NO absolute path:
 * `rel` is an opaque, store-relative token (two hex chars / a sha-256 / an
 * extension) that only `SourceFileStore::locate()` may resolve, and only
 * inside its own directory. A leaked `source_ref` therefore grants nothing on
 * the filesystem.
 *
 * Tables imported before retention existed keep their old `source_ref` (the
 * original file name) and simply never parse as a descriptor -- which is what
 * makes refresh report "this table's source file was not kept" instead of
 * pretending it can re-read something that no longer exists.
 *
 * @since 2.6.0
 */
final class FileSourceRef {

	public const VERSION   = 1;
	public const MAX_BYTES = 16384;
	public const KIND_CSV  = 'csv';
	public const KIND_XLSX = 'xlsx';
	public const KIND_XML  = 'xml';
	/** Legacy .xls (BIFF 8) and OpenDocument .ods (dt#23, P12) -- same retention shape as their .xlsx sibling. */
	public const KIND_XLS   = 'xls';
	public const KIND_ODS   = 'ods';
	private const SHA_REGEX = '/^[a-f0-9]{64}$/D';
	private const REL_REGEX = '/^[a-f0-9]{2}\/[a-f0-9]{64}\.[a-z0-9]{1,10}$/D';

	private string $kind;
	private string $rel;
	private string $sha256;
	private string $name;
	private bool $header      = false;
	private string $delimiter = ',';
	private string $record    = '';
	/** @var array<string,string> Column key => XML column name. */
	private array $mapping = array();

	private function __construct() {}

	/** @param array{rel:string,sha256:string,name:string} $retained */
	public static function for_csv( array $retained, bool $header, string $delimiter ): self {
		$ref         = self::base( $retained, self::KIND_CSV );
		$ref->header = $header;
		// Fail closed on a delimiter the detector could never have produced:
		// a corrupted descriptor must not silently re-parse as comma.
		if ( ! in_array( $delimiter, DelimiterDetector::CANDIDATES, true ) ) {
			throw self::invalid();
		}
		$ref->delimiter = $delimiter;
		$ref->guard();
		return $ref;
	}

	/**
	 * The header flag matters for XLSX exactly as for CSV: without it a
	 * refresh would re-import the first sheet row as data.
	 *
	 * @param array{rel:string,sha256:string,name:string} $retained
	 */
	public static function for_xlsx( array $retained, bool $header ): self {
		$ref         = self::base( $retained, self::KIND_XLSX );
		$ref->header = $header;
		$ref->guard();
		return $ref;
	}

	/**
	 * The legacy .xls sibling: same retention, same header rule, same
	 * sheet-0 convention.
	 *
	 * @param array{rel:string,sha256:string,name:string} $retained
	 */
	public static function for_xls( array $retained, bool $header ): self {
		$ref         = self::base( $retained, self::KIND_XLS );
		$ref->header = $header;
		$ref->guard();
		return $ref;
	}

	/**
	 * The OpenDocument sibling: same retention, same header rule, same
	 * sheet-0 convention.
	 *
	 * @param array{rel:string,sha256:string,name:string} $retained
	 */
	public static function for_ods( array $retained, bool $header ): self {
		$ref         = self::base( $retained, self::KIND_ODS );
		$ref->header = $header;
		$ref->guard();
		return $ref;
	}

	/**
	 * @param array{rel:string,sha256:string,name:string} $retained
	 * @param array<string,mixed>  $mapping Column key => XML column name.
	 */
	public static function for_xml( array $retained, string $record_path, array $mapping ): self {
		$ref         = self::base( $retained, self::KIND_XML );
		$ref->record = XmlReader::validate_path( $record_path );
		$keys        = array();
		foreach ( $mapping as $key => $name ) {
			if ( 1 !== preg_match( '/^c[1-9][0-9]{0,8}$/D', $key ) || ! is_string( $name ) || '' === $name || strlen( $name ) > XmlReader::MAX_NAME_BYTES || ! mb_check_encoding( $name, 'UTF-8' ) || isset( $keys[ $key ] ) ) {
				throw self::invalid();
			}
			$keys[ $key ]         = true;
			$ref->mapping[ $key ] = $name;
		}
		$ref->guard();
		return $ref;
	}

	/** @param array<string,mixed> $raw */
	public static function from_array( array $raw ): self {
		if ( array_diff( array_keys( $raw ), array( 'version', 'kind', 'rel', 'sha256', 'name', 'header', 'delimiter', 'record', 'mapping' ) ) || self::VERSION !== ( $raw['version'] ?? null ) ) {
			throw self::invalid();
		}
		$kind = $raw['kind'] ?? '';
		if ( ! is_string( $kind ) || ! in_array( $kind, array( self::KIND_CSV, self::KIND_XLSX, self::KIND_XML, self::KIND_XLS, self::KIND_ODS ), true ) ) {
			throw self::invalid();
		}
		$ref       = new self();
		$ref->kind = $kind;
		self::token( $ref, $raw );
		$header    = $raw['header'] ?? false;
		$delimiter = $raw['delimiter'] ?? ',';
		$record    = $raw['record'] ?? '';
		$mapping   = $raw['mapping'] ?? array();
		if ( ! is_bool( $header ) || ! is_string( $delimiter ) || ! is_string( $record ) || ! is_array( $mapping ) ) {
			throw self::invalid();
		}
		$ref->header    = $header;
		$ref->delimiter = $delimiter;
		$ref->record    = XmlReader::validate_path( $record );
		foreach ( $mapping as $key => $name ) {
			if ( ! is_string( $key ) || ! is_string( $name ) ) {
				throw self::invalid();
			}
			$ref->mapping[ $key ] = $name;
		}
		$ref->guard();
		return $ref;
	}

	public static function from_json( string $json ): self {
		if ( strlen( $json ) > self::MAX_BYTES || 0 !== strpos( ltrim( $json ), '{' ) ) {
			throw self::not_kept();
		}
		try {
			$raw = json_decode( $json, true, 20, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			throw self::not_kept();
		}
		if ( ! is_array( $raw ) ) {
			throw self::not_kept();
		}
		return self::from_array( $raw );
	}

	public function to_json(): string {
		$payload = array(
			'version'   => self::VERSION,
			'kind'      => $this->kind,
			'rel'       => $this->rel,
			'sha256'    => $this->sha256,
			'name'      => $this->name,
			'header'    => $this->header,
			'delimiter' => $this->delimiter,
			'record'    => $this->record,
			'mapping'   => $this->mapping,
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Strict encoding; descriptors must not be silently repaired.
		$json = json_encode( $payload );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES ) {
			throw self::invalid();
		}
		return $json;
	}

	public function kind(): string {
		return $this->kind; }
	public function rel(): string {
		return $this->rel; }
	public function sha256(): string {
		return $this->sha256; }
	public function name(): string {
		return $this->name; }
	public function header(): bool {
		return $this->header; }
	public function delimiter(): string {
		return $this->delimiter; }
	public function record(): string {
		return $this->record; }

	/** @return array<string,string> Column key => XML column name. */
	public function mapping(): array {
		return $this->mapping; }

	/** The store-relative token format every producer and consumer agrees on. */
	public static function valid_rel( string $rel ): bool {
		return 1 === preg_match( self::REL_REGEX, $rel );
	}

	/** Cheap "is this source_ref a descriptor at all" probe for the tables list. */
	public static function is_ref_json( string $source_ref ): bool {
		return 0 === strpos( ltrim( $source_ref ), '{"version":1' );
	}

	/** @param array{rel:string,sha256:string,name:string} $retained */
	private static function base( array $retained, string $kind ): self {
		$ref = new self();
		self::token( $ref, $retained );
		$ref->kind = $kind;
		return $ref;
	}

	/**
	 * @param array<string,mixed> $raw
	 */
	private static function token( self $ref, array $raw ): void {
		$rel  = $raw['rel'] ?? '';
		$sha  = $raw['sha256'] ?? '';
		$name = $raw['name'] ?? '';
		if ( ! is_string( $rel ) || ! self::valid_rel( $rel ) || ! is_string( $sha ) || 1 !== preg_match( self::SHA_REGEX, $sha ) || ! is_string( $name ) || '' === $name || strlen( $name ) > 255 || ! mb_check_encoding( $name, 'UTF-8' ) ) {
			throw self::invalid();
		}
		$ref->rel    = $rel;
		$ref->sha256 = $sha;
		$ref->name   = $name;
	}

	/** Kind-specific required fields, enforced identically on both paths in. */
	private function guard(): void {
		if ( self::KIND_CSV === $this->kind ) {
			if ( ! in_array( $this->delimiter, DelimiterDetector::CANDIDATES, true ) ) {
				throw self::invalid();
			}
			return;
		}
		if ( self::KIND_XML === $this->kind ) {
			foreach ( $this->mapping as $key => $name ) {
				if ( 1 !== preg_match( '/^c[1-9][0-9]{0,8}$/D', $key ) || '' === $name || strlen( $name ) > XmlReader::MAX_NAME_BYTES || ! mb_check_encoding( $name, 'UTF-8' ) ) {
					throw self::invalid();
				}
			}
		}
	}

	private static function invalid(): ImportException {
		return new ImportException(
			esc_html__( 'The stored source descriptor for this table is invalid, so it cannot be refreshed. Re-import the source file.', '404ops-data-tables' )
		);
	}

	/** The old-import case: the source_ref predates retention, or is a name. */
	private static function not_kept(): ImportException {
		return new ImportException(
			esc_html__( 'This table was imported without keeping a copy of its source file, so there is nothing to re-read. Import the file again to make it refreshable.', '404ops-data-tables' )
		);
	}
}
