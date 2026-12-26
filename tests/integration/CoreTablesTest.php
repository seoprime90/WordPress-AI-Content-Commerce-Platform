<?php
/**
 * The jobs, audit and diagnostic tables against a real database (AIW-402).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Database\SchemaState;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\SchemaLease;
use Aiw\Core\Database\SchemaStateStore;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Kernel;
use wpdb;

/**
 * Core tables.
 */
class CoreTablesTest extends SchemaTestCase {

	private const TABLES = array( 'jobs', 'audit_log', 'diagnostic_log' );

	/**
	 * Column => type, nullable, default, extra. Written out here so the test does not trust the code.
	 */
	private const COLUMNS = array(
		'jobs'           => array(
			'id'           => array( 'bigint unsigned', 'NO', null, 'auto_increment' ),
			'uuid'         => array( 'char(36)', 'NO', null, '' ),
			'module'       => array( 'varchar(64)', 'NO', null, '' ),
			'type'         => array( 'varchar(64)', 'NO', null, '' ),
			'args'         => array( 'longtext', 'NO', null, '' ),
			'user_id'      => array( 'bigint unsigned', 'YES', null, '' ),
			'status'       => array( 'varchar(20)', 'NO', 'queued', '' ),
			'attempts'     => array( 'int unsigned', 'NO', '0', '' ),
			'max_attempts' => array( 'int unsigned', 'NO', null, '' ),
			'lease_until'  => array( 'datetime', 'YES', null, '' ),
			'cursor'       => array( 'longtext', 'YES', null, '' ),
			'progress'     => array( 'tinyint unsigned', 'NO', '0', '' ),
			'error'        => array( 'text', 'YES', null, '' ),
			'created_at'   => array( 'datetime', 'NO', null, '' ),
			'updated_at'   => array( 'datetime', 'NO', null, '' ),
			'finished_at'  => array( 'datetime', 'YES', null, '' ),
		),
		'audit_log'      => array(
			'id'          => array( 'bigint unsigned', 'NO', null, 'auto_increment' ),
			'created_at'  => array( 'datetime', 'NO', null, '' ),
			'actor_id'    => array( 'bigint unsigned', 'NO', '0', '' ),
			'action'      => array( 'varchar(64)', 'NO', null, '' ),
			'object_type' => array( 'varchar(40)', 'NO', null, '' ),
			'object_id'   => array( 'varchar(191)', 'NO', null, '' ),
			'before'      => array( 'longtext', 'YES', null, '' ),
			'after'       => array( 'longtext', 'YES', null, '' ),
		),
		'diagnostic_log' => array(
			'id'         => array( 'bigint unsigned', 'NO', null, 'auto_increment' ),
			'created_at' => array( 'datetime', 'NO', null, '' ),
			'user_id'    => array( 'bigint unsigned', 'YES', null, '' ),
			'level'      => array( 'varchar(10)', 'NO', null, '' ),
			'channel'    => array( 'varchar(40)', 'NO', null, '' ),
			'message'    => array( 'text', 'NO', null, '' ),
			'context'    => array( 'longtext', 'YES', null, '' ),
			'expires_at' => array( 'datetime', 'NO', null, '' ),
		),
	);

	/**
	 * Index => unique, columns.
	 */
	private const INDEXES = array(
		'jobs'           => array(
			'PRIMARY'      => array( true, array( 'id' ) ),
			'uuid'         => array( true, array( 'uuid' ) ),
			'status_lease' => array( false, array( 'status', 'lease_until' ) ),
			'user_id'      => array( false, array( 'user_id' ) ),
		),
		'audit_log'      => array(
			'PRIMARY'    => array( true, array( 'id' ) ),
			'created_at' => array( false, array( 'created_at' ) ),
			'actor_id'   => array( false, array( 'actor_id' ) ),
			'object'     => array( false, array( 'object_type', 'object_id' ) ),
		),
		'diagnostic_log' => array(
			'PRIMARY'       => array( true, array( 'id' ) ),
			'created_at'    => array( false, array( 'created_at' ) ),
			'channel_level' => array( false, array( 'channel', 'level' ) ),
			'expires_at'    => array( false, array( 'expires_at' ) ),
			'user_id'       => array( false, array( 'user_id' ) ),
		),
	);

