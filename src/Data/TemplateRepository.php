<?php
/**
 * @package Ops404DataTables
 */

namespace Ops404DataTables\Data;

use Ops404DataTables\Support\Clock;
use Ops404DataTables\Table\Template;
use Ops404DataTables\Table\TemplateCatalog;
use Ops404DataTables\Table\TemplateDocument;
use Ops404DataTables\Table\TemplateEdit;
use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/**
 * Where saved table templates live: ONE non-autoloaded option.
 *
 * Every rule about what may be stored -- the bounds, the monotonic ids, the
 * normalization -- is `Table\TemplateCatalog`'s and `Table\Template`'s, and
 * pure. This class is only "read the option, hand it to the catalog, write
 * what comes back", which is why a corrupted option can degrade to an empty
 * list but never to a fatal: `catalog()` re-normalizes on EVERY read.
 *
 * NON-AUTOLOADED, on purpose. A catalog can reach half a megabyte, and it is
 * read only on the handful of admin screens that offer templates -- never on a
 * front-end request, and never by the shortcode, the REST surface or a block.
 * (`update_option()`'s third argument applies when the row is created, which
 * is the only time this option is ever added.) The option name is a literal in
 * `Uninstaller::options()`, and `UninstallCoverageTest` fails the build if
 * that ever stops being true.
 *
 * NAMED LIMIT: the write is a read-modify-write on one row with no lock. Two
 * admins saving a template in the same instant can lose one of the two saves
 * (last writer wins); the loser is told nothing. Saving a template is a rare,
 * single-admin action on a settings-scale option, so slice 1 does not pay for
 * a lock -- but it is the honest answer to "what if two people...".
 *
 * @since 3.14.0
 */
final class TemplateRepository {

	public const OPTION = 'ops404_data_tables_templates';

	public function catalog(): TemplateCatalog {
		return TemplateCatalog::from_option( get_option( self::OPTION, array() ) );
	}

	/** @return list<Template> */
	public function all(): array {
		return $this->catalog()->items();
	}

	public function find( int $id ): ?Template {
		return $this->catalog()->find( $id );
	}

	/**
	 * Captures a table's presentation under $name.
	 *
	 * @return array{status:string,id:int} status is one of `ok`, `name_empty`,
	 *         `limit`, `too_large`, `write_failed`.
	 */
	public function save_from_table( string $name, TableDef $table ): array {
		$result = $this->catalog()->with_captured( $name, Clock::now_mysql(), $table->columns(), $table->settings() );

		if ( 'ok' !== $result['status'] || null === $result['catalog'] ) {
			return array(
				'status' => $result['status'],
				'id'     => 0,
			);
		}

		if ( ! $this->write( $result['catalog'] ) ) {
			return array(
				'status' => 'write_failed',
				'id'     => 0,
			);
		}

		return array(
			'status' => 'ok',
			'id'     => $result['id'],
		);
	}

	/**
	 * @return string `deleted`, `missing` (no such template) or `write_failed`.
	 */
	public function delete( int $id ): string {
		$next = $this->catalog()->without( $id );

		if ( null === $next ) {
			return 'missing';
		}

		return $this->write( $next ) ? 'deleted' : 'write_failed';
	}

