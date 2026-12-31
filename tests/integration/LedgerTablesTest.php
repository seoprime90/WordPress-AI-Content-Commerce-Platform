<?php
/**
 * The ledger tables and the execution lock row against a real database (AIW-403).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Database\SchemaState;
use Aiw\Core\Database\LedgerReportedModel;
use Aiw\Core\Database\LedgerTables;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Kernel;
use mysqli;

/**
 * Ledger tables.
 */
class LedgerTablesTest extends SchemaTestCase {

	/**
	 * Column => type, nullable, default, extra. Written out here so the test does not trust the code.
	 */
	private const COLUMNS = array(
		'ai_requests' => array(
			'id'               => array( 'bigint unsigned', 'NO', null, 'auto_increment' ),
			'request_uuid'     => array( 'char(36)', 'NO', null, '' ),
			'attempt_no'       => array( 'int unsigned', 'NO', null, '' ),
			'idempotency_key'  => array( 'varchar(191)', 'YES', null, '' ),
			'user_id'          => array( 'bigint unsigned', 'NO', '0', '' ),
			'module'           => array( 'varchar(64)', 'NO', null, '' ),
			'task'             => array( 'varchar(128)', 'NO', null, '' ),
			'adapter'          => array( 'varchar(64)', 'NO', null, '' ),
			'provider'         => array( 'varchar(64)', 'NO', null, '' ),
			'model'            => array( 'varchar(191)', 'NO', null, '' ),
			'state'            => array( 'varchar(20)', 'NO', null, '' ),
			'outcome'          => array( 'varchar(20)', 'YES', null, '' ),
			'error_class'      => array( 'varchar(40)', 'YES', null, '' ),
			'flags'            => array( 'varchar(191)', 'YES', null, '' ),
			'reserved_micros'  => array( 'bigint unsigned', 'NO', '0', '' ),
			'cost_micros'      => array( 'bigint unsigned', 'YES', null, '' ),
			'cost_source'      => array( 'varchar(20)', 'YES', null, '' ),
			'input_tokens'     => array( 'bigint unsigned', 'YES', null, '' ),
			'output_tokens'    => array( 'bigint unsigned', 'YES', null, '' ),
			'thought_tokens'   => array( 'bigint unsigned', 'YES', null, '' ),
			'price_snapshot'   => array( 'longtext', 'YES', null, '' ),
			'site_period'      => array( 'varchar(20)', 'NO', null, '' ),
			'user_period'      => array( 'varchar(20)', 'NO', null, '' ),
			'context_manifest' => array( 'longtext', 'YES', null, '' ),
			'latency_ms'       => array( 'int unsigned', 'YES', null, '' ),
			'created_at'       => array( 'datetime', 'NO', null, '' ),
			'sent_at'          => array( 'datetime', 'YES', null, '' ),
			'settled_at'       => array( 'datetime', 'YES', null, '' ),
			'expires_at'       => array( 'datetime', 'YES', null, '' ),
			'costed'           => array( 'tinyint unsigned', 'NO', '1', '' ),
			'blocking'         => array( 'tinyint unsigned', 'NO', '0', '' ),
			'block_reason'     => array( 'varchar(40)', 'YES', null, '' ),
			'resolved_at'      => array( 'datetime', 'YES', null, '' ),
			'resolved_by'      => array( 'bigint unsigned', 'YES', null, '' ),
			'resolution'       => array( 'varchar(20)', 'YES', null, '' ),
			'resolution_note'  => array( 'text', 'YES', null, '' ),
			'reported_model'   => array( 'varchar(191)', 'YES', null, '' ),
		),
		'ai_counters' => array(
			'scope_type'        => array( 'varchar(10)', 'NO', null, '' ),
			'scope_id'          => array( 'bigint unsigned', 'NO', null, '' ),
			'period_key'        => array( 'varchar(20)', 'NO', null, '' ),
			'spent_micros'      => array( 'bigint unsigned', 'NO', '0', '' ),
			'reserved_micros'   => array( 'bigint unsigned', 'NO', '0', '' ),
			'request_count'     => array( 'int unsigned', 'NO', '0', '' ),
			'holder_attempt_id' => array( 'bigint unsigned', 'NO', '0', '' ),
			'holder_token'      => array( 'varchar(64)', 'YES', null, '' ),
			'held_since'        => array( 'datetime', 'YES', null, '' ),
			'updated_at'        => array( 'datetime', 'NO', null, '' ),
		),
	);