	/**
	 * Starts without the tables the kernel made at boot.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		foreach ( self::TABLES as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->real_table( 'aiw_' . $table ) ) );
		}
	}

	/**
	 * A fresh install creates the exact columns and indexes in InnoDB.
	 */
	public function test_fresh_install_creates_the_approved_schema() {
		$runner = $this->migrate();

		$this->assertSame( SchemaState::Ready, $runner->state( 'core' ), implode( "\n", $this->lines ) );
		$this->assertSame( 1, $this->state_data()['versions']['core'] );
		$this->assert_schema();
	}

	/**
	 * The kernel registers the step, so boot and activation create the tables.
	 */
	public function test_the_kernel_migrates_the_core_tables() {
		Kernel::migrate_platform();

		$this->assert_schema();
	}

	/**
	 * A second run writes nothing.
	 */
	public function test_rerun_writes_nothing() {
		$this->migrate();

		$writes = $this->writes(
			function () {
				$this->migrate();
			}
		);

		$this->assertSame( array(), $writes );
	}

	/**
	 * A lost state row replays without schema changes and keeps the rows.
	 */
	public function test_a_lost_state_row_keeps_tables_and_rows() {
		$this->migrate();
		$this->insert_job( 'kept' );
		$this->drop_state();

		$writes = $this->writes(
			function () {
				$this->migrate();
			}
		);

		$this->assertSame( array(), preg_grep( '/^\s*(CREATE|ALTER|DROP)/i', $writes ) );
		$this->assertSame( array( 'kept' ), $this->job_uuids() );
		$this->assert_schema();
	}

