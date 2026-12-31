<?php
/**
 * The container as WordPress builds it.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\AdapterRegistry;
use Aiw\Contracts\Ai\AiGateway;
use Aiw\Contracts\Ai\TaskRegistry;
use Aiw\Contracts\Exception\ReservedService;
use Aiw\Contracts\Skills\SkillResolver;
use Aiw\Core\Skills\NullSkillResolver;
use Aiw\Gateway\Pipeline;
use Aiw\Gateway\TaskList;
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
	 * Modules declare tasks and adapters through shared registries.
	 */
	public function test_ai_registries_are_shared_core_services(): void {
		$container = Kernel::container();

		$this->assertInstanceOf( TaskList::class, $container->get( TaskRegistry::class ) );
		$this->assertSame( $container->get( TaskRegistry::class ), $container->get( TaskRegistry::class ) );
		$this->assertInstanceOf( Pipeline::class, $container->get( AiGateway::class ) );
	}

	/**
	 * Modules get this container, so it must not hand out anything that can call a provider.
	 */
	public function test_adapters_are_not_in_the_container(): void {
		$this->assertFalse( Kernel::container()->has( AdapterRegistry::class ) );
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
