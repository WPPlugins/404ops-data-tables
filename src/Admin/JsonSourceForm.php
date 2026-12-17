<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Admin;

use Ops404DataTables\Sync\AutoRefresh;
use Ops404DataTables\Sync\JsonSourceConfig;
use Ops404DataTables\Sync\RefreshSchedules;
use Ops404DataTables\Sync\Schedules;
use Ops404DataTables\Table\TableDef;

/** Standalone native WordPress form shared by initial import and Source tab. */
final class JsonSourceForm {
	/**
	 * @param TableDef|null          $table An existing JSON table (its Source tab), or null on Add New.
	 * @param StartFromTemplate|null $start dt#29: Add New's "Start from a template" select; never on a Source tab.
	 */
	public static function render( ?TableDef $table = null, ?StartFromTemplate $start = null ): void {
		$config = null === $table ? null : JsonSourceConfig::from_json( $table->source_ref() );
		$fields = null === $config ? array() : $config->mapping()->fields();
		if ( null !== $table ) {
			$by_key = array_column( $fields, null, 'key' );
			$fields = array();
			foreach ( $table->columns() as $column ) {
				$old      = $by_key[ $column->key() ] ?? array();
				$fields[] = array(
					'key'      => $column->key(),
					'label'    => $column->label(),
					'path'     => $old['path'] ?? '',
					'type'     => $column->type(),
					'currency' => $column->currency(),
					'required' => $old['required'] ?? false,
				);
			}
		}
		$id = null === $table ? 0 : $table->id();
		echo '<section class="ops404-json-source"><h2>' . esc_html( null === $table ? __( 'Import native JSON', '404ops-data-tables' ) : __( 'JSON source and replacement', '404ops-data-tables' ) ) . '</h2>';
		echo '<p>' . esc_html__( 'Import a JSON file or a public HTTPS API. Select the records array and nested fields directly; no CSV conversion is needed.', '404ops-data-tables' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Limits: 512 KiB per file/page, 20 pages, 10 MiB downloaded, 50,000 rows. Public sources only: authentication, XML and private Google Sheets are not supported. For published Google Sheets, use Publish to web → CSV and the CSV URL importer.', '404ops-data-tables' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-json-form data-json-existing="' . esc_attr( (string) $id ) . '" data-json-fields="' . esc_attr( (string) wp_json_encode( $fields ) ) . '">';
		wp_nonce_field( JsonImportController::NONCE, 'json_nonce', false );
		self::hidden( 'action', JsonImportController::ACTION );
		self::hidden( 'json_table', (string) $id );
		self::hidden( 'json_state', null === $table ? '' : JsonPreviewProof::issue( 'state', array( 'snapshot' => JsonPreviewProof::snapshot( $table ) ) ) );
		self::hidden( 'json_proof', '' );
		self::hidden( 'json_digest', '' );
		self::hidden( 'json_fields', '' );
		if ( null === $table ) {
			self::input( 'json_name', __( 'Table name', '404ops-data-tables' ), '', 'text' );
			if ( null !== $start ) {
				$start->render( 'ops404-dt-json-template', 'csv-tables-json-template' );
			}
		}
		echo '<p><label for="json_kind">' . esc_html__( 'Source kind', '404ops-data-tables' ) . ' <select id="json_kind" name="json_kind"><option value="file"' . selected( null === $config ? 'file' : $config->kind(), 'file', false ) . '>' . esc_html__( 'JSON file', '404ops-data-tables' ) . '</option><option value="url"' . selected( null === $config ? 'file' : $config->kind(), 'url', false ) . '>' . esc_html__( 'Public HTTPS JSON URL', '404ops-data-tables' ) . '</option></select></label></p>';
		echo '<div data-json-file-controls><p><label for="json_file">' . esc_html__( 'Choose a JSON file', '404ops-data-tables' ) . '<br /><input id="json_file" type="file" name="json_file" accept=".json,application/json" /></label></p><p class="description">' . esc_html__( 'Keep this page open while inspecting and previewing. Your file stays selected in this browser; the server does not retain the upload between requests.', '404ops-data-tables' ) . '</p></div>';
		echo '<div data-json-url-controls>';
		self::input( 'json_url', __( 'Public HTTPS URL', '404ops-data-tables' ), null === $config ? '' : $config->url(), 'url' );
		echo '<p><label for="json_paginated"><input id="json_paginated" type="checkbox" name="json_paginated" value="1"' . checked( null !== $config && null !== $config->next_pointer(), true, false ) . ' /> ' . esc_html__( 'Follow a JSON next-page field', '404ops-data-tables' ) . '</label></p>';
		self::input( 'json_next', __( 'Next-page JSON Pointer', '404ops-data-tables' ), null === $config ? '/next' : ( $config->next_pointer() ?? '/next' ) );
		echo '<p class="description">' . esc_html__( 'The next field must contain an absolute HTTPS URL on the same host, or null on the last page. Redirects and credentials in URLs are not supported.', '404ops-data-tables' ) . '</p></div>';
		self::input( 'json_records', __( 'Records JSON Pointer (empty for a root array)', '404ops-data-tables' ), null === $config ? '' : $config->records_pointer() );
		echo '<p class="description">' . esc_html__( 'Example: /data/items. Field paths are relative to each record, such as /customer/name or /tags/0. Use ~1 for a slash in a property name and ~0 for a tilde.', '404ops-data-tables' ) . '</p>';
		echo '<p><button type="button" class="button" data-json-operation="inspect" data-testid="csv-tables-json-inspect">' . esc_html__( 'Inspect fields', '404ops-data-tables' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Field inspection examines at most 50 records from the first page only. Preview validates every configured page before you can create or replace a table.', '404ops-data-tables' ) . '</p><div data-json-inspection></div>';
		echo '<h3>' . esc_html__( 'Map fields to table columns', '404ops-data-tables' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Text preserves the original number or string exactly. Number expands exponents without rounding, within 20 integral and 10 fractional digits. Missing optional values become blank; required missing/null values stop the import.', '404ops-data-tables' ) . '</p>';
		if ( null !== $table ) {
			echo '<p class="description">' . esc_html__( 'Column keys, types, labels, visibility and order follow the existing table. Change columns in the Columns tab, then review this mapping.', '404ops-data-tables' ) . '</p>';
		}
		echo '<div class="ops404-json-scroll"><table class="widefat striped" data-json-map><thead><tr>';
		foreach ( array( __( 'Key', '404ops-data-tables' ), __( 'Label', '404ops-data-tables' ), __( 'Field path', '404ops-data-tables' ), __( 'Type', '404ops-data-tables' ), __( 'Required', '404ops-data-tables' ), __( 'Order', '404ops-data-tables' ) ) as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody></tbody></table></div>';
		if ( null === $table ) {
			echo '<p><button type="button" class="button" data-json-add data-testid="csv-tables-json-add">' . esc_html__( 'Add mapped column', '404ops-data-tables' ) . '</button></p>';
		}
		echo '<p><label for="json_allow_empty"><input id="json_allow_empty" type="checkbox" name="json_allow_empty" value="1"' . checked( null !== $config && $config->allow_empty(), true, false ) . ' /> ' . esc_html__( 'Allow a valid empty records array to publish an empty table (removes all current rows on refresh)', '404ops-data-tables' ) . '</label></p>';
		if ( null !== $table ) {
			echo '<p><label for="json_schedule">' . esc_html__( 'Automatic refresh', '404ops-data-tables' ) . ' <select id="json_schedule" name="json_schedule">';
			foreach ( Schedules::labels() as $schedule => $label ) {
				if ( in_array( $schedule, Schedules::available(), true ) ) {
					echo '<option value="' . esc_attr( $schedule ) . '"' . selected( $schedule, $table->sync_schedule(), false ) . '>' . esc_html( $label ) . '</option>';
				}
			}
			echo '</select></label></p><p class="description">' . esc_html__( 'Manual refresh is free. Hourly/daily scheduling requires Pro and a public URL. WordPress cron may run late on quiet sites; uploaded files must be replaced manually.', '404ops-data-tables' ) . '</p>';
		}
		self::auto_refresh_fields( $table, $config );
		echo '<p><button type="button" class="button" data-json-operation="preview" data-testid="csv-tables-json-preview">' . esc_html__( 'Preview table', '404ops-data-tables' ) . '</button> ';
		if ( null === $table ) {
			echo '<button type="button" class="button button-primary" data-json-operation="create" data-testid="csv-tables-json-create" data-json-reviewed disabled>' . esc_html__( 'Create table', '404ops-data-tables' ) . '</button>';
		} else {
			echo '<button type="button" class="button" data-json-operation="save" data-testid="csv-tables-json-save" data-json-reviewed disabled>' . esc_html__( 'Save source settings', '404ops-data-tables' ) . '</button> <button type="button" class="button button-primary" data-json-operation="replace" data-testid="csv-tables-json-replace" data-json-reviewed disabled>' . esc_html__( 'Refresh / replace rows', '404ops-data-tables' ) . '</button>';
		}
		echo '</p><p role="status" aria-live="polite" data-json-status></p><p><button type="button" class="button" data-json-reload data-testid="csv-tables-json-reload" hidden>' . esc_html( null === $table ? __( 'Reload import page', '404ops-data-tables' ) : __( 'Reload Source tab', '404ops-data-tables' ) ) . '</button></p><div class="ops404-json-scroll" data-json-preview></div><noscript><p>' . esc_html__( 'Enable JavaScript to inspect and preview JSON. CSV and Excel import remain available above.', '404ops-data-tables' ) . '</p></noscript></form></section>';
	}

	private static function hidden( string $name, string $value ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
	}

	/**
	 * The auto-refresh schedule for an EXISTING refreshable source: a JSON
	 * FILE table (the URL kind is a sync source, not a refreshable one).
	 * Rendered inside THIS form -- the JSON tab is one standalone form by
	 * audit -- and read back by `JsonImportController::process()` on the
	 * form's own save/replace operations.
	 */
	private static function auto_refresh_fields( ?TableDef $table, ?JsonSourceConfig $config ): void {
		if ( null === $table || null === $config || 'file' !== $config->kind() ) {
			return;
		}

		echo '<p><label for="auto_refresh">' . esc_html__( 'Refresh automatically', '404ops-data-tables' ) . ' <select id="auto_refresh" name="auto_refresh">';
		$current = (string) $table->setting( AutoRefresh::KEY_SCHEDULE );
		foreach ( RefreshSchedules::labels() as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $value, $current, false ), esc_html( $label ) );
		}
		echo '</select></label></p>';

		$stored_max = $table->setting( AutoRefresh::KEY_MAX_ATTEMPTS );
		$stored_max = max( 0, min( AutoRefresh::MAX_ATTEMPTS_CAP, is_numeric( $stored_max ) ? (int) $stored_max : 0 ) );

		printf(
			'<p><label for="auto_refresh_max_attempts">%1$s <input type="number" id="auto_refresh_max_attempts" name="auto_refresh_max_attempts" class="small-text" min="0" max="%2$d" step="1" value="%3$d" /></label></p>',
			esc_html__( 'Stop trying after this many failed attempts in a row (0 means never stop):', '404ops-data-tables' ),
			(int) AutoRefresh::MAX_ATTEMPTS_CAP,
			(int) $stored_max
		);
		echo '<p class="description">' . esc_html__( 'A scheduled refresh re-reads the retained copy of your file; if a run fails, the table keeps its previous rows and the reason appears under Last auto-refresh.', '404ops-data-tables' ) . '</p>';
	}

	private static function input( string $name, string $label, string $value, string $type = 'text' ): void {
		echo '<p><label for="' . esc_attr( $name ) . '">' . esc_html( $label ) . '<br /><input id="' . esc_attr( $name ) . '" class="large-text" type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" /></label></p>';
	}
}
