<?php
/** @package Ops404DataTables */

namespace Ops404DataTables\Formula;

use Ops404DataTables\Table\TableDef;

defined( 'ABSPATH' ) || exit;

/** Late-bound formula configuration provider implemented by an add-on. */
interface Provider {
	public function materializer( TableDef $table ): Materializer;
}