	/**
	 * Index => unique, columns.
	 */
	private const INDEXES = array(
		'ai_requests' => array(
			'PRIMARY'       => array( true, array( 'id' ) ),
			'request'       => array( true, array( 'request_uuid', 'attempt_no' ) ),
			'idempotency'   => array( true, array( 'user_id', 'idempotency_key', 'attempt_no' ) ),
			'state_expires' => array( false, array( 'state', 'expires_at' ) ),
			'blocking'      => array( false, array( 'blocking' ) ),
			'user_created'  => array( false, array( 'user_id', 'created_at' ) ),
		),
		'ai_counters' => array(
			'PRIMARY' => array( true, array( 'scope_type', 'scope_id', 'period_key' ) ),
		),
	);

	/**
	 * Starts without the tables the kernel made at boot.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		foreach ( array_keys( self::COLUMNS ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->real_table( 'aiw_' . $table ) ) );
		}
	}

	/**
	 * A fresh install creates the exact columns and unique indexes in InnoDB, with a free lock row.
	 */
	public function test_fresh_install_creates_the_ledger_and_a_free_lock() {
		$runner = $this->migrate();

		$this->assertSame( SchemaState::Ready, $runner->state( 'gateway' ), implode( "\n", $this->lines ) );
		$this->assert_schema();
		$this->assertSame( array( array( 'lock', '0', '', '0', null, null ) ), $this->lock_rows() );
	}

	/**
	 * A site on version 1 gains the column, keeping its free lock.
	 */
	public function test_version_1_upgrades_in_place() {
		$this->runner( array( new LedgerTables() ), 'gateway' )->run( 'gateway' );
		$this->assertNotContains( 'reported_model', ( new WpSchemaBuilder() )->columns( 'ai_requests' ) );

		$runner = $this->migrate();

		$this->assertSame( SchemaState::Ready, $runner->state( 'gateway' ), implode( "\n", $this->lines ) );
		$this->assert_schema();
		$this->assertSame( 2, $this->state_data()['versions']['gateway'] );
		$this->assertCount( 1, $this->lock_rows() );
	}

	/**
	 * The kernel registers the step for the gateway component.
	 */
	public function test_the_kernel_migrates_the_ledger_tables() {
		Kernel::migrate_platform();

		$this->assert_schema();
		$this->assertCount( 1, $this->lock_rows() );
	}

	/**
	 * A second run writes nothing.
	 */
	public function test_rerun_writes_nothing() {
		$this->migrate();

		$this->assertSame(
			array(),
			$this->writes(
				function () {
					$this->migrate();
				}
			)
		);
	}

