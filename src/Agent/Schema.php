<?php

namespace Ops404DataTables\Agent;

defined( 'ABSPATH' ) || exit;

final class Schema {
	/** @return array{type:string,minimum:int,maximum:int,description:string} */
	public static function id_property( string $description ): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 9007199254740991,
			'description' => $description,
		);
	}

	/** @return array<string,array{type:string,minimum:int,maximum:int}> */
	public static function paging_properties(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 10000,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 50,
			),
		);
	}
}
