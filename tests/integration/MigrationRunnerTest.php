<?php
/**
 * The migration lifecycle against a real database.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Database\SchemaBuilder;
use Aiw\Contracts\Database\SchemaState;
use Aiw\Contracts\Database\SchemaStatus;
use Aiw\Contracts\Modules\Requirements;
use Aiw\Core\Container\ServiceContainer;
use Aiw\Core\Database\SchemaLease;
use Aiw\Core\Database\SchemaStateStore;
use Aiw\Core\Modules\ModuleRunner;
use Aiw\Kernel;
use Aiw\Tests\Fixtures\FixtureMigration;
use Aiw\Tests\Fixtures\FixtureModule;
use Aiw\Tests\Fixtures\ItemSchema;
use RuntimeException;

/**
 * Migration lifecycle.
 */
class MigrationRunnerTest extends SchemaTestCase {

	/**
	 * Fresh install creates verifies seeds and records the version.
	 */
	public function test_fresh_install_creates_verifies_seeds_and_records_the_version() {
		$runner = $this->runner( ItemSchema::steps( 3 ) );
		$this->assertSame( SchemaState::Pending, $runner->state( 'items' ) );

		$runner->run( 'items' );

		$this->assertSame( SchemaState::Ready, $runner->state( 'items' ), implode( "\n", $this->lines ) );
		$this->assertSame( 3, $this->state_data()['versions']['items'] );
		$this->assertSame( '', $this->state_data()['owner'], 'the lock is released' );
		$this->assertSame( array( 'lock' ), array_column( $this->items(), 'code' ) );
		$this->assertSame( array(), $runner->problems() );
	}

	/**
	 * Upgrade only adds and keeps existing rows.
	 */
	public function test_upgrade_only_adds_and_keeps_existing_rows() {
		global $wpdb;

		$this->runner( ItemSchema::steps( 1 ) )->run( 'items' );
		$wpdb->insert( $wpdb->prefix . 'aiw_items', array( 'code' => 'mine' ) );

		$runner = $this->runner( ItemSchema::steps( 3 ) );
		$runner->run( 'items' );

		$this->assertSame( SchemaState::Ready, $runner->state( 'items' ), implode( "\n", $this->lines ) );
		$this->assertSame( array( 'lock', 'mine' ), array_column( $this->items(), 'code' ) );
		$this->assertSame( array( '0', '0' ), array_column( $this->items(), 'total' ) );
	}

	/**
	 * Rerun writes nothing.
	 */
	public function test_rerun_writes_nothing() {
		$this->runner( ItemSchema::steps( 3 ) )->run( 'items' );
		$before = ( new SchemaStateStore() )->read();

		$writes = $this->writes(
			function () {
				$this->runner( ItemSchema::steps( 3 ) )->run( 'items' );
			}
		);

		$this->assertSame( array(), $writes );
		$this->assertSame( $before, ( new SchemaStateStore() )->read() );
	}

	/**
	 * A lost state row replays without schema changes or duplicate rows.
	 */
	public function test_a_lost_state_row_replays_without_schema_changes_or_duplicate_rows() {
		$this->runner( ItemSchema::steps( 3 ) )->run( 'items' );
		$this->drop_state();

		$writes = $this->writes(
			function () {
				$this->runner( ItemSchema::steps( 3 ) )->run( 'items' );
			}
		);

		$this->assertSame( array(), preg_grep( '/^\s*(CREATE|ALTER|DROP)/i', $writes ) );
		$this->assertSame( 3, $this->state_data()['versions']['items'], implode( "\n", $this->lines ) );
		$this->assertCount( 1, $this->items() );
	}

