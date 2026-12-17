<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Data\TableRepository;
use Ops404DataTables\Data\RowRepository;
use Ops404DataTables\Data\SyncLogRepository;
use Ops404DataTables\Import\Importer;
use Ops404DataTables\Sync\SyncRunner;
use Ops404DataTables\Import\ImportException;
use Ops404DataTables\Import\JsonPointer;
use Ops404DataTables\Import\JsonReader;
use Ops404DataTables\Sync\AutoRefresh;
use Ops404DataTables\Sync\JsonSourceConfig;
use Ops404DataTables\Sync\JsonSourceService;
use Ops404DataTables\Sync\RefreshSchedules;
use Ops404DataTables\Sync\Sources;
use Ops404DataTables\Sync\SourceFileStore;
use Ops404DataTables\Table\TableDef;

/** Admin-only JSON workflow. Retains an uploaded file's bytes since dt#18 (P02) so file sources can be refreshed. */
final class JsonImportController {
	public const ACTION       = 'ops404_dt_json_source';
	public const NONCE        = 'ops404_dt_json_source';
	private const STALE_STATE = 41001;

	private JsonSourceService $service;
	private TableRepository $tables;
	private ?SourceFileStore $store;

	/** @var array{rel:string,sha256:string}|null Retained upload for THIS request, if any. */
	private ?array $retained = null;

	/** dt#29: "Start from a template" on create (`StartFromTemplate`); null applies nothing. */
	private ?StartFromTemplate $start;

