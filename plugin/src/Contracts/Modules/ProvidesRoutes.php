<?php
/**
 * Optional: a module with REST routes.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

use Aiw\Contracts\Rest\Route;

defined( 'ABSPATH' ) || exit;

/**
 * Optional: a module with routes under aiw/v1. Asked only while the module is running.
 */
interface ProvidesRoutes {

	/**
	 * The routes. The platform checks their capabilities and arguments.
	 *
	 * @return Route[]
	 */
	public function routes(): array;
}
