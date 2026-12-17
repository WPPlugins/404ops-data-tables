<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Sync;

use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\JsonMapping;
use Ops404DataTables\Import\JsonPointer;

/**
 * Closed, versioned, nonsecret descriptor. Never contains a local file path:
 * the optional `file` token added in 2.6.0 (dt#18 refresh) is NOT a path --
 * it is `SourceFileStore`'s opaque, store-relative token plus a content
 * hash, which only `SourceFileStore::locate()` may resolve inside its own
 * private directory. URL sources never carry it.
 */
final class JsonSourceConfig {
	public const MAX_BYTES = 16384;

	private string $kind;
	private string $url;
	private string $records_pointer;
	private ?string $next_pointer;
	private bool $allow_empty;
	private JsonMapping $mapping;
	/** @var array{rel:string,sha256:string}|null Retained source copy (file kind, since 2.6.0). */
	private ?array $file = null;

	/** @param array<string,mixed> $raw */
	public static function from_array( array $raw ): self {
		$config = self::parse( $raw );
		JsonPointer::validate_input( $config->records_pointer );
		if ( null !== $config->next_pointer ) {
			JsonPointer::validate_input( $config->next_pointer );
		}
		foreach ( $config->mapping->fields() as $field ) {
			JsonPointer::validate_input( $field['path'] );
		}
		return $config;
	}

	/** @param array<string,mixed> $raw */
	private static function parse( array $raw ): self {
		if ( array_diff( array_keys( $raw ), array( 'version', 'kind', 'url', 'records_pointer', 'next_pointer', 'allow_empty', 'fields', 'file' ) ) || 1 !== ( $raw['version'] ?? null ) || ! in_array( $raw['kind'] ?? null, array( 'file', 'url' ), true ) || ! is_string( $raw['url'] ?? '' ) || ! is_string( $raw['records_pointer'] ?? '' ) || ( isset( $raw['next_pointer'] ) && ! is_string( $raw['next_pointer'] ) ) || ! is_bool( $raw['allow_empty'] ?? false ) || ! is_array( $raw['fields'] ?? null ) ) {
			throw self::invalid();
		}
		$config                  = new self();
		$config->kind            = $raw['kind'];
		$config->url             = $raw['url'] ?? '';
		$config->records_pointer = $raw['records_pointer'] ?? '';
		$config->next_pointer    = $raw['next_pointer'] ?? null;
		$config->allow_empty     = $raw['allow_empty'] ?? false;
		$config->mapping         = new JsonMapping( $raw['fields'] );
		new JsonPointer( $config->records_pointer );
		if ( null !== $config->next_pointer ) {
			new JsonPointer( $config->next_pointer );
		}
		$file = $raw['file'] ?? null;
		if ( null !== $file ) {
			if ( ! is_array( $file ) || array_diff( array_keys( $file ), array( 'rel', 'sha256' ) ) || ! isset( $file['rel'], $file['sha256'] ) || ! is_string( $file['rel'] ) || ! is_string( $file['sha256'] ) || ! FileSourceRef::valid_rel( $file['rel'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $file['sha256'] ) ) {
				throw self::invalid();
			}
			$config->file = array(
				'rel'    => $file['rel'],
				'sha256' => $file['sha256'],
			);
		}
		if ( 'url' === $config->kind ) {
			if ( null !== $config->file ) {
				throw self::invalid();
			}
			JsonRemoteSource::validate_url( $config->url );
		} elseif ( '' !== $config->url || null !== $config->next_pointer ) {
			throw self::invalid();
		}
		$config->to_json();
		return $config;
	}

	public static function from_json( string $json ): self {
		if ( strlen( $json ) > self::MAX_BYTES ) {
			throw self::invalid();
		}
		try {
			$raw = json_decode( $json, true, 40, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			throw self::invalid();
		}
		if ( ! is_array( $raw ) ) {
			throw self::invalid();
		}
		return self::parse( $raw );
	}

	public function to_json(): string {
		$payload = $this->payload();
		// The token is omitted when null so pre-2.6.0 descriptors round-trip
		// without adding an unused key to old tables' stored refs.
		if ( null !== $this->file ) {
			$payload['file'] = $this->file;
		}
		return self::encode( $payload );
	}

	/**
	 * The canonical descriptor WITHOUT the retained-file token: the payload
	 * every settings-equality comparison is made over. create/replace/save
	 * record the private copy's token AFTER the settings themselves are
	 * proven, so the stored descriptor can legitimately carry a token the
	 * request's own config never had -- that bookkeeping must never read as
	 * "the settings changed" (see JsonSourceService::same_config()).
	 */
	public function content_json(): string {
		return self::encode( $this->payload() );
	}

	/** @return array<string,mixed> */
	private function payload(): array {
		return array(
			'version'         => 1,
			'kind'            => $this->kind,
			'url'             => $this->url,
			'records_pointer' => $this->records_pointer,
			'fields'          => $this->mapping->fields(),
			'next_pointer'    => $this->next_pointer,
			'allow_empty'     => $this->allow_empty,
		);
	}

	/**
	 * @param array<string,mixed> $payload
	 */
	private static function encode( array $payload ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Strict encoding rejects invalid UTF-8; descriptors must not be silently repaired.
		$json = json_encode( $payload, JSON_HEX_TAG );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES ) {
			throw self::invalid();
		}
		return $json;
	}

	public function kind(): string {
		return $this->kind; }
	public function url(): string {
		return $this->url; }
	public function records_pointer(): string {
		return $this->records_pointer; }
	public function next_pointer(): ?string {
		return $this->next_pointer; }
	public function allow_empty(): bool {
		return $this->allow_empty; }
	public function mapping(): JsonMapping {
		return $this->mapping; }

	/** @return array{rel:string,sha256:string}|null */
	public function file(): ?array {
		return $this->file; }

	/** Immutable with-file variant used when an upload's copy is retained. */
	public function with_file( string $rel, string $sha256 ): self {
		$clone                  = new self();
		$clone->kind            = $this->kind;
		$clone->url             = $this->url;
		$clone->records_pointer = $this->records_pointer;
		$clone->next_pointer    = $this->next_pointer;
		$clone->allow_empty     = $this->allow_empty;
		$clone->mapping         = new JsonMapping( $this->mapping->fields() );
		if ( ! FileSourceRef::valid_rel( $rel ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $sha256 ) ) {
			throw self::invalid();
		}
		$clone->file = array(
			'rel'    => $rel,
			'sha256' => $sha256,
		);
		$clone->to_json();
		return $clone;
	}

	private static function invalid(): ImportException {
		return new ImportException( esc_html__( 'The JSON source settings are invalid or unsupported. Only public sources without authentication are supported.', '404ops-data-tables' ) );
	}
}