	public function __construct( JsonSourceService $service, TableRepository $tables, ?SourceFileStore $store = null, ?StartFromTemplate $start = null ) {
		$this->service = $service;
		$this->tables  = $tables;
		$this->store   = $store;
		$this->start   = $start;
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	public function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to manage tables.', '404ops-data-tables' ) ), 403 );
		}
		check_ajax_referer( self::NONCE, 'json_nonce' );
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			wp_send_json_error( array( 'message' => __( 'Use the JSON import form to submit this request.', '404ops-data-tables' ) ), 405 );
		}
		try {
			$path = null;
			if ( isset( $_FILES['json_file'] ) && ( ! isset( $_FILES['json_file']['error'] ) || UPLOAD_ERR_NO_FILE !== $_FILES['json_file']['error'] ) ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- is_uploaded_file binds the PHP-generated path; it is never persisted or returned.
				$file = $_FILES['json_file'];
				if ( UPLOAD_ERR_OK !== $file['error'] || ! is_string( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) || $file['size'] > JsonReader::MAX_BYTES ) {
					throw new ImportException( esc_html__( 'Choose a JSON file of at most 512 KiB. The upload could not be read.', '404ops-data-tables' ) );
				}
				$path = $file['tmp_name'];
			}
			$input = array();
			$fields = array(
				'json_operation',
				'json_table',
				'json_state',
				'json_kind',
				'json_url',
				'json_records',
				'json_fields',
				'json_paginated',
				'json_next',
				'json_allow_empty',
				'json_name',
				'json_schedule',
				'json_digest',
				'json_proof',
				'auto_refresh',
				'auto_refresh_max_attempts',
				StartFromTemplate::FIELD,
			);
			foreach ( $fields as $field ) {
				if ( ! isset( $_POST[ $field ] ) ) {
					continue;
				}
				if ( ! is_string( $_POST[ $field ] ) ) {
					throw self::invalid();
				}
				// The operation, URL, pointers and mapping are validated by their typed parsers in process().
				$value = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve exact path segments and nested JSON for the validators; text sanitization would change property names.
				if ( strlen( $value ) > JsonSourceConfig::MAX_BYTES || ! mb_check_encoding( $value, 'UTF-8' ) ) {
					throw self::invalid();
				}
				$input[ $field ] = $value;
			}
			$result = $this->process( $input, $path, isset( $_FILES['json_file']['name'] ) && is_string( $_FILES['json_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['json_file']['name'] ) ) : null );
			wp_send_json_success( $result );
		} catch ( ImportException $error ) {
			wp_send_json_error(
				array(
					'message' => $error->getMessage(),
					'reload'  => self::STALE_STATE === $error->getCode(),
				),
				400
			);
		} catch ( \Throwable $error ) {
			wp_send_json_error( array( 'message' => __( 'The JSON operation could not finish. Reload the table to check its state before retrying.', '404ops-data-tables' ) ), 500 );
		}
	}

	/**
	 * Internal application entrypoint for checked AJAX input and real-DB tests.
	 * @param array<string,mixed> $input Unslashed form input; nonce checked by handle().
	 * @param string|null         $upload Local path to the checked uploaded file, if any.
	 * @param string|null         $upload_name The upload's original client-side name.
	 * @return array<string,mixed>
	 */
	public function process( array $input, ?string $upload = null, ?string $upload_name = null ): array {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			throw new ImportException( esc_html__( 'You do not have permission to manage tables.', '404ops-data-tables' ) );
		}
		$operation = self::text( $input, 'json_operation' );
		$id        = self::text( $input, 'json_table', '0' );
		if ( ! ctype_digit( $id ) || ! in_array( $operation, array( 'inspect', 'preview', 'create', 'save', 'replace' ), true ) ) {
			throw self::invalid();
		}
		$table = '0' === $id ? null : $this->tables->find( (int) $id );
		if ( '0' !== $id && ( null === $table || ! in_array( $table->source_type(), array( Sources::JSON, Sources::JSON_URL ), true ) ) ) {
			throw self::invalid();
		}
		$snapshot = JsonPreviewProof::snapshot( $table );
		if ( null !== $table ) {
			try {
				JsonPreviewProof::verify( self::text( $input, 'json_state' ), 'state', array( 'snapshot' => $snapshot ) );
			} catch ( ImportException $error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped message plus internal outcome code; the signed state is still required.
				throw new ImportException( esc_html__( 'This Source page expired or the table changed. Reload the Source tab, select your JSON file again if needed, and preview again before continuing.', '404ops-data-tables' ), self::STALE_STATE );
			}
		}
		$kind    = self::text( $input, 'json_kind', 'file' );
		$url     = self::text( $input, 'json_url' );
		$records = self::text( $input, 'json_records' );
		if ( ! in_array( $kind, array( 'file', 'url' ), true ) || ( 'file' === $kind && '' !== $url ) ) {
			throw self::invalid();
		}
		if ( 'inspect' === $operation ) {
			JsonPointer::validate_input( $records );
			$inspection = 'file' === $kind ? JsonSourceService::inspect_file( $upload ?? '', $records ) : JsonSourceService::inspect_url( $url, $records );
			return array( 'inspection' => $inspection );
		}
		$fields_json = self::text( $input, 'json_fields' );
		if ( strlen( $fields_json ) > JsonSourceConfig::MAX_BYTES ) {
			throw self::invalid();
		}
		$fields = json_decode( $fields_json, true );
		$config = JsonSourceConfig::from_array(
			array(
				'version'         => 1,
				'kind'            => $kind,
				'url'             => $url,
				'records_pointer' => $records,
				'next_pointer'    => '1' === self::text( $input, 'json_paginated', '0' ) ? self::text( $input, 'json_next' ) : null,
				'allow_empty'     => '1' === self::text( $input, 'json_allow_empty', '0' ),
				'fields'          => $fields,
			)
		);
		$this->retained = null;
		$name = null === $table ? sanitize_text_field( self::text( $input, 'json_name' ) ) : $table->name();
		if ( '' === trim( $name ) || strlen( $name ) > 512 ) {
			throw new ImportException( esc_html__( 'Enter a table name of at most 512 bytes.', '404ops-data-tables' ) );
		}
		$context = array(
			'snapshot' => $snapshot,
			'config'   => hash( 'sha256', $config->to_json() ),
			'name'     => $name,
			'schedule' => self::text( $input, 'json_schedule', 'manual' ),
		);
		if ( 'save' === $operation ) {
			if ( null === $table ) {
				throw self::invalid();
			}
			$context['rows'] = self::text( $input, 'json_digest' );
			JsonPreviewProof::verify( self::text( $input, 'json_proof' ), 'preview', $context );
			$this->retain_file( $kind, $upload, $upload_name );
			if ( ! $this->service->save_config( $table, $this->with_retained_token( $table, $config ), $context['schedule'] ) ) {
				throw new ImportException( esc_html__( 'The JSON source settings could not be fully saved. Reload the Source tab to check its state.', '404ops-data-tables' ) );
			}
			$this->persist_auto_refresh( $table->id(), $config, $input );
			$after = $this->tables->find( $table->id() );
			return array(
				'message' => __( 'Source settings saved. Preview again to refresh or replace the rows.', '404ops-data-tables' ),
				'state'   => JsonPreviewProof::issue( 'state', array( 'snapshot' => JsonPreviewProof::snapshot( $after ) ) ),
			);
		}
		if ( in_array( $operation, array( 'create', 'replace' ), true ) ) {
			$reviewed         = $context;
			$reviewed['rows'] = self::text( $input, 'json_digest' );
			JsonPreviewProof::verify( self::text( $input, 'json_proof' ), 'preview', $reviewed );
		}
		$columns  = null === $table ? null : $table->columns();
		$order    = null === $table ? 'mdy' : (string) $table->setting( 'date_order' );
		$prepared = 'file' === $kind ? $this->service->prepare_file( $upload ?? '', $config, $columns, $order ) : $this->service->prepare_url( $config, $columns, $order );
		try {
			$context['rows'] = $prepared->fingerprint();
			if ( 'preview' === $operation ) {
				$preview = $prepared->preview( 50 );
				$clipped = false;
				foreach ( $preview as &$row ) {
					foreach ( $row as &$cell ) {
						if ( strlen( $cell ) > 256 ) {
							$cell    = mb_strcut( $cell, 0, 256, 'UTF-8' ) . '…';
							$clipped = true;
						}
					}
					unset( $cell );
				}
				unset( $row );
				return array(
					'rows'          => $preview,
					'cells_clipped' => $clipped,
					'total'         => $prepared->count(),
					'columns'       => $prepared->columns()->to_array(),
					'digest'        => $context['rows'],
					'proof'         => JsonPreviewProof::issue( 'preview', $context ),
				);
			}
			JsonPreviewProof::verify( self::text( $input, 'json_proof' ), 'preview', $context );
			if ( 'create' === $operation && null === $table ) {
				$result = $this->service->create( $prepared, $name );
				$this->retain_file( $kind, $upload, $upload_name );
				$this->persist_retained_token( $result['table_id'] );
				// dt#29: the chosen template (the form's `ops404_dt_template`,
				// sent with the rest of the form data) is applied by the
				// editor's own apply; its notice replaces the plain "saved".
				$args = array(
					'table' => $result['table_id'],
					'tab'   => 'source',
				);
				if ( null !== $this->start ) {
					$args = $this->start->with_template( $args, $result['table_id'], StartFromTemplate::chosen( $input ) );
				}
				if ( ! isset( $args[ Notices::ARG ] ) ) {
					$args[ Notices::ARG ] = 'saved';
				}
				return array(
					'redirect' => Menu::page_url( Menu::SLUG_EDIT, $args ),
				);
			}
			if ( 'replace' === $operation && null !== $table ) {
				$outcome = ( new SyncRunner( $this->tables, new Importer( $this->tables, new RowRepository() ), new SyncLogRepository() ) )->run_prepared( $table, $prepared );
				if ( SyncLogRepository::STATUS_OK !== $outcome['status'] ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- SyncRunner supplies an escaped translated message.
					throw new ImportException( $outcome['message'] );
				}
				$this->retain_file( $kind, $upload, $upload_name );
				$this->persist_retained_token( $table->id() );
				$this->persist_auto_refresh( $table->id(), $config, $input );
				return array(
					'redirect' => Menu::page_url(
						Menu::SLUG_EDIT,
						array(
							'table'      => $table->id(),
							'tab'        => 'source',
							Notices::ARG => 'saved',
						)
					),
				);
			}
			throw self::invalid();
		} finally {
			$prepared->close();
		}
	}

	/** Retain only a committed file operation. Inspections and previews do not allocate storage. */
	private function retain_file( string $kind, ?string $upload, ?string $name ): void {
		if ( 'file' !== $kind || null === $upload || null === $this->store ) {
			return;
		}
		try {
			$this->retained = $this->store->retain( $upload, '' !== (string) $name ? (string) $name : 'source.json', 'json' );
		} catch ( ImportException $error ) {
			$this->retained = null;
		}
	}

	/** @param array<string,mixed> $input */
	private static function text( array $input, string $key, string $fallback = '' ): string {
		$value = $input[ $key ] ?? $fallback;
		if ( ! is_string( $value ) ) {
			throw self::invalid();
		}
		return $value;
	}

	/**
	 * The config to SAVE: the request's own config plus the retained-copy
	 * token. A save without a re-picked file must not silently wipe the
	 * stored token (that would quietly make the table unrefreshable), and a
	 * save WITH a fresh file swaps in the new token. The token is written
	 * here rather than being carried in the proofed config on purpose: the
	 * preview proof hashes the reviewed settings, and apply_prepared()'s
	 * same_config() compares content, not bookkeeping.
	 */
	private function with_retained_token( TableDef $table, JsonSourceConfig $config ): JsonSourceConfig {
		if ( null !== $this->retained ) {
			return $config->with_file( $this->retained['rel'], $this->retained['sha256'] );
		}
		if ( Sources::JSON !== $table->source_type() ) {
			return $config;
		}
		try {
			$stored = JsonSourceConfig::from_json( $table->source_ref() );
		} catch ( ImportException $error ) {
			return $config;
		}
		$file = $stored->file();

		return null !== $file ? $config->with_file( $file['rel'], $file['sha256'] ) : $config;
	}

	/**
	 * Records the retained copy's token on the table's SAVED config, after a
	 * create or replace has actually published. Runs outside the import's
	 * locks on purpose: a failure here leaves the table fully functional
	 * with a legacy (token-less) config -- refresh unavailable, everything
	 * else unchanged.
	 */
	private function persist_retained_token( int $table_id ): void {
		if ( null === $this->retained ) {
			return;
		}
		$after = $this->tables->find( $table_id );
		if ( null === $after || Sources::JSON !== $after->source_type() ) {
			return;
		}
		try {
			$config = JsonSourceConfig::from_json( $after->source_ref() )->with_file( $this->retained['rel'], $this->retained['sha256'] );
		} catch ( ImportException $error ) {
			return;
		}
		$this->tables->update_source( $after->id(), Sources::JSON, $config->to_json(), $after->sync_schedule(), $after->sync_new_cols() );
	}

	/**
	 * Records the request's auto-refresh schedule next to the saved source,
	 * for the dt#18 follow-up. The KIND decides: a JSON FILE source is
	 * refreshable and takes the schedule; a save that switches to the URL
	 * kind retires any stored schedule, exactly as the ordinary save retires
	 * one when a table is re-pointed at a URL -- a schedule on a source
	 * nothing re-reads is a ghost, and the runner's own selection-time gate
	 * makes it inert even if one were stored behind this back.
	 *
	 * Rides the JSON form's own save/replace operations because the JSON tab
	 * is one standalone form (pinned by audit): these fields render inside
	 * it and arrive here, never through the ordinary editor save.
	 *
	 * @param array<string,mixed> $input
	 */
	private function persist_auto_refresh( int $table_id, JsonSourceConfig $config, array $input ): void {
		if ( 'file' !== $config->kind() ) {
			$this->tables->patch_auto_refresh(
				$table_id,
				array(
					AutoRefresh::KEY_SCHEDULE => RefreshSchedules::OFF,
					AutoRefresh::KEY_NEXT_AT  => null,
				)
			);

			return;
		}

		// A form that predates the field (or a caller that never sends it)
		// changes nothing: only an explicit value re-stores the schedule.
		if ( ! array_key_exists( 'auto_refresh', $input ) || ! is_string( $input['auto_refresh'] ) ) {
			return;
		}

		$schedule = RefreshSchedules::sanitize( sanitize_key( $input['auto_refresh'] ) );
		$max      = absint( is_string( $input['auto_refresh_max_attempts'] ?? null ) ? (string) $input['auto_refresh_max_attempts'] : '0' );

		$this->tables->patch_auto_refresh(
			$table_id,
			array(
				AutoRefresh::KEY_SCHEDULE     => $schedule,
				AutoRefresh::KEY_MAX_ATTEMPTS => min( $max, AutoRefresh::MAX_ATTEMPTS_CAP ),
				AutoRefresh::KEY_NEXT_AT      => RefreshSchedules::next_run( $schedule ),
				AutoRefresh::KEY_FAILURES     => 0,
			)
		);
	}

	private static function invalid(): ImportException {
		return new ImportException( esc_html__( 'The JSON request is invalid. Reload and preview the source again.', '404ops-data-tables' ) );
	}
}
