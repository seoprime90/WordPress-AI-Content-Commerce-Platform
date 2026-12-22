<?php
/**
 * Modules as WordPress starts them.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Modules\ModuleRegistry;
use Aiw\Contracts\Modules\ModuleState;
use Aiw\Core\Container\ServiceContainer;
use Aiw\Core\Modules\ModuleRunner;
use Aiw\Core\Modules\ModuleSwitches;
use Aiw\Kernel;
use Aiw\Tests\Fixtures\FixtureModule;
use WP_UnitTestCase;

/**
 * Covers the registry through the kernel.
 */
final class ModuleRegistryTest extends WP_UnitTestCase {

	/**
	 * The fixture added through the filter registered at init and booted.
	 */
	public function test_fixture_registers_and_boots(): void {
		$modules = Kernel::container()->get( ModuleRegistry::class );

		$this->assertSame( ModuleState::Active, $modules->status( 'fixture' )->state );
		$this->assertContains( 'register fixture', FixtureModule::$calls );
		$this->assertContains( 'boot fixture', FixtureModule::$calls );
		$this->assertSame( 5, has_action( 'init', array( $modules, 'register_all' ) ) );
		$this->assertSame( 25, has_action( 'init', array( $modules, 'boot_all' ) ) );
	}

	/**
	 * Switching a module off keeps it from running on the next start, and on brings it back.
	 */
	public function test_disable_and_enable(): void {
		$switches = new ModuleSwitches();
		$start    = static function () use ( $switches ): ModuleState {
			$runner = new ModuleRunner( new ServiceContainer(), $switches->disabled( ... ), static fn() => true, '7.0' );
			$runner->add( new FixtureModule() );
			$runner->register_all();
			$runner->boot_all();
			return $runner->status( 'fixture' )->state;
		};

		$switches->disable( 'fixture' );
		$switches->disable( 'fixture' );
		$this->assertSame( array( 'fixture' ), $switches->disabled() );
		$this->assertSame( ModuleState::Disabled, $start() );

		$switches->enable( 'fixture' );
		$this->assertSame( ModuleState::Active, $start() );

		update_option( ModuleSwitches::OPTION, 'damaged' );
		$this->assertSame( array(), $switches->disabled() );
	}
}
