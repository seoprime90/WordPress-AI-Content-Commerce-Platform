<?php
/**
 * Holds modules and reports their state.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

defined( 'ABSPATH' ) || exit;

/**
 * Holds modules and reports their state.
 */
interface ModuleRegistry {

	/**
	 * Adds a module.
	 *
	 * @param Module $module The module.
	 * @return void
	 */
	public function add( Module $module ): void;

	/**
	 * State of a module.
	 *
	 * @param string $id Module id.
	 * @return ModuleStatus State and reason.
	 */
	public function status( string $id ): ModuleStatus;
}
