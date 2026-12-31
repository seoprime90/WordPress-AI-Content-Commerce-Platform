<?php
/**
 * The gateway pipeline with the fake adapter on real ledger tables (AIW-605).
 *
 * @package Aiw
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\ProviderWarning;
use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\AiResult;
use Aiw\Contracts\Ai\CostSource;
use Aiw\Contracts\Ai\ErrorClass;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Contracts\Ai\TokenUsage;
use Aiw\Contracts\Logging\Logger;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\LedgerReportedModel;
use Aiw\Core\Database\LedgerTables;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Gateway\AdapterList;
use Aiw\Gateway\Budget\BudgetConfigStore;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\CostCalculator;
use Aiw\Gateway\Budget\LedgerTransaction;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Disclosure;
use Aiw\Gateway\Pipeline;
use Aiw\Gateway\TaskList;
use Aiw\Tests\Fixtures\Ai\CrashPoint;
use Aiw\Tests\Fixtures\Ai\FakeAdapter;
use Aiw\Tests\Fixtures\Ai\SimulatedCrash;
use Aiw\Tests\Fixtures\Budget\StubAuditLog;
use Aiw\Tests\Fixtures\Budget\StubPermissions;
use Closure;
use RuntimeException;

require_once dirname( __DIR__ ) . '/fixtures/Ai/CrashPoint.php';
require_once dirname( __DIR__ ) . '/fixtures/Ai/SimulatedCrash.php';
require_once dirname( __DIR__ ) . '/fixtures/Ai/FakeAdapter.php';
require_once dirname( __DIR__ ) . '/fixtures/Budget/StubAuditLog.php';
require_once dirname( __DIR__ ) . '/fixtures/Budget/StubPermissions.php';

/**
 * Pipeline behaviour per outcome, and what it leaves in the ledger.
 */
final class PipelineTest extends RealTablesTestCase {

	/**
	 * Adapter.
	 *
	 * @var FakeAdapter
	 */
	private $fake;

	/**
	 * Warning service.
	 *
	 * @var Disclosure
	 */
	private $disclosure;

	/**
	 * User allowed to use AI.
	 *
	 * @var int
	 */
	private $user;

	/**
	 * Real ledger tables, a policy with a fallback, a price and a budget.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		$schema = new WpSchemaBuilder();
		( new CoreTables() )->up( $schema );
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );
		$this->clean();

		$this->fake       = new FakeAdapter();
		$this->disclosure = new Disclosure( new StubAuditLog() );
		$this->user       = self::factory()->user->create();

		update_option(
			'aiw_ai_policy',
			array(
				'global' => array(
					'models' => array(
						array(
							'adapter'  => 'fake',
							'provider' => 'fake',
							'model'    => 'primary',
						),
						array(
							'adapter'  => 'fake',
							'provider' => 'fake',
							'model'    => 'fallback',
						),
					),
				),
			)
		);

		$price = array(
			'input'  => 1000000,
			'output' => 1000000,
			'date'   => '2026-12-01',
		);
		update_option(
			'aiw_ai_prices',
			array(
				'fake' => array(
					'fake' => array(
						'primary'  => $price,
						'fallback' => $price,
					),
				),
			)
		);
		update_option( BudgetConfigStore::OPTION, array( 'site_monthly_micros' => 1000000 ) );
	}

	/**
	 * Removes rows, options and the user.
	 */
	public function tear_down() {
		$this->clean();
		foreach ( array( 'aiw_ai_policy', 'aiw_ai_prices', BudgetConfigStore::OPTION ) as $option ) {
			delete_option( $option );
		}
		wp_delete_user( $this->user );

		parent::tear_down();
	}

	/**
	 * A paid request reserves, sends once, settles on reported usage and announces it.
	 */
	public function test_success_settles_reported_usage() {
		$this->fake->costed = true;
		$this->fake->will_return( 'hello', new TokenUsage( 10, 20 ) );

		$events = array();
		add_action(
			'aiw_ai_request_completed',
			static function ( $data ) use ( &$events ) {
				$events[] = $data;
			}
		);

		$result = $this->run_task();

		$this->assertSame( array( 'hello', 'primary', 30, CostSource::Reported, 1 ), array( $result->output, $result->model, $result->costMicros, $result->costSource, $result->attempts ) );
		$this->assertSame( array( array( 'settled', '30' ) ), $this->rows( 'state, cost_micros' ) );
		$this->assertSame( array( '30', '0' ), $this->site_counter() );
		$this->assertCount( 1, $events );
		$this->assertArrayNotHasKey( 'input', $events[0] );
	}

