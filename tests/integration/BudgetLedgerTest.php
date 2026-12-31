<?php
/**
 * Integration tests for budget reservation, execution lock, overages and audited resolution (AIW-603).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\CostSource;
use Aiw\Contracts\Ai\ErrorClass;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Ai\TokenUsage;
use Aiw\Core\Audit\DatabaseAuditLog;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\LedgerReportedModel;
use Aiw\Core\Database\LedgerTables;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Contracts\Database\SchemaState;
use Aiw\Contracts\Database\SchemaStatus;
use Aiw\Gateway\Budget\AdmissionRecovery;
use Aiw\Gateway\Budget\Recovery;
use Aiw\Gateway\Budget\BudgetConfig;
use Aiw\Gateway\Budget\BudgetConfigStore;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\CostCalculator;
use Aiw\Gateway\Budget\ExecutionLease;
use Aiw\Gateway\Budget\LedgerTransaction;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\ReservationRequest;
use Aiw\Gateway\Budget\ResolutionKind;
use Aiw\Gateway\Budget\SettlementInput;
use Aiw\Gateway\Budget\SpendingLockResolver;
use Aiw\Tests\Fixtures\Budget\StubAuditLog;
use Aiw\Tests\Fixtures\Budget\StubPermissions;
use DateTimeZone;
use InvalidArgumentException;
use mysqli;
use RuntimeException;

require_once dirname( __DIR__ ) . '/fixtures/Budget/StubAuditLog.php';
require_once dirname( __DIR__ ) . '/fixtures/Budget/StubPermissions.php';

/**
 * BudgetLedger and SpendingLockResolver integration tests on real InnoDB tables.
 */
class BudgetLedgerTest extends RealTablesTestCase {

	/**
	 * Controlled Unix timestamp for deterministic clock tests.
	 *
	 * @var int
	 */
	private int $now = 0;

	/**
	 * Controlled timezone.
	 *
	 * @var string
	 */
	private string $tz = 'UTC';

	/**
	 * Ensures real InnoDB ledger and core tables exist and starts clean.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		$this->now = gmmktime( 12, 0, 0, 12, 15, 2026 );
		$this->tz  = 'UTC';

		$schema = new WpSchemaBuilder();
		( new CoreTables() )->up( $schema );
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_requests' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_counters' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_audit_log' ) );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (scope_type, scope_id, period_key, holder_attempt_id, updated_at) VALUES ('lock', 0, '', 0, %s)",
				$wpdb->prefix . 'aiw_ai_counters',
				gmdate( 'Y-m-d H:i:s', $this->now )
			)
		);

		delete_option( BudgetConfigStore::OPTION );
	}

	/**
	 * Cleans options and rows after each test.
	 */
	public function tear_down() {
		global $wpdb;

		delete_option( BudgetConfigStore::OPTION );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_requests' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_ai_counters' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_audit_log' ) );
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
	 * Missing or invalid budget refuses costed requests with aiw_budget_required, while fake requests succeed.
	 */
	public function test_missing_or_invalid_budget_refuses_costed_requests_but_allows_fake() {
		$ledger = $this->ledger();

		$invalid_options = array(
			null,
			array(),
			'unlimited',
			array( 'site_monthly_micros' => -10 ),
			array(
				'currency'            => 'EUR',
				'site_monthly_micros' => 10000,
			),
		);

		foreach ( $invalid_options as $raw ) {
			if ( null === $raw ) {
				delete_option( BudgetConfigStore::OPTION );
			} else {
				update_option( BudgetConfigStore::OPTION, $raw, false );
			}

			$error = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request() ) );
			$this->assertSame( GatewayErrorCode::BudgetRequired, $error->error );
		}

		// Fake adapter needs no budget and writes nothing to ai_counters.
		delete_option( BudgetConfigStore::OPTION );
		$reservation = $ledger->reserve( $this->reservation_request( costed: false, price: null ) );
		$lease       = $ledger->acquire_and_mark_sent( $reservation, 30 );
		$settled     = $ledger->settle( $lease, SettlementInput::succeeded( null, 12 ) );

