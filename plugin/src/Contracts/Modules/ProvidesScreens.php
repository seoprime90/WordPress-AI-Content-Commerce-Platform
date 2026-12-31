<?php
/**
 * Optional: a module with admin screens.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

use Aiw\Contracts\Admin\Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Optional: a module with admin screens. Asked only while the module is running.
 */
interface ProvidesScreens {

	/**
	 * The screens.
	 *
	 * @return Screen[]
	 */
	public function screens(): array;
}