	/**
	 * A replay with the lock row present leaves a held lock held, even with a request in flight.
	 */
	public function test_replay_keeps_a_held_lock_while_a_request_is_in_flight() {
		global $wpdb;

		$this->migrate();
		$this->insert_request( array( 'state' => 'sent' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET holder_attempt_id = 1, holder_token = 't'", $this->table_name( 'ai_counters' ) ) );
		$this->drop_state();

		$runner = $this->migrate();

		$this->assertSame( SchemaState::Ready, $runner->state( 'gateway' ), implode( "\n", $this->lines ) );
		$this->assertSame( array( array( 'lock', '0', '', '1', 't', null ) ), $this->lock_rows() );
		$this->assert_schema();
	}

	/**
	 * A missing lock row is not recreated while a paid request has no recorded outcome.
	 */
	public function test_the_lock_is_not_recreated_while_a_costed_request_is_sent() {
		$this->lose_the_lock_row();
		$this->insert_request( array( 'state' => 'sent' ) );

		$runner = $this->migrate();

		$this->assertSame( SchemaState::Failed, $runner->state( 'gateway' ) );
		$this->assertSame( array(), $this->lock_rows() );
		$this->assertStringContainsString( 'no recorded outcome', implode( "\n", $this->lines ) );
		$this->assert_schema();
	}

	/**
	 * Attempts that cannot have an unknown paid outcome do not stop the repair.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public function harmless_attempts() {
		return array(
			'free and sent' => array(
				array(
					'state'  => 'sent',
					'costed' => 0,
				),
			),
			'reserved'      => array( array( 'state' => 'reserved' ) ),
			'settled'       => array( array( 'state' => 'settled' ) ),
			'released'      => array( array( 'state' => 'released' ) ),
			'unresolved'    => array(
				array(
					'state'    => 'unresolved',
					'blocking' => 1,
				),
			),
		);
	}

	/**
	 * The lock row comes back when no costed attempt is sent.
	 *
	 * @dataProvider harmless_attempts
	 *
	 * @param array<string, mixed> $attempt Stored attempt.
	 */
	public function test_the_lock_is_recreated_when_no_costed_request_is_sent( $attempt ) {
		$this->lose_the_lock_row();
		$this->insert_request( $attempt );

		$runner = $this->migrate();

		$this->assertSame( SchemaState::Ready, $runner->state( 'gateway' ), implode( "\n", $this->lines ) );
		$this->assertCount( 1, $this->lock_rows() );
	}

	/**
	 * Statements the guard needs.
	 *
	 * @return array<string, string[]>
	 */
	public function guard_statements() {
		return array(
			'marker'    => array( '/^SET @aiw_lock_guard/' ),
			'isolation' => array( '/^SET TRANSACTION/' ),
			'begin'     => array( '/^START TRANSACTION/' ),
			'the check' => array( '/FOR UPDATE/' ),
			'commit'    => array( '/^COMMIT/' ),
		);
	}

	/**
	 * If the guard cannot run, nothing is seeded.
	 *
	 * @dataProvider guard_statements
	 *
	 * @param string $statement Pattern of the statement that fails.
	 */
	public function test_a_failing_guard_query_fails_closed( $statement ) {
		$this->lose_the_lock_row();

		$break = static function ( $query ) use ( $statement ) {
			return preg_match( $statement, $query ) ? 'SELECT broken FROM' : $query;
		};

		add_filter( 'query', $break );
		$runner = $this->migrate();
		remove_filter( 'query', $break );

		$this->assertSame( SchemaState::Failed, $runner->state( 'gateway' ) );
		$this->assertSame( array(), $this->lock_rows() );
	}

	/**
	 * The guard does not trust the sender to take the lock first: while it decides, no other
	 * connection can make an attempt sent.
	 */
	public function test_no_attempt_can_become_sent_while_the_lock_row_is_being_seeded() {
		global $wpdb;

		$this->lose_the_lock_row();
		$this->insert_request( array( 'state' => 'reserved' ) );
		$requests = $this->table_name( 'ai_requests' );
		$other    = $this->second_connection();
		$errors   = array();

		$interfere = function ( $query ) use ( $requests, $other, &$errors ) {
			if ( preg_match( '/^INSERT INTO `?\S*aiw_ai_counters/', $query ) ) {
				foreach ( array( "UPDATE {$requests} SET state = 'sent'", $this->insert_sql( $requests ) ) as $statement ) {
					$other->query( $statement );
					$errors[] = $other->errno;
				}
			}

			return $query;
		};

		add_filter( 'query', $interfere );
		$runner = $this->migrate();
		remove_filter( 'query', $interfere );

		// 1205 is a lock wait timeout.
		$this->assertSame( array( 1205, 1205 ), $errors );
		$this->assertSame( SchemaState::Ready, $runner->state( 'gateway' ), implode( "\n", $this->lines ) );
		$this->assertCount( 1, $this->lock_rows() );
		// The guard's locks end with it.
		$this->assertTrue( $other->query( "UPDATE {$requests} SET state = 'sent'" ) );
		$other->close();
		$this->assertSame( 'sent', $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM %i', $requests ) ) );
	}

	/**
	 * Moments at which the database connection is lost. WordPress reconnects and repeats the
	 * statement outside the transaction.
	 *
	 * @return array<string, string[]>
	 */
	public function lost_connections() {
		return array(
			'before the isolation level' => array( '/^SET TRANSACTION/' ),
			'before the transaction'     => array( '/^START TRANSACTION/' ),
			'before the check'           => array( '/FOR UPDATE/' ),
			'before the insert'          => array( '/^INSERT INTO `?\S*aiw_ai_counters/' ),
			'before the commit'          => array( '/^COMMIT/' ),
		);
	}

	/**
	 * A lost connection leaves no lock row and a step that will run again.
	 *
	 * @dataProvider lost_connections
	 *
	 * @param string $statement Pattern of the statement the connection dies before.
	 */
	public function test_a_lost_connection_leaves_the_gateway_not_ready( $statement ) {
		global $wpdb;

		$this->lose_the_lock_row();
		$other  = $this->second_connection();
		$killed = false;
		$kill   = static function ( $query ) use ( $statement, $other, &$killed ) {
			global $wpdb;

			if ( ! $killed && preg_match( $statement, $query ) ) {
				$killed = $other->query( 'KILL ' . (int) mysqli_thread_id( $wpdb->dbh ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions
			}

			return $query;
		};

		$repeated = null;
		$watch    = static function ( $modes ) use ( &$killed, &$repeated ) {
			global $wpdb;

			if ( $killed && null === $repeated ) {
				$repeated = $wpdb->last_query;
			}

			return $modes;
		};

		add_filter( 'query', $kill );
		add_filter( 'incompatible_sql_modes', $watch );
		$runner = $this->migrate();
		remove_filter( 'query', $kill );
		remove_filter( 'incompatible_sql_modes', $watch );
		$other->close();

		$this->assertTrue( $killed );
		$this->assertMatchesRegularExpression( $statement, (string) $repeated, 'the statement was repeated' );
		wp_cache_flush();
		$this->assertNotSame( SchemaState::Ready, $runner->state( 'gateway' ) );
		$this->assertArrayNotHasKey( 'gateway', $this->state_data()['versions'] );
		$this->assertSame( array(), $this->lock_rows() );

		$this->now += 700;
		$this->assertSame( SchemaState::Ready, $this->migrate()->state( 'gateway' ), implode( "\n", $this->lines ) );
		$this->assertCount( 1, $this->lock_rows() );
	}

	/**
	 * Connection ids start again when the server restarts, so a new connection can have the old
	 * one's id. The guard must still tell the two apart.
	 */
	public function test_a_reconnect_that_reuses_the_connection_id_inserts_nothing() {
		global $wpdb;

		$this->lose_the_lock_row();
		$other  = $this->second_connection();
		$old    = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
		$killed = false;
		$reused = false;
		$kill   = static function ( $query ) use ( $other, $old, &$killed ) {
			if ( ! $killed && preg_match( '/^INSERT INTO `?\S*aiw_ai_counters/', $query ) ) {
				$killed = $other->query( 'KILL ' . $old );
			}

			return $query;
		};
		// Runs while WordPress sets up the new connection.
		$reuse = static function ( $modes ) use ( $old, &$killed, &$reused ) {
			global $wpdb;

			if ( $killed && ! $reused ) {
				$reused = mysqli_query( $wpdb->dbh, 'SET @@pseudo_thread_id = ' . $old ); // phpcs:ignore WordPress.DB.RestrictedFunctions
			}

			return $modes;
		};

		add_filter( 'query', $kill );
		add_filter( 'incompatible_sql_modes', $reuse );
		$runner = $this->migrate();
		remove_filter( 'query', $kill );
		remove_filter( 'incompatible_sql_modes', $reuse );
		$other->close();

		$this->assertTrue( $reused );
		$this->assertSame( $old, (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' ) );
		wp_cache_flush();
		$this->assertNotSame( SchemaState::Ready, $runner->state( 'gateway' ) );
		$this->assertSame( array(), $this->lock_rows() );
	}

	/**
	 * Lost before the session marker, the whole sequence runs on the new connection.
	 */
	public function test_a_connection_lost_before_the_guard_starts_is_replaced() {
		global $wpdb;

		$this->lose_the_lock_row();
		$other  = $this->second_connection();
		$killed = false;
		$kill   = static function ( $query ) use ( $other, &$killed ) {
			global $wpdb;

			if ( ! $killed && preg_match( '/^SET @aiw_lock_guard/', $query ) ) {
				$killed = $other->query( 'KILL ' . (int) mysqli_thread_id( $wpdb->dbh ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions
			}

			return $query;
		};

		add_filter( 'query', $kill );
		$runner = $this->migrate();
		remove_filter( 'query', $kill );
		$other->close();

		$this->assertTrue( $killed );
		wp_cache_flush();
		$this->assertSame( SchemaState::Ready, $runner->state( 'gateway' ), implode( "\n", $this->lines ) );
		$this->assertCount( 1, $this->lock_rows() );
	}

	/**
	 * Even a server that shows uncommitted rows does not pass one off as the lock.
	 */
	public function test_verify_does_not_accept_an_uncommitted_lock_row() {
		global $wpdb;

		$this->lose_the_lock_row();
		$counters = $this->table_name( 'ai_counters' );
		$other    = $this->second_connection();
		$other->query( 'START TRANSACTION' );
		$this->assertTrue( $other->query( "INSERT INTO {$counters} (scope_type, scope_id, period_key, updated_at) VALUES ('lock', 0, '', '2026-01-01 00:00:00')" ) );

		$timeout = (int) $wpdb->get_var( 'SELECT @@innodb_lock_wait_timeout' );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
		$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED' );

		try {
			$verified = ( new LedgerTables() )->verify( new WpSchemaBuilder() );
		} finally {
			$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
			$wpdb->query( $wpdb->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', $timeout ) );
			$other->query( 'ROLLBACK' );
			$other->close();
		}

		$this->assertFalse( $verified );
	}

	/**
	 * With the gateway off, the tables are there to resolve the attempt, and the next run repairs.
	 */
	public function test_a_blocked_gateway_recovers_once_the_attempt_is_resolved() {
		global $wpdb;

		$this->lose_the_lock_row();
		$this->insert_request( array( 'state' => 'sent' ) );
		$this->assertSame( SchemaState::Failed, $this->migrate()->state( 'gateway' ) );

		$this->assertSame(
			1,
			$wpdb->update(
				$this->table_name( 'ai_requests' ),
				array(
					'state'    => 'unresolved',
					'blocking' => 1,
				),
				array( 'state' => 'sent' )
			)
		);

		$this->now += 300;
		$runner     = $this->migrate();

		$this->assertSame( SchemaState::Ready, $runner->state( 'gateway' ), implode( "\n", $this->lines ) );
		$this->assertCount( 1, $this->lock_rows() );
	}

	/**
	 * A step that stops at the second table records nothing and completes on a later attempt.
	 */
	public function test_an_interrupted_step_records_nothing_and_resumes() {
		$break = static function ( $query ) {
			return preg_match( '/^CREATE TABLE \S*aiw_ai_counters/', $query ) ? 'CREATE TABLE' : $query;
		};

		add_filter( 'query', $break );
		$runner = $this->migrate();
		remove_filter( 'query', $break );

		$this->assertSame( SchemaState::Failed, $runner->state( 'gateway' ) );
		$this->assertArrayNotHasKey( 'gateway', $this->state_data()['versions'] );
		$this->assertNull( ( new WpSchemaBuilder() )->engine( 'ai_counters' ) );

		$this->now += 300;
		$runner     = $this->migrate();

		$this->assertSame( SchemaState::Ready, $runner->state( 'gateway' ), implode( "\n", $this->lines ) );
		$this->assert_schema();
		$this->assertCount( 1, $this->lock_rows() );
	}

	/**
	 * Verification notices a lost unique index and a missing column.
	 */
	public function test_verify_checks_indexes_and_columns() {
		global $wpdb;

		$step   = new LedgerTables();
		$schema = new WpSchemaBuilder();

		$this->migrate();
		$this->assertTrue( $step->verify( $schema ) );

		$requests = $this->table_name( 'ai_requests' );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX request', $requests ) );
		$this->assertFalse( $step->verify( $schema ), 'index' );

		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD UNIQUE KEY request (request_uuid, attempt_no), DROP COLUMN latency_ms', $requests ) );
		$this->assertFalse( $step->verify( $schema ), 'column' );
	}

	/**
	 * One row per attempt and per idempotency key; attempts without a key do not collide.
	 */
	public function test_the_unique_indexes_reject_duplicates() {
		global $wpdb;

		$this->migrate();
		$first = array(
			'request_uuid'    => 'a',
			'idempotency_key' => 'k',
		);
		$this->assertSame( 1, $this->insert_request( $first ) );
		$this->assertSame( 1, $this->insert_request( array( 'request_uuid' => 'b' ) ) );
		$this->assertSame( 1, $this->insert_request( array( 'request_uuid' => 'c' ) ) );

		$quiet = $wpdb->suppress_errors( true );

		$this->assertFalse( $this->insert_request( array( 'request_uuid' => 'a' ) ), 'same attempt' );
		$this->assertFalse(
			$this->insert_request(
				array(
					'request_uuid'    => 'd',
					'idempotency_key' => 'k',
				)
			),
			'same key'
		);
		$this->assertFalse(
			$wpdb->insert(
				$this->table_name( 'ai_counters' ),
				array(
					'scope_type' => 'lock',
					'scope_id'   => 0,
					'period_key' => '',
					'updated_at' => '2026-01-01 00:00:00',
				)
			),
			'second lock row'
		);
		$wpdb->suppress_errors( $quiet );
	}

	/**
	 * Deleting the plugin drops the ledger only if the owner chose removal.
	 */
	public function test_uninstall_drops_the_ledger_only_when_the_owner_chose_it() {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'aiw-platform/aiw-platform.php' );
		$this->migrate();

		delete_option( 'aiw_remove_data_on_uninstall' );
		include AIW_PLUGIN_DIR . 'uninstall.php';
		$this->assert_schema();

		update_option( 'aiw_remove_data_on_uninstall', 1 );
		try {
			include AIW_PLUGIN_DIR . 'uninstall.php';

			foreach ( array_keys( self::COLUMNS ) as $table ) {
				$this->assertNull( ( new WpSchemaBuilder() )->engine( $table ), $table );
			}
		} finally {
			Kernel::grant_capabilities();
		}
	}

	/**
	 * Runs the gateway step as one request would.
	 *
	 * @return \Aiw\Core\Database\MigrationRunner
	 */
	private function migrate() {
		$runner = $this->runner( array( new LedgerTables(), new LedgerReportedModel() ), 'gateway' );
		$runner->run( 'gateway' );

		return $runner;
	}

	/**
	 * A migrated ledger whose lock row and state row are gone, so the step replays.
	 */
	private function lose_the_lock_row() {
		global $wpdb;

		$this->migrate();
		$this->assertSame( 1, $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $this->table_name( 'ai_counters' ) ) ) );
		$this->drop_state();
		$this->lines = array();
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
	 * Inserts an attempt with the required values.
	 *
	 * @param array<string, mixed> $values Other values.
	 * @return int|false
	 */
	private function insert_request( array $values ) {
		global $wpdb;

		return $wpdb->insert(
			$this->table_name( 'ai_requests' ),
			$values + array(
				'request_uuid' => 'u',
				'attempt_no'   => 1,
				'module'       => 'core',
				'task'         => 'test',
				'adapter'      => 'a',
				'provider'     => 'p',
				'model'        => 'm',
				'state'        => 'reserved',
				'site_period'  => '2026-01',
				'user_period'  => '2026-01-01',
				'created_at'   => '2026-01-01 00:00:00',
			)
		);
	}

	/**
	 * An insert of a sent, costed attempt.
	 *
	 * @param string $table Full table name.
	 * @return string
	 */
	private function insert_sql( $table ) {
		return "INSERT INTO {$table} (request_uuid, attempt_no, module, task, adapter, provider, model, state, site_period, user_period, created_at)"
			. " VALUES ('z', 1, 'core', 'test', 'a', 'p', 'm', 'sent', '2026-01', '2026-01-01', '2026-01-01 00:00:00')";
	}

	/**
	 * A connection outside WordPress that gives up on a lock after a second.
	 *
	 * @return mysqli
	 */
	private function second_connection() {
		// phpcs:disable WordPress.DB.RestrictedClasses, WordPress.DB.RestrictedFunctions
		mysqli_report( MYSQLI_REPORT_OFF );
		$host  = explode( ':', DB_HOST );
		$other = new mysqli( $host[0], DB_USER, DB_PASSWORD, DB_NAME, (int) ( $host[1] ?? 3306 ) );
		$other->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
		// phpcs:enable

		return $other;
	}

	/**
	 * Lock rows: scope, holder and since.
	 *
	 * @return array<int, array<int, string|null>>
	 */
	private function lock_rows() {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( "SELECT scope_type, scope_id, period_key, holder_attempt_id, holder_token, held_since FROM %i WHERE scope_type = 'lock'", $this->table_name( 'ai_counters' ) ), ARRAY_N );
	}

	/**
	 * Asserts engine, every column and every index.
	 */
	private function assert_schema() {
		global $wpdb;

		$schema = new WpSchemaBuilder();

		foreach ( self::COLUMNS as $table => $expected ) {
			$this->assertSame( 'InnoDB', $schema->engine( $table ), $table );

			$columns = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $this->table_name( $table ) ), ARRAY_A ) as $row ) {
				// MariaDB reports integer display widths and MySQL 8.4 does not.
				$type                     = preg_replace( '/^(\w*int)\(\d+\)/', '$1', $row['Type'] );
				$columns[ $row['Field'] ] = array( $type, $row['Null'], $row['Default'], $row['Extra'] );
			}
			$this->assertSame( $expected, $columns, $table );

			$indexes = array();
			foreach ( $schema->indexes( $table ) as $index => $data ) {
				$indexes[ $index ] = array( $data['unique'], $data['columns'] );
			}
			$wanted = self::INDEXES[ $table ];
			ksort( $wanted );
			ksort( $indexes );
			$this->assertSame( $wanted, $indexes, $table );
		}
	}
}
