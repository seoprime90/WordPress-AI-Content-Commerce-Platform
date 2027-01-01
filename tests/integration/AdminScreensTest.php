<?php
/**
 * The admin menu, its scripts, and what a module adds to it (AIW2-201).
 *
 * @package Aiw
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- The test resets the menu WordPress builds.

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Admin\Screen;
use Aiw\Contracts\Rest\Route;
use Aiw\Kernel;
use Aiw\Tests\Fixtures\FixtureModule;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers AdminScreens through the kernel.
 */
final class AdminScreensTest extends WP_UnitTestCase {

	/**
	 * A module screen and route, and an empty menu.
	 */
	public function set_up() {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		FixtureModule::$screens = array( new Screen( 'demo', 'Demo', 'aiw_use_ai', 'https://example.test/demo.js' ) );
		FixtureModule::$routes  = array( new Route( 'GET', '/demo', array(), array( 'aiw_use_ai' ), static fn(): array => array( 'demo' => true ) ) );

		$GLOBALS['menu']    = array();
		$GLOBALS['submenu'] = array();
	}

	/**
	 * Forgets what the fixture offered and what was enqueued.
	 */
	public function tear_down() {
		FixtureModule::$screens = array();
		FixtureModule::$routes  = array();

		foreach ( array( 'aiw-overview', 'aiw-control', 'aiw-demo' ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}

		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Without any of our capabilities there is no menu.
	 */
	public function test_no_capability_no_menu(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		Kernel::register_menu();

		$this->assertSame( array(), $GLOBALS['menu'] );
	}

	/**
	 * The menu holds only the screens the user may see, and loads a script on its own screen only.
	 */
	public function test_menu_and_assets(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		Kernel::register_menu();
		$this->assertSame( array( 'aiw-demo' ), array_column( $GLOBALS['submenu']['aiw-demo'], 2 ) );

		$GLOBALS['menu']    = array();
		$GLOBALS['submenu'] = array();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Kernel::register_menu();
		$this->assertSame( array( 'aiw-overview', 'aiw-control', 'aiw-demo' ), array_column( $GLOBALS['submenu']['aiw-overview'], 2 ) );

		Kernel::enqueue_screen( 'index.php' );
		$this->assertFalse( wp_script_is( 'aiw-overview' ) );

		Kernel::enqueue_screen( get_plugin_page_hookname( 'aiw-overview', 'aiw-overview' ) );
		$this->assertTrue( wp_script_is( 'aiw-overview' ) );
		$this->assertFalse( wp_script_is( 'aiw-demo' ) );
		$this->assertFileExists( AIW_PLUGIN_DIR . 'assets/overview.js' );
	}

	/**
	 * A module's route is served with the platform's permission check.
	 */
	public function test_module_routes(): void {
		$GLOBALS['wp_rest_server'] = null;

		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( new WP_REST_Request( 'GET', '/aiw/v1/demo' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array( 'demo' => true ), rest_do_request( new WP_REST_Request( 'GET', '/aiw/v1/demo' ) )->get_data() );
	}
}