	/**
	 * The model the provider says it used is noted beside the requested one, never instead of it.
	 */
	public function test_a_different_reported_model_is_noted() {
		$this->fake->will_return( 'hello', new TokenUsage( 10, 20 ) );

		$this->run_task();

		$this->assertSame( array( array( 'primary', 'fake-model-reported' ) ), $this->rows( 'model, reported_model' ) );
	}

	/**
	 * Provider text is untrusted: it is cleaned and cut to the column, and a match is not noted.
	 *
	 * @dataProvider reported_models
	 *
	 * @param string|null $reported What the provider returns.
	 * @param string|null $stored   What is kept.
	 */
	public function test_reported_model_is_cleaned( ?string $reported, ?string $stored ) {
		$this->fake->will_report( $reported );

		$this->run_task();

		$this->assertSame( array( array( $stored ) ), $this->rows( 'reported_model' ) );
	}

	/**
	 * Reported names and what is kept of them.
	 *
	 * @return array<string, array{string|null, string|null}>
	 */
	public static function reported_models(): array {
		return array(
			'same as requested' => array( 'primary', null ),
			'none'              => array( null, null ),
			'markup'            => array( "<b>other</b>\n", 'other' ),
			'too long'          => array( str_repeat( 'a', 300 ), str_repeat( 'a', 191 ) ),
		);
	}

	/**
	 * One budget covers the request: each call gets what is left, and the lock deadline counts from
	 * the same number.
	 */
	public function test_each_call_gets_the_time_left() {
		$now                    = 100.0;
		$this->fake->costed     = true;
		$this->fake->on_execute = static function () use ( &$now ) {
			$now += 8;
		};
		$this->fake->will_fail( ErrorClass::RateLimited )->will_return( 'hello' );

		$this->pipeline(
			null,
			static function () use ( &$now ) {
				return $now;
			}
		)->run( new AiRequest( 'demo.write', $this->user, 'i', 't', 50 ) );

		$this->assertSame( array( 20, 12 ), $this->fake->timeouts );

		foreach ( $this->rows( 'sent_at, expires_at' ) as $index => list( $sent, $expires ) ) {
			$this->assertSame( $this->fake->timeouts[ $index ] + 60, strtotime( $expires ) - strtotime( $sent ) );
		}
	}

	/**
	 * A fallback that could not finish in time is not started.
	 */
	public function test_no_fallback_without_enough_time() {
		$now                    = 100.0;
		$this->fake->on_execute = static function () use ( &$now ) {
			$now += 16;
		};
		$this->fake->will_fail( ErrorClass::RateLimited );

		try {
			$this->pipeline(
				null,
				static function () use ( &$now ) {
					return $now;
				}
			)->run( new AiRequest( 'demo.write', $this->user, 'i', 't', 50 ) );
			$this->fail( 'Not refused.' );
		} catch ( GatewayError $error ) {
			$this->assertSame( GatewayErrorCode::Provider, $error->error );
		}

		$this->assertCount( 1, $this->rows( 'state' ) );
	}

	/**
	 * Time spent before the first call counts; with none left nothing is reserved or sent.
	 */
	public function test_nothing_is_reserved_when_the_time_is_gone() {
		$reads = 0;

		try {
			$this->pipeline(
				null,
				static function () use ( &$reads ) {
					return 0 === $reads++ ? 0.0 : 30.0;
				}
			)->run( new AiRequest( 'demo.write', $this->user, 'i', 't', 50 ) );
			$this->fail( 'Not refused.' );
		} catch ( GatewayError $error ) {
			$this->assertSame( GatewayErrorCode::Provider, $error->error );
		}

		$this->assertSame( array(), $this->rows( 'state' ) );
		$this->assertSame( array(), $this->fake->calls );
	}

	/**
	 * A reply without usage is charged the reservation, never zero.
	 */
	public function test_unknown_usage_is_charged_the_reservation() {
		$this->fake->costed = true;
		$this->fake->will_return( 'hello' );

		$result = $this->run_task();
		$row    = $this->rows( 'reserved_micros, cost_micros, cost_source' )[0];

		$this->assertGreaterThan( 0, $result->costMicros );
		$this->assertSame( $row[0], $row[1] );
		$this->assertSame( 'estimated', $row[2] );
	}

