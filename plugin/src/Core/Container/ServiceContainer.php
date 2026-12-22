<?php
/**
 * The container. Not a security boundary: modules are ordinary PHP.
 *
 * @package Aiw
 */

namespace Aiw\Core\Container;

defined( 'ABSPATH' ) || exit;

use Aiw\Contracts\Container;
use Aiw\Contracts\Exception\CircularDependency;
use Aiw\Contracts\Exception\ReservedService;
use Aiw\Contracts\Exception\ServiceAlreadyBound;
use Aiw\Contracts\Exception\ServiceNotFound;
use Closure;

/**
 * The container. Not a security boundary: modules are ordinary PHP.
 */
final class ServiceContainer implements Container {

	/**
	 * Factories by id.
	 *
	 * @var array<string, Closure>
	 */
	private array $factories = array();

	/**
	 * Built services.
	 *
	 * @var array<string, object>
	 */
	private array $instances = array();

	/**
	 * Ids being built.
	 *
	 * @var array<string, true>
	 */
	private array $building = array();

	/**
	 * Binds a service. Core ids and ids already bound are refused.
	 *
	 * @param string  $id      Service id.
	 * @param Closure $factory Factory.
	 * @return void
	 * @throws ReservedService When the id belongs to core.
	 */
	public function bind( string $id, Closure $factory ): void {
		// Core contract names are reserved, in any letter case.
		if ( 0 === stripos( ltrim( $id, '\\' ), 'Aiw\\Contracts\\' ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the id is a class name from code.
			throw new ReservedService( 'The service id is reserved for core: ' . $id );
		}
		$this->add( $id, $factory );
	}

	/**
	 * Binds a core service. Not part of the contract modules see.
	 *
	 * @param string  $id      Service id.
	 * @param Closure $factory Factory.
	 * @return void
	 */
	public function bindCore( string $id, Closure $factory ): void {
		$this->add( $id, $factory );
	}

	/**
	 * Returns the shared instance.
	 *
	 * @param string $id Service id.
	 * @return object The service.
	 * @throws ServiceNotFound    When nothing is bound.
	 * @throws CircularDependency When the service needs itself.
	 */
	public function get( string $id ): object {
		if ( isset( $this->instances[ $id ] ) ) {
			return $this->instances[ $id ];
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the id is a class name from code.
			throw new ServiceNotFound( 'No service is bound: ' . $id );
		}

		if ( isset( $this->building[ $id ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the id is a class name from code.
			throw new CircularDependency( 'The service needs itself: ' . $id );
		}

		$this->building[ $id ] = true;

		try {
			$service = ( $this->factories[ $id ] )( $this );
		} finally {
			unset( $this->building[ $id ] );
		}

		$this->instances[ $id ] = $service;

		return $service;
	}

	/**
	 * Whether a service is bound.
	 *
	 * @param string $id Service id.
	 * @return bool True when bound.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}

	/**
	 * Stores a factory once.
	 *
	 * @param string  $id      Service id.
	 * @param Closure $factory Factory.
	 * @return void
	 * @throws ServiceAlreadyBound When the id is taken.
	 */
	private function add( string $id, Closure $factory ): void {
		if ( isset( $this->factories[ $id ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the id is a class name from code.
			throw new ServiceAlreadyBound( 'The service id is already bound: ' . $id );
		}

		$this->factories[ $id ] = $factory;
	}
}
