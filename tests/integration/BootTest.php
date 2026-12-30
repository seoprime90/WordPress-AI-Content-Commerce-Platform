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

	/**
	 * Removal covers the AI settings too, which do not end in "_settings".
	 */
	public function test_uninstall_removes_ai_settings(): void {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'aiw-platform/aiw-platform.php' );
		$options = array( 'aiw_ai_policy', 'aiw_ai_prices', 'aiw_ai_budgets' );
		foreach ( $options as $option ) {
			update_option( $option, array( 'kept' => true ) );
		}
		set_transient( 'aiw_ai_models', array( 'model' ), HOUR_IN_SECONDS );

		update_option( 'aiw_remove_data_on_uninstall', 1 );
		include AIW_PLUGIN_DIR . 'uninstall.php';

		foreach ( $options as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}
		$this->assertFalse( get_transient( 'aiw_ai_models' ) );
	}

	/**
	 * Deactivation leaves nothing scheduled, in either scheduler, and keeps the data.
	 */
	public function test_deactivation_unschedules_and_keeps_data(): void {
		$hooks = array( 'aiw_run_job', 'aiw_run_recurring', 'aiw_job_sweep' );
		foreach ( $hooks as $hook ) {
			as_schedule_single_action( time() + HOUR_IN_SECONDS, $hook, array( 'x' ), 'aiw' );
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, $hook, array( 'x' ) );
		}
		update_option( 'aiw_ai_policy', array( 'kept' => true ) );

		do_action( 'deactivate_' . plugin_basename( AIW_PLUGIN_FILE ), false );

		foreach ( $hooks as $hook ) {
			$this->assertFalse( as_has_scheduled_action( $hook ), $hook );
			$this->assertFalse( wp_next_scheduled( $hook, array( 'x' ) ), $hook );
		}
		$this->assertSame( array( 'kept' => true ), get_option( 'aiw_ai_policy' ) );
	}

	/**
	 * Before Action Scheduler is ready its functions exist but must not be called; this test case fails on the notice.
	 */
	public function test_deactivation_leaves_an_unready_action_scheduler_alone(): void {
		$ready = new \ReflectionProperty( \ActionScheduler::class, 'data_store_initialized' );
		as_schedule_single_action( time() + HOUR_IN_SECONDS, 'aiw_job_sweep', array(), 'aiw' );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'aiw_job_sweep' );
		$was_ready = $ready->getValue();
		$ready->setValue( null, false );

		try {
			aiw_platform_deactivate();
		} finally {
			$ready->setValue( null, $was_ready );
		}

		$this->assertFalse( wp_next_scheduled( 'aiw_job_sweep' ) );
		$this->assertTrue( as_has_scheduled_action( 'aiw_job_sweep' ) );
	}
}
