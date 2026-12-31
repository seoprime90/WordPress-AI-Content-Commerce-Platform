<?php
/**
 * AIW-901: interruption and contention with real, separate processes.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\Price;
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
use Aiw\Gateway\Budget\Recovery;
use Aiw\Gateway\Budget\ReservationRequest;
use DateTimeZone;

/**
 * Kills workers part way and races them against each other; the money must still add up.
 */
class InterruptionProcessTest extends RealTablesTestCase {

	/**
	 * Fresh ledger with a free lock and a budget.
	 */
	public function set_up() {
		parent::set_up();

		$schema = new WpSchemaBuilder();
		( new CoreTables() )->up( $schema );
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );
		$this->reset_ledger();
		( new BudgetConfigStore() )->save( new BudgetConfig( 1000000, 1000000, 100000 ) );
	}

	/**
	 * Leaves the ledger as other tests expect it.
	 */
	public function tear_down() {
		delete_option( BudgetConfigStore::OPTION );
		$this->reset_ledger();
		parent::tear_down();
	}

	/**
	 * A process killed between reserving and sending: nothing was sent, so recovery releases it.
	 */
	public function test_killed_before_sending_is_released_at_no_cost() {
		$this->kill_worker_at( 'reserved' );
		$this->assertSame( 'reserved', $this->attempt()->state );

		$this->recovery()->run();

		$this->assertSame( 'released', $this->attempt()->state );
		$this->assertSame( array( 0, 0 ), $this->site_money() );
		$this->assertFalse( $this->ledger()->lock_status()->held );
	}

	/**
	 * F4 and F5: a process killed while the provider is being called, or while writing the settlement.
	 *
	 * @dataProvider killed_after_sending
	 * @param string $point Where the worker dies.
	 */
	public function test_killed_after_sending_keeps_the_lock_until_recovery_blocks( string $point ) {
		$this->kill_worker_at( $point );

		// The uncommitted settlement is rolled back whole.
		$this->assertSame( 'sent', $this->attempt()->state );
		$this->assertSame( array( 0, 1000 ), $this->site_money() );
		$this->assertTrue( $this->ledger()->lock_status()->held );
		$this->assertSame( GatewayErrorCode::Busy, $this->refusal() );

		$this->recovery()->run();
		$this->recovery()->run();

		$this->assertSame( 'unresolved', $this->attempt()->state );
		$this->assertSame( 1, (int) $this->attempt()->blocking );
		$this->assertSame( array( 1000, 0 ), $this->site_money() );
		$this->assertFalse( $this->ledger()->lock_status()->held );
		$this->assertSame( GatewayErrorCode::SpendingLock, $this->refusal() );
	}

	/**
	 * Where a sent attempt can be cut off.
	 *
	 * @return array<string, array{string}>
	 */
	public function killed_after_sending(): array {
		return array(
			'during the call'   => array( 'sent' ),
			'before the commit' => array( 'settling' ),
		);
	}

	/**
	 * Twenty processes settling one attempt: the cost, here above the reservation, is recorded once and in full.
	 */
	public function test_parallel_settlements_apply_once() {
		$results = $this->run_workers( array_fill( 0, 20, array( 'settle', $this->sent_lease() ) ) );

		$this->assertSame( 1, count( array_keys( $results, 'applied', true ) ) );
		$this->assertSame( 19, count( array_keys( $results, 'ignored', true ) ) );
		$this->assertSame( array( 1500, 0 ), $this->site_money() );
		$this->assertSame( 1500, (int) $this->attempt()->cost_micros );
		$this->assertSame( 1, (int) $this->attempt()->blocking );
	}

	/**
	 * F8: twenty processes recovering one expired attempt charge it once.
	 */
	public function test_parallel_recovery_charges_once() {
		$this->sent_lease();

		$results = $this->run_workers( array_fill( 0, 20, array( 'recover', '' ) ) );

		$this->assertSame( array_fill( 0, 20, 'recovered' ), $results );
		$this->assertSame( 'unresolved', $this->attempt()->state );
		$this->assertSame( array( 1000, 0 ), $this->site_money() );
		$this->assertFalse( $this->ledger()->lock_status()->held );
	}

	/**
	 * F15: late replies racing recovery end with the reported cost, counted once, whoever wins.
	 */
	public function test_late_replies_racing_recovery_record_one_cost() {
		$lease = $this->sent_lease();
		$jobs  = array();

		for ( $i = 0; $i < 10; $i++ ) {
			$jobs[] = array( 'settle', $lease );
			$jobs[] = array( 'recover', '' );
		}

		$this->run_workers( $jobs );

		$this->assertSame( array( 1500, 0 ), $this->site_money() );
		$this->assertSame( 1500, (int) $this->attempt()->cost_micros );
		$this->assertSame( 1, (int) $this->attempt()->blocking );
		$this->assertFalse( $this->ledger()->lock_status()->held );
	}

	/**
	 * Sustained contention: never two sent at once, never above the budget, every cost counted once.
	 */
	public function test_sustained_contention_stays_within_the_budget() {
		global $wpdb;

		// Room for 30 settled requests of 200 and one reservation of 1000 on top.
		( new BudgetConfigStore() )->save( new BudgetConfig( 7000, 7000, 100000 ) );

		$results = $this->run_workers( array_fill( 0, 10, array( 'loop', '40' ) ) );
		$done    = 0;

		foreach ( $results as $output ) {
			$this->assertStringStartsWith( 'done:', $output );
			$done += (int) substr( $output, 5 );
		}

		list( $spent, $reserved ) = $this->site_money();

		$this->assertGreaterThan( 0, $done );
		$this->assertSame( $done * 200, $spent );
		$this->assertSame( 0, $reserved );
		$this->assertLessThanOrEqual( 7000, $spent );
		$this->assertSame( $spent, (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(cost_micros) FROM %i WHERE state = 'settled'", $wpdb->prefix . 'aiw_ai_requests' ) ) );
		$this->assertFalse( $this->ledger()->lock_status()->held );
	}

	/**
	 * A serialized lease of an attempt that is sent and holds the lock.
	 */
	private function sent_lease(): string {
		$price = new Price( 1000000, 1000000, '2026-12-01' );
		$lease = $this->ledger()->acquire_and_mark_sent( $this->ledger()->reserve( $this->request( 'parent', $price ) ), 30 );

		return base64_encode( serialize( $lease ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Handed to the test's own worker.
	}

	/**
	 * A costed reservation of 1000 micro-dollars.
	 *
	 * @param string $uuid  Request id.
	 * @param Price  $price Price.
	 */
	private function request( string $uuid, Price $price ): ReservationRequest {
		return new ReservationRequest(
			$uuid,
			1,
			'core',
			new AiRequest( 'content.draft', 2, '', '', 1000 ),
			new ModelInfo( 'ai-client', 'provider', 'model-a', array( 'text_generation' ), $price ),
			true,
			$price
		);
	}

	/**
	 * Why a new costed request is refused.
	 */
	private function refusal(): ?GatewayErrorCode {
		try {
			$this->ledger()->reserve( $this->request( wp_generate_uuid4(), new Price( 1000000, 1000000, '2026-12-01' ) ) );
		} catch ( GatewayError $error ) {
			return $error->error;
		}

		return null;
	}

	/**
	 * A ledger on the workers' day.
	 */
	private function ledger(): BudgetLedger {
		return new BudgetLedger( new BudgetConfigStore(), new CostCalculator(), new LedgerTransaction(), $this->clock( 0 ) );
	}

	/**
	 * Recovery after every deadline has passed.
	 */
	private function recovery(): Recovery {
		return new Recovery( new LedgerTransaction(), $this->clock( 3600 ) );
	}

	/**
	 * The fixed clock.
	 *
	 * @param int $later Seconds after noon.
	 */
	private function clock( int $later ): PeriodClock {
		$now = gmmktime( 12, 0, 0, 12, 15, 2026 ) + $later;

		return new PeriodClock( static fn(): int => $now, static fn(): DateTimeZone => new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The one ledger row.
	 */
	private function attempt(): object {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id LIMIT 1', $wpdb->prefix . 'aiw_ai_requests' ) );
	}

	/**
	 * Site spent and reserved micro-dollars.
	 *
	 * @return int[]
	 */
	private function site_money(): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT spent_micros, reserved_micros FROM %i WHERE scope_type = 'site' AND period_key = '2026-12'", $wpdb->prefix . 'aiw_ai_counters' ) );

		return array( (int) $row->spent_micros, (int) $row->reserved_micros );
	}

	/**
	 * Empties the ledger and restores the free lock row.
	 */
	private function reset_ledger(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_requests' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_counters' ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (scope_type, scope_id, period_key, holder_attempt_id, updated_at) VALUES ('lock', 0, '', 0, %s)",
				$wpdb->prefix . 'aiw_ai_counters',
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}

	/**
	 * Starts a worker.
	 *
	 * @param string $mode     Worker mode.
	 * @param string $argument Its argument.
	 * @param float  $start    When to begin.
	 * @return array{resource, resource[]}
	 */
	private function start_worker( string $mode, string $argument, float $start ): array {
		$process = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- These tests need real processes.
			array( PHP_BINARY, __DIR__ . '/interrupt-worker.php', $mode, (string) $start, $argument ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process );

		return array( $process, $pipes );
	}

	/**
	 * Runs a worker to the given point and kills it with SIGKILL, so it can clean nothing up.
	 *
	 * @param string $point reserved, sent or settling.
	 */
	private function kill_worker_at( string $point ): void {
		list( $process, $pipes ) = $this->start_worker( 'hang', $point, microtime( true ) );
		$line                    = trim( (string) fgets( $pipes[1] ) );

		proc_terminate( $process, 9 );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $process );

		$this->assertSame( 'ready', $line );
		wp_cache_flush();
	}

	/**
	 * Runs workers that all begin at the same instant.
	 *
	 * @param array<int, array{string, string}> $jobs Mode and argument of each.
	 * @return string[]
	 */
	private function run_workers( array $jobs ): array {
		$start   = microtime( true ) + 3;
		$workers = array();

		foreach ( $jobs as list( $mode, $argument ) ) {
			$workers[] = $this->start_worker( $mode, $argument, $start );
		}

		$outputs = array();

		foreach ( $workers as list( $process, $pipes ) ) {
			$stdout = trim( (string) stream_get_contents( $pipes[1] ) );
			$stderr = trim( (string) stream_get_contents( $pipes[2] ) );
			fclose( $pipes[1] );
			fclose( $pipes[2] );

			$this->assertSame( 0, proc_close( $process ), 'Worker failed: ' . $stdout . ' ' . $stderr );
			$outputs[] = $stdout;
		}

		wp_cache_flush();

		return $outputs;
	}
}