	/**
	 * A failed step keeps the old version backs off and retries after an update.
	 */
	public function test_a_failed_step_keeps_the_old_version_backs_off_and_retries_after_an_update() {
		$calls   = 0;
		$steps   = ItemSchema::steps( 1 );
		$steps[] = new FixtureMigration(
			'items',
			2,
			static function () use ( &$calls ) {
				++$calls;
				throw new RuntimeException( 'canary-secret-must-not-appear' );
			}
		);

		$this->runner( $steps )->run( 'items' );
		$runner = $this->runner( $steps );

		$this->assertSame( SchemaState::Failed, $runner->state( 'items' ) );
		$this->assertSame( array( 'items' => SchemaState::Failed ), $runner->problems() );
		$this->assertSame( 1, $this->state_data()['versions']['items'] );
		$this->assertStringContainsString( 'RuntimeException', implode( "\n", $this->lines ) );
		$this->assertStringNotContainsString( 'canary', implode( "\n", $this->lines ) . ( new SchemaStateStore() )->read() );

		// Not due: no attempt and no lock.
		$this->assertSame(
			array(),
			$this->writes(
				static function () use ( $runner ) {
					$runner->run( 'items' );
				}
			)
		);

		foreach ( array( 300, 3600, 86400, 86400 ) as $attempt => $wait ) {
			$this->now += $wait - 1;
			$this->runner( $steps )->run( 'items' );
			$this->assertSame( $attempt + 1, $calls, 'too early' );
			++$this->now;
			$this->runner( $steps )->run( 'items' );
			$this->assertSame( $attempt + 2, $calls, 'due' );
		}

		$this->assertSame( SchemaState::Pending, $this->runner( $steps, 'items', '1.0.1' )->state( 'items' ) );
		$this->runner( $steps, 'items', '1.0.1' )->run( 'items' );
		$this->assertSame( 6, $calls );
		$this->assertSame( 1, $this->state_data()['failures']['items']['attempts'] );
	}

	/**
	 * A failed verification is not recorded as done.
	 */
	public function test_a_failed_verification_is_not_recorded_as_done() {
		$steps = array(
			new FixtureMigration(
				'items',
				1,
				static function () {},
				static function () {
					return false;
				}
			),
		);

		$runner = $this->runner( $steps );
		$runner->run( 'items' );

		$this->assertSame( SchemaState::Failed, $runner->state( 'items' ) );
		$this->assertArrayNotHasKey( 'items', $this->state_data()['versions'] );
	}

	/**
	 * A held lock is skipped and an expired one taken over.
	 */
	public function test_a_held_lock_is_skipped_and_an_expired_one_taken_over() {
		SchemaLease::acquire( new SchemaStateStore(), $this->clock(), 'aaaa' );
		$runner = $this->runner( ItemSchema::steps( 1 ) );

		$runner->run( 'items' );
		$this->assertSame( SchemaState::Pending, $runner->state( 'items' ) );
		$this->assertSame( 'aaaa', $this->state_data()['owner'] );

		$this->now += SchemaLease::LIFETIME;
		$runner->run( 'items' );
		$this->assertSame( SchemaState::Ready, $runner->state( 'items' ), implode( "\n", $this->lines ) );
	}

	/**
	 * Losing the lock during a step records nothing.
	 */
	public function test_losing_the_lock_during_a_step_records_nothing() {
		$steps = array(
			new FixtureMigration(
				'items',
				1,
				function () {
					$this->now += SchemaLease::LIFETIME;
					$this->assertNotNull( SchemaLease::acquire( new SchemaStateStore(), $this->clock(), 'bbbb' ) );
				}
			),
		);

		$this->runner( $steps )->run( 'items' );

		$this->assertArrayNotHasKey( 'items', $this->state_data()['versions'] );
		$this->assertArrayNotHasKey( 'items', $this->state_data()['failures'] );
		$this->assertSame( 'bbbb', $this->state_data()['owner'], 'another worker\'s lock is not released' );
		$this->assertStringContainsString( 'nothing was recorded', implode( "\n", $this->lines ) );
	}

	/**
	 * A newer database is left alone.
	 */
	public function test_a_newer_database_is_left_alone() {
		$this->runner( ItemSchema::steps( 3 ) )->run( 'items' );
		$old    = $this->runner( ItemSchema::steps( 2 ) );
		$before = ( new SchemaStateStore() )->read();

		$writes = $this->writes(
			static function () use ( $old ) {
				$old->run( 'items' );
			}
		);

		$this->assertSame( SchemaState::Newer, $old->state( 'items' ) );
		$this->assertSame( array(), $writes );
		$this->assertSame( $before, ( new SchemaStateStore() )->read() );
		$this->assertSame( SchemaState::Newer, $this->runner( array() )->state( 'items' ) );
	}

	/**
	 * States of unregistered platform and unusable components.
	 */
	public function test_states_of_unregistered_platform_and_unusable_components() {
		$runner = $this->runner( array() );

		$this->assertSame( SchemaState::Unknown, $runner->state( 'nobody' ) );
		$this->assertSame( SchemaState::Ready, $runner->state( 'items' ) );
		$this->assertSame( SchemaState::Unknown, $this->runner( array(), 'core' )->state( 'core' ) );

		$nothing = static function () {};
		$bad     = array(
			'gap'             => array( new FixtureMigration( 'items', 2, $nothing ) ),
			'duplicate'       => array( new FixtureMigration( 'items', 1, $nothing ), new FixtureMigration( 'items', 1, $nothing ) ),
			'claims core'     => array( new FixtureMigration( 'core', 1, $nothing ) ),
			'not a migration' => array( 'text' ),
		);

		foreach ( $bad as $case => $steps ) {
			$runner = $this->runner( $steps );
			$runner->run( 'items' );
			$this->assertSame( SchemaState::Failed, $runner->state( 'items' ), $case );
		}

		$this->assertNull( ( new SchemaStateStore() )->read(), 'nothing was run' );
	}

