<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Import;

/** Bounded mapping discovery. Returned strings still require output escaping. */
final class JsonInspection {
	/**
	 * @param mixed $tree Parsed JSON.
	 * @return array{paths:array<int,array{path:string,kinds:string[],samples:string[]}>,rows_inspected:int,truncated:bool}
	 */
	public static function inspect( $tree, string $records_pointer ): array {
		$selected = ( new JsonPointer( $records_pointer ) )->select( $tree );
		if ( ! $selected['found'] || ! is_array( $selected['value'] ) ) {
			throw new ImportException( esc_html__( 'The JSON records path must select an array of objects.', '404ops-data-tables' ) );
		}
		$paths     = array();
		$inspected = 0;
		$truncated = count( $selected['value'] ) > 50;
		foreach ( array_slice( $selected['value'], 0, 50 ) as $record ) {
			if ( ! $record instanceof \stdClass ) {
				throw new ImportException( esc_html__( 'Each JSON record must be an object.', '404ops-data-tables' ) );
			}
			self::walk( $record, '', $paths, $truncated );
			++$inspected;
		}
		return array(
			'paths'          => array_values( $paths ),
			'rows_inspected' => $inspected,
			'truncated'      => $truncated,
		);
	}

	/**
	 * @param mixed $value Parsed JSON value.
	 * @param array<string,array{path:string,kinds:string[],samples:string[]}> $paths Collected scalar paths.
	 */
	private static function walk( $value, string $path, array &$paths, bool &$truncated ): void {
		if ( is_array( $value ) || $value instanceof \stdClass ) {
			foreach ( ( $value instanceof \stdClass ? get_object_vars( $value ) : $value ) as $key => $child ) {
				if ( false !== strpbrk( (string) $key, '<>' ) ) {
					continue;
				}
				$segment = str_replace( array( '~', '/' ), array( '~0', '~1' ), (string) $key );
				self::walk( $child, $path . '/' . $segment, $paths, $truncated );
			}
			return;
		}
		if ( strlen( $path ) > 1024 || ( ! isset( $paths[ $path ] ) && count( $paths ) >= 100 ) ) {
			$truncated = true;
			return;
		}
		$kind = $value instanceof JsonNumber ? 'number' : ( null === $value ? 'null' : ( is_bool( $value ) ? 'boolean' : 'string' ) );
		$text = $value instanceof JsonNumber ? $value->text() : ( null === $value ? '' : ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value ) );
		if ( strlen( $text ) > 256 ) {
			$text      = mb_strcut( $text, 0, 256, 'UTF-8' ) . '…';
			$truncated = true;
		}
		$paths[ $path ] = $paths[ $path ] ?? array(
			'path'    => $path,
			'kinds'   => array(),
			'samples' => array(),
		);
		if ( ! in_array( $kind, $paths[ $path ]['kinds'], true ) ) {
			$paths[ $path ]['kinds'][] = $kind;
		}
		if ( count( $paths[ $path ]['samples'] ) < 3 && ! in_array( $text, $paths[ $path ]['samples'], true ) ) {
			$paths[ $path ]['samples'][] = $text;
		}
	}
}
