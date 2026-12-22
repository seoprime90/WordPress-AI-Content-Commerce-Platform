<?php
/**
 * The container as WordPress builds it.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Exception\ReservedService;
use Aiw\Contracts\Skills\SkillResolver;
use Aiw\Core\Skills\NullSkillResolver;
use Aiw\Kernel;
use stdClass;
use WP_UnitTestCase;

/**
 * Covers Kernel::boot().
 */
final class KernelContainerTest extends WP_UnitTestCase {

	/**
	 * The container exists after plugins_loaded and keeps one instance per id.
	 */
	public function test_container_is_built_once(): void {
		$container = Kernel::container();
		$this->assertNotNull( $container );

		$resolver = $container->get( SkillResolver::class );
		$this->assertInstanceOf( NullSkillResolver::class, $resolver );

		Kernel::start();
		Kernel::boot();
		$this->assertSame( $container, Kernel::container() );
		$this->assertSame( $resolver, Kernel::container()->get( SkillResolver::class ) );
	}

	/**
	 * Other code cannot replace a core service.
	 */
	public function test_core_service_cannot_be_replaced(): void {
		$this->expectException( ReservedService::class );
		Kernel::container()->bind(
			SkillResolver::class,
			static function () {
				return new stdClass();
			}
		);
	}
}