		$this->assertTrue( $settled->applied );
		$this->assertSame( 0, $settled->cost_micros );
	}

	/**
	 * A saved zero budget is set (not BudgetRequired) and refuses every priced request and unknown-price request.
	 */
	public function test_zero_budget_refuses_priced_and_unknown_price_requests_with_budget_error() {
		$this->save_budget( 0, null, null, true );
		$ledger = $this->ledger();

		$priced_error = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request() ) );
		$this->assertSame( GatewayErrorCode::Budget, $priced_error->error );

		$unknown_error = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( price: null ) ) );
		$this->assertSame( GatewayErrorCode::Budget, $unknown_error->error );
	}

	/**
	 * Per-request maximum and unknown-price policy enforcement.
	 */
	public function test_per_request_maximum_and_unknown_price_rules() {
		$this->save_budget( 100000, 100000, 10, false );
		$ledger = $this->ledger();

		// Request estimates 1000 micros; per-request cap is 999 -> refused before touching counters.
		$ai_req  = new AiRequest( 'content.draft', 2, '', '', 1000 );
		$price   = new Price( 1000000, 1000000, '2026-12-01' );
		$model   = new ModelInfo( 'ai-client', 'provider', 'model-a', array( 'text_generation' ), $price );
		$cap_req = new ReservationRequest( 'cap-1', 1, 'core', $ai_req, $model, true, $price, 999 );

		$cap_err = $this->catch_gateway_error( fn() => $ledger->reserve( $cap_req ) );
		$this->assertSame( GatewayErrorCode::Budget, $cap_err->error );
		$this->assertSame( 0, $this->request_count() );

		// Unknown price blocked by default.
		$unk_err = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'unk-blocked', price: null ) ) );
		$this->assertSame( GatewayErrorCode::Budget, $unk_err->error );

		// Unknown price admitted when explicitly allowed and site budget > 0; still uses execution lock and settles as Unknown.
		$this->save_budget( 100000, 100000, 10, true );
		$res   = $ledger->reserve( $this->reservation_request( request_uuid: 'unk-allowed', price: null ) );
		$lease = $ledger->acquire_and_mark_sent( $res, 30 );
		$this->assertTrue( $ledger->lock_status()->held );
		$settled = $ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 100, 100 ), 15 ) );

		$this->assertTrue( $settled->applied );
		$this->assertNull( $settled->cost_micros );
		$this->assertSame( CostSource::Unknown, $settled->cost_source );
		$this->assertFalse( $ledger->lock_status()->held );
	}

	/**
	 * Rollback: when user daily budget or rate limit fails after site update, neither counter changes.
	 */
	public function test_rollback_leaves_all_counters_unchanged_on_user_or_rate_refusal() {
		// Each request costs 1000 micros (1000 tokens * $1/1M).
		$this->save_budget( 10000, 500, 5 );
		$ledger = $this->ledger();

		$error = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( user_id: 7 ) ) );
		$this->assertSame( GatewayErrorCode::Budget, $error->error );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );
		$this->assertSame( 0, $this->counter_value( 'user', 7, '2026-12-15', 'reserved_micros' ) );
		$this->assertSame( 0, $this->request_count() );

		// Now user daily fits, but rate limit is 0 -> both site and user must roll back.
		$this->save_budget( 10000, 5000, 0 );
		$rate_error = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( user_id: 7 ) ) );
		$this->assertSame( GatewayErrorCode::Rate, $rate_error->error );
		$this->assertGreaterThanOrEqual( 1, (int) $rate_error->retryAfterSeconds ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );
		$this->assertSame( 0, $this->counter_value( 'user', 7, '2026-12-15', 'reserved_micros' ) );
		$this->assertSame( 0, $this->request_count() );
	}

	/**
	 * Rate limit rises once on attempt 1, ignores fallback attempt 2, and resets next minute.
	 */
	public function test_rate_limit_applies_only_to_first_attempt_and_resets_next_minute() {
		$this->save_budget( 100000, 100000, 1 );
		$ledger = $this->ledger();

		$first = $ledger->reserve( $this->reservation_request( request_uuid: 'req-1', attempt_no: 1, user_id: 4 ) );
		$this->assertTrue( $ledger->release( $first ) );

		// Second new request in same minute is rate-limited.
		$error = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'req-2', attempt_no: 1, user_id: 4 ) ) );
		$this->assertSame( GatewayErrorCode::Rate, $error->error );

		// Fallback attempt 2 of the first request does not consume another rate slot.
		$fallback = $ledger->reserve( $this->reservation_request( request_uuid: 'req-1', attempt_no: 2, user_id: 4 ) );
		$this->assertTrue( $ledger->release( $fallback ) );

		// Advancing 60 seconds opens the next minute bucket.
		$this->now += 60;
		$next       = $ledger->reserve( $this->reservation_request( request_uuid: 'req-3', attempt_no: 1, user_id: 4 ) );
		$this->assertGreaterThan( 0, $next->attempt_id );
	}

	/**
	 * System requests (user_id = 0) count against the site budget only and bypass user daily/rate limits.
	 */
	public function test_system_requests_count_against_site_budget_only() {
		$this->save_budget( 5000, 0, 0 );
		$ledger = $this->ledger();

		$res = $ledger->reserve( $this->reservation_request( user_id: 0 ) );
		$this->assertSame( 1000, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );

		$lease   = $ledger->acquire_and_mark_sent( $res, 30 );
		$settled = $ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 100, 200 ), 45 ) );
		$this->assertTrue( $settled->applied );
		$this->assertSame( 300, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );
	}

	/**
	 * Duplicate idempotency key returns aiw_duplicate with first uuid and state, without changing counters.
	 */
	public function test_idempotency_key_refuses_duplicate_without_changing_counters() {
		$this->save_budget( 10000, 10000, 10 );
		$ledger = $this->ledger();

		$first = $ledger->reserve(
			$this->reservation_request(
				request_uuid: 'uuid-first',
				attempt_no: 1,
				user_id: 5,
				idempotency_key: 'idem-abc'
			)
		);

		$dup = $this->catch_gateway_error(
			fn() => $ledger->reserve(
				$this->reservation_request(
					request_uuid: 'uuid-second',
					attempt_no: 1,
					user_id: 5,
					idempotency_key: 'idem-abc'
				)
			)
		);
		$this->assertSame( GatewayErrorCode::Duplicate, $dup->error );
		$this->assertStringContainsString( 'uuid-first', $dup->getMessage() );
		$this->assertStringContainsString( 'reserved', $dup->getMessage() );
		$this->assertSame( 1000, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );

		// Same key for a different user is allowed.
		$other_user = $ledger->reserve(
			$this->reservation_request(
				request_uuid: 'uuid-other-user',
				attempt_no: 1,
				user_id: 6,
				idempotency_key: 'idem-abc'
			)
		);
		$this->assertGreaterThan( $first->attempt_id, $other_user->attempt_id );

		// Fallback attempt 2 with same user & key is allowed.
		$attempt2 = $ledger->reserve(
			$this->reservation_request(
				request_uuid: 'uuid-first',
				attempt_no: 2,
				user_id: 5,
				idempotency_key: 'idem-abc'
			)
		);
		$this->assertGreaterThan( $other_user->attempt_id, $attempt2->attempt_id );
	}

	/**
	 * A request refused before sending frees its key; once sent, the key is spent for good.
	 */
	public function test_a_key_refused_before_sending_can_be_used_again() {
		$this->save_budget( 100000, 100000, 10 );
		$ledger  = $this->ledger();
		$retry   = fn( string $uuid ) => $ledger->reserve( $this->reservation_request( request_uuid: $uuid, user_id: 5, idempotency_key: 'job-1' ) );
		$refused = $retry( 'first' );
		$holder  = $ledger->acquire_and_mark_sent( $ledger->reserve( $this->reservation_request( request_uuid: 'holder', user_id: 6 ) ), 30 );

		$this->assertSame( GatewayErrorCode::Busy, $this->catch_gateway_error( fn() => $ledger->acquire_and_mark_sent( $refused, 30 ) )->error );
		$ledger->settle( $holder, SettlementInput::succeeded( new TokenUsage( 1, 1 ) ) );

		$second = $retry( 'second' );
		$this->assertNull( $this->request_row( $refused->attempt_id )->idempotency_key );
		$this->assertSame( GatewayErrorCode::Duplicate, $this->catch_gateway_error( fn() => $retry( 'third' ) )->error );

		$lease = $ledger->acquire_and_mark_sent( $second, 30 );
		// While it is in flight the lock answers first.
		$this->assertSame( GatewayErrorCode::Busy, $this->catch_gateway_error( fn() => $retry( 'fourth' ) )->error );
		$ledger->settle( $lease, SettlementInput::failed( ErrorClass::Timeout, true ) );
		$this->assertSame( GatewayErrorCode::Duplicate, $this->catch_gateway_error( fn() => $retry( 'fifth' ) )->error );
	}

	/**
	 * A failed reply that reports its tokens is never charged below the reservation, and an overage locks.
	 */
	public function test_a_failed_reply_with_reported_usage_records_an_overage() {
		$this->save_budget( 100000, 100000, 10 );
		$ledger = $this->ledger();
		$send   = fn( string $uuid ) => $ledger->acquire_and_mark_sent( $ledger->reserve( $this->reservation_request( request_uuid: $uuid, user_id: 2 ) ), 30 );

		$under = $ledger->settle( $send( 'under' ), SettlementInput::failed( ErrorClass::ContentRefused, true, usage: new TokenUsage( 1, 1 ) ) );
		$this->assertSame( array( 1000, false ), array( $under->cost_micros, $under->blocking ) );

		$over = $ledger->settle( $send( 'over' ), SettlementInput::failed( ErrorClass::ContentRefused, true, usage: new TokenUsage( 500, 1000 ) ) );
		$this->assertSame( array( 1500, true ), array( $over->cost_micros, $over->blocking ) );
		$this->assertSame( 2500, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( GatewayErrorCode::SpendingLock, $this->catch_gateway_error( fn() => $send( 'next' ) )->error );
	}

	/**
	 * Lock-before-send commits state=sent, deadline=timeout+60s, and holder before send; double settle is a no-op.
	 */
	public function test_lock_before_send_and_double_settlement_idempotency() {
		$this->save_budget( 10000, 10000, 10 );
		$ledger = $this->ledger();

		$res   = $ledger->reserve( $this->reservation_request( user_id: 3 ) );
		$lease = $ledger->acquire_and_mark_sent( $res, 30 );

		// Verify committed lock state before provider call.
		$status = $ledger->lock_status();
		$this->assertTrue( $status->exists );
		$this->assertTrue( $status->held );
		$this->assertSame( $res->attempt_id, $status->holder_attempt_id );

		$row = $this->request_row( $res->attempt_id );
		$this->assertSame( 'sent', $row->state );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $this->now + 90 ), $row->expires_at );

		// Settle with reported usage (100 in + 300 out @ $1/1M = 400 micros).
		$first = $ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 100, 300, 50 ), 120 ) );
		$this->assertTrue( $first->applied );
		$this->assertSame( 400, $first->cost_micros );
		$this->assertSame( CostSource::Reported, $first->cost_source );
		$this->assertFalse( $first->blocking );
		$this->assertFalse( $ledger->lock_status()->held );

		// Second settle call changes nothing.
		$second = $ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 999, 999 ), 120 ) );
		$this->assertFalse( $second->applied );
		$this->assertSame( 400, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 400, $this->counter_value( 'user', 3, '2026-12-15', 'spent_micros' ) );
	}

	/**
	 * Unknown usage (null or all-zero) settles at reserved_micros with source estimated.
	 */
	public function test_unknown_usage_settles_at_reserved_with_estimated_source() {
		$this->save_budget( 10000, 10000, 10 );
		$ledger = $this->ledger();

		$res1   = $ledger->reserve( $this->reservation_request( request_uuid: 'u-null', user_id: 2 ) );
		$lease1 = $ledger->acquire_and_mark_sent( $res1, 30 );
		$s1     = $ledger->settle( $lease1, SettlementInput::succeeded( null, 20 ) );

		$this->assertTrue( $s1->applied );
		$this->assertSame( 1000, $s1->cost_micros );
		$this->assertSame( CostSource::Estimated, $s1->cost_source );
		$this->assertFalse( $s1->blocking );

		$res2   = $ledger->reserve( $this->reservation_request( request_uuid: 'u-zero', user_id: 2 ) );
		$lease2 = $ledger->acquire_and_mark_sent( $res2, 30 );
		$s2     = $ledger->settle( $lease2, SettlementInput::succeeded( new TokenUsage( 0, 0, 0 ), 25 ) );

		$this->assertTrue( $s2->applied );
		$this->assertSame( 1000, $s2->cost_micros );
		$this->assertSame( CostSource::Estimated, $s2->cost_source );
		$this->assertSame( 2000, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
	}

	/**
	 * Recorded may-be-billed errors settle at reserved without blocking; non-billed errors settle at zero.
	 */
	public function test_may_be_billed_and_non_billed_failures() {
		$this->save_budget( 10000, 10000, 10 );
		$ledger = $this->ledger();

		// 429 rate limited (may have been billed) -> settles at reserved, releases lock, does not block.
		$res1   = $ledger->reserve( $this->reservation_request( request_uuid: 'u-429', user_id: 2 ) );
		$lease1 = $ledger->acquire_and_mark_sent( $res1, 30 );
		$s1     = $ledger->settle( $lease1, SettlementInput::failed( ErrorClass::RateLimited, true, 50 ) );

		$this->assertTrue( $s1->applied );
		$this->assertSame( 1000, $s1->cost_micros );
		$this->assertFalse( $s1->blocking );
		$this->assertFalse( $ledger->lock_status()->held );

		// 401 sign-in (certainly not billed) -> settles at 0, releases lock, does not block.
		$res2   = $ledger->reserve( $this->reservation_request( request_uuid: 'u-401', user_id: 2 ) );
		$lease2 = $ledger->acquire_and_mark_sent( $res2, 30 );
		$s2     = $ledger->settle( $lease2, SettlementInput::failed( ErrorClass::SignIn, false, 10 ) );

		$this->assertTrue( $s2->applied );
		$this->assertSame( 0, $s2->cost_micros );
		$this->assertFalse( $s2->blocking );
		$this->assertSame( 1000, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );
	}

	/**
	 * F2: Settling or releasing with another attempt's id or token leaves both lock and attempt unchanged.
	 */
	public function test_f2_mismatched_attempt_id_or_token_leaves_lock_and_attempt_unchanged() {
		$this->save_budget( 10000, 10000, 10 );
		$ledger = $this->ledger();

		$res_a = $ledger->reserve( $this->reservation_request( request_uuid: 'u-a', user_id: 2 ) );
		$res_b = $ledger->reserve( $this->reservation_request( request_uuid: 'u-b', user_id: 2 ) );
		$lease = $ledger->acquire_and_mark_sent( $res_a, 30 );

		$wrong_token = new ExecutionLease( $res_a, str_repeat( '0', 64 ), $lease->sent_at, $lease->expires_at, $lease->send_by_timestamp, $lease->connection_id );
		$wrong_id    = new ExecutionLease( $res_b, $lease->token, $lease->sent_at, $lease->expires_at, $lease->send_by_timestamp, $lease->connection_id );

		$this->assertFalse( $ledger->settle( $wrong_token, SettlementInput::succeeded( new TokenUsage( 10, 10 ) ) )->applied );
		$this->assertFalse( $ledger->settle( $wrong_id, SettlementInput::succeeded( new TokenUsage( 10, 10 ) ) )->applied );
		$this->assertFalse( $ledger->release_unsent_lease( $wrong_token ) );
		$this->assertFalse( $ledger->release_unsent_lease( $wrong_id ) );

		// Lock and attempt A are completely intact.
		$this->assertSame( $res_a->attempt_id, $ledger->lock_status()->holder_attempt_id );
		$this->assertSame( 'sent', $this->request_row( $res_a->attempt_id )->state );
		$this->assertSame( 'reserved', $this->request_row( $res_b->attempt_id )->state );
	}

	/**
	 * F3: Missing lock row, unreadable lock row, or failed verification read refuses and never sends.
	 */
	public function test_f3_missing_unreadable_or_unverified_lock_row_refuses_without_sending() {
		global $wpdb;

		$this->save_budget( 10000, 10000, 10 );
		$ledger = $this->ledger();

		// Case 1: Lock row missing before reserve.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE scope_type = 'lock'", $wpdb->prefix . 'aiw_ai_counters' ) );
		$err = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f3-1' ) ) );
		$this->assertSame( GatewayErrorCode::SpendingLock, $err->error );
		$this->assertSame( 0, $this->request_count() );

		// Restore lock row, reserve, then delete lock row before acquire -> refuses & releases reservation.
		$this->restore_free_lock();
		$res = $ledger->reserve( $this->reservation_request( request_uuid: 'f3-2' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE scope_type = 'lock'", $wpdb->prefix . 'aiw_ai_counters' ) );

		$err2 = $this->catch_gateway_error( fn() => $ledger->acquire_and_mark_sent( $res, 30 ) );
		$this->assertSame( GatewayErrorCode::SpendingLock, $err2->error );
		$this->assertSame( 'released', $this->request_row( $res->attempt_id )->state );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );

		// Case 2: Post-commit verification read fails -> releases unsent lease at zero cost & refuses.
		$this->restore_free_lock();
		$res3       = $ledger->reserve( $this->reservation_request( request_uuid: 'f3-3' ) );
		$break_read = static function ( $query ) {
			if ( str_contains( $query, '@aiw_lease_conn AS guard' ) ) {
				return 'SELECT broken FROM';
			}
			return $query;
		};
		add_filter( 'query', $break_read );
		try {
			$err3 = $this->catch_gateway_error( fn() => $ledger->acquire_and_mark_sent( $res3, 30 ) );
		} finally {
			remove_filter( 'query', $break_read );
		}
		$this->assertSame( GatewayErrorCode::SpendingLock, $err3->error );
		$this->assertSame( 'released', $this->request_row( $res3->attempt_id )->state );
		$this->assertFalse( $ledger->lock_status()->held );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );

		// Case 3: Send-by window (10s) already passed before verification completes -> releases unsent lease & refuses.
		$res4        = $ledger->reserve( $this->reservation_request( request_uuid: 'f3-4' ) );
		$slow_commit = function ( $query ) {
			if ( str_contains( $query, '@aiw_lease_conn AS guard' ) ) {
				$this->now += 11;
			}
			return $query;
		};
		add_filter( 'query', $slow_commit );
		try {
			$err4 = $this->catch_gateway_error( fn() => $ledger->acquire_and_mark_sent( $res4, 30 ) );
		} finally {
			remove_filter( 'query', $slow_commit );
		}
		$this->assertSame( GatewayErrorCode::Busy, $err4->error );
		$this->assertSame( 'released', $this->request_row( $res4->attempt_id )->state );
		$this->assertFalse( $ledger->lock_status()->held );
	}

	/**
	 * Overage records the full cost (never capped), locks all costed requests even with remaining budget, and fires events.
	 */
	public function test_overage_records_full_cost_and_engages_spending_lock() {
		$this->save_budget( 100000, 100000, 10 );
		$ledger = $this->ledger();

		$locked_events = array();
		$listener      = static function ( $payload ) use ( &$locked_events ) {
			$locked_events[] = $payload;
		};
		add_action( 'aiw_budget_locked', $listener );

		try {
			// Reserved = 1000 micros; actual usage = 1001 micros (exceeds by 1 micro-dollar!).
			$res   = $ledger->reserve( $this->reservation_request( request_uuid: 'over-1', user_id: 2 ) );
			$lease = $ledger->acquire_and_mark_sent( $res, 30 );
			$set   = $ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 500, 501 ), 80 ) );
		} finally {
			remove_action( 'aiw_budget_locked', $listener );
		}

		$this->assertTrue( $set->applied );
		$this->assertSame( 1001, $set->cost_micros );
		$this->assertTrue( $set->blocking );
		$this->assertSame( BudgetLedger::BLOCK_OVER_RESERVATION, $set->block_reason );
		$this->assertFalse( $ledger->lock_status()->held );
		$this->assertSame( 1, $ledger->lock_status()->blocking_count );
		$this->assertSame( 1001, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );
		$this->assertSame( 1001, $this->counter_value( 'user', 2, '2026-12-15', 'spent_micros' ) );
		$this->assertCount( 1, $locked_events );

		// Remaining budget is 98,999 micros, yet all costed requests are refused.
		$err = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'after-over', user_id: 2 ) ) );
		$this->assertSame( GatewayErrorCode::SpendingLock, $err->error );
	}

	/**
	 * Failed settlement retries, tries one fallback blocking write, and keeps the execution lock held even if fallback fails.
	 */
	public function test_failed_settlement_keeps_lock_held_and_refuses_further_costed_requests() {
		$this->save_budget( 100000, 100000, 10 );
		$ledger = $this->ledger();

		$res   = $ledger->reserve( $this->reservation_request( request_uuid: 'fail-settle', user_id: 2 ) );
		$lease = $ledger->acquire_and_mark_sent( $res, 30 );

		// Break the guarded settlement UPDATE, allowing the small fallback UPDATE to succeed.
		$break_settle = static function ( $query ) {
			if ( str_contains( $query, "SET state = 'settled'" ) ) {
				return 'UPDATE broken SET x = 1';
			}
			return $query;
		};
		add_filter( 'query', $break_settle );
		try {
			$result = $ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 100, 100 ), 40 ) );
		} finally {
			remove_filter( 'query', $break_settle );
		}

		$this->assertFalse( $result->applied );
		$this->assertTrue( $result->settlement_failed );
		$this->assertTrue( $result->blocking );
		$this->assertNotNull( $result->warning );
		$this->assertTrue( $ledger->lock_status()->held );
		$this->assertSame( $res->attempt_id, $ledger->lock_status()->holder_attempt_id );
		$this->assertSame( 1, (int) $this->request_row( $res->attempt_id )->blocking );
		$this->assertSame( BudgetLedger::BLOCK_UNRECORDED_OUTCOME, $this->request_row( $res->attempt_id )->block_reason );

		// Every subsequent costed request is refused.
		$err = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'after-fail' ) ) );
		$this->assertSame( GatewayErrorCode::SpendingLock, $err->error );
	}

	/**
	 * When both settlement and the fallback blocking write fail, the execution lock stays held and refuses all costed requests.
	 */
	public function test_both_settlement_and_fallback_block_write_failing_still_holds_execution_lock() {
		$this->save_budget( 100000, 100000, 10 );
		$ledger = $this->ledger();

		$res   = $ledger->reserve( $this->reservation_request( request_uuid: 'fail-both', user_id: 2 ) );
		$lease = $ledger->acquire_and_mark_sent( $res, 30 );

		$break_all = static function ( $query ) {
			if ( str_contains( $query, "SET state = 'settled'" ) || str_contains( $query, 'SET blocking = 1' ) ) {
				return 'UPDATE broken SET x = 1';
			}
			return $query;
		};
		add_filter( 'query', $break_all );
		try {
			$result = $ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 100, 100 ), 40 ) );
		} finally {
			remove_filter( 'query', $break_all );
		}

		$this->assertFalse( $result->applied );
		$this->assertTrue( $result->settlement_failed );
		$this->assertTrue( $ledger->lock_status()->held );
		$this->assertSame( $res->attempt_id, $ledger->lock_status()->holder_attempt_id );

		// Even with blocking = 0, the held execution lock refuses every subsequent costed request.
		$err = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'after-both-fail', user_id: 9 ) ) );
		$this->assertSame( GatewayErrorCode::Busy, $err->error );
	}

	/**
	 * F6: the database is unavailable for the whole settlement and comes back; nothing further is admitted.
	 */
	public function test_f6_database_down_during_settlement_stays_closed_until_recovered() {
		$this->save_budget( 100000, 100000, 10 );
		$ledger = $this->ledger();
		$res    = $ledger->reserve( $this->reservation_request( request_uuid: 'f6', user_id: 2 ) );
		$lease  = $ledger->acquire_and_mark_sent( $res, 30 );

		$down = static fn(): string => 'SELECT * FROM aiw_database_is_down';
		add_filter( 'query', $down );

		try {
			$result = $ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 100, 100 ), 40 ) );
		} finally {
			remove_filter( 'query', $down );
		}

		$this->assertFalse( $result->applied );
		$this->assertTrue( $result->settlement_failed );
		$this->assertTrue( $ledger->lock_status()->held );
		$this->assertSame( 'sent', $this->request_row( $res->attempt_id )->state );

		$err = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f6-next', user_id: 9 ) ) );
		$this->assertSame( GatewayErrorCode::Busy, $err->error );

		$this->now += 3600;
		( new Recovery( new LedgerTransaction(), $this->clock() ) )->run();

		$row = $this->request_row( $res->attempt_id );
		$this->assertSame( array( 'unresolved', '1' ), array( $row->state, (string) $row->blocking ) );
		$this->assertSame( $row->reserved_micros, $row->cost_micros );
		$this->assertFalse( $ledger->lock_status()->held );
		$err = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f6-later', user_id: 9 ) ) );
		$this->assertSame( GatewayErrorCode::SpendingLock, $err->error );
	}

	/**
	 * F11: a recorded 429, timeout or 5xx is charged and frees the lock without blocking, and the next attempt sends.
	 *
	 * @dataProvider may_have_been_billed
	 * @param ErrorClass $error Failure.
	 */
	public function test_f11_recorded_uncertain_failure_frees_the_lock_and_allows_the_next_attempt( ErrorClass $error ) {
		$this->save_budget( 100000, 100000, 10 );
		$ledger = $this->ledger();
		$res    = $ledger->reserve( $this->reservation_request( request_uuid: 'f11', user_id: 2 ) );
		$done   = $ledger->settle( $ledger->acquire_and_mark_sent( $res, 30 ), SettlementInput::failed( $error, true, 10 ) );

		$this->assertTrue( $done->applied );
		$this->assertSame( 1000, $done->cost_micros );
		$this->assertFalse( $done->blocking );
		$this->assertFalse( $ledger->lock_status()->held );

		$next = $ledger->reserve( $this->reservation_request( request_uuid: 'f11', attempt_no: 2, user_id: 2 ) );
		$ledger->acquire_and_mark_sent( $next, 30 );

		$this->assertSame( $next->attempt_id, $ledger->lock_status()->holder_attempt_id );
		$this->assertSame( 1000, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 1000, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );
	}

	/**
	 * The failures that may still be billed.
	 *
	 * @return array<string, array{ErrorClass}>
	 */
	public function may_have_been_billed(): array {
		return array(
			'429'     => array( ErrorClass::RateLimited ),
			'timeout' => array( ErrorClass::Timeout ),
			'5xx'     => array( ErrorClass::ProviderDown ),
		);
	}

	/**
	 * F9: an unusable uploads directory changes nothing; neither lock is a file.
	 */
	public function test_f9_locks_do_not_depend_on_the_uploads_directory() {
		$this->save_budget( 100000, 100000, 10 );
		$ledger  = $this->ledger();
		$missing = static function ( array $dirs ): array {
			$dirs['basedir'] = '/proc/aiw-no-uploads';
			$dirs['path']    = '/proc/aiw-no-uploads';
			$dirs['error']   = 'Uploads are unavailable.';
			return $dirs;
		};
		add_filter( 'upload_dir', $missing );

		try {
			$res   = $ledger->reserve( $this->reservation_request( request_uuid: 'f9', user_id: 2 ) );
			$lease = $ledger->acquire_and_mark_sent( $res, 30 );

			$busy = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f9-b', user_id: 9 ) ) );
			$this->assertSame( GatewayErrorCode::Busy, $busy->error );

			// Over the reservation: the spending lock engages too.
			$this->assertTrue( $ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 1000, 500 ) ) )->blocking );

			$locked = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f9-c', user_id: 9 ) ) );
			$this->assertSame( GatewayErrorCode::SpendingLock, $locked->error );
		} finally {
			remove_filter( 'upload_dir', $missing );
		}
	}

	/**
	 * F10: Other user, fallback, retry, system job, raised budget and new month are all refused while locked.
	 */
	public function test_f10_all_costed_paths_raised_limit_and_new_month_refused_while_locked() {
		$this->save_budget( 10000, 10000, 10 );
		$ledger = $this->ledger();

		// Trigger spending lock via overage.
		$res   = $ledger->reserve( $this->reservation_request( request_uuid: 'f10-origin', user_id: 2 ) );
		$lease = $ledger->acquire_and_mark_sent( $res, 30 );
		$ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 1000, 500 ) ) );

		// Another user.
		$this->assertSame( GatewayErrorCode::SpendingLock, $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f10-u2', user_id: 99 ) ) )->error );
		// Fallback / retry (attempt 2).
		$this->assertSame( GatewayErrorCode::SpendingLock, $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f10-origin', attempt_no: 2, user_id: 2 ) ) )->error );
		// System job (user 0).
		$this->assertSame( GatewayErrorCode::SpendingLock, $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f10-sys', user_id: 0 ) ) )->error );
		// Raised monthly limit.
		$this->save_budget( 999999999, 999999999, 100 );
		$this->assertSame( GatewayErrorCode::SpendingLock, $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f10-raised', user_id: 2 ) ) )->error );
		// New month rollover (Jan 2027).
		$this->now = gmmktime( 0, 5, 0, 1, 1, 2027 );
		$this->assertSame( GatewayErrorCode::SpendingLock, $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'f10-jan', user_id: 2 ) ) )->error );
	}

	/**
	 * F12: Fake requests work while execution lock is held and while spending lock is active, touching nothing in counters.
	 */
	public function test_f12_fake_requests_work_while_locked_and_touch_no_counters() {
		$this->save_budget( 10000, 10000, 10 );
		$ledger = $this->ledger();

		// Hold execution lock with a costed request.
		$real_res   = $ledger->reserve( $this->reservation_request( request_uuid: 'real-held', user_id: 2 ) );
		$real_lease = $ledger->acquire_and_mark_sent( $real_res, 30 );

		// Fake request succeeds while lock is held.
		$fake1 = $ledger->reserve( $this->reservation_request( request_uuid: 'fake-1', user_id: 2, costed: false, price: null ) );
		$fl1   = $ledger->acquire_and_mark_sent( $fake1, 30 );
		$this->assertTrue( $ledger->settle( $fl1, SettlementInput::succeeded( null ) )->applied );
		$this->assertSame( $real_res->attempt_id, $ledger->lock_status()->holder_attempt_id );

		// Trigger spending lock via overage.
		$ledger->settle( $real_lease, SettlementInput::succeeded( new TokenUsage( 2000, 2000 ) ) );
		$this->assertSame( 1, $ledger->lock_status()->blocking_count );

		// Fake request succeeds while spending lock is active.
		$fake2 = $ledger->reserve( $this->reservation_request( request_uuid: 'fake-2', user_id: 2, costed: false, price: null ) );
		$fl2   = $ledger->acquire_and_mark_sent( $fake2, 30 );
		$this->assertTrue( $ledger->settle( $fl2, SettlementInput::succeeded( null ) )->applied );
		$this->assertSame( 4000, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
	}

	/**
	 * Month rollover: an attempt reserved in Dec and settled in Jan updates Dec; Jan starts fresh.
	 */
	public function test_month_rollover_settles_to_reserved_period_and_opens_fresh_month() {
		$this->now = gmmktime( 23, 59, 55, 12, 31, 2026 );
		$this->save_budget( 1000, 1000, 10 );
		$ledger = $this->ledger();

		$dec_res   = $ledger->reserve( $this->reservation_request( request_uuid: 'dec-last', user_id: 2 ) );
		$dec_lease = $ledger->acquire_and_mark_sent( $dec_res, 30 );

		// Advance clock across midnight into January 2027 before settlement.
		$this->now = gmmktime( 0, 0, 5, 1, 1, 2027 );
		$settled   = $ledger->settle( $dec_lease, SettlementInput::succeeded( new TokenUsage( 500, 500 ) ) );
		$this->assertTrue( $settled->applied );

		$this->assertSame( 1000, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );

		// January 2027 has a fresh 1000-micro budget.
		$jan_res = $ledger->reserve( $this->reservation_request( request_uuid: 'jan-first', user_id: 2 ) );
		$this->assertSame( '2027-01', $jan_res->site_period );
		$this->assertSame( 1000, $this->counter_value( 'site', 0, '2027-01', 'reserved_micros' ) );
	}

	/**
	 * F13: With two blocking attempts, resolving one keeps the site locked; resolving the last reopens it.
	 */
	public function test_f13_two_blocking_attempts_require_resolving_both_to_reopen() {
		global $wpdb;

		$this->save_budget( 100000, 100000, 10 );
		$ledger   = $this->ledger();
		$audit    = new StubAuditLog( new DatabaseAuditLog( new SecretRedactor() ) );
		$resolver = $this->resolver( array( 1 => array( 'aiw_manage_ai' ) ), $audit );

		// Create first blocking overage attempt.
		$res1   = $ledger->reserve( $this->reservation_request( request_uuid: 'b1', user_id: 2 ) );
		$lease1 = $ledger->acquire_and_mark_sent( $res1, 30 );
		$ledger->settle( $lease1, SettlementInput::succeeded( new TokenUsage( 1000, 500 ) ) );

		// Insert a second blocking unresolved attempt (as recovery would).
		$wpdb->insert(
			$wpdb->prefix . 'aiw_ai_requests',
			array(
				'request_uuid'    => 'b2',
				'attempt_no'      => 1,
				'user_id'         => 2,
				'module'          => 'core',
				'task'            => 'content.draft',
				'adapter'         => 'ai-client',
				'provider'        => 'test',
				'model'           => 'm1',
				'state'           => 'unresolved',
				'reserved_micros' => 1000,
				'cost_micros'     => 1000,
				'cost_source'     => 'provisional',
				'site_period'     => '2026-12',
				'user_period'     => '2026-12-15',
				'created_at'      => gmdate( 'Y-m-d H:i:s', $this->now - 600 ),
				'sent_at'         => gmdate( 'Y-m-d H:i:s', $this->now - 600 ),
				'expires_at'      => gmdate( 'Y-m-d H:i:s', $this->now - 400 ),
				'costed'          => 1,
				'blocking'        => 1,
				'block_reason'    => 'unrecorded_outcome',
			)
		);
		$second_id = (int) $wpdb->insert_id;

		$unlocked_events = array();
		$listener        = static function ( $payload ) use ( &$unlocked_events ) {
			$unlocked_events[] = $payload;
		};
		add_action( 'aiw_budget_unlocked', $listener );

		try {
			$r1 = $resolver->resolve( $res1->attempt_id, 1, ResolutionKind::Override, 'Accepted provider invoice.' );
			$this->assertSame( 1, $r1->remaining_blocking );
			$this->assertFalse( $r1->unlocked );
			$this->assertCount( 0, $unlocked_events );

			// Still refused!
			$this->assertSame( GatewayErrorCode::SpendingLock, $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'still-locked' ) ) )->error );

			// Resolve the second (last) blocking attempt -> reopens.
			$r2 = $resolver->resolve( $second_id, 1, ResolutionKind::Reconciled, 'Verified on provider billing dashboard.', 1200 );
			$this->assertSame( 0, $r2->remaining_blocking );
			$this->assertTrue( $r2->unlocked );
			$this->assertCount( 1, $unlocked_events );
		} finally {
			remove_action( 'aiw_budget_unlocked', $listener );
		}

		// Costed requests now resume.
		$after = $ledger->reserve( $this->reservation_request( request_uuid: 'reopened' ) );
		$this->assertGreaterThan( 0, $after->attempt_id );
	}

	/**
	 * F14: Resolution without capability, without note, too early, or with a failing audit write is rejected and leaves block intact.
	 */
	public function test_f14_resolution_rejects_bad_capability_note_cooldown_and_failed_audit() {
		global $wpdb;

		$this->save_budget( 100000, 100000, 10 );
		$ledger = $this->ledger();

		// Create an unresolved unrecorded_outcome whose deadline is right now.
		$deadline = $this->now;
		$wpdb->insert(
			$wpdb->prefix . 'aiw_ai_requests',
			array(
				'request_uuid'    => 'unrec-1',
				'attempt_no'      => 1,
				'user_id'         => 2,
				'module'          => 'core',
				'task'            => 'content.draft',
				'adapter'         => 'ai-client',
				'provider'        => 'test',
				'model'           => 'm1',
				'state'           => 'unresolved',
				'reserved_micros' => 1000,
				'cost_micros'     => 1000,
				'cost_source'     => 'provisional',
				'site_period'     => '2026-12',
				'user_period'     => '2026-12-15',
				'created_at'      => gmdate( 'Y-m-d H:i:s', $deadline - 100 ),
				'sent_at'         => gmdate( 'Y-m-d H:i:s', $deadline - 90 ),
				'expires_at'      => gmdate( 'Y-m-d H:i:s', $deadline ),
				'costed'          => 1,
				'blocking'        => 1,
				'block_reason'    => 'unrecorded_outcome',
			)
		);
		$attempt_id = (int) $wpdb->insert_id;

		// Seed site & user counters with the provisional 1000 spent.
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (scope_type, scope_id, period_key, spent_micros, updated_at) VALUES ('site', 0, '2026-12', 1000, %s)", $wpdb->prefix . 'aiw_ai_counters', gmdate( 'Y-m-d H:i:s', $this->now ) ) );
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (scope_type, scope_id, period_key, spent_micros, updated_at) VALUES ('user', 2, '2026-12-15', 1000, %s)", $wpdb->prefix . 'aiw_ai_counters', gmdate( 'Y-m-d H:i:s', $this->now ) ) );

		$audit    = new StubAuditLog( new DatabaseAuditLog( new SecretRedactor() ) );
		$resolver = $this->resolver( array( 1 => array( 'aiw_manage_ai' ) ), $audit );

		// 1. Missing capability (user 2 has no aiw_manage_ai).
		$forb = $this->catch_gateway_error( fn() => $resolver->resolve( $attempt_id, 2, ResolutionKind::Override, 'note' ) );
		$this->assertSame( GatewayErrorCode::Forbidden, $forb->error );

		// 2. Empty / whitespace note.
		try {
			$resolver->resolve( $attempt_id, 1, ResolutionKind::Override, '   ' );
			$this->fail( 'Expected InvalidArgumentException for empty note.' );
		} catch ( InvalidArgumentException ) {
			$this->addToAssertionCount( 1 );
		}

		// 3. Too early: 299 seconds after deadline (cooldown is 300s).
		$this->now = $deadline + 299;
		$early     = $this->catch_gateway_error( fn() => $resolver->resolve( $attempt_id, 1, ResolutionKind::Override, 'Checking early.' ) );
		$this->assertSame( GatewayErrorCode::SpendingLock, $early->error );
		$this->assertSame( 1, $early->retryAfterSeconds ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$this->assertSame( 1, (int) $this->request_row( $attempt_id )->blocking );

		// Advance to exact 300s cooldown.
		$this->now = $deadline + 300;

		// 4. Reconciled unrecorded_outcome without final_cost_micros is rejected.
		try {
			$resolver->resolve( $attempt_id, 1, ResolutionKind::Reconciled, 'Missing provider figure.' );
			$this->fail( 'Expected InvalidArgumentException for missing final_cost_micros.' );
		} catch ( InvalidArgumentException ) {
			$this->addToAssertionCount( 1 );
		}

		// 5. Failing audit write (exception in AuditLog) rolls back block & counter adjustment.
		$audit->should_fail = true;
		$audit_err          = $this->catch_gateway_error( fn() => $resolver->resolve( $attempt_id, 1, ResolutionKind::Reconciled, 'Checked invoice.', 2500 ) );
		$this->assertSame( GatewayErrorCode::SpendingLock, $audit_err->error );
		$this->assertSame( 1, (int) $this->request_row( $attempt_id )->blocking );
		$this->assertSame( 'unresolved', $this->request_row( $attempt_id )->state );
		$this->assertSame( 1000, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 1000, $this->counter_value( 'user', 2, '2026-12-15', 'spent_micros' ) );

		// 6. Failing real database audit INSERT also rolls back the transaction.
		$audit->should_fail = false;
		$break_audit        = static function ( $query ) {
			if ( str_contains( $query, 'aiw_audit_log' ) ) {
				return 'INSERT INTO broken_audit VALUES (1)';
			}
			return $query;
		};
		add_filter( 'query', $break_audit );
		try {
			$db_audit_err = $this->catch_gateway_error( fn() => $resolver->resolve( $attempt_id, 1, ResolutionKind::Reconciled, 'Checked invoice.', 2500 ) );
		} finally {
			remove_filter( 'query', $break_audit );
		}
		$this->assertSame( GatewayErrorCode::SpendingLock, $db_audit_err->error );
		$this->assertSame( 1, (int) $this->request_row( $attempt_id )->blocking );
		$this->assertSame( 1000, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );

		// 7. With working audit log, resolution commits, adjusts spent by +1500 (1000 -> 2500), and writes real audit row.
		$done = $resolver->resolve( $attempt_id, 1, ResolutionKind::Reconciled, 'Verified invoice #99.', 2500 );
		$this->assertTrue( $done->unlocked );
		$this->assertSame( 1000, $done->old_cost_micros );
		$this->assertSame( 2500, $done->new_cost_micros );
		$this->assertSame( 2500, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 2500, $this->counter_value( 'user', 2, '2026-12-15', 'spent_micros' ) );
		$this->assertSame( 'settled', $this->request_row( $attempt_id )->state );
		$this->assertSame( 0, (int) $this->request_row( $attempt_id )->blocking );

		$audit_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'aiw_audit_log' ) );
		$this->assertNotNull( $audit_row );
		$this->assertSame( 'ai_spending_lock_resolved', $audit_row->action );
		$this->assertSame( 'ai_request', $audit_row->object_type );
		$this->assertSame( (string) $attempt_id, $audit_row->object_id );
		$this->assertSame( 1, (int) $audit_row->actor_id );
	}

	/**
	 * Resolving a failed-settlement sent attempt after cooldown clears reserved, adds final cost to spent, and frees lock.
	 */
	public function test_resolving_sent_blocking_attempt_clears_reservation_and_execution_lock() {
		$this->save_budget( 100000, 100000, 10 );
		$ledger   = $this->ledger();
		$audit    = new StubAuditLog( new DatabaseAuditLog( new SecretRedactor() ) );
		$resolver = $this->resolver( array( 1 => array( 'aiw_manage_ai' ) ), $audit );

		$res   = $ledger->reserve( $this->reservation_request( request_uuid: 'sent-block', user_id: 2 ) );
		$lease = $ledger->acquire_and_mark_sent( $res, 30 );

		$break_settle = static function ( $query ) {
			return str_contains( $query, "SET state = 'settled'" ) ? 'UPDATE broken SET x = 1' : $query;
		};
		add_filter( 'query', $break_settle );
		try {
			$ledger->settle( $lease, SettlementInput::succeeded( new TokenUsage( 100, 100 ) ) );
		} finally {
			remove_filter( 'query', $break_settle );
		}

		// Deadline was $this->now + 90; advance 90 + 300 seconds.
		$this->now += 390;
		$result     = $resolver->resolve( $res->attempt_id, 1, ResolutionKind::Reconciled, 'Provider charged 750.', 750 );

		$this->assertTrue( $result->unlocked );
		$this->assertFalse( $ledger->lock_status()->held );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );
		$this->assertSame( 750, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 0, $this->counter_value( 'user', 2, '2026-12-15', 'reserved_micros' ) );
		$this->assertSame( 750, $this->counter_value( 'user', 2, '2026-12-15', 'spent_micros' ) );
	}

	/**
	 * Reconciling an over_reservation adjusts spent downward when provider billed less, and allows omitting final_cost_micros.
	 */
	public function test_over_reservation_reconciliation_adjusts_spent_downward_and_supports_optional_final_cost() {
		$this->save_budget( 100000, 100000, 10 );
		$ledger   = $this->ledger();
		$audit    = new StubAuditLog( new DatabaseAuditLog( new SecretRedactor() ) );
		$resolver = $this->resolver( array( 1 => array( 'aiw_manage_ai' ) ), $audit );

		// First overage: reserved 1000, settled at 2500 -> reconciled downward to 1800 (-700).
		$res1   = $ledger->reserve( $this->reservation_request( request_uuid: 'ov-down', user_id: 2 ) );
		$lease1 = $ledger->acquire_and_mark_sent( $res1, 30 );
		$ledger->settle( $lease1, SettlementInput::succeeded( new TokenUsage( 1000, 1500 ) ) );
		$this->assertSame( 2500, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );

		$r1 = $resolver->resolve( $res1->attempt_id, 1, ResolutionKind::Reconciled, 'Invoice confirmed 1800.', 1800 );
		$this->assertTrue( $r1->unlocked );
		$this->assertSame( 2500, $r1->old_cost_micros );
		$this->assertSame( 1800, $r1->new_cost_micros );
		$this->assertSame( 1800, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
		$this->assertSame( 1800, $this->counter_value( 'user', 2, '2026-12-15', 'spent_micros' ) );

		// Second overage: reserved 1000, settled at 1500 -> reconciled without final_cost_micros (optional for over_reservation).
		$res2   = $ledger->reserve( $this->reservation_request( request_uuid: 'ov-opt', user_id: 2 ) );
		$lease2 = $ledger->acquire_and_mark_sent( $res2, 30 );
		$ledger->settle( $lease2, SettlementInput::succeeded( new TokenUsage( 500, 1000 ) ) );

		$r2 = $resolver->resolve( $res2->attempt_id, 1, ResolutionKind::Reconciled, 'Matches recorded 1500.' );
		$this->assertTrue( $r2->unlocked );
		$this->assertSame( 1500, $r2->new_cost_micros );
		$this->assertSame( 3300, $this->counter_value( 'site', 0, '2026-12', 'spent_micros' ) );
	}

	/**
	 * F18: Connection killed and replaced at each point during lock acquisition never authorizes a provider call.
	 *
	 * @dataProvider acquisition_drop_points
	 * @param string $pattern SQL pattern before which the MySQL thread is killed.
	 */
	public function test_f18_connection_replaced_during_acquisition_refuses( string $pattern ) {
		$this->save_budget( 100000, 100000, 10 );
		$ledger = $this->ledger();
		$res    = $ledger->reserve( $this->reservation_request( request_uuid: 'f18-' . md5( $pattern ), user_id: 2 ) );

		$other  = $this->second_connection();
		$killed = false;
		$kill   = static function ( $query ) use ( $pattern, $other, &$killed ) {
			global $wpdb;

			if ( ! $killed && preg_match( $pattern, $query ) ) {
				$killed = (bool) $other->query( 'KILL ' . (int) mysqli_thread_id( $wpdb->dbh ) ); // phpcs:ignore WordPress.DB.RestrictedFunctions
			}

			return $query;
		};

		add_filter( 'query', $kill );
		try {
			$error = $this->catch_gateway_error( fn() => $ledger->acquire_and_mark_sent( $res, 30 ) );
		} finally {
			remove_filter( 'query', $kill );
			$other->close();
		}

		$this->assertTrue( $killed );
		$this->assertContains( $error->error, array( GatewayErrorCode::Busy, GatewayErrorCode::SpendingLock ) );
		$this->assertFalse( $ledger->lock_status()->held );
		$this->assertSame( 'released', $this->request_row( $res->attempt_id )->state );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );
	}

	/**
	 * Statements in acquire_and_mark_sent() before which the connection is killed.
	 *
	 * @return array<string, string[]>
	 */
	public function acquisition_drop_points(): array {
		return array(
			'before lock row SELECT'     => array( '/SELECT holder_attempt_id.*FOR UPDATE/' ),
			'before lock UPDATE'         => array( '/SET holder_attempt_id =/' ),
			'before attempt sent UPDATE' => array( "/SET state = 'sent'/" ),
			'before COMMIT'              => array( '/^COMMIT$/' ),
			'before verification read'   => array( '/@aiw_lease_conn AS guard/' ),
		);
	}

	/**
	 * Connection replaced during reservation (even with reused CONNECTION_ID()) leaves counters and requests untouched.
	 */
	public function test_connection_replaced_with_reused_id_during_reservation_leaves_nothing_written() {
		global $wpdb;

		$this->save_budget( 100000, 100000, 10 );
		$ledger = $this->ledger();

		$other  = $this->second_connection();
		$old_id = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
		$killed = false;
		$reused = false;

		$kill  = static function ( $query ) use ( $other, $old_id, &$killed ) {
			if ( ! $killed && str_contains( $query, 'INSERT INTO' ) && str_contains( $query, 'aiw_ai_requests' ) ) {
				$killed = (bool) $other->query( 'KILL ' . $old_id );
			}
			return $query;
		};
		$reuse = static function ( $modes ) use ( $old_id, &$killed, &$reused ) {
			global $wpdb;

			if ( $killed && ! $reused ) {
				$reused = (bool) mysqli_query( $wpdb->dbh, 'SET @@pseudo_thread_id = ' . $old_id ); // phpcs:ignore WordPress.DB.RestrictedFunctions
			}
			return $modes;
		};

		add_filter( 'query', $kill );
		add_filter( 'incompatible_sql_modes', $reuse );
		try {
			$error = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'reused-id', user_id: 2 ) ) );
		} finally {
			remove_filter( 'query', $kill );
			remove_filter( 'incompatible_sql_modes', $reuse );
			$other->close();
		}

		$this->assertTrue( $killed );
		$this->assertTrue( $reused );
		$this->assertSame( GatewayErrorCode::Busy, $error->error );
		$this->assertSame( 0, $this->request_count() );
		$this->assertSame( 0, $this->counter_value( 'site', 0, '2026-12', 'reserved_micros' ) );
		$this->assertSame( 0, $this->counter_value( 'user', 2, '2026-12-15', 'reserved_micros' ) );
	}

	/**
	 * AIW-604 seam: AdmissionRecovery runs before costed admission and fails closed when it throws.
	 */
	public function test_admission_recovery_seam_runs_before_costed_admission_and_fails_closed() {
		$this->save_budget( 10000, 10000, 10 );
		$calls  = 0;
		$should = false;

		$hook = new class( $calls, $should ) implements AdmissionRecovery {
			/**
			 * Counter reference.
			 *
			 * @var int
			 */
			private int $calls_ref;

			/**
			 * Whether to throw.
			 *
			 * @var bool
			 */
			private bool $throw_ref;

			/**
			 * Creates the hook.
			 *
			 * @param int  $calls  Call counter.
			 * @param bool $should Throw switch.
			 */
			public function __construct( int &$calls, bool &$should ) {
				$this->calls_ref = &$calls;
				$this->throw_ref = &$should;
			}

			/**
			 * Runs before admission.
			 *
			 * @throws RuntimeException When configured to fail.
			 */
			public function recover_before_admission(): void {
				++$this->calls_ref;

				if ( $this->throw_ref ) {
					throw new RuntimeException( 'Simulated recovery failure.' );
				}
			}
		};

		$ledger = $this->ledger( $hook );
		$res    = $ledger->reserve( $this->reservation_request( request_uuid: 'rec-ok' ) );
		$this->assertSame( 1, $calls );
		$this->assertTrue( $ledger->release( $res ) );

		// Fake request does not invoke costed recovery.
		$ledger->reserve( $this->reservation_request( request_uuid: 'rec-fake', costed: false, price: null ) );
		$this->assertSame( 1, $calls );

		// Throwing recovery fails closed with SpendingLock.
		$should = true;
		$err    = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'rec-fail' ) ) );
		$this->assertSame( 2, $calls );
		$this->assertSame( GatewayErrorCode::SpendingLock, $err->error );
	}

	/**
	 * Builds a BudgetLedger backed by this test's controlled clock.
	 *
	 * @param AdmissionRecovery|null $recovery Optional recovery hook.
	 * @return BudgetLedger
	 */
	private function ledger( ?AdmissionRecovery $recovery = null ): BudgetLedger {
		return new BudgetLedger(
			new BudgetConfigStore(),
			new CostCalculator(),
			new LedgerTransaction(),
			$this->clock(),
			$recovery
		);
	}

	/**
	 * Paid work needs both platform schemas ready; anything else, or no answer, refuses (ADR-024).
	 *
	 * @dataProvider unready_schemas
	 * @param string           $component Component that is not ready.
	 * @param SchemaState|null $state     Its state, or null when reading it fails.
	 */
	public function test_a_schema_that_is_not_ready_refuses_paid_work( string $component, ?SchemaState $state ) {
		$this->save_budget( 100000 );
		$status = new class( $component, $state ) implements SchemaStatus {
			/**
			 * Remembers the component to report as not ready.
			 *
			 * @param string           $component Component.
			 * @param SchemaState|null $state     Its state, or null to fail.
			 */
			public function __construct( private string $component, private ?SchemaState $state ) {}

			/**
			 * State of one component.
			 *
			 * @param string $component Component.
			 * @return SchemaState
			 * @throws RuntimeException When unreadable.
			 */
			public function state( string $component ): SchemaState {
				if ( $component !== $this->component ) {
					return SchemaState::Ready;
				}

				return $this->state ?? throw new RuntimeException( 'unreadable' );
			}
		};
		$ledger = new BudgetLedger( new BudgetConfigStore(), new CostCalculator(), new LedgerTransaction(), $this->clock(), null, $status );

		$err = $this->catch_gateway_error( fn() => $ledger->reserve( $this->reservation_request( request_uuid: 'schema', user_id: 2 ) ) );

		$this->assertSame( GatewayErrorCode::SpendingLock, $err->error );
		$this->assertFalse( $ledger->lock_status()->held );
	}

	/**
	 * Component and state.
	 *
	 * @return array<string, array{string, SchemaState|null}>
	 */
	public static function unready_schemas(): array {
		return array(
			'core failed'        => array( 'core', SchemaState::Failed ),
			'core unreadable'    => array( 'core', null ),
			'gateway failed'     => array( 'gateway', SchemaState::Failed ),
			'gateway unreadable' => array( 'gateway', null ),
		);
	}

	/**
	 * Builds a SpendingLockResolver backed by this test's controlled clock.
	 *
	 * @param array<int, string[]> $grants User capability map.
	 * @param StubAuditLog         $audit  Audit log stub.
	 * @return SpendingLockResolver
	 */
	private function resolver( array $grants, StubAuditLog $audit ): SpendingLockResolver {
		return new SpendingLockResolver(
			new StubPermissions( $grants ),
			$audit,
			new LedgerTransaction(),
			$this->clock()
		);
	}

	/**
	 * Controlled PeriodClock.
	 *
	 * @return PeriodClock
	 */
	private function clock(): PeriodClock {
		return new PeriodClock(
			fn(): int => $this->now,
			fn(): DateTimeZone => new DateTimeZone( $this->tz )
		);
	}

	/**
	 * Saves a valid USD budget into aiw_ai_budgets.
	 *
	 * @param int      $site_monthly Monthly site budget.
	 * @param int|null $user_daily   Optional daily user budget.
	 * @param int|null $user_rpm     Optional user rate limit.
	 * @param bool     $allow_unk    Allow unknown price.
	 */
	private function save_budget( int $site_monthly, ?int $user_daily = null, ?int $user_rpm = null, bool $allow_unk = false ): void {
		( new BudgetConfigStore() )->save(
			new BudgetConfig( $site_monthly, $user_daily, $user_rpm, $allow_unk )
		);
	}

	/**
	 * Builds a ReservationRequest whose default estimate is exactly 1000 micros (0 input + 1000 maxOutput @ $1/1M).
	 *
	 * @param string      $request_uuid    Request UUID.
	 * @param int         $attempt_no      Attempt number.
	 * @param int         $user_id         User id.
	 * @param string|null $idempotency_key Idempotency key.
	 * @param bool        $costed          Costed flag.
	 * @param Price|null  $price           Explicit price; defaults to $1/1M in & out when $costed is true.
	 * @return ReservationRequest
	 */
	private function reservation_request(
		string $request_uuid = 'req-default',
		int $attempt_no = 1,
		int $user_id = 1,
		?string $idempotency_key = null,
		bool $costed = true,
		?Price $price = new Price( 1000000, 1000000, '2026-12-01' ),
	): ReservationRequest {
		$ai_request = new AiRequest(
			'content.draft',
			$user_id,
			'',
			'',
			1000,
			idempotencyKey: $idempotency_key
		);
		$model      = new ModelInfo(
			$costed ? 'ai-client' : 'fake',
			$costed ? 'provider' : 'fake',
			'model-a',
			array( 'text_generation' ),
			$price
		);

		return new ReservationRequest(
			$request_uuid,
			$attempt_no,
			'core',
			$ai_request,
			$model,
			$costed,
			$price
		);
	}

	/**
	 * Executes a callable and asserts it throws GatewayError.
	 *
	 * @param callable $callback Callable expected to throw.
	 * @return GatewayError
	 */
	private function catch_gateway_error( callable $callback ): GatewayError {
		try {
			$callback();
		} catch ( GatewayError $error ) {
			return $error;
		}

		$this->fail( 'Expected GatewayError was not thrown.' );
	}

	/**
	 * Reads one counter column value, returning 0 if the row does not exist.
	 *
	 * @param string $scope  site, user or rate.
	 * @param int    $id     Scope id.
	 * @param string $period Period key.
	 * @param string $column Column name.
	 * @return int
	 */
	private function counter_value( string $scope, int $id, string $period, string $column ): int {
		global $wpdb;

		$val = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT %i FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s',
				$column,
				$wpdb->prefix . 'aiw_ai_counters',
				$scope,
				$id,
				$period
			)
		);

		return null === $val ? 0 : (int) $val;
	}

	/**
	 * Counts rows in ai_requests.
	 *
	 * @return int
	 */
	private function request_count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aiw_ai_requests' ) );
	}

	/**
	 * Reads one row from ai_requests.
	 *
	 * @param int $id Attempt id.
	 * @return object
	 */
	private function request_row( int $id ): object {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', $id ) );
		$this->assertIsObject( $row );

		return $row;
	}

	/**
	 * Restores a clean, free execution lock row.
	 */
	private function restore_free_lock(): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"REPLACE INTO %i (scope_type, scope_id, period_key, holder_attempt_id, holder_token, held_since, updated_at) VALUES ('lock', 0, '', 0, NULL, NULL, %s)",
				$wpdb->prefix . 'aiw_ai_counters',
				gmdate( 'Y-m-d H:i:s', $this->now )
			)
		);
	}

	/**
	 * Opens a separate mysqli connection for KILL-based reconnect tests.
	 *
	 * @return mysqli
	 */
	private function second_connection(): mysqli {
		// phpcs:disable WordPress.DB.RestrictedClasses, WordPress.DB.RestrictedFunctions
		mysqli_report( MYSQLI_REPORT_OFF );
		$host  = explode( ':', DB_HOST );
		$other = new mysqli( $host[0], DB_USER, DB_PASSWORD, DB_NAME, (int) ( $host[1] ?? 3306 ) );
		$other->query( 'SET SESSION innodb_lock_wait_timeout = 2' );
		// phpcs:enable

		return $other;
	}
}
