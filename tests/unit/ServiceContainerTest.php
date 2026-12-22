<?php
/**
 * Container behaviour.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Container;
use Aiw\Contracts\Exception\CircularDependency;
use Aiw\Contracts\Exception\ReservedService;
use Aiw\Contracts\Exception\ServiceAlreadyBound;
use Aiw\Contracts\Exception\ServiceNotFound;
use Aiw\Core\Container\ServiceContainer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * Covers ServiceContainer.
 */
final class ServiceContainerTest extends TestCase {

	/**
	 * The factory runs once, on first use, and receives the container.
	 */
	public function test_builds_one_instance_on_first_use(): void {
		$container = new ServiceContainer();
		$calls     = 0;

		$container->bind(
			'vendor.service',
			function ( Container $given ) use ( &$calls, $container ) {
				++$calls;
				$this->assertSame( $container, $given );
				return new stdClass();
			}
		);

		$this->assertTrue( $container->has( 'vendor.service' ) );
		$this->assertSame( 0, $calls );
		$this->assertSame( $container->get( 'vendor.service' ), $container->get( 'vendor.service' ) );
		$this->assertSame( 1, $calls );
	}

	/**
	 * Core ids cannot be taken or replaced through the contract.
	 */
	public function test_core_ids_are_protected(): void {
		$container = new ServiceContainer();
		$factory   = static function () {
			return new stdClass();
		};
		$container->bindCore( 'Aiw\Contracts\Skills\SkillResolver', $factory );
		$original = $container->get( 'Aiw\Contracts\Skills\SkillResolver' );

		foreach ( array( 'Aiw\Contracts\Skills\SkillResolver', '\Aiw\Contracts\Jobs\JobQueue', 'aiw\contracts\Anything' ) as $id ) {
			try {
				$container->bind( $id, $factory );
				$this->fail( 'Bound a reserved id: ' . $id );
			} catch ( ReservedService $error ) {
				$this->assertStringContainsString( 'reserved', $error->getMessage() );
			}
		}

		$this->assertSame( $original, $container->get( 'Aiw\Contracts\Skills\SkillResolver' ) );
		$this->expectException( ServiceAlreadyBound::class );
		$container->bindCore( 'Aiw\Contracts\Skills\SkillResolver', $factory );
	}

	/**
	 * No id can be bound twice.
	 */
	public function test_an_id_is_bound_once(): void {
		$container = new ServiceContainer();
		$factory   = static function () {
			return new stdClass();
		};
		$container->bind( 'vendor.service', $factory );

		$this->expectException( ServiceAlreadyBound::class );
		$container->bind( 'vendor.service', $factory );
	}

	/**
	 * Unknown ids fail by name.
	 */
	public function test_unknown_id(): void {
		$this->expectException( ServiceNotFound::class );
		( new ServiceContainer() )->get( 'missing' );
	}

	/**
	 * A cycle is reported instead of recursing forever.
	 */
	public function test_circular_build(): void {
		$container = new ServiceContainer();
		$container->bind(
			'a',
			static function ( Container $c ) {
				return $c->get( 'b' );
			}
		);
		$container->bind(
			'b',
			static function ( Container $c ) {
				return $c->get( 'a' );
			}
		);

		$this->expectException( CircularDependency::class );
		$container->get( 'a' );
	}

	/**
	 * A failed build is not cached and does not look like a cycle next time.
	 */
	public function test_failed_build_can_be_retried(): void {
		$container = new ServiceContainer();
		$attempts  = 0;
		$container->bind(
			'flaky',
			static function () use ( &$attempts ) {
				if ( 1 === ++$attempts ) {
					throw new RuntimeException( 'first time' );
				}
				return new stdClass();
			}
		);

		try {
			$container->get( 'flaky' );
			$this->fail( 'Expected the first build to fail.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'first time', $error->getMessage() );
		}

		$this->assertInstanceOf( stdClass::class, $container->get( 'flaky' ) );
	}
}
