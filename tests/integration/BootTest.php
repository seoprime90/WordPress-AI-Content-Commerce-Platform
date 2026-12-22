<?php
/**
 * The plugin inside WordPress on a supported site.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Kernel;
use WP_UnitTestCase;

/**
 * Covers startup, notices and uninstall.
 */
final class BootTest extends WP_UnitTestCase {

	/**
	 * Uninstalling changes roles in memory too; reload them once the database is rolled back.
	 */
	public function tear_down(): void {
		parent::tear_down();
		// The options cache still holds what was rolled back.
		wp_cache_flush();
		wp_roles()->for_site();
	}

	/**
	 * The kernel started and no requirement is unmet.
	 */
	public function test_kernel_starts(): void {
		$this->assertSame( array(), aiw_platform_site_unmet_requirements() );
		$this->assertTrue( Kernel::is_started() );
		$this->assertFalse( has_action( 'admin_notices', 'aiw_platform_requirements_notice' ) );
	}

	/**
	 * Notices reach only users who can manage plugins.
	 */
	public function test_notice_is_limited_to_plugin_managers(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( '', get_echo( 'aiw_platform_print_notice', array( 'Secret <detail>' ) ) );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		$this->assertStringContainsString( 'Secret &lt;detail&gt;', get_echo( 'aiw_platform_print_notice', array( 'Secret <detail>' ) ) );
	}

	/**
	 * Data stays unless the owner chose removal.
	 */
	public function test_uninstall_respects_the_owner_choice(): void {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'aiw-platform/aiw-platform.php' );

		update_option( 'aiw_remove_data_on_uninstall', 0 );
		include AIW_PLUGIN_DIR . 'uninstall.php';
		$this->assertSame( '0', (string) get_option( 'aiw_remove_data_on_uninstall' ) );

		update_option( 'aiw_remove_data_on_uninstall', 1 );
		include AIW_PLUGIN_DIR . 'uninstall.php';
		$this->assertFalse( get_option( 'aiw_remove_data_on_uninstall' ) );
	}
}
