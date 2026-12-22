<?php
/**
 * Where a module is in its lifecycle.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * Where a module is in its lifecycle.
 */
enum ModuleState: string {

	/**
	 * Running.
	 */
	case Active = 'active';

	/**
	 * Switched off by the owner.
	 */
	case Disabled = 'disabled';

	/**
	 * A requirement is missing.
	 */
	case Unavailable = 'unavailable';

	/**
	 * It threw while starting.
	 */
	case Failed = 'failed';
}
