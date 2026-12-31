<?php
/**
 * Integration tests for recovery and reconciliation (AIW-604).
 *
 * @package Aiw
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.DB.DirectDatabaseQuery

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\ErrorClass;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Ai\TokenUsage;
use Aiw\Contracts\Database\SchemaState;
use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobOutcomeType;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\LedgerReportedModel;
use Aiw\Core\Database\LedgerTables;
use Aiw\Core\Database\MigrationRunner;
use Aiw\Core\Database\SchemaStateStore;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Gateway\Budget\BudgetConfig;
use Aiw\Gateway\Budget\BudgetConfigStore;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\CostCalculator;
use Aiw\Gateway\Budget\ExecutionLease;
use Aiw\Gateway\Budget\LedgerTransaction;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\Recovery;
use Aiw\Gateway\Budget\RecoveryJob;
use Aiw\Gateway\Budget\ReservationRequest;
use Aiw\Gateway\Budget\ResolutionKind;
use Aiw\Gateway\Budget\SettlementInput;
use Aiw\Gateway\Budget\SpendingLockResolver;
use Aiw\Kernel;
use Aiw\Tests\Fixtures\Budget\StubAuditLog;
use Aiw\Tests\Fixtures\Budget\StubPermissions;
use Closure;
use DateTimeZone;
use Throwable;

require_once dirname( __DIR__ ) . '/fixtures/Budget/StubAuditLog.php';
require_once dirname( __DIR__ ) . '/fixtures/Budget/StubPermissions.php';

/**
 * Recovery on real InnoDB tables, with a controlled clock.
 */
class RecoveryTest extends RealTablesTestCase {

	/**
	 * Controlled Unix time.
	 *
	 * @var int
	 */
	private int $now = 0;