	/**
	 * A failing primary is followed by the fallback, each with its own settled row. A 429 is charged.
	 */
	public function test_fallback_after_a_rate_limit() {
		$this->fake->costed = true;
		$this->fake->will_fail( ErrorClass::RateLimited, false, 429 )->will_return( 'ok', new TokenUsage( 1, 1 ) );

		$result = $this->run_task();
		$rows   = $this->rows( 'attempt_no, model, state, reserved_micros, cost_micros' );

		$this->assertSame( array( 'fallback', 2 ), array( $result->model, $result->attempts ) );
		$this->assertSame( array( '1', 'primary', 'settled' ), array_slice( $rows[0], 0, 3 ) );
		$this->assertSame( $rows[0][3], $rows[0][4] );
		$this->assertSame( array( '2', 'fallback', 'settled' ), array_slice( $rows[1], 0, 3 ) );
	}

	/**
	 * A failure that was certainly not billed costs nothing.
	 */
	public function test_unbilled_failure_costs_nothing() {
		$this->fake->costed = true;
		$this->fake->will_fail( ErrorClass::SignIn )->will_fail( ErrorClass::Network );

		$error = $this->refused();

		$this->assertSame( array( GatewayErrorCode::Provider, 60 ), array( $error->error, $error->retryAfterSeconds ) );
		$this->assertSame( array( array( '0' ), array( '0' ) ), $this->rows( 'cost_micros' ) );
		$this->assertSame( array( '0', '0' ), $this->site_counter() );
	}

	/**
	 * A refusal of the content is never sent to another model.
	 */
	public function test_refused_content_does_not_fall_back() {
		$this->fake->will_fail( ErrorClass::ContentRefused, true );

		$error = $this->refused();

		$this->assertSame( array( GatewayErrorCode::Provider, null ), array( $error->error, $error->retryAfterSeconds ) );
		$this->assertCount( 1, $this->fake->calls );
	}

	/**
	 * Broken JSON is charged by its tokens and tried on the fallback.
	 */
	public function test_invalid_json_falls_back() {
		$this->fake->costed = true;
		$this->fake->will_return( 'not json', new TokenUsage( 2, 3 ) )->will_return( '{"a":1}', new TokenUsage( 1, 1 ) );

		$result = $this->run_task( new AiRequest( 'demo.data', $this->user, 'i', 't', 50, OutputKind::Json, array( 'type' => 'object' ) ) );

		$this->assertSame( '{"a":1}', $result->output );
		$this->assertSame(
			array( array( 'succeeded', 'bad_output', '5' ), array( 'succeeded', null, '2' ) ),
			$this->rows( 'outcome, error_class, cost_micros' )
		);
	}

	/**
	 * A cost above the reservation is returned with a warning and stops the next paid request.
	 */
	public function test_overage_locks_paid_requests() {
		$this->fake->costed = true;
		$this->fake->will_return( 'long', new TokenUsage( 500, 500 ) );

		$this->assertCount( 1, $this->run_task()->warnings );
		$this->assertSame( GatewayErrorCode::SpendingLock, $this->refused()->error );
		$this->assertCount( 1, $this->fake->calls );
	}

	/**
	 * The fake adapter needs no budget and takes no lock.
	 */
	public function test_free_adapter_needs_no_budget() {
		delete_option( BudgetConfigStore::OPTION );
		$this->fake->will_return( 'free' );

		$this->assertSame( 0, $this->run_task()->costMicros );
	}

	/**
	 * A paid request without a budget is refused before anything is sent.
	 */
	public function test_paid_adapter_needs_a_budget() {
		delete_option( BudgetConfigStore::OPTION );
		$this->fake->costed = true;

		$this->assertSame( GatewayErrorCode::BudgetRequired, $this->refused()->error );
		$this->assertSame( array(), $this->fake->calls );
		$this->assertSame( array(), $this->rows( 'id' ) );
	}

	/**
	 * A budget too small for the estimate sends nothing and does not try the fallback.
	 */
	public function test_budget_refusal_sends_nothing() {
		update_option( BudgetConfigStore::OPTION, array( 'site_monthly_micros' => 1 ) );
		$this->fake->costed = true;

		$this->assertSame( GatewayErrorCode::Budget, $this->refused()->error );
		$this->assertSame( array(), $this->fake->calls );
	}

