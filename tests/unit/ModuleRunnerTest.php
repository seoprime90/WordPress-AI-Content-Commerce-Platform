<?php
/**
 * Ordering, two passes and isolation.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Admin\Screen;
use Aiw\Contracts\Modules\ModuleState;
use Aiw\Contracts\Privacy\PersonalDataHandler;
use Aiw\Contracts\Privacy\PurgeTarget;
use Aiw\Contracts\Rest\Route;
use Aiw\Contracts\Skills\SkillResolver;
use Aiw\Contracts\Modules\Requirements;
use Aiw\Core\Container\ServiceContainer;
use Aiw\Core\Modules\ModuleRunner;
use Aiw\Tests\Fixtures\FixtureModule;
use PHPUnit\Framework\TestCase;

/**
 * Covers ModuleRunner.
 */
final class ModuleRunnerTest extends TestCase {

	/**
	 * Clears the call log.
	 */
	protected function setUp(): void {
		FixtureModule::$calls    = array();
		FixtureModule::$handlers = array();
		FixtureModule::$targets  = array();
		FixtureModule::$resolver = null;
		FixtureModule::$screens  = array();
		FixtureModule::$routes   = array();
	}

	/**
	 * A runner with one present plugin.
	 *
	 * @param string[] $disabled Switched-off ids.
	 * @return ModuleRunner
	 */
	private function runner( array $disabled = array() ): ModuleRunner {
		return new ModuleRunner(
			new ServiceContainer(),
			static fn(): array => $disabled,
			static fn( string $plugin ): bool => 'present/present.php' === $plugin,
			'7.0.4-alpha'
		);
	}

	/**
	 * Requirements on other modules.
	 *
	 * @param string ...$modules Ids.
	 * @return Requirements
	 */
	private static function needs( string ...$modules ): Requirements {
		return new Requirements( $modules );
	}

	/**
	 * Adds the modules and runs both passes.
	 *
	 * @param ModuleRunner  $runner     The runner.
	 * @param FixtureModule ...$modules Modules.
	 * @return void
	 */
	private static function start( ModuleRunner $runner, FixtureModule ...$modules ): void {
		foreach ( $modules as $module ) {
			$runner->add( $module );
		}
		$runner->register_all();
		$runner->boot_all();
	}

	/**
	 * Every register runs before any boot, in dependency order, once.
	 */
	public function test_all_register_before_any_boots_dependencies_first(): void {
		$runner = $this->runner();
		self::start( $runner, new FixtureModule( 'c', self::needs( 'b' ) ), new FixtureModule( 'b', self::needs( 'a' ) ), new FixtureModule( 'a' ) );

		$this->assertSame( array( 'register a', 'register b', 'register c', 'boot a', 'boot b', 'boot c' ), FixtureModule::$calls );
		$this->assertSame( ModuleState::Active, $runner->status( 'c' )->state );

		$runner->register_all();
		$runner->boot_all();
		$this->assertCount( 6, FixtureModule::$calls );
	}

	/**
	 * Startup steps that can throw.
	 *
	 * @return array<string, array{string}>
	 */
	public static function steps(): array {
		return array(
			'requirements' => array( 'requirements' ),
			'register'     => array( 'register' ),
			'boot'         => array( 'boot' ),
		);
	}

	/**
	 * A module that throws fails alone, its dependants are left out, and the message is not kept.
	 *
	 * @dataProvider steps
	 *
	 * @param string $step Where it throws.
	 */
	public function test_a_throwing_module_is_isolated( string $step ): void {
		$runner = $this->runner();
		self::start(
			$runner,
			new FixtureModule( 'broken', null, $step ),
			new FixtureModule( 'child', self::needs( 'broken' ) ),
			new FixtureModule( 'grandchild', self::needs( 'child' ) ),
			new FixtureModule( 'other' )
		);

		$this->assertSame( ModuleState::Failed, $runner->status( 'broken' )->state );
		$this->assertStringContainsString( 'RuntimeException', $runner->status( 'broken' )->reason );
		$this->assertStringNotContainsString( 'canary', $runner->status( 'broken' )->reason );
		$this->assertSame( ModuleState::Unavailable, $runner->status( 'child' )->state );
		$this->assertStringContainsString( '"broken"', $runner->status( 'child' )->reason );
		$this->assertSame( ModuleState::Unavailable, $runner->status( 'grandchild' )->state );
		$this->assertSame( ModuleState::Active, $runner->status( 'other' )->state );
		$this->assertNotContains( 'boot child', FixtureModule::$calls );
	}

	/**
	 * Cycle members fail; their dependants are left out.
	 */
	public function test_cycles_fail_with_their_path(): void {
		$runner = $this->runner();
		self::start(
			$runner,
			new FixtureModule( 'uses-cycle', self::needs( 'a' ) ),
			new FixtureModule( 'a', self::needs( 'b' ) ),
			new FixtureModule( 'b', self::needs( 'a' ) ),
			new FixtureModule( 'self', self::needs( 'self' ) ),
			new FixtureModule( 'other' )
		);

		foreach ( array( 'a', 'b', 'self' ) as $id ) {
			$this->assertSame( ModuleState::Failed, $runner->status( $id )->state, $id );
		}
		$this->assertStringContainsString( 'a -> b -> a', $runner->status( 'a' )->reason );
		$this->assertSame( ModuleState::Unavailable, $runner->status( 'uses-cycle' )->state );
		$this->assertSame( array( 'register other', 'boot other' ), FixtureModule::$calls );
	}

