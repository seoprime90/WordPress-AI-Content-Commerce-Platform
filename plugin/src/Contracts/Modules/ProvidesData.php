<?php
/**
 * Optional: a module that stores personal or expiring data.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

use Aiw\Contracts\Privacy\PersonalDataHandler;
use Aiw\Contracts\Privacy\PurgeTarget;

defined( 'ABSPATH' ) || exit;

/**
 * Optional: a module that stores personal or expiring data.
 *
 * Both methods are called even when the module is switched off or did not start, because its data
 * remains: they must not rely on register() or boot(), and the handlers must cope with a missing
 * table.
 */
interface ProvidesData {

	/**
	 * Exporters and erasers of the module's personal data.
	 *
	 * @return PersonalDataHandler[]
	 */
	public function personal_data_handlers(): array;

	/**
	 * What expires. Each target's setting key must be declared by the platform's retention settings;
	 * a period of 0 keeps everything.
	 *
	 * @return PurgeTarget[]
	 */
	public function purge_targets(): array;
}
