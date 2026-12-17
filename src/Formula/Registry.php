<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/** Free-owned inert bridge. The latest compatible add-on registers one provider. */
final class Registry {
	private static ?Provider $provider = null;

	public static function register( Provider $provider ): void {
		self::$provider = $provider;
	}

	public static function configuration( TableDef $table ): Configuration {
		return self::materializer( $table )->configuration();
	}

	public static function materializer( TableDef $table ): Materializer {
		return null === self::$provider ? new EmptyMaterializer() : self::$provider->materializer( $table );
	}

	/** Clears a deactivated provider during a same-process plugin reboot. */
	public static function clear(): void {
		self::$provider = null;
	}
}