	/**
	 * Clean real tables with a free lock row and a budget.
	 */
	public function set_up() {
		parent::set_up();

		$this->now = gmmktime( 12, 0, 0, 12, 15, 2026 );
		$schema    = new WpSchemaBuilder();
		( new CoreTables() )->up( $schema );
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );
		$this->wipe();
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );
		( new BudgetConfigStore() )->save( new BudgetConfig( 100000, null, null, false ) );
	}

	/**
	 * Leaves a free lock row behind.
	 */
	public function tear_down() {
		$this->wipe();
		( new LedgerTables() )->up( new WpSchemaBuilder() );
		( new LedgerReportedModel() )->up( new WpSchemaBuilder() );
		delete_option( BudgetConfigStore::OPTION );
		delete_option( SchemaStateStore::OPTION );

		parent::tear_down();
	}

	/**
	 * F4 and F5: nothing moves before the stored deadline; at it the attempt is charged once and blocks.
	 */
	public function test_sent_attempt_is_charged_provisionally_at_its_deadline_and_only_once() {
		$lease = $this->sent( 'key-1' );
		$id    = $lease->reservation->attempt_id;
		$row   = $this->row( $id );
		$this->assertSame( 30 + BudgetLedger::SENT_DEADLINE_MARGIN_SECONDS, strtotime( $row->expires_at . ' UTC' ) - strtotime( $row->sent_at . ' UTC' ) );

		$this->now += 89;
		$this->recovery()->run();
		$this->assertSame( 'sent', $this->row( $id )->state );
		$this->assertSame( $id, $this->holder() );

		++$this->now;
		$this->recovery()->run();
		$this->recovery()->run();

		$row = $this->row( $id );
		$this->assertSame( 'unresolved', $row->state );
		$this->assertSame( 'provisional', $row->cost_source );
		$this->assertSame( 1000, (int) $row->cost_micros );
		$this->assertSame( 1, (int) $row->blocking );
		$this->assertSame( 'unrecorded_outcome', $row->block_reason );
		$this->assertSame( array( 1000, 0 ), $this->money() );
		$this->assertSame( 0, $this->holder() );

		// Still closed to new requests; even after an administrator reopens, the same request is never run again.
		$this->assert_refused( GatewayErrorCode::SpendingLock, fn() => $this->ledger()->reserve( $this->request( 'req-2' ) ) );
		$this->now += 400;
		$this->resolver()->resolve( $id, 1, ResolutionKind::Override, 'Accepted.' );
		$this->assert_refused( GatewayErrorCode::Duplicate, fn() => $this->ledger()->reserve( $this->request( 'req-3', 'key-1' ) ) );
	}

	/**
	 * A failed reply arriving after recovery changes the amount only when its tokens prove an overage.
	 *
	 * @dataProvider late_failed_replies
	 * @param int  $output   Reported output tokens.
	 * @param bool $resolved Whether an administrator resolved the attempt first.
	 * @param int  $cost     Expected cost.
	 * @param int  $blocking Expected blocking flag.
	 */
	public function test_a_late_failed_reply_raises_the_charge_only_for_a_proven_overage( int $output, bool $resolved, int $cost, int $blocking ) {
		$lease      = $this->sent();
		$this->now += 90;
		$this->recovery()->run();

		if ( $resolved ) {
			$this->now += 400;
			$this->resolver()->resolve( $lease->attempt_id(), 1, ResolutionKind::Override, 'Accepted.' );
		}

		$this->ledger()->settle( $lease, SettlementInput::failed( ErrorClass::ContentRefused, true, usage: new TokenUsage( 1, $output ) ) );

		$row = $this->row( $lease->attempt_id() );
		$this->assertSame( array( $cost, $blocking ), array( (int) $row->cost_micros, (int) $row->blocking ) );
		$this->assertSame( array( $cost, 0 ), $this->money() );
	}

	/**
	 * Output tokens, resolved first, expected cost and block.
	 *
	 * @return array<string, array{int, bool, int, int}>
	 */
	public static function late_failed_replies(): array {
		return array(
			'under, unresolved' => array( 1, false, 1000, 1 ),
			'under, resolved'   => array( 1, true, 1000, 0 ),
			'over, unresolved'  => array( 1499, false, 1500, 1 ),
			'over, resolved'    => array( 1499, true, 1500, 1 ),
		);
	}

	/**
	 * An attempt that was never sent is released; a fake one is settled at zero.
	 */
	public function test_expired_unsent_and_fake_attempts_cost_nothing() {
		$reserved = $this->ledger()->reserve( $this->request( 'req-reserved' ) );
		$fake     = $this->ledger()->reserve( $this->request( 'req-fake', null, false ) );
		$this->ledger()->acquire_and_mark_sent( $fake, 30 );

		$this->now += 200;
		$this->recovery()->run();

		$this->assertSame( 'released', $this->row( $reserved->attempt_id )->state );
		$this->assertSame( 'settled', $this->row( $fake->attempt_id )->state );
		$this->assertSame( 0, (int) $this->row( $fake->attempt_id )->cost_micros );
		$this->assertSame( array( 0, 0 ), $this->money() );
		$this->assertGreaterThan( 0, $this->ledger()->reserve( $this->request( 'req-next' ) )->attempt_id );
	}

	/**
	 * F8: a recovery transaction that fails part way changes nothing, refuses admission and can be retried.
	 */
	public function test_failed_recovery_leaves_the_lock_held_and_succeeds_when_retried() {
		$id         = $this->sent()->reservation->attempt_id;
		$this->now += 200;
		$fail       = static fn( string $sql ): string => str_contains( $sql, 'SET holder_attempt_id = 0' ) ? 'SELECT * FROM aiw_injected_failure' : $sql;

		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );
		$this->assert_refused( GatewayErrorCode::SpendingLock, fn() => $this->ledger( $this->recovery() )->reserve( $this->request( 'req-2' ) ) );
		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $quiet );

		$this->assertSame( 'sent', $this->row( $id )->state );
		$this->assertSame( 0, (int) $this->row( $id )->blocking );
		$this->assertSame( array( 0, 1000 ), $this->money() );
		$this->assertSame( $id, $this->holder() );

		$this->recovery()->run();

		$this->assertSame( 'unresolved', $this->row( $id )->state );
		$this->assertSame( array( 1000, 0 ), $this->money() );
		$this->assertSame( 0, $this->holder() );
	}

	/**
	 * With the lock row gone and the gateway not ready, recovery resolves the sent attempt and has the row recreated.
	 */
	public function test_recovery_repairs_a_missing_lock_row_while_the_gateway_is_not_ready() {
		global $wpdb;

		$id = $this->sent()->reservation->attempt_id;
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE scope_type = 'lock'", $wpdb->prefix . 'aiw_ai_counters' ) );
		delete_option( SchemaStateStore::OPTION );

		$runner = new MigrationRunner( new SchemaStateStore(), new WpSchemaBuilder(), new ErrorLogLogger( new SecretRedactor() ), '1.0.0' );
		$runner->add( 'gateway', static fn(): array => array( new LedgerTables(), new LedgerReportedModel() ) );
		$runner->run( 'gateway' );
		$this->assertSame( SchemaState::Failed, $runner->state( 'gateway' ) );

		$recovery = $this->recovery( static fn() => $runner->rerun( 'gateway' ) );

		// The attempt is still within its deadline: no repair yet.
		$recovery->run();
		$this->assertNull( $this->holder() );

		$this->now += 200;
		$recovery->run();

		$this->assertSame( 'unresolved', $this->row( $id )->state );
		$this->assertSame( 0, $this->holder() );
		$this->assertSame( SchemaState::Ready, $runner->state( 'gateway' ) );
		$this->assert_refused( GatewayErrorCode::SpendingLock, fn() => $this->ledger()->reserve( $this->request( 'req-2' ) ) );

		// A row that disappears after the step succeeded is recreated the same way.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE scope_type = 'lock'", $wpdb->prefix . 'aiw_ai_counters' ) );
		$recovery->run();
		$this->assertSame( 0, $this->holder() );
	}

	/**
	 * A holder pointing to a finished or missing attempt becomes a blocking item, once.
	 */
	public function test_stranded_lock_holder_becomes_a_blocking_item() {
		global $wpdb;

		foreach ( array( 'finished', 'missing' ) as $case ) {
			$this->wipe();
			( new LedgerTables() )->up( new WpSchemaBuilder() );
			( new LedgerReportedModel() )->up( new WpSchemaBuilder() );

			$lease = $this->sent();
			$id    = $lease->reservation->attempt_id;

			if ( 'finished' === $case ) {
				$wpdb->update( $wpdb->prefix . 'aiw_ai_requests', array( 'state' => 'settled' ), array( 'id' => $id ) );
			} else {
				$wpdb->delete( $wpdb->prefix . 'aiw_ai_requests', array( 'id' => $id ) );
			}

			$this->recovery()->run();
			$this->recovery()->run();

			$this->assertSame( 0, $this->holder(), $case );
			$this->assertSame( 1, (int) $this->row( $id )->blocking, $case );
			$this->assertSame( 'unrecorded_outcome', $this->row( $id )->block_reason, $case );
		}
	}

	/**
	 * Reserved counters are recomputed from the ledger, in both directions.
	 */
	public function test_reserved_counters_are_reconciled_with_the_ledger() {
		global $wpdb;

		$this->ledger()->reserve( $this->request( 'req-1' ) );

		foreach ( array( 9999, 0 ) as $wrong ) {
			$wpdb->update( $wpdb->prefix . 'aiw_ai_counters', array( 'reserved_micros' => $wrong ), array( 'scope_type' => 'site' ) );
			$this->recovery()->run();
			$this->assertSame( array( 0, 1000 ), $this->money() );
		}
	}

	/**
	 * F15: a reply after recovery corrects the spent amount once and keeps the block.
	 */
	public function test_late_reply_corrects_spent_once_and_keeps_the_block() {
		$lease      = $this->sent();
		$this->now += 200;
		$this->recovery()->run();

		$reply  = SettlementInput::succeeded( new TokenUsage( 100, 200 ), 45 );
		$first  = $this->ledger()->settle( $lease, $reply );
		$second = $this->ledger()->settle( $lease, $reply );

		$this->assertTrue( $first->applied );
		$this->assertFalse( $second->applied );
		$this->assertSame( 300, (int) $this->row( $lease->reservation->attempt_id )->cost_micros );
		$this->assertSame( 1, (int) $this->row( $lease->reservation->attempt_id )->blocking );
		$this->assertSame( array( 300, 0 ), $this->money() );
	}

	/**
	 * A reply without the provider's own usage leaves the provisional charge in place.
	 */
	public function test_late_reply_without_usage_keeps_the_provisional_charge() {
		foreach ( array( SettlementInput::succeeded( null, 45 ), SettlementInput::failed( ErrorClass::Unknown, false, 45 ) ) as $index => $reply ) {
			$this->wipe();
			( new LedgerTables() )->up( new WpSchemaBuilder() );
			( new LedgerReportedModel() )->up( new WpSchemaBuilder() );

			$lease      = $this->sent();
			$this->now += 200;
			$this->recovery()->run();
			$this->ledger()->settle( $lease, $reply );

			$this->assertSame( 'provisional', $this->row( $lease->reservation->attempt_id )->cost_source, (string) $index );
			$this->assertSame( array( 1000, 0 ), $this->money(), (string) $index );
		}
	}

	/**
	 * F15: after resolution, a cost above the reservation blocks again; a lower one never lowers a reconciled figure.
	 */
	public function test_late_reply_after_resolution() {
		foreach ( array( array( 2000, 2000, 1 ), array( 200, 700, 0 ) ) as list( $output, $expected, $blocking ) ) {
			$this->wipe();
			( new LedgerTables() )->up( new WpSchemaBuilder() );
			( new LedgerReportedModel() )->up( new WpSchemaBuilder() );

			$lease      = $this->sent();
			$this->now += 200;
			$this->recovery()->run();
			$this->now += 400;
			$this->resolver()->resolve( $lease->reservation->attempt_id, 1, ResolutionKind::Reconciled, 'From the invoice.', 700 );

			$this->ledger()->settle( $lease, SettlementInput::succeeded( new TokenUsage( 1, $output - 1 ), 45 ) );

			$row = $this->row( $lease->reservation->attempt_id );
			$this->assertSame( $expected, (int) $row->cost_micros );
			$this->assertSame( $blocking, (int) $row->blocking );
			$this->assertSame( array( $expected, 0 ), $this->money() );
		}
	}

	/**
	 * A repeated settle of a normally settled overage is not a late reply.
	 */
	public function test_duplicate_settle_after_a_resolved_overage_changes_nothing() {
		$lease = $this->sent();
		$reply = SettlementInput::succeeded( new TokenUsage( 1000, 1000 ), 45 );
		$this->ledger()->settle( $lease, $reply );
		$this->resolver()->resolve( $lease->reservation->attempt_id, 1, ResolutionKind::Reconciled, 'From the invoice.', 1500 );

		$this->assertFalse( $this->ledger()->settle( $lease, $reply )->applied );
		$this->assertSame( 0, (int) $this->row( $lease->reservation->attempt_id )->blocking );
		$this->assertSame( array( 1500, 0 ), $this->money() );
	}

	/**
	 * One missing token count does not hide an overage the other side already proves.
	 */
	public function test_late_reply_with_partial_usage_still_records_an_overage() {
		$lease      = $this->sent();
		$this->now += 200;
		$this->recovery()->run();

		$this->ledger()->settle( $lease, SettlementInput::succeeded( new TokenUsage( 0, 5000 ), 45 ) );

		$this->assertSame( array( 5000, 0 ), $this->money() );
	}

	/**
	 * A reply within the reconciled amount does not block again, even above the reservation.
	 */
	public function test_late_reply_within_the_reconciled_amount_stays_unblocked() {
		$lease      = $this->sent();
		$this->now += 200;
		$this->recovery()->run();
		$this->now += 400;
		$this->resolver()->resolve( $lease->reservation->attempt_id, 1, ResolutionKind::Reconciled, 'From the invoice.', 1500 );

		$this->ledger()->settle( $lease, SettlementInput::succeeded( new TokenUsage( 600, 600 ), 45 ) );

		$this->assertSame( 0, (int) $this->row( $lease->reservation->attempt_id )->blocking );
		$this->assertSame( array( 1500, 0 ), $this->money() );
	}

	/**
	 * Repairing twice never takes a ready schema back to pending.
	 */
	public function test_repair_never_lowers_the_stored_schema_version() {
		delete_option( SchemaStateStore::OPTION );
		$runner = new MigrationRunner( new SchemaStateStore(), new WpSchemaBuilder(), new ErrorLogLogger( new SecretRedactor() ), '1.0.0' );
		$runner->add( 'gateway', static fn(): array => array( new LedgerTables(), new LedgerReportedModel() ) );
		$runner->run( 'gateway' );

		$states = array();
		$watch  = static function ( string $sql ) use ( &$states, $runner ): string {
			if ( str_contains( $sql, 'SET @aiw_lock_guard' ) ) {
				$states[] = $runner->state( 'gateway' );
			}

			return $sql;
		};
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE scope_type = 'lock'", $wpdb->prefix . 'aiw_ai_counters' ) );
		add_filter( 'query', $watch );
		$runner->rerun( 'gateway' );
		remove_filter( 'query', $watch );

		$this->assertSame( array( SchemaState::Ready ), $states );
		$this->assertSame( 0, $this->holder() );
	}

	/**
	 * A reply for an attempt that is still sent but no longer holds the lock changes nothing (F2).
	 */
	public function test_settle_with_another_token_changes_nothing() {
		$lease = $this->sent();
		$other = new ExecutionLease( $lease->reservation, str_repeat( 'a', 64 ), $lease->sent_at, $lease->expires_at, $lease->send_by_timestamp, $lease->connection_id );

		$this->assertFalse( $this->ledger()->settle( $other, SettlementInput::succeeded( new TokenUsage( 100, 200 ), 45 ) )->applied );
		$this->assertSame( 'sent', $this->row( $lease->reservation->attempt_id )->state );
		$this->assertSame( array( 0, 1000 ), $this->money() );
	}

	/**
	 * The scheduled job runs recovery, and the kernel registers it.
	 */
	public function test_scheduled_job_recovers() {
		$id         = $this->sent()->reservation->attempt_id;
		$this->now += 200;

		$outcome = ( new RecoveryJob( $this->recovery() ) )->handle( new JobContext( wp_generate_uuid4(), RecoveryJob::TYPE, array(), null, 1 ) );

		$this->assertSame( JobOutcomeType::Done, $outcome->type );
		$this->assertSame( 'unresolved', $this->row( $id )->state );
		$this->assertNotFalse( has_action( 'init', array( Kernel::class, 'schedule_recovery' ) ) );
	}

	/**
	 * Empties the ledger.
	 */
	private function wipe(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_requests' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_counters' ) );
	}

	/**
	 * Controlled clock.
	 *
	 * @return PeriodClock
	 */
	private function clock(): PeriodClock {
		return new PeriodClock( fn(): int => $this->now, static fn(): DateTimeZone => new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Ledger on the controlled clock.
	 *
	 * @param Recovery|null $recovery Recovery.
	 * @return BudgetLedger
	 */
	private function ledger( ?Recovery $recovery = null ): BudgetLedger {
		return new BudgetLedger( new BudgetConfigStore(), new CostCalculator(), new LedgerTransaction(), $this->clock(), $recovery );
	}

	/**
	 * Recovery on the controlled clock.
	 *
	 * @param Closure|null $repair Lock repair.
	 * @return Recovery
	 */
	private function recovery( ?Closure $repair = null ): Recovery {
		return new Recovery( new LedgerTransaction(), $this->clock(), null, $repair );
	}

	/**
	 * Resolver for user 1.
	 *
	 * @return SpendingLockResolver
	 */
	private function resolver(): SpendingLockResolver {
		return new SpendingLockResolver( new StubPermissions( array( 1 => array( 'aiw_manage_ai' ) ) ), new StubAuditLog(), new LedgerTransaction(), $this->clock() );
	}

	/**
	 * A costed request reserving 1000 micros, or a fake one.
	 *
	 * @param string      $uuid   Request UUID.
	 * @param string|null $key    Idempotency key.
	 * @param bool        $costed Costed.
	 * @return ReservationRequest
	 */
	private function request( string $uuid, ?string $key = null, bool $costed = true ): ReservationRequest {
		$price = $costed ? new Price( 1000000, 1000000, '2026-12-01' ) : null;
		$model = new ModelInfo( $costed ? 'ai-client' : 'fake', 'provider', 'model-a', array( 'text_generation' ), $price );

		return new ReservationRequest( $uuid, 1, 'core', new AiRequest( 'content.draft', 1, '', '', 1000, idempotencyKey: $key ), $model, $costed, $price );
	}

	/**
	 * A costed attempt that was sent and never settled.
	 *
	 * @param string|null $key Idempotency key.
	 * @return ExecutionLease
	 */
	private function sent( ?string $key = null ): ExecutionLease {
		return $this->ledger()->acquire_and_mark_sent( $this->ledger()->reserve( $this->request( 'req-1', $key ) ), 30 );
	}

	/**
	 * Asserts a gateway refusal.
	 *
	 * @param GatewayErrorCode $code     Expected code.
	 * @param callable         $callback Call.
	 */
	private function assert_refused( GatewayErrorCode $code, callable $callback ): void {
		try {
			$callback();
			$this->fail( 'Expected a refusal.' );
		} catch ( GatewayError $error ) {
			$this->assertSame( $code, $error->error );
		}
	}

	/**
	 * One attempt row.
	 *
	 * @param int $id Attempt id.
	 * @return object
	 */
	private function row( int $id ): object {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', $id ) );
	}

	/**
	 * Lock holder, or null without a lock row.
	 *
	 * @return int|null
	 */
	private function holder(): ?int {
		global $wpdb;

		$holder = $wpdb->get_var( $wpdb->prepare( "SELECT holder_attempt_id FROM %i WHERE scope_type = 'lock'", $wpdb->prefix . 'aiw_ai_counters' ) );

		return null === $holder ? null : (int) $holder;
	}

	/**
	 * Site spent and reserved.
	 *
	 * @return array{int, int}
	 */
	private function money(): array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( "SELECT spent_micros, reserved_micros FROM %i WHERE scope_type = 'site'", $wpdb->prefix . 'aiw_ai_counters' ) );

		return array( (int) $row->spent_micros, (int) $row->reserved_micros );
	}
}