	/**
	 * Adds the template a document carries -- an uploaded file or a built-in
	 * starter -- through `TemplateDocument::parse()` (the envelope) and
	 * `TemplateCatalog::with_template()` (the bounds and the name suffix).
	 * There is no other way in: a starter is imported exactly like a file.
	 *
	 * $name, when given, replaces the document's own name BEFORE the
	 * collision check (a starter's translated name); it is cleaned by the
	 * same `Template::with_name()` read.
	 *
	 * @since 3.18.0
	 * @return array{status:string,id:int,name:string,renamed:bool,dropped:list<string>,adjusted:list<string>,dropped_count:int,adjusted_count:int}
	 *         status is one of `ok`, `too_large`, `invalid`, `version`,
	 *         `empty`, `limit`, `write_failed`.
	 */
	public function import_document( string $bytes, string $name = '' ): array {
		$parsed = TemplateDocument::parse( $bytes );
		$answer = array(
			'status'         => $parsed['status'],
			'id'             => 0,
			'name'           => '',
			'renamed'        => false,
			'dropped'        => $parsed['dropped'],
			'adjusted'       => $parsed['adjusted'],
			'dropped_count'  => $parsed['dropped_count'],
			'adjusted_count' => $parsed['adjusted_count'],
		);

		$template = $parsed['template'];
		if ( 'ok' !== $parsed['status'] || null === $template ) {
			return $answer;
		}

		if ( '' !== $name ) {
			$template = $template->with_name( $name ) ?? $template;
		}

		$added = $this->catalog()->with_template( $template, Clock::now_mysql() );

		if ( 'ok' !== $added['status'] || null === $added['catalog'] ) {
			$answer['status'] = $added['status'];

			return $answer;
		}

		if ( ! $this->write( $added['catalog'] ) ) {
			$answer['status'] = 'write_failed';

			return $answer;
		}

		$answer['id']      = $added['id'];
		$answer['name']    = $added['name'];
		$answer['renamed'] = $added['renamed'];

		return $answer;
	}

	/**
	 * The export document for template $id, as the JSON bytes a download
	 * carries, or NULL when there is no such template.
	 *
	 * @since 3.18.0
	 */
	public function export_json( int $id ): ?string {
		$template = $this->find( $id );
		if ( null === $template ) {
			return null;
		}

		$json = wp_json_encode(
			TemplateDocument::export( $template, '404ops Data Tables ' . OPS404_DATA_TABLES_VERSION ),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		return is_string( $json ) ? $json . "\n" : null;
	}

	/**
	 * @since 3.18.0
	 * @return string `renamed`, `unchanged`, `missing`, `name_empty`,
	 *         `name_taken`, `too_large` or `write_failed`.
	 */
	public function rename( int $id, string $name ): string {
		$catalog = $this->catalog();
		$current = $catalog->find( $id );

		// `update_option()` answers false for an unchanged value, so a name
		// that CLEANS to the current one is answered here, not reported as a
		// failed write.
		$cleaned = null === $current ? null : $current->with_name( $name );
		if ( null !== $current && null !== $cleaned && $cleaned->name() === $current->name() ) {
			return 'unchanged';
		}

		$result = $catalog->renamed( $id, $name );

		if ( 'ok' !== $result['status'] || null === $result['catalog'] ) {
			return $result['status'];
		}

		return $this->write( $result['catalog'] ) ? 'renamed' : 'write_failed';
	}

	/**
	 * Stores an in-place edit of template $id (dt#29): the `view=edit` form's
	 * raw subtree through `Table\TemplateEdit::apply()` (the one normalizer,
	 * `Template::from_array()`) and `TemplateCatalog::replaced()` (the name
	 * and byte rules). The id and creation stamp never change.
	 *
	 * @since 3.28.0
	 * @param array<mixed> $raw The unslashed `tpl` POST subtree.
	 * @return string `updated`, `unchanged`, `missing`, `name_empty`,
	 *         `name_taken`, `no_columns`, `too_large` or `write_failed`.
	 */
	public function update( int $id, array $raw ): string {
		$catalog = $this->catalog();
		$current = $catalog->find( $id );
		if ( null === $current ) {
			return 'missing';
		}

		$edit = TemplateEdit::apply( $current, $raw );
		if ( 'ok' !== $edit['status'] || null === $edit['template'] ) {
			return $edit['status'];
		}

		$result = $catalog->replaced( $edit['template'] );
		if ( 'ok' !== $result['status'] || null === $result['catalog'] ) {
			return $result['status'];
		}

		// `update_option()` answers false for an unchanged value; an edit that
		// normalizes to the stored template is answered here, not reported as
		// a failed write (the rename precedent).
		if ( $result['catalog']->to_array() === $catalog->to_array() ) {
			return 'unchanged';
		}

		return $this->write( $result['catalog'] ) ? 'updated' : 'write_failed';
	}

	private function write( TemplateCatalog $catalog ): bool {
		return update_option( self::OPTION, $catalog->to_array(), false );
	}
}