	/**
	 * Without the warning accepted, nothing is reserved; with it, the request runs.
	 */
	public function test_warning_gate() {
		$this->fake->costed  = true;
		$this->fake->warning = new ProviderWarning( 'Read this.', '1' );

		$this->assertSame( GatewayErrorCode::DisclosureRequired, $this->refused()->error );
		$this->assertSame( array(), $this->rows( 'id' ) );

		$this->disclosure->acknowledge( $this->user, 'fake', 'fake', '1' );
		$this->fake->will_return( 'ok', new TokenUsage( 1, 1 ) );

		$this->assertSame( 'ok', $this->run_task()->output );
		$this->assertFalse( $this->disclosure->acknowledged( $this->user + 1, 'fake', 'fake', '1' ) );

		// A changed warning must be accepted again.
		$this->fake->warning = new ProviderWarning( 'Read this too.', '2' );
		$this->assertSame( GatewayErrorCode::DisclosureRequired, $this->refused()->error );
	}

	/**
	 * Each provider is accepted on its own; the old single AI Client acknowledgement still counts.
	 */
	public function test_acknowledgements_are_per_adapter_and_provider() {
		$this->disclosure->acknowledge( $this->user, 'ai-client', 'one', '1' );
		$this->assertTrue( $this->disclosure->acknowledged( $this->user, 'ai-client', 'one', '1' ) );
		$this->assertFalse( $this->disclosure->acknowledged( $this->user, 'ai-client', 'two', '1' ) );
		$this->assertFalse( $this->disclosure->acknowledged( $this->user, 'direct', 'one', '1' ) );

		update_user_option( $this->user, Disclosure::OPTION, 1 );
		$this->assertTrue( $this->disclosure->acknowledged( $this->user, 'ai-client', 'two', '1' ) );
		$this->assertFalse( $this->disclosure->acknowledged( $this->user, 'ai-client', 'two', '2' ) );
		$this->assertFalse( $this->disclosure->acknowledged( $this->user, 'direct', 'one', '1' ) );
	}

	/**
	 * Users without the capability, the system user and unknown tasks write nothing.
	 */
	public function test_refused_callers_and_tasks() {
		$other = new AiRequest( 'demo.write', 0, 'i', 't', 50 );
		$this->assertSame( GatewayErrorCode::Forbidden, $this->refused( $other )->error );

		$unknown = new AiRequest( 'demo.none', $this->user, 'i', 't', 50 );
		$this->assertSame( GatewayErrorCode::NoPolicy, $this->refused( $unknown )->error );

		$this->assertSame( array(), $this->rows( 'id' ) );
	}

	/**
	 * A repeated key never reaches the provider again.
	 */
	public function test_duplicate_key_is_refused() {
		$this->fake->will_return( 'once' );
		$request = new AiRequest( 'demo.write', $this->user, 'i', 't', 50, idempotencyKey: 'k1' );

		$this->run_task( $request );

		$this->assertSame( GatewayErrorCode::Duplicate, $this->refused( $request )->error );
		$this->assertCount( 1, $this->fake->calls );
	}

	/**
	 * Dying after reserving: nothing was sent, no lock is held and no cost is recorded as billed.
	 */
	public function test_crash_after_reserve() {
		$this->fake->costed = true;
		$this->fake->crash_at( CrashPoint::AfterReserve );

		$this->crash( fn () => $this->fake->reached( CrashPoint::AfterReserve ) );

		$this->assertSame( array(), $this->fake->calls );
		$this->assertSame( array( array( 'reserved', null, null ) ), $this->rows( 'state, sent_at, cost_micros' ) );
		$this->assertFalse( $this->ledger()->lock_status()->held );

		$this->fake->will_return( 'next', new TokenUsage( 1, 1 ) );
		$this->assertSame( 'next', $this->run_task()->output );
	}

	/**
	 * Dying once sent keeps the reservation and the lock: no other paid request starts.
	 */
	public function test_crash_after_sent_keeps_the_lock() {
		$this->fake->costed = true;
		$this->fake->will_return( 'lost' )->crash_at( CrashPoint::AfterReturn );

		$this->crash();

		$this->assertSame( array( array( 'sent' ) ), $this->rows( 'state' ) );
		$this->assertSame( GatewayErrorCode::Busy, $this->refused()->error );
		$this->assertCount( 1, $this->fake->calls );
	}

	/**
	 * A listener that throws changes nothing.
	 */
	public function test_listener_failure_is_ignored() {
		add_action(
			'aiw_ai_request_completed',
			static function () {
				throw new RuntimeException( 'listener' );
			}
		);
		$this->fake->will_return( 'ok' );

		$this->assertSame( 'ok', $this->run_task()->output );
	}