	/**
	 * An unreadable or odd stored state is never overwritten.
	 */
	public function test_an_unreadable_or_odd_stored_state_is_never_overwritten() {
		$store = new SchemaStateStore();

		foreach ( array( 'not json', '{"revision":1,"owner":"","expires":0,"versions":{"items":"1"},"failures":[]}' ) as $value ) {
			$this->drop_state();
			$store->create( $value );
			$runner = $this->runner( ItemSchema::steps( 1 ) );

			$runner->run( 'items' );

			$this->assertSame( SchemaState::Failed, $runner->state( 'items' ) );
			$this->assertSame( array(), $this->items_table_columns() );
			$this->assertSame( $value, $store->read() );
		}
	}

	/**
	 * A failed module takes its dependants down and leaves others running.
	 */
	public function test_a_failed_module_takes_its_dependants_down_and_leaves_others_running() {
		$nothing = static function () {};
		$broken  = static function () {
			throw new RuntimeException( 'broken' );
		};
		$runner  = $this->runner( array() );
		$modules = new ModuleRunner(
			new ServiceContainer(),
			static function () {
				return array();
			},
			static function () {
				return true;
			},
			'7.0',
			static function ( $id, $module ) use ( $runner ) {
				$runner->add( $id, $module->migrations( ... ) );
				$runner->run( $id );
				return SchemaState::Ready === $runner->state( $id ) ? null : 'Database not ready.';
			}
		);
		$modules->add( new FixtureModule( 'bad', null, '', 1, array(), array( new FixtureMigration( 'bad', 1, $broken ) ) ) );
		$modules->add( new FixtureModule( 'child', new Requirements( modules: array( 'bad' ) ), '', 1, array(), array( new FixtureMigration( 'child', 1, $nothing ) ) ) );
		$modules->add( new FixtureModule( 'good', null, '', 1, array(), array( new FixtureMigration( 'good', 1, $nothing ) ) ) );

		$modules->register_all();
		$modules->boot_all();

		$this->assertSame( 'unavailable', $modules->status( 'bad' )->state->value );
		$this->assertSame( 'unavailable', $modules->status( 'child' )->state->value );
		$this->assertSame( 'active', $modules->status( 'good' )->state->value );
		$this->assertArrayNotHasKey( 'child', $this->state_data()['versions'], 'a dependant is not migrated' );
		$this->assertSame( 1, $this->state_data()['versions']['good'] );
	}

	/**
	 * The kernel offers schema status and writes nothing once its tables exist.
	 */
	public function test_the_kernel_offers_schema_status_and_writes_nothing_once_migrated() {
		$status = Kernel::container()->get( SchemaStatus::class );
		Kernel::migrate_platform();

		$this->assertSame( SchemaState::Ready, $status->state( 'core' ) );
		$this->assertSame( SchemaState::Unknown, $status->state( 'gateway' ) );
		$this->assertSame( SchemaState::Ready, $status->state( 'fixture' ) );
		$this->assertSame(
			array(),
			$this->writes(
				static function () {
					Kernel::migrate_platform();
				}
			)
		);
	}

	/**
	 * A failed update is shown to administrators and to nobody else.
	 */
	public function test_administrators_are_told_about_a_failed_update() {
		$runner = $this->runner( array( new FixtureMigration( 'items', 2, static function () {} ) ) );
		$kernel = new \ReflectionProperty( Kernel::class, 'migrations' );
		$kernel->setAccessible( true );
		$original = $kernel->getValue();
		$kernel->setValue( null, $runner );

		try {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
			$this->assertSame( '', $this->notices() );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$this->assertStringContainsString( 'database update for &quot;items&quot; failed', $this->notices() );
		} finally {
			$kernel->setValue( null, $original );
		}
	}

	/**
	 * What the schema notice prints.
	 *
	 * @return string
	 */
	private function notices() {
		ob_start();
		Kernel::report_schema_problems();

		return (string) ob_get_clean();
	}

	/**
	 * Columns of the items table, none when it does not exist.
	 *
	 * @return string[]
	 */
	private function items_table_columns() {
		return ( new \Aiw\Core\Database\WpSchemaBuilder() )->columns( 'items' );
	}
}
