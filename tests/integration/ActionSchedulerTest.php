<?php
/**
 * The bundled Action Scheduler as WordPress runs it, alone or beside WooCommerce's copy.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Core\Jobs\ActionSchedulerReadiness;
use ActionScheduler;
use ActionScheduler_Versions;
use WP_UnitTestCase;

/**
 * Covers the bundled library and ActionSchedulerReadiness.
 */
final class ActionSchedulerTest extends WP_UnitTestCase {

	/**
	 * Our copy is registered, and WordPress runs the newest copy present.
	 */
	public function test_newest_copy_runs(): void {
		$registered = array_keys( ActionScheduler_Versions::instance()->get_versions() );
		$running    = ActionScheduler_Versions::instance()->latest_version();

		$this->assertContains( '4.2.0', $registered );

		usort( $registered, 'version_compare' );
		$this->assertSame( end( $registered ), $running );

		if ( '' === (string) getenv( 'AIW_WOOCOMMERCE_DIR' ) ) {
			$this->assertSame( array( '4.2.0' ), $registered );
			$this->assertStringContainsString( 'libraries/action-scheduler', ActionScheduler::plugin_path( '' ) );
		} else {
			$this->assertTrue( class_exists( 'WooCommerce', false ) );
		}
	}

	/**
	 * Work asked for before initialisation waits for it, and nothing is called too early.
	 */
	public function test_early_work_waits_until_ready(): void {
		$early = $GLOBALS['aiw_early'];

		$this->assertFalse( $early['ready_at_plugins_loaded'] );
		$this->assertFalse( $early['ran_immediately'] );
		$this->assertGreaterThan( 0, $early['action_id'] ?? 0 );
		$this->assertSame( array(), $early['misuse'] );
	}

	/**
	 * Once ready, work runs at once and a queued action can be executed.
	 */
	public function test_ready_work_runs_and_actions_execute(): void {
		$readiness = new ActionSchedulerReadiness();
		$this->assertTrue( $readiness->is_ready() );

		$ran = 0;
		add_action(
			'aiw_test_run',
			static function () use ( &$ran ) {
				++$ran;
			}
		);

		$id = 0;
		$readiness->when_ready(
			static function () use ( &$id ) {
				$id = as_enqueue_async_action( 'aiw_test_run' );
			}
		);
		$this->assertGreaterThan( 0, $id );

		ActionScheduler::runner()->process_action( $id );
		$this->assertSame( 1, $ran );
	}
}
