<?php
/**
 * A deliberately small service container. Services are shared and built on first use.
 *
 * @package Aiw
 */

namespace Aiw\Contracts;

defined( 'ABSPATH' ) || exit;

use Closure;

/**
 * A deliberately small service container. Services are shared and built on first use.
 */
interface Container {

	/**
	 * Binds a service factory.
	 *
	 * @param string  $id      Service id.
	 * @param Closure $factory Receives the container and returns the service.
	 * @return void
	 * @throws Exception\ServiceAlreadyBound When the id is taken.
	 * @throws Exception\ReservedService When the id belongs to core.
	 */
	public function bind( string $id, Closure $factory ): void;

	/**
	 * Returns the shared instance of a service.
	 *
	 * @param string $id Service id.
	 * @return object The service.
	 * @throws Exception\ServiceNotFound When nothing is bound.
	 * @throws Exception\CircularDependency When the service needs itself.
	 */
	public function get( string $id ): object;

	/**
	 * Whether a service is bound.
	 *
	 * @param string $id Service id.
	 * @return bool True when bound.
	 */
	public function has( string $id ): bool;
}
