<?php
/**
 * A unit of functionality with its own lifecycle.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Contract names are camelCase.

use Aiw\Contracts\Container;
use Aiw\Contracts\Database\Migration;

/**
 * A unit of functionality with its own lifecycle.
 */
interface Module {

	/**
	 * Module id, for example "skills".
	 *
	 * @return string The id.
	 */
	public function id(): string;

	/**
	 * Module API version the module was written for.
	 *
	 * @return int The version.
	 */
	public function apiVersion(): int;

	/**
	 * What must be present before the module can run.
	 *
	 * @return Requirements The requirements.
	 */
	public function requirements(): Requirements;

	/**
	 * Binds services. Must have no side effects.
	 *
	 * @param Container $services The container.
	 * @return void
	 */
	public function register( Container $services ): void;

	/**
	 * Adds hooks, routes, screens and tasks.
	 *
	 * @param Context $context Boot context.
	 * @return void
	 */
	public function boot( Context $context ): void;

	/**
	 * Capabilities the module adds.
	 *
	 * @return array<string, string[]> Capability mapped to default roles.
	 */
	public function capabilities(): array;

	/**
	 * Ordered schema steps.
	 *
	 * @return Migration[] The migrations.
	 */
	public function migrations(): array;
}