	/**
	 * Availability and estimate read the policy and price and write nothing.
	 */
	public function test_availability_and_estimate() {
		$this->assertTrue( $this->pipeline()->isAvailable( 'demo.write' ) );
		$this->assertFalse( $this->pipeline()->isAvailable( 'demo.none' ) );
		$this->assertGreaterThan( 0, $this->pipeline()->estimate( new AiRequest( 'demo.write', $this->user, 'i', 't', 50 ) )->costMicros );
		$this->assertSame( array(), $this->rows( 'id' ) );
	}

	/**
	 * Runs until the scripted crash.
	 *
	 * @param Closure|null $after_reserve Hook.
	 */
	private function crash( ?Closure $after_reserve = null ): void {
		try {
			$this->pipeline( $after_reserve )->run( new AiRequest( 'demo.write', $this->user, 'i', 't', 50 ) );
			$this->fail( 'Did not crash.' );
		} catch ( SimulatedCrash $crash ) {
			$this->assertSame( 'Scripted crash.', $crash->getMessage() );
		}
	}

	/**
	 * The ledger on the test's tables.
	 *
	 * @return BudgetLedger
	 */
	private function ledger(): BudgetLedger {
		return new BudgetLedger( new BudgetConfigStore(), new CostCalculator(), new LedgerTransaction(), new PeriodClock() );
	}

	/**
	 * A gateway with two demo tasks.
	 *
	 * @param Closure|null $after_reserve Interruption hook.
	 * @param Closure|null $monotonic     Clock in seconds.
	 * @return Pipeline
	 */
	private function pipeline( ?Closure $after_reserve = null, ?Closure $monotonic = null ): Pipeline {
		$tasks = new TaskList();
		$tasks->add( new TaskDefinition( 'demo.write', 'demo', array( 'text_generation' ), OutputKind::Text, 50, false ) );
		$tasks->add( new TaskDefinition( 'demo.data', 'demo', array( 'text_generation' ), OutputKind::Json, 50, false ) );

		$adapters = new AdapterList();
		$adapters->add( $this->fake );

		$logger = new class() implements Logger {
			/**
			 * Discards.
			 *
			 * @param string $level   Level.
			 * @param string $channel Channel.
			 * @param string $message Message.
			 * @param array  $context Context.
			 */
			public function log( string $level, string $channel, string $message, array $context = array() ): void {}
		};

		return new Pipeline(
			$tasks,
			$adapters,
			new StubPermissions( array( $this->user => array( 'aiw_use_ai' ) ) ),
			$this->ledger(),
			new CostCalculator(),
			new PeriodClock(),
			$this->disclosure,
			$logger,
			$after_reserve,
			$monotonic
		);
	}

	/**
	 * Runs a request, by default the text task.
	 *
	 * @param AiRequest|null $request Request.
	 * @return AiResult
	 */
	private function run_task( ?AiRequest $request = null ): AiResult {
		return $this->pipeline()->run( $request ?? new AiRequest( 'demo.write', $this->user, 'i', 't', 50 ) );
	}

	/**
	 * Expects a gateway error and returns it.
	 *
	 * @param AiRequest|null $request Request.
	 * @return GatewayError
	 */
	private function refused( ?AiRequest $request = null ): GatewayError {
		try {
			$this->run_task( $request );
		} catch ( GatewayError $error ) {
			return $error;
		}

		$this->fail( 'Not refused.' );
	}

	/**
	 * Ledger rows in order.
	 *
	 * @param string $columns Fixed column list from a test.
	 * @return array<int, array<int, string|null>>
	 */
	private function rows( string $columns ): array {
		global $wpdb;

		return $wpdb->get_results( "SELECT {$columns} FROM {$wpdb->prefix}aiw_ai_requests ORDER BY id", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Spent and reserved of the site.
	 *
	 * @return string[]
	 */
	private function site_counter(): array {
		global $wpdb;

		return $wpdb->get_row( "SELECT spent_micros, reserved_micros FROM {$wpdb->prefix}aiw_ai_counters WHERE scope_type = 'site'", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Empties the ledger and leaves the execution lock row free.
	 */
	private function clean(): void {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->prefix}aiw_ai_requests" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}aiw_ai_counters" );
		$wpdb->query( "INSERT INTO {$wpdb->prefix}aiw_ai_counters (scope_type, scope_id, period_key, holder_attempt_id, updated_at) VALUES ('lock', 0, '', 0, UTC_TIMESTAMP())" );
	}
}