	/**
	 * Missing module, plugin, WordPress version or API version.
	 */
	public function test_unmet_requirements(): void {
		$runner = $this->runner();
		self::start(
			$runner,
			new FixtureModule( 'no-module', self::needs( 'absent' ) ),
			new FixtureModule( 'no-plugin', new Requirements( array(), array( 'absent/absent.php' ) ) ),
			new FixtureModule( 'new-wp', new Requirements( array(), array(), '7.1' ) ),
			new FixtureModule( 'old-api', null, '', 2 ),
			new FixtureModule( 'fine', new Requirements( array(), array( 'present/present.php' ), '7.0' ) )
		);

		foreach ( array( 'no-module', 'no-plugin', 'new-wp', 'old-api' ) as $id ) {
			$this->assertSame( ModuleState::Unavailable, $runner->status( $id )->state, $id );
			$this->assertNotSame( '', $runner->status( $id )->reason );
		}
		$this->assertSame( ModuleState::Active, $runner->status( 'fine' )->state );
	}

	/**
	 * Disabled modules take their dependants with them.
	 */
	public function test_a_disabled_module_and_its_dependants_do_not_run(): void {
		$runner = $this->runner( array( 'a' ) );
		self::start( $runner, new FixtureModule( 'a' ), new FixtureModule( 'b', self::needs( 'a' ) ) );

		$this->assertSame( ModuleState::Disabled, $runner->status( 'a' )->state );
		$this->assertSame( ModuleState::Unavailable, $runner->status( 'b' )->state );
		$this->assertSame( array(), FixtureModule::$calls );
	}

	/**
	 * A later registration cannot take over or take down a module.
	 */
	public function test_a_duplicate_or_bad_id_never_replaces_a_module(): void {
		$runner = $this->runner();
		self::start( $runner, new FixtureModule( 'a' ), new FixtureModule( 'a', null, 'boot' ), new FixtureModule( 'Bad Id' ) );
		$runner->add( new FixtureModule( 'late' ) );

		$this->assertSame( ModuleState::Active, $runner->status( 'a' )->state );
		$this->assertCount( 3, $runner->rejected() );
		$this->assertSame( 'Unknown module.', $runner->status( 'late' )->reason );
	}

	/**
	 * Platform component names cannot be module ids.
	 */
	public function test_platform_component_names_cannot_be_module_ids() {
		$runner = $this->runner();
		$runner->add( new FixtureModule( 'core' ) );
		$runner->add( new FixtureModule( 'gateway' ) );

		$this->assertCount( 2, $runner->rejected() );
		$this->assertSame( 'Unknown module.', $runner->status( 'core' )->reason );
	}

	/**
	 * Stored data outlives a module being switched off or broken, so its handlers are still asked
	 * for; a module that throws, or hands over something else, adds nothing.
	 */
	public function test_data_handlers_of_every_module_are_collected(): void {
		$handler                 = $this->createStub( PersonalDataHandler::class );
		$target                  = $this->createStub( PurgeTarget::class );
		FixtureModule::$handlers = array( $handler, new \stdClass() );
		FixtureModule::$targets  = array( $target, 'text' );
		$runner                  = $this->runner( array( 'off' ) );

		self::start( $runner, new FixtureModule( 'off' ), new FixtureModule( 'broken', null, 'data' ) );

		$this->assertSame( array( $handler ), $runner->personal_data_handlers() );
		$this->assertSame( array( $target ), $runner->purge_targets() );
	}

	/**
	 * Only a running module resolves Skills, so switching Skills off takes effect at once.
	 */
	public function test_only_a_running_module_resolves_skills(): void {
		FixtureModule::$resolver = $this->createStub( SkillResolver::class );

		$off = $this->runner( array( 'skills' ) );
		self::start( $off, new FixtureModule( 'skills' ) );
		$this->assertNull( $off->skill_resolver() );

		$on = $this->runner();
		self::start( $on, new FixtureModule( 'skills' ) );
		$this->assertSame( FixtureModule::$resolver, $on->skill_resolver() );
	}

	/**
	 * A switched-off module has no screens or routes.
	 */
	public function test_only_running_modules_have_screens_and_routes(): void {
		$screen                 = new Screen( 'demo', 'Demo', 'aiw_manage', 'demo.js' );
		$route                  = new Route( 'GET', '/demo', array(), array( 'aiw_manage' ), static fn(): array => array() );
		FixtureModule::$screens = array( $screen, 'not a screen' );
		FixtureModule::$routes  = array( $route );
		$runner                 = $this->runner( array( 'off' ) );

		self::start( $runner, new FixtureModule( 'on' ), new FixtureModule( 'off' ) );

		$this->assertSame( array( $screen ), $runner->screens() );
		$this->assertSame( array( $route ), $runner->routes() );
	}
}
