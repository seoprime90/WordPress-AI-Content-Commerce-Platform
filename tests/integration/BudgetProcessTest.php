<?php
/**
 * Real multi-process concurrency tests for budget reservation and the execution lock (AIW-603).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\LedgerReportedModel;
use Aiw\Core\Database\LedgerTables;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Gateway\Budget\BudgetConfig;
use Aiw\Gateway\Budget\BudgetConfigStore;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\CostCalculator;
use Aiw\Gateway\Budget\LedgerTransaction;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\ReservationRequest;
use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\Price;
use DateTimeZone;

/**
 * Spawns 20 separate PHP processes with independent database connections to prove budget & lock invariants.
 */
class BudgetProcessTest extends RealTablesTestCase {

	/**
	 * Ensures clean real InnoDB ledger tables before each concurrency test.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		$schema = new WpSchemaBuilder();
		( new CoreTables() )->up( $schema );
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_requests' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_counters' ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (scope_type, scope_id, period_key, holder_attempt_id, updated_at) VALUES ('lock', 0, '', 0, %s)",
				$wpdb->prefix . 'aiw_ai_counters',
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		delete_option( BudgetConfigStore::OPTION );
	}

	/**
	 * Cleans ledger rows and options after each test.
	 */
	public function tear_down() {
		global $wpdb;

		delete_option( BudgetConfigStore::OPTION );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_requests' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_counters' ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (scope_type, scope_id, period_key, holder_attempt_id, updated_at) VALUES ('lock', 0, '', 0, %s)",
				$wpdb->prefix . 'aiw_ai_counters',
				gmdate( 'Y-m-d H:i:s' )
			)
		);

		parent::tear_down();
	}

	/**
	 * 20 parallel processes reserving against a budget for 5 requests never exceed the budget.
	 */
	public function test_twenty_parallel_processes_never_reserve_above_budget() {
		global $wpdb;

		// Budget = 5000 micros; each worker reserves 1000 micros -> exactly 5 can fit.
		( new BudgetConfigStore() )->save( new BudgetConfig( 5000, 5000, 100 ) );

		$results  = $this->run_workers( 20, 'reserve' );
		$reserved = 0;
		$refused  = 0;

		foreach ( $results as $output ) {
			if ( str_starts_with( $output, 'reserved:' ) ) {
				++$reserved;
			} elseif ( 'error:aiw_budget' === $output ) {
				++$refused;
			} else {
				$this->fail( 'Unexpected worker output: ' . $output );
			}
		}

		$this->assertSame( 5, $reserved );
		$this->assertSame( 15, $refused );

		$site_reserved = (int) $wpdb->get_var( $wpdb->prepare( "SELECT reserved_micros FROM %i WHERE scope_type = 'site' AND scope_id = 0 AND period_key = '2026-12'", $wpdb->prefix . 'aiw_ai_counters' ) );
		$user_reserved = (int) $wpdb->get_var( $wpdb->prepare( "SELECT reserved_micros FROM %i WHERE scope_type = 'user' AND scope_id = 2 AND period_key = '2026-12-15'", $wpdb->prefix . 'aiw_ai_counters' ) );
		$rows          = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aiw_ai_requests' ) );

		$this->assertSame( 5000, $site_reserved );
		$this->assertSame( 5000, $user_reserved );
		$this->assertSame( 5, $rows );
	}

	/**
	 * F1: 20 parallel processes send costed requests at once -> at most 1 sent, 19 get aiw_busy with nothing left reserved.
	 */
	public function test_f1_twenty_parallel_processes_allow_at_most_one_sent_request() {
		global $wpdb;

		( new BudgetConfigStore() )->save( new BudgetConfig( 100000, 100000, 100 ) );

		$results = $this->run_workers( 20, 'f1' );
		$sent    = 0;
		$busy    = 0;

		foreach ( $results as $output ) {
			if ( str_starts_with( $output, 'sent:' ) ) {
				++$sent;
			} elseif ( 'error:aiw_busy' === $output ) {
				++$busy;
			} else {
				$this->fail( 'Unexpected F1 worker output: ' . $output );
			}
		}

		$this->assertSame( 1, $sent );
		$this->assertSame( 19, $busy );

		$sent_rows     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE state = 'sent'", $wpdb->prefix . 'aiw_ai_requests' ) );
		$reserved_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE state = 'reserved'", $wpdb->prefix . 'aiw_ai_requests' ) );
		$site_reserved = (int) $wpdb->get_var( $wpdb->prepare( "SELECT reserved_micros FROM %i WHERE scope_type = 'site' AND scope_id = 0 AND period_key = '2026-12'", $wpdb->prefix . 'aiw_ai_counters' ) );

		$this->assertSame( 1, $sent_rows );
		$this->assertSame( 0, $reserved_rows );
		$this->assertSame( 1000, $site_reserved );
	}

	/**
	 * 20 parallel processes with the same idempotency key admit exactly 1 and refuse 19 with aiw_duplicate.
	 */
	public function test_twenty_parallel_processes_with_same_idempotency_key_admit_one() {
		global $wpdb;

		( new BudgetConfigStore() )->save( new BudgetConfig( 100000, 100000, 100 ) );

		$results   = $this->run_workers( 20, 'idempotent', 'shared-idem-key' );
		$reserved  = 0;
		$duplicate = 0;

		foreach ( $results as $output ) {
			if ( str_starts_with( $output, 'reserved:' ) ) {
				++$reserved;
			} elseif ( 'error:aiw_duplicate' === $output ) {
				++$duplicate;
			} else {
				$this->fail( 'Unexpected idempotency worker output: ' . $output );
			}
		}

		$this->assertSame( 1, $reserved );
		$this->assertSame( 19, $duplicate );
		$this->assertSame( 1000, (int) $wpdb->get_var( $wpdb->prepare( "SELECT reserved_micros FROM %i WHERE scope_type = 'site' AND scope_id = 0 AND period_key = '2026-12'", $wpdb->prefix . 'aiw_ai_counters' ) ) );
	}

	/**
	 * Retries racing for a key that was released before sending admit exactly one.
	 */
	public function test_parallel_retries_of_a_released_key_admit_one() {
		( new BudgetConfigStore() )->save( new BudgetConfig( 100000, 100000, 100 ) );
		$this->assertStringStartsWith( 'reserved:', $this->run_workers( 1, 'idempotent', 'released-key' )[0] );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'released'", $wpdb->prefix . 'aiw_ai_requests' ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET request_uuid = %s', $wpdb->prefix . 'aiw_ai_requests', 'released-first' ) );

		$results = $this->run_workers( 20, 'idempotent', 'released-key' );

		$this->assertCount( 1, preg_grep( '/^reserved:/', $results ) );
		$this->assertCount( 19, preg_grep( '/^error:aiw_duplicate$/', $results ) );
	}

	/**
	 * F12: Parallel fake-adapter processes all succeed while the execution lock is held by a real request.
	 */
	public function test_f12_parallel_fake_processes_succeed_while_lock_is_held() {
		( new BudgetConfigStore() )->save( new BudgetConfig( 100000, 100000, 100 ) );
		$fixed_now = gmmktime( 12, 0, 0, 12, 15, 2026 );
		$ledger    = new BudgetLedger(
			new BudgetConfigStore(),
			new CostCalculator(),
			new LedgerTransaction(),
			new PeriodClock(
				static fn(): int => $fixed_now,
				static fn(): DateTimeZone => new DateTimeZone( 'UTC' )
			)
		);

		$price = new Price( 1000000, 1000000, '2026-12-01' );
		$real  = $ledger->reserve(
			new ReservationRequest(
				'real-holder',
				1,
				'core',
				new AiRequest( 'content.draft', 2, '', '', 1000 ),
				new ModelInfo( 'ai-client', 'provider', 'model-a', array( 'text_generation' ), $price ),
				true,
				$price
			)
		);
		$ledger->acquire_and_mark_sent( $real, 30 );

		$results = $this->run_workers( 10, 'fake' );

		foreach ( $results as $output ) {
			$this->assertSame( 'ok', $output );
		}

		$this->assertSame( $real->attempt_id, $ledger->lock_status()->holder_attempt_id );
	}

	/**
	 * Spawns N synchronized worker processes and collects their stdout results.
	 *
	 * @param int    $count Number of processes.
	 * @param string $mode  Worker mode.
	 * @param string $extra Optional extra argument.
	 * @return string[]
	 */
	private function run_workers( int $count, string $mode, string $extra = '' ): array {
		$start   = (string) ( microtime( true ) + 2.5 );
		$workers = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$args = array( PHP_BINARY, __DIR__ . '/budget-worker.php', $mode, $start, (string) $i );

			if ( '' !== $extra ) {
				$args[] = $extra;
			}

			$process = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Concurrency tests need real processes.
				$args,
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
			$this->assertIsResource( $process );
			$workers[] = array( $process, $pipes );
		}

		$outputs = array();

		foreach ( $workers as $worker ) {
			$stdout = trim( (string) stream_get_contents( $worker[1][1] ) );
			$stderr = trim( (string) stream_get_contents( $worker[1][2] ) );
			fclose( $worker[1][1] );
			fclose( $worker[1][2] );
			$code = proc_close( $worker[0] );

			$this->assertSame( 0, $code, 'Worker failed with stdout=' . $stdout . ' stderr=' . $stderr );
			$outputs[] = $stdout;
		}

		wp_cache_flush();

		return $outputs;
	}
}
