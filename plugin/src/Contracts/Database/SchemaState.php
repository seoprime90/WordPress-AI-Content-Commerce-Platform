<?php
/**
 * State of a component's schema.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Database;

defined( 'ABSPATH' ) || exit;

/**
 * State of a component's schema. Only Ready is usable.
 */
enum SchemaState: string {

	// Not registered in this request, or a platform component with no migrations.
	case Unknown = 'unknown';

	// A step failed, or the migration list or stored state is unusable.
	case Failed = 'failed';

	// The database was written by newer code.
	case Newer = 'newer';

	case Ready = 'ready';

	// Steps are waiting, or another request is running them.
	case Pending = 'pending';
}