	/**
	 * Partial tables, including ones without the reserved-word columns, are completed.
	 */
	public function test_existing_partial_tables_are_completed_and_keep_rows() {
		global $wpdb;

		$this->migrate();
		$this->insert_job( 'kept' );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN `cursor`, DROP COLUMN progress, DROP INDEX status_lease', $this->table_name( 'jobs' ) ) );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN `before`, DROP COLUMN `after`, DROP INDEX object', $this->table_name( 'audit_log' ) ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $this->table_name( 'diagnostic_log' ) ) );
		$this->drop_state();

		$runner = $this->migrate();

		$this->assertSame( SchemaState::Ready, $runner->state( 'core' ), implode( "\n", $this->lines ) );
		$this->assertSame( array( 'kept' ), $this->job_uuids() );
		// Added columns go to the end, so only the order differs from a fresh install.
		$this->assert_schema( false );
	}

	/**
	 * A step that stops at the last table records nothing and completes on a later attempt.
	 */
	public function test_an_interrupted_step_records_nothing_and_resumes() {
		$break = static function ( $query ) {
			return preg_match( '/^CREATE TABLE \S*aiw_diagnostic_log/', $query ) ? 'CREATE TABLE' : $query;
		};

		add_filter( 'query', $break );
		$runner = $this->migrate();
		remove_filter( 'query', $break );

		$this->assertSame( SchemaState::Failed, $runner->state( 'core' ) );
		$this->assertArrayNotHasKey( 'core', $this->state_data()['versions'] );
		$this->assertNull( ( new WpSchemaBuilder() )->engine( 'diagnostic_log' ) );
		$this->insert_job( 'kept' );

		$this->now += 300;
		$runner     = $this->migrate();

		$this->assertSame( SchemaState::Ready, $runner->state( 'core' ), implode( "\n", $this->lines ) );
		$this->assertSame( array( 'kept' ), $this->job_uuids() );
		$this->assert_schema();
	}

	/**
	 * While another request holds the lock nothing is created.
	 */
	public function test_a_held_lock_creates_nothing() {
		$this->assertNotNull( SchemaLease::acquire( new SchemaStateStore(), $this->clock(), 'other' ) );

		$runner = $this->migrate();

		$this->assertSame( SchemaState::Pending, $runner->state( 'core' ) );
		$this->assert_no_tables( self::TABLES );
	}

	/**
	 * A database user who may not create tables leaves the component failed.
	 */
	public function test_missing_create_privilege_fails_the_component() {
		global $wpdb;

		$user     = 'aiw_limited';
		$password = wp_generate_password( 24, false );
		$admin    = $wpdb;

		$admin->query( $admin->prepare( 'DROP USER IF EXISTS %s@%s', $user, '%' ) );
		$this->assertNotFalse( $admin->query( $admin->prepare( 'CREATE USER %s@%s IDENTIFIED BY %s', $user, '%', $password ) ) );

		try {
			$this->assertNotFalse( $admin->query( $admin->prepare( 'GRANT SELECT, INSERT, UPDATE, DELETE ON %i.* TO %s@%s', DB_NAME, $user, '%' ) ) );

			$limited = new wpdb( $user, $password, DB_NAME, DB_HOST );
			$limited->set_prefix( $admin->prefix );
			$limited->suppress_errors( true );

			$GLOBALS['wpdb'] = $limited; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			try {
				$runner = $this->migrate();
				$state  = $runner->state( 'core' );
			} finally {
				$GLOBALS['wpdb'] = $admin; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$limited->close();
			}
		} finally {
			$admin->query( $admin->prepare( 'DROP USER IF EXISTS %s@%s', $user, '%' ) );
		}

		wp_cache_flush();
		$this->assertSame( SchemaState::Failed, $state, implode( "\n", $this->lines ) );
		$this->assertArrayNotHasKey( 'core', $this->state_data()['versions'] );
		$this->assert_no_tables( self::TABLES );
	}

	/**
	 * An existing table in another engine is left as it is.
	 */
	public function test_a_table_that_is_not_innodb_is_refused_and_untouched() {
		global $wpdb;

		$table = $this->table_name( 'jobs' );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id int) ENGINE=MyISAM', $table ) );

		$runner = $this->migrate();

		$this->assertSame( SchemaState::Failed, $runner->state( 'core' ) );
		$this->assertSame( 'MyISAM', ( new WpSchemaBuilder() )->engine( 'jobs' ) );
		$this->assertSame( array( 'id' ), ( new WpSchemaBuilder() )->columns( 'jobs' ) );
	}

	/**
	 * Hand-altered definitions that disagree with the approved ones.
	 *
	 * @return array<string, string[]>
	 */
	public function conflicting_changes() {
		return array(
			'narrower column'       => array( 'jobs', "MODIFY status varchar(10) NOT NULL DEFAULT 'queued'" ),
			'wider column'          => array( 'audit_log', 'MODIFY action varchar(100) NOT NULL' ),
			'other default'         => array( 'jobs', "MODIFY status varchar(20) NOT NULL DEFAULT 'running'" ),
			'smaller text type'     => array( 'jobs', 'MODIFY args text NOT NULL' ),
			'uuid index not unique' => array( 'jobs', 'DROP INDEX uuid, ADD INDEX uuid (uuid)' ),
		);
	}

	/**
	 * A conflicting table makes the step fail without being changed.
	 *
	 * @dataProvider conflicting_changes
	 *
	 * @param string $table  Short table name.
	 * @param string $change ALTER TABLE clause.
	 */
	public function test_a_conflicting_definition_fails_and_is_not_changed( $table, $change ) {
		global $wpdb;

		$this->migrate();
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ', $this->table_name( $table ) ) . $change ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$before = $this->definition( $table );
		$this->drop_state();

		$runner = $this->migrate();

		$this->assertSame( SchemaState::Failed, $runner->state( 'core' ), implode( "\n", $this->lines ) );
		$this->assertSame( $before, $this->definition( $table ) );
	}

	/**
	 * Known limit: dbDelta does not compare nullability, so this drift passes unnoticed.
	 */
	public function test_nullability_drift_is_not_detected() {
		global $wpdb;

		$this->migrate();
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY module varchar(64) NULL', $this->table_name( 'jobs' ) ) ) );
		$this->drop_state();

		$this->assertSame( SchemaState::Ready, $this->migrate()->state( 'core' ) );
	}

	/**
	 * Verification notices a missing column, a missing index and a lost uniqueness.
	 */
	public function test_verify_checks_columns_indexes_and_uniqueness() {
		global $wpdb;

		$step   = new CoreTables();
		$schema = new WpSchemaBuilder();
		$jobs   = $this->table_name( 'jobs' );

		$this->migrate();
		$this->assertTrue( $step->verify( $schema ) );

		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX uuid, ADD INDEX uuid (uuid)', $jobs ) );
		$this->assertFalse( $step->verify( $schema ), 'uniqueness' );

		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX uuid, ADD UNIQUE KEY uuid (uuid), DROP INDEX user_id', $jobs ) );
		$this->assertFalse( $step->verify( $schema ), 'index' );

		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD KEY user_id (user_id), DROP COLUMN `cursor`', $jobs ) );
		$this->assertFalse( $step->verify( $schema ), 'column' );
	}

	/**
	 * Two jobs cannot share a UUID.
	 */
	public function test_a_duplicate_uuid_is_rejected() {
		global $wpdb;

		$this->migrate();
		$this->assertSame( 1, $this->insert_job( 'same' ) );

		$quiet = $wpdb->suppress_errors( true );
		$again = $this->insert_job( 'same' );
		$wpdb->suppress_errors( $quiet );

		$this->assertFalse( $again );
		$this->assertSame( array( 'same' ), $this->job_uuids() );
	}

	/**
	 * The reserved words work in every kind of statement.
	 */
	public function test_reserved_columns_can_be_written_and_read() {
		global $wpdb;

		$this->migrate();
		$jobs  = $this->table_name( 'jobs' );
		$audit = $this->table_name( 'audit_log' );
		$text  = '{"title":"سلام 🌍"}';

		$this->insert_job( 'cur', array( 'cursor' => $text ) );
		$this->assertSame( $text, $wpdb->get_var( $wpdb->prepare( 'SELECT `cursor` FROM %i WHERE %i = %s', $jobs, 'cursor', $text ) ) );
		$this->assertSame( 1, $wpdb->update( $jobs, array( 'cursor' => '{}' ), array( 'cursor' => $text ) ) );
		$this->assertSame( 1, $wpdb->delete( $jobs, array( 'cursor' => '{}' ) ) );

		$this->assertSame(
			1,
			$wpdb->insert(
				$audit,
				array(
					'created_at'  => '2026-01-01 00:00:00',
					'action'      => 'settings.changed',
					'object_type' => 'settings',
					'object_id'   => 'core',
					'before'      => $text,
					'after'       => null,
				)
			)
		);
		$this->assertSame( 1, $wpdb->update( $audit, array( 'after' => $text ), array( 'before' => $text ) ) );
		$this->assertSame(
			array(
				'before' => $text,
				'after'  => $text,
			),
			$wpdb->get_row( $wpdb->prepare( 'SELECT `before`, `after` FROM %i', $audit ), ARRAY_A )
		);
	}

	/**
	 * A UTC value is stored and returned unchanged whatever the session time zone is.
	 */
	public function test_utc_values_do_not_depend_on_the_session_time_zone() {
		global $wpdb;

		$this->migrate();
		$zone = $wpdb->get_var( 'SELECT @@session.time_zone' );
		$utc  = gmdate( 'Y-m-d H:i:s', 1000000 );

		$wpdb->query( "SET time_zone = '+03:30'" );
		$this->insert_job( 'utc', array( 'created_at' => $utc ) );
		$wpdb->query( "SET time_zone = '-08:00'" );
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT created_at FROM %i', $this->table_name( 'jobs' ) ) );
		$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $zone ) );

		$this->assertSame( $utc, $stored );
	}

	/**
	 * Deleting the plugin keeps the tables unless the owner chose removal.
	 */
	public function test_uninstall_drops_the_tables_only_when_the_owner_chose_it() {
		global $wpdb;

		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'aiw-platform/aiw-platform.php' );
		$other = $this->real_table( 'aiw_items' );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id int)', $other ) );
		$this->migrate();
		$this->insert_job( 'kept' );

		delete_option( 'aiw_remove_data_on_uninstall' );
		include AIW_PLUGIN_DIR . 'uninstall.php';
		update_option( 'aiw_remove_data_on_uninstall', 0 );
		include AIW_PLUGIN_DIR . 'uninstall.php';

		$this->assertSame( array( 'kept' ), $this->job_uuids() );
		$this->assert_schema();

		update_option( 'aiw_remove_data_on_uninstall', 1 );
		try {
			include AIW_PLUGIN_DIR . 'uninstall.php';

			$this->assert_no_tables( self::TABLES );
			$this->assertNotNull( ( new WpSchemaBuilder() )->engine( 'items' ), 'only the listed tables go' );
		} finally {
			// Later tests expect the roles the kernel set up.
			Kernel::grant_capabilities();
		}
	}

	/**
	 * Runs the core step as one request would.
	 *
	 * @return \Aiw\Core\Database\MigrationRunner
	 */
	private function migrate() {
		$runner = $this->runner( array( new CoreTables() ), 'core' );
		$runner->run( 'core' );

		return $runner;
	}

	/**
	 * Full table name.
	 *
	 * @param string $table Short name.
	 * @return string
	 */
	private function table_name( $table ) {
		return ( new WpSchemaBuilder() )->table( $table );
	}

	/**
	 * Inserts a job with the required values.
	 *
	 * @param string                $uuid  Identifier.
	 * @param array<string, string> $extra Other values.
	 * @return int|false
	 */
	private function insert_job( $uuid, array $extra = array() ) {
		global $wpdb;

		return $wpdb->insert(
			$this->table_name( 'jobs' ),
			$extra + array(
				'uuid'         => $uuid,
				'module'       => 'core',
				'type'         => 'test',
				'args'         => '{}',
				'max_attempts' => 3,
				'created_at'   => '2026-01-01 00:00:00',
				'updated_at'   => '2026-01-01 00:00:00',
			)
		);
	}

	/**
	 * Identifiers of the stored jobs.
	 *
	 * @return string[]
	 */
	private function job_uuids() {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( 'SELECT uuid FROM %i ORDER BY id', $this->table_name( 'jobs' ) ) );
	}

	/**
	 * The server's own description of a table, without the counter.
	 *
	 * @param string $table Short name.
	 * @return string
	 */
	private function definition( $table ) {
		global $wpdb;

		return preg_replace( '/ AUTO_INCREMENT=\d+/', '', $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $this->table_name( $table ) ), ARRAY_N )[1] );
	}

	/**
	 * Asserts that none of the tables exists.
	 *
	 * @param string[] $tables Short names.
	 */
	private function assert_no_tables( array $tables ) {
		foreach ( $tables as $table ) {
			$this->assertNull( ( new WpSchemaBuilder() )->engine( $table ), $table );
		}
	}

	/**
	 * Asserts engine, every column and every index.
	 *
	 * @param bool $ordered Whether column order must match too.
	 */
	private function assert_schema( $ordered = true ) {
		global $wpdb;

		$schema = new WpSchemaBuilder();

		foreach ( self::TABLES as $table ) {
			$this->assertSame( 'InnoDB', $schema->engine( $table ), $table );

			$columns = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $this->table_name( $table ) ), ARRAY_A ) as $row ) {
				// MariaDB reports integer display widths and MySQL 8.4 does not.
				$type                     = preg_replace( '/^(\w*int)\(\d+\)/', '$1', $row['Type'] );
				$columns[ $row['Field'] ] = array( $type, $row['Null'], $row['Default'], $row['Extra'] );
			}

			$expected = self::COLUMNS[ $table ];
			if ( ! $ordered ) {
				ksort( $expected );
				ksort( $columns );
			}
			$this->assertSame( $expected, $columns, $table );

			$indexes = array();
			foreach ( $schema->indexes( $table ) as $index => $data ) {
				$indexes[ $index ] = array( $data['unique'], $data['columns'] );
			}
			$expected = self::INDEXES[ $table ];
			ksort( $expected );
			ksort( $indexes );
			$this->assertSame( $expected, $indexes, $table );
		}
	}
}
