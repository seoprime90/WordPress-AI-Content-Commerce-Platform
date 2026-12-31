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
use Aiw\Contracts\Privacy\PersonalDataHandler;
use Aiw\Contracts\Skills\SkillContext;
use Aiw\Contracts\Skills\SkillResolver;
use Aiw\Tests\Fixtures\FixtureModule;
use Aiw\Core\Skills\ModuleSkillResolver;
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
		$this->assertInstanceOf( ModuleSkillResolver::class, $resolver );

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
	 * Modules supply the Skill resolver and personal data handlers through contracts.
	 */
	public function test_module_data_and_resolver_reach_the_platform(): void {
		$handler                 = $this->createStub( PersonalDataHandler::class );
		FixtureModule::$handlers = array( $handler );
		$handler->method( 'id' )->willReturn( 'fixture-data' );
		$handler->method( 'label' )->willReturn( 'Fixture data' );

		try {
			$this->assertStringContainsString( 'fixture-data', implode( ' ', array_keys( Kernel::register_privacy_exporters( array() ) ) ) );
		} finally {
			FixtureModule::$handlers = array();
		}

		// The built-in Skills module answers: with no Skills, only what the request asks for.
		$this->assertSame( 'asked', Kernel::container()->get( SkillResolver::class )->resolve( new SkillContext( 'demo.write', 'en', requestInstructions: 'asked' ) )->instructions );
		// After modules boot, so their purge targets are included.
		$this->assertSame( 30, has_action( 'init', array( Kernel::class, 'schedule_privacy_purge' ) ) );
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
