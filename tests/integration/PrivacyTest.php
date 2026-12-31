<?php
/**
 * Integration tests for privacy callbacks, user deletion and retention purges (AIW-505).
 *
 * @package Aiw
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\Price;
use Aiw\Contracts\Ai\TokenUsage;
use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobOutcomeType;
use Aiw\Contracts\Jobs\JobQueue;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Settings\Settings;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\LedgerReportedModel;
use Aiw\Core\Database\LedgerTables;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Privacy\AuditLogPrivacy;
use Aiw\Core\Privacy\DiagnosticLogPrivacy;
use Aiw\Core\Privacy\JobsPrivacy;
use Aiw\Core\Privacy\PrivacyCoordinator;
use Aiw\Core\Privacy\PurgeJob;
use Aiw\Core\Privacy\PurgeRunner;
use Aiw\Core\Privacy\RetentionSettings;
use Aiw\Gateway\Budget\BudgetConfig;
use Aiw\Gateway\Budget\BudgetConfigStore;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\CostCalculator;
use Aiw\Gateway\Budget\LedgerTransaction;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\ReservationRequest;
use Aiw\Gateway\Budget\SettlementInput;
use Aiw\Gateway\Disclosure;
use Aiw\Gateway\Privacy\AiCountersPrivacy;
use Aiw\Gateway\Privacy\AiRequestsPrivacy;
use Aiw\Gateway\Privacy\DisclosurePrivacy;
use Aiw\Kernel;
use Aiw\Gateway\Budget\Recovery;
use DateTimeZone;
use RuntimeException;

/**
 * Covers export, erasure, pending jobs, open reservations, user deletion and purge on real tables.
 */
final class PrivacyTest extends RealTablesTestCase {

	/**
	 * Controlled Unix timestamp for deterministic clocks.
	 *
	 * @var int
	 */
	private int $now = 0;

	/**
	 * Administrator user id.
	 *
	 * @var int
	 */
	private int $admin = 0;

	/**
	 * Primary subject user id.
	 *
	 * @var int
	 */
	private int $alice = 0;

	/**
	 * Bystander user id whose data must never be affected.
	 *
	 * @var int
	 */
	private int $bob = 0;

	/**
	 * Creates real tables, users and a clean ledger with a budget.
	 */
	public function set_up() {
		parent::set_up();

		$this->now = gmmktime( 12, 0, 0, 12, 29, 2026 );
		$schema    = new WpSchemaBuilder();
		( new CoreTables() )->up( $schema );
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );
		$this->wipe_tables();
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );

		( new BudgetConfigStore() )->save( new BudgetConfig( 500000, 100000, 60, false ) );
		delete_option( 'aiw_privacy_settings' );
		delete_option( 'aiw_pending_erasures' );

		$this->admin = self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_email' => 'admin-privacy@example.test',
			)
		);
		$this->alice = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'alice-privacy@example.test',
			)
		);
		$this->bob   = self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'bob-privacy@example.test',
			)
		);
	}

	/**
	 * Restores clean tables, options and users.
	 */
	public function tear_down() {
		$this->wipe_tables();
		( new LedgerTables() )->up( new WpSchemaBuilder() );
		( new LedgerReportedModel() )->up( new WpSchemaBuilder() );
		delete_option( BudgetConfigStore::OPTION );
		delete_option( 'aiw_privacy_settings' );
		delete_option( 'aiw_pending_erasures' );

		foreach ( array( $this->admin, $this->alice, $this->bob ) as $user_id ) {
			if ( $user_id > 0 && false !== get_userdata( $user_id ) ) {
				remove_action( 'delete_user', array( Kernel::class, 'on_delete_user' ), 10 );
				wp_delete_user( $user_id );
				add_action( 'delete_user', array( Kernel::class, 'on_delete_user' ), 10, 1 );
			}
		}

		parent::tear_down();
	}

	/**
	 * All exporters, erasers, deletion hooks, purge schedule and retention defaults are registered.
	 */
	public function test_kernel_registers_privacy_callbacks_and_unset_retention_defaults(): void {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );

		$expected = array(
			'aiw-jobs',
			'aiw-audit-log',
			'aiw-diagnostic-log',
			'aiw-ai-requests',
			'aiw-ai-counters',
			'aiw-preferences',
		);

		foreach ( $expected as $slug ) {
			$this->assertArrayHasKey( $slug, $exporters );
			$this->assertArrayHasKey( $slug, $erasers );
		}

		$this->assertNotFalse( has_action( 'delete_user', array( Kernel::class, 'on_delete_user' ) ) );
		$this->assertNotFalse( has_action( 'remove_user_from_blog', array( Kernel::class, 'on_remove_user_from_blog' ) ) );
		$this->assertNotFalse( has_action( 'wpmu_delete_user', array( Kernel::class, 'on_wpmu_delete_user' ) ) );
		$this->assertNotFalse( has_action( 'init', array( Kernel::class, 'schedule_privacy_purge' ) ) );

		$settings = Kernel::container()->get( Settings::class );
		assert( $settings instanceof Settings );

		foreach (
			array(
				RetentionSettings::JOBS_DAYS,
				RetentionSettings::AUDIT_LOG_DAYS,
				RetentionSettings::DIAGNOSTIC_LOG_DAYS,
				RetentionSettings::AI_REQUESTS_DAYS,
				RetentionSettings::AI_COUNTERS_DAYS,
			) as $key
		) {
			$this->assertSame( 0, $settings->get( RetentionSettings::MODULE, $key ) );
		}
	}

	/**
	 * Exporting returns only the requested user's records across all tables and preferences, paged cleanly.
	 */
	public function test_export_per_table_is_paged_and_excludes_other_users(): void {
		global $wpdb;

		$this->seed_job( $this->alice, 'succeeded', '2026-12-20 10:00:00' );
		$this->seed_job( $this->alice, 'queued', '2026-12-21 10:00:00' );
		$this->seed_job( $this->alice, 'failed', '2026-12-22 10:00:00' );
		$this->seed_job( $this->bob, 'succeeded', '2026-12-20 10:00:00' );

		$audit = Kernel::container()->get( AuditLog::class );
		assert( $audit instanceof AuditLog );
		$audit->record( $this->alice, 'settings.updated', new ObjectRef( 'settings', 'demo' ), array( 'email' => 'alice@example.test' ), array( 'email' => 'alice2@example.test' ) );
		$audit->record( $this->bob, 'settings.updated', new ObjectRef( 'settings', 'demo' ), array( 'email' => 'bob@example.test' ), array( 'email' => 'bob2@example.test' ) );

		$this->seed_diagnostic( $this->alice, 'Alice error', '2026-12-20 10:00:00' );
		$this->seed_diagnostic( $this->bob, 'Bob error', '2026-12-20 10:00:00' );

		$this->seed_settled_request( $this->alice, 'req-alice-1', 'key-alice-1', 2500, '2026-12-20 10:00:00' );
		$this->seed_settled_request( $this->bob, 'req-bob-1', 'key-bob-1', 4000, '2026-12-20 10:00:00' );

		$disclosure = new Disclosure( $audit );
		$disclosure->acknowledge( $this->alice, 'ai-client', 'demo', '1' );
		$disclosure->acknowledge( $this->bob, 'ai-client', 'demo', '1' );

		// Use a coordinator with page size 2 to exercise pagination on jobs (3 rows).
		$coordinator = $this->coordinator( 2 );
		$exporters   = $coordinator->register_exporters( array() );

		$jobs_p1 = $exporters['aiw-jobs']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertFalse( $jobs_p1['done'] );
		$this->assertCount( 2, $jobs_p1['data'] );

		$jobs_p2 = $exporters['aiw-jobs']['callback']( 'alice-privacy@example.test', 2 );
		$this->assertTrue( $jobs_p2['done'] );
		$this->assertCount( 1, $jobs_p2['data'] );

		$audit_export = $exporters['aiw-audit-log']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $audit_export['done'] );
		$this->assertCount( 2, $audit_export['data'] ); // settings.updated + ai_disclosure_acknowledged.
		$this->assertStringNotContainsString( 'bob@example.test', (string) wp_json_encode( $audit_export['data'] ) );

		$diag_export = $exporters['aiw-diagnostic-log']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $diag_export['done'] );
		$this->assertCount( 1, $diag_export['data'] );
		$this->assertStringContainsString( 'Alice error', (string) wp_json_encode( $diag_export['data'] ) );
		$this->assertStringNotContainsString( 'Bob error', (string) wp_json_encode( $diag_export['data'] ) );

		$req_export = $exporters['aiw-ai-requests']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $req_export['done'] );
		$this->assertCount( 1, $req_export['data'] );
		$this->assertStringContainsString( 'req-alice-1', (string) wp_json_encode( $req_export['data'] ) );
		$this->assertStringNotContainsString( 'req-bob-1', (string) wp_json_encode( $req_export['data'] ) );

		$cnt_export = $exporters['aiw-ai-counters']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $cnt_export['done'] );
		$this->assertNotEmpty( $cnt_export['data'] );
		// Site and lock rows must never be exported.
		$cnt_json = (string) wp_json_encode( $cnt_export['data'] );
		$this->assertStringNotContainsString( '"value":"site"', $cnt_json );
		$this->assertStringNotContainsString( '"value":"lock"', $cnt_json );

		$pref_export = $exporters['aiw-preferences']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $pref_export['done'] );
		$this->assertCount( 1, $pref_export['data'] );

		// Unknown email returns empty, done => true.
		$unknown = $exporters['aiw-jobs']['callback']( 'nobody@example.test', 1 );
		$this->assertSame( array(), $unknown['data'] );
		$this->assertTrue( $unknown['done'] );

		// Silence unused global warning.
		$this->assertNotEmpty( $wpdb->prefix );
	}

	/**
	 * Erasure cancels pending jobs, anonymises audit & AI requests keeping actions/costs, deletes
	 * diagnostics, user counters and disclosure meta, leaves other users untouched and is idempotent.
	 */
	public function test_erase_per_table_keeps_anonymous_records_and_leaves_other_users_untouched(): void {
		global $wpdb;

		$alice_queued  = $this->seed_job( $this->alice, 'queued', '2026-12-20 10:00:00' );
		$alice_running = $this->seed_job( $this->alice, 'running', '2026-12-20 10:05:00' );
		$alice_done    = $this->seed_job( $this->alice, 'succeeded', '2026-12-20 10:10:00' );
		$bob_queued    = $this->seed_job( $this->bob, 'queued', '2026-12-20 10:15:00' );

		$audit = Kernel::container()->get( AuditLog::class );
		assert( $audit instanceof AuditLog );
		$audit->record( $this->alice, 'settings.updated', new ObjectRef( 'settings', 'demo' ), array( 'owner' => 'Alice Personal' ), array( 'owner' => 'Alice New' ) );
		$audit->record( $this->bob, 'settings.updated', new ObjectRef( 'settings', 'demo' ), array( 'owner' => 'Bob Personal' ), array( 'owner' => 'Bob New' ) );

		$this->seed_diagnostic( $this->alice, 'Alice diag 1', '2026-12-20 10:00:00' );
		$this->seed_diagnostic( $this->alice, 'Alice diag 2', '2026-12-20 10:01:00' );
		$this->seed_diagnostic( $this->bob, 'Bob diag', '2026-12-20 10:02:00' );

		$alice_settled_id = $this->seed_settled_request( $this->alice, 'req-alice-settled', 'idem-alice-1', 2500, '2026-12-20 10:00:00' );
		$bob_settled_id   = $this->seed_settled_request( $this->bob, 'req-bob-settled', 'idem-bob-1', 3500, '2026-12-20 10:00:00' );
		// Simulate Alice having resolved Bob's blocking attempt.
		$wpdb->update(
			$wpdb->prefix . 'aiw_ai_requests',
			array(
				'resolved_at'     => '2026-12-21 10:00:00',
				'resolved_by'     => $this->alice,
				'resolution'      => 'reconciled',
				'resolution_note' => 'Verified by Alice',
			),
			array( 'id' => $bob_settled_id )
		);

		$disclosure = new Disclosure( $audit );
		$disclosure->acknowledge( $this->alice, 'ai-client', 'demo', '1' );
		$disclosure->acknowledge( $this->bob, 'ai-client', 'demo', '1' );

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );

		$jobs_res = $erasers['aiw-jobs']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $jobs_res['items_removed'] );
		$this->assertTrue( $jobs_res['items_retained'] );
		$this->assertNotEmpty( $jobs_res['messages'] );
		$this->assertTrue( $jobs_res['done'] );

		// Alice's queued and running jobs were cancelled and anonymised; succeeded job kept status without user_id.
		$this->assertSame( 'cancelled', $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE uuid = %s', $wpdb->prefix . 'aiw_jobs', $alice_queued ) ) );
		$this->assertSame( 'cancelled', $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE uuid = %s', $wpdb->prefix . 'aiw_jobs', $alice_running ) ) );
		$this->assertSame( 'succeeded', $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE uuid = %s', $wpdb->prefix . 'aiw_jobs', $alice_done ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_jobs', $this->alice ) ) );
		// Bob's queued job is untouched.
		$this->assertSame( 'queued', $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE uuid = %s', $wpdb->prefix . 'aiw_jobs', $bob_queued ) ) );

		$audit_res = $erasers['aiw-audit-log']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $audit_res['items_removed'] );
		$this->assertTrue( $audit_res['items_retained'] );
		$this->assertNotEmpty( $audit_res['messages'] );
		$this->assertTrue( $audit_res['done'] );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE actor_id = %d OR (object_type = %s AND object_id = %s)', $wpdb->prefix . 'aiw_audit_log', $this->alice, 'user', (string) $this->alice ) ) );
		// Anonymised audit actions remain without personal payloads.
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE actor_id = 0 AND %i IS NULL AND %i IS NULL', $wpdb->prefix . 'aiw_audit_log', 'before', 'after' ) ) );
		// Bob's audit records remain intact.
		$this->assertSame( 2, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE actor_id = %d', $wpdb->prefix . 'aiw_audit_log', $this->bob ) ) );

		$diag_res = $erasers['aiw-diagnostic-log']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $diag_res['items_removed'] );
		$this->assertFalse( $diag_res['items_retained'] );
		$this->assertTrue( $diag_res['done'] );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_diagnostic_log', $this->alice ) ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_diagnostic_log', $this->bob ) ) );

		$req_res = $erasers['aiw-ai-requests']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $req_res['items_removed'] );
		$this->assertTrue( $req_res['items_retained'] );
		$this->assertNotEmpty( $req_res['messages'] );
		$this->assertTrue( $req_res['done'] );
		$alice_req = $wpdb->get_row( $wpdb->prepare( 'SELECT user_id, idempotency_key, cost_micros FROM %i WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', $alice_settled_id ) );
		$this->assertSame( 0, (int) $alice_req->user_id );
		$this->assertNull( $alice_req->idempotency_key );
		$this->assertSame( 2500, (int) $alice_req->cost_micros );
		// Alice's resolver id & note on Bob's row were removed, while Bob's user_id and cost stayed intact.
		$bob_req = $wpdb->get_row( $wpdb->prepare( 'SELECT user_id, cost_micros, resolved_by, resolution, resolution_note FROM %i WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', $bob_settled_id ) );
		$this->assertSame( $this->bob, (int) $bob_req->user_id );
		$this->assertSame( 3500, (int) $bob_req->cost_micros );
		$this->assertNull( $bob_req->resolved_by );
		$this->assertSame( 'reconciled', $bob_req->resolution );
		$this->assertNull( $bob_req->resolution_note );

		$cnt_res = $erasers['aiw-ai-counters']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $cnt_res['items_removed'] );
		$this->assertFalse( $cnt_res['items_retained'] );
		$this->assertTrue( $cnt_res['done'] );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE scope_type IN (%s, %s) AND scope_id = %d', $wpdb->prefix . 'aiw_ai_counters', 'user', 'rate', $this->alice ) ) );
		$this->assertGreaterThan( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE scope_type IN (%s, %s) AND scope_id = %d', $wpdb->prefix . 'aiw_ai_counters', 'user', 'rate', $this->bob ) ) );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE scope_type = 'lock'", $wpdb->prefix . 'aiw_ai_counters' ) ) );
		$this->assertGreaterThan( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE scope_type = 'site'", $wpdb->prefix . 'aiw_ai_counters' ) ) );

		$prefs = apply_filters( 'wp_privacy_personal_data_exporters', array() )['aiw-preferences']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertStringContainsString( 'ai-client:demo (1)', (string) wp_json_encode( $prefs['data'] ) );

		$pref_res = $erasers['aiw-preferences']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $pref_res['items_removed'] );
		$this->assertFalse( $pref_res['items_retained'] );
		$this->assertTrue( $pref_res['done'] );
		$this->assertFalse( $disclosure->acknowledged( $this->alice, 'ai-client', 'demo', '1' ) );
		$this->assertTrue( $disclosure->acknowledged( $this->bob, 'ai-client', 'demo', '1' ) );

		// Repeating erasure is a clean no-op.
		foreach ( array_keys( $erasers ) as $slug ) {
			if ( ! str_starts_with( $slug, 'aiw-' ) ) {
				continue;
			}

			$repeat = $erasers[ $slug ]['callback']( 'alice-privacy@example.test', 1 );
			$this->assertFalse( $repeat['items_removed'], $slug );
			$this->assertFalse( $repeat['items_retained'], $slug );
			$this->assertTrue( $repeat['done'], $slug );
		}
	}

	/**
	 * Open reservations (reserved and sent) stay intact during erasure so settlement and counters
	 * never break; counters are deleted only after settlement and a follow-up erasure completes.
	 */
	public function test_open_reservations_are_retained_until_settled_without_breaking_settlement(): void {
		global $wpdb;

		$ledger = $this->ledger();
		// One settled attempt, one open sent attempt, and one open reserved attempt for Alice.
		$settled_id = $this->seed_settled_request( $this->alice, 'req-alice-done', 'idem-done', 1000, '2026-12-29 11:00:00' );
		$sent_res   = $ledger->reserve( $this->reservation_request( $this->alice, 'req-alice-sent', 'idem-sent' ) );
		$sent_lease = $ledger->acquire_and_mark_sent( $sent_res, 30 );
		// Release lock? No: reserve a second non-costed reserved attempt so we test both states open simultaneously.
		$reserved_fake = $ledger->reserve( $this->reservation_request( $this->alice, 'req-alice-reserved', 'idem-res', false ) );

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );

		// First erasure pass: settled row is anonymised, open attempts and counters are retained and NOT done.
		$req_first = $erasers['aiw-ai-requests']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $req_first['items_removed'] );
		$this->assertTrue( $req_first['items_retained'] );
		$this->assertFalse( $req_first['done'] );
		$this->assertNotEmpty( $req_first['messages'] );

		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', $settled_id ) ) );
		$this->assertSame( $this->alice, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', $sent_res->attempt_id ) ) );
		$this->assertSame( $this->alice, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', $reserved_fake->attempt_id ) ) );

		$cnt_first = $erasers['aiw-ai-counters']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertFalse( $cnt_first['items_removed'] );
		$this->assertTrue( $cnt_first['items_retained'] );
		// Done for now, so WordPress stops asking; the daily job finishes it.
		$this->assertTrue( $cnt_first['done'] );
		$this->assertSame( array( $this->alice ), get_option( 'aiw_pending_erasures' ) );
		$this->assertNotEmpty( $cnt_first['messages'] );
		$this->assertGreaterThan( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE scope_type = 'user' AND scope_id = %d", $wpdb->prefix . 'aiw_ai_counters', $this->alice ) ) );

		// Settlement and release still succeed cleanly using Alice's user counter!
		$settlement = $ledger->settle( $sent_lease, SettlementInput::succeeded( new TokenUsage( 400, 400 ), 50 ) );
		$this->assertTrue( $settlement->applied );
		$this->assertTrue( $ledger->release( $reserved_fake ) );

		$user_counter = $wpdb->get_row( $wpdb->prepare( "SELECT spent_micros, reserved_micros FROM %i WHERE scope_type = 'user' AND scope_id = %d", $wpdb->prefix . 'aiw_ai_counters', $this->alice ) );
		$this->assertSame( 0, (int) $user_counter->reserved_micros );
		$this->assertSame( 1800, (int) $user_counter->spent_micros ); // 1000 earlier settled + 800 just settled.

		// Re-run erasure now that open reservations have settled: everything finishes cleanly.
		$req_second = $erasers['aiw-ai-requests']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $req_second['items_removed'] );
		$this->assertTrue( $req_second['items_retained'] );
		$this->assertTrue( $req_second['done'] );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_ai_requests', $this->alice ) ) );
		$this->assertSame( 800, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT cost_micros FROM %i WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', $sent_res->attempt_id ) ) );

		$cnt_second = $erasers['aiw-ai-counters']['callback']( 'alice-privacy@example.test', 1 );
		$this->assertTrue( $cnt_second['items_removed'] );
		$this->assertFalse( $cnt_second['items_retained'] );
		$this->assertTrue( $cnt_second['done'] );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE scope_type IN (%s, %s) AND scope_id = %d', $wpdb->prefix . 'aiw_ai_counters', 'user', 'rate', $this->alice ) ) );
	}

	/**
	 * Erasing a user with an unresolved attempt still lets its late reply correct the site total.
	 */
	public function test_late_reply_after_erasure_corrects_the_site_total(): void {
		global $wpdb;

		$lease      = $this->ledger()->acquire_and_mark_sent( $this->ledger()->reserve( $this->reservation_request( $this->alice, 'req-late', 'idem-late' ) ), 30 );
		$this->now += 200;
		( new Recovery( new LedgerTransaction(), $this->clock() ) )->run();
		Kernel::on_remove_user_from_blog( $this->alice, get_current_blog_id() );

		$this->assertTrue( $this->ledger()->settle( $lease, SettlementInput::succeeded( new TokenUsage( 100, 200 ), 40 ) )->applied );
		$this->assertSame( 300, (int) $wpdb->get_var( $wpdb->prepare( "SELECT spent_micros FROM %i WHERE scope_type = 'site'", $wpdb->prefix . 'aiw_ai_counters' ) ) );
	}

	/**
	 * A failed page during export or erasure reports done => false so WordPress can retry.
	 */
	public function test_failed_page_reports_not_done(): void {
		$this->seed_diagnostic( $this->alice, 'Should fail', '2026-12-20 10:00:00' );

		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );

		$fail = static fn( string $sql ): string => str_contains( $sql, 'aiw_diagnostic_log' ) ? 'SELECT * FROM aiw_nonexistent_table_505' : $sql;

		add_filter( 'query', $fail );
		try {
			$export_res = $exporters['aiw-diagnostic-log']['callback']( 'alice-privacy@example.test', 1 );
			$erase_res  = $erasers['aiw-diagnostic-log']['callback']( 'alice-privacy@example.test', 1 );
		} finally {
			remove_filter( 'query', $fail );
		}

		$this->assertSame( array(), $export_res['data'] );
		$this->assertFalse( $export_res['done'] );

		$this->assertFalse( $erase_res['items_removed'] );
		$this->assertTrue( $erase_res['items_retained'] );
		$this->assertNotEmpty( $erase_res['messages'] );
		$this->assertFalse( $erase_res['done'] );
	}

	/**
	 * Deleting a WordPress user triggers the same clean-up across all tables and preferences.
	 */
	public function test_user_deletion_runs_privacy_cleanup_and_handles_open_reservations_safely(): void {
		global $wpdb;

		$queued_uuid = $this->seed_job( $this->alice, 'queued', '2026-12-20 10:00:00' );
		$audit       = Kernel::container()->get( AuditLog::class );
		assert( $audit instanceof AuditLog );
		$audit->record( $this->alice, 'settings.updated', new ObjectRef( 'settings', 'demo' ), array( 'k' => 'v' ), array( 'k' => 'v2' ) );
		$this->seed_diagnostic( $this->alice, 'Alice log', '2026-12-20 10:00:00' );
		$this->seed_settled_request( $this->alice, 'req-alice-del', 'idem-del', 1500, '2026-12-20 10:00:00' );
		$this->seed_settled_request( $this->bob, 'req-bob-stay', 'idem-bob-stay', 2200, '2026-12-20 10:00:00' );

		$disclosure = new Disclosure( $audit );
		$disclosure->acknowledge( $this->alice, 'ai-client', 'demo', '1' );
		$disclosure->acknowledge( $this->bob, 'ai-client', 'demo', '1' );

		wp_delete_user( $this->alice );
		$deleted_id  = $this->alice;
		$this->alice = 0;

		$this->assertSame( 'cancelled', $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE uuid = %s', $wpdb->prefix . 'aiw_jobs', $queued_uuid ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_jobs', $deleted_id ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE actor_id = %d', $wpdb->prefix . 'aiw_audit_log', $deleted_id ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_diagnostic_log', $deleted_id ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_ai_requests', $deleted_id ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE scope_type IN (%s, %s) AND scope_id = %d', $wpdb->prefix . 'aiw_ai_counters', 'user', 'rate', $deleted_id ) ) );
		$this->assertFalse( $disclosure->acknowledged( $deleted_id, 'ai-client', 'demo', '1' ) );

		// Bob's data is untouched.
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_ai_requests', $this->bob ) ) );
		$this->assertTrue( $disclosure->acknowledged( $this->bob, 'ai-client', 'demo', '1' ) );

		// Deleting a user who still has an open reservation does not loop infinitely or break settlement.
		$charlie = self::factory()->user->create( array( 'role' => 'editor' ) );
		$lease   = $this->ledger()->acquire_and_mark_sent( $this->ledger()->reserve( $this->reservation_request( $charlie, 'req-charlie-open', 'idem-charlie' ) ), 30 );
		$this->seed_diagnostic( $charlie, 'Charlie diag', '2026-12-20 10:00:00' );

		wp_delete_user( $charlie );

		// Diagnostics were deleted, but open reservation and user counter stayed so settlement succeeds.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_diagnostic_log', $charlie ) ) );
		$this->assertSame( $charlie, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', $lease->reservation->attempt_id ) ) );
		$this->assertTrue( $this->ledger()->settle( $lease, SettlementInput::succeeded( new TokenUsage( 200, 200 ), 40 ) )->applied );

		// The deleted user cannot be looked up again: the daily job must finish the clean-up.
		$this->assertContains( $charlie, get_option( 'aiw_pending_erasures' ) );
		Kernel::schedule_privacy_purge();
		$queue = Kernel::container()->get( JobQueue::class );
		$uuid  = $queue->run_recurring( 'core.privacy_purge' );
		$queue->run_job( (string) $uuid );
		$this->assertNotContains( $charlie, get_option( 'aiw_pending_erasures' ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $wpdb->prefix . 'aiw_ai_requests', $charlie ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE scope_type IN (%s, %s) AND scope_id = %d', $wpdb->prefix . 'aiw_ai_counters', 'user', 'rate', $charlie ) ) );
	}

	/**
	 * Purge respects unset defaults, purges only expired eligible rows, protects open/unresolved/blocking
	 * rows and the execution lock row, and is safe to retry and repeat.
	 */
	public function test_purge_respects_unset_defaults_protects_ledger_invariants_and_is_idempotent(): void {
		global $wpdb;

		$old_time    = '2025-01-01 00:00:00';
		$recent_time = '2026-12-28 00:00:00';

		// Jobs: old finished vs old queued/running vs recent finished.
		$old_done_job    = $this->seed_job( $this->alice, 'succeeded', $old_time, $old_time );
		$old_queued_job  = $this->seed_job( $this->alice, 'queued', $old_time );
		$old_running_job = $this->seed_job( $this->alice, 'running', $old_time );
		$recent_done_job = $this->seed_job( $this->alice, 'succeeded', $recent_time, $recent_time );

		// Audit log: old vs recent.
		$wpdb->insert(
			$wpdb->prefix . 'aiw_audit_log',
			array(
				'created_at'  => $old_time,
				'actor_id'    => $this->alice,
				'action'      => 'old.action',
				'object_type' => 'settings',
				'object_id'   => 'demo',
			)
		);
		$old_audit_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$wpdb->prefix . 'aiw_audit_log',
			array(
				'created_at'  => $recent_time,
				'actor_id'    => $this->alice,
				'action'      => 'recent.action',
				'object_type' => 'settings',
				'object_id'   => 'demo',
			)
		);
		$recent_audit_id = (int) $wpdb->insert_id;

		// Diagnostic log: old (even with past expires_at!) vs recent.
		$old_diag_id    = $this->seed_diagnostic( $this->alice, 'Old diag', $old_time, '2025-01-15 00:00:00' );
		$recent_diag_id = $this->seed_diagnostic( $this->alice, 'Recent diag', $recent_time, '2027-01-15 00:00:00' );

		// AI requests: old settled, old released, old reserved, old sent, old unresolved, old blocking, old lock-holder, recent settled.
		$old_settled_id     = $this->insert_raw_request( $this->alice, 'settled', 0, '2025-01', '2025-01-01', $old_time, $old_time );
		$old_released_id    = $this->insert_raw_request( $this->alice, 'released', 0, '2025-01', '2025-01-01', $old_time, $old_time );
		$old_reserved_id    = $this->insert_raw_request( $this->alice, 'reserved', 0, '2025-02', '2025-02-01', $old_time, null );
		$old_sent_id        = $this->insert_raw_request( $this->alice, 'sent', 0, '2025-03', '2025-03-01', $old_time, null );
		$old_unresolved_id  = $this->insert_raw_request( $this->alice, 'unresolved', 1, '2025-04', '2025-04-01', $old_time, $old_time );
		$old_blocking_id    = $this->insert_raw_request( $this->alice, 'settled', 1, '2025-05', '2025-05-01', $old_time, $old_time );
		$old_lock_holder_id = $this->insert_raw_request( $this->alice, 'settled', 0, '2025-01', '2025-01-01', $old_time, $old_time );
		$recent_settled_id  = $this->insert_raw_request( $this->alice, 'settled', 0, '2026-12', '2026-12-28', $recent_time, $recent_time );

		// AI counters: lock row (with old updated_at and pointing at old_lock_holder_id), current site period (with old updated_at!), old closed site/user/rate counters,
		// old site counter with unresolved attempt, old user counter with reserved_micros > 0.
		$wpdb->update(
			$wpdb->prefix . 'aiw_ai_counters',
			array(
				'holder_attempt_id' => $old_lock_holder_id,
				'updated_at'        => $old_time,
			),
			array(
				'scope_type' => 'lock',
				'scope_id'   => 0,
				'period_key' => '',
			)
		);
		$this->insert_counter( 'site', 0, '2026-12', 500, 0, 0, $old_time ); // Current month -> MUST NOT purge!
		$this->insert_counter( 'site', 0, '2025-01', 500, 0, 0, $old_time ); // Old closed month -> purge.
		$this->insert_counter( 'site', 0, '2025-04', 500, 0, 0, $old_time ); // Has unresolved attempt -> MUST NOT purge!
		$this->insert_counter( 'user', $this->alice, '2025-01-01', 500, 0, 0, $old_time ); // Old closed -> purge.
		$this->insert_counter( 'user', $this->alice, '2025-02-01', 0, 1000, 0, $old_time ); // reserved_micros > 0 -> MUST NOT purge!
		$this->insert_counter( 'rate', $this->alice, '2025-01-01 00:00', 0, 0, 5, $old_time ); // Old rate -> purge.

		// 1. Default unset settings: PurgeJob purges NOTHING (not even 2-year-old diagnostic_log rows!).
		$runner = $this->purge_runner( 2 );
		$job    = new PurgeJob( $runner );
		$out    = $job->handle( new JobContext( wp_generate_uuid4(), PurgeJob::TYPE, array(), null, 1 ) );
		$this->assertSame( JobOutcomeType::Done, $out->type );
		$this->assertSame( 1, $this->count_where( 'aiw_jobs', 'uuid', $old_done_job ) );
		$this->assertSame( 1, $this->count_where( 'aiw_audit_log', 'id', $old_audit_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_diagnostic_log', 'id', $old_diag_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_ai_requests', 'id', $old_settled_id ) );

		// 2. Configure explicit 30-day retention for all 5 tables.
		$settings = Kernel::container()->get( Settings::class );
		assert( $settings instanceof Settings );
		$settings->update(
			RetentionSettings::MODULE,
			array(
				RetentionSettings::JOBS_DAYS           => 30,
				RetentionSettings::AUDIT_LOG_DAYS      => 30,
				RetentionSettings::DIAGNOSTIC_LOG_DAYS => 30,
				RetentionSettings::AI_REQUESTS_DAYS    => 30,
				RetentionSettings::AI_COUNTERS_DAYS    => 30,
			),
			$this->admin
		);

		// 3. Inject a transient failure on diagnostic_log to test retry safety.
		$fail = static fn( string $sql ): string => str_contains( $sql, 'DELETE FROM' ) && str_contains( $sql, 'aiw_diagnostic_log' ) ? 'DELETE FROM aiw_nonexistent_505' : $sql;
		add_filter( 'query', $fail );
		try {
			$runner->run_batch();
			$this->fail( 'Expected purge failure to propagate for retry.' );
		} catch ( RuntimeException ) {
			// Expected.
			$this->addToAssertionCount( 1 );
		} finally {
			remove_filter( 'query', $fail );
		}

		// 4. Retry via PurgeJob until Done (batch size 2 exercises continuation).
		$cursor = array();
		$guard  = 0;
		do {
			$outcome = $job->handle( new JobContext( wp_generate_uuid4(), PurgeJob::TYPE, array(), null, 1, $cursor ) );
			$cursor  = $outcome->cursor;
			++$guard;
		} while ( JobOutcomeType::Continue === $outcome->type && $guard < 10 );

		$this->assertSame( JobOutcomeType::Done, $outcome->type );

		// Jobs: old finished purged; old queued/running and recent finished kept.
		$this->assertSame( 0, $this->count_where( 'aiw_jobs', 'uuid', $old_done_job ) );
		$this->assertSame( 1, $this->count_where( 'aiw_jobs', 'uuid', $old_queued_job ) );
		$this->assertSame( 1, $this->count_where( 'aiw_jobs', 'uuid', $old_running_job ) );
		$this->assertSame( 1, $this->count_where( 'aiw_jobs', 'uuid', $recent_done_job ) );

		// Audit & diagnostic logs: old purged, recent kept.
		$this->assertSame( 0, $this->count_where( 'aiw_audit_log', 'id', $old_audit_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_audit_log', 'id', $recent_audit_id ) );
		$this->assertSame( 0, $this->count_where( 'aiw_diagnostic_log', 'id', $old_diag_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_diagnostic_log', 'id', $recent_diag_id ) );

		// AI requests: old settled & released purged; reserved, sent, unresolved, blocking, lock-holder, recent all kept.
		$this->assertSame( 0, $this->count_where( 'aiw_ai_requests', 'id', $old_settled_id ) );
		$this->assertSame( 0, $this->count_where( 'aiw_ai_requests', 'id', $old_released_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_ai_requests', 'id', $old_reserved_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_ai_requests', 'id', $old_sent_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_ai_requests', 'id', $old_unresolved_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_ai_requests', 'id', $old_blocking_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_ai_requests', 'id', $old_lock_holder_id ) );
		$this->assertSame( 1, $this->count_where( 'aiw_ai_requests', 'id', $recent_settled_id ) );

		// AI counters: lock row, current month site counter, unresolved site counter, reserved user counter all kept; old closed purged.
		$this->assertSame( 1, $this->count_counter( 'lock', 0, '' ) );
		$this->assertSame( 1, $this->count_counter( 'site', 0, '2026-12' ) );
		$this->assertSame( 0, $this->count_counter( 'site', 0, '2025-01' ) );
		$this->assertSame( 1, $this->count_counter( 'site', 0, '2025-04' ) );
		$this->assertSame( 0, $this->count_counter( 'user', $this->alice, '2025-01-01' ) );
		$this->assertSame( 1, $this->count_counter( 'user', $this->alice, '2025-02-01' ) );
		$this->assertSame( 0, $this->count_counter( 'rate', $this->alice, '2025-01-01 00:00' ) );

		// 5. Repeat purge is an idempotent no-op.
		$repeat = $runner->run_batch();
		$this->assertFalse( $repeat['has_more'] );
		$this->assertSame( 0, array_sum( $repeat['deleted'] ) );
	}

	/**
	 * Builds a PrivacyCoordinator with a configurable page size.
	 *
	 * @param int $per_page Page size.
	 * @return PrivacyCoordinator
	 */
	private function coordinator( int $per_page ): PrivacyCoordinator {
		$jobs   = Kernel::container()->get( JobQueue::class );
		$logger = Kernel::container()->get( Logger::class );
		assert( $jobs instanceof JobQueue && $logger instanceof Logger );

		return new PrivacyCoordinator(
			array(
				new JobsPrivacy( $jobs ),
				new AuditLogPrivacy(),
				new DiagnosticLogPrivacy(),
				new AiRequestsPrivacy( new LedgerTransaction() ),
				new AiCountersPrivacy( new LedgerTransaction(), $this->clock() ),
				new DisclosurePrivacy(),
			),
			$logger,
			$per_page
		);
	}

	/**
	 * Builds a PurgeRunner on the controlled clock.
	 *
	 * @param int $batch_size Batch size.
	 * @return PurgeRunner
	 */
	private function purge_runner( int $batch_size ): PurgeRunner {
		$jobs     = Kernel::container()->get( JobQueue::class );
		$settings = Kernel::container()->get( Settings::class );
		$logger   = Kernel::container()->get( Logger::class );
		assert( $jobs instanceof JobQueue && $settings instanceof Settings && $logger instanceof Logger );

		return new PurgeRunner(
			new RetentionSettings( $settings ),
			array(
				new JobsPrivacy( $jobs ),
				new AuditLogPrivacy(),
				new DiagnosticLogPrivacy(),
				new AiRequestsPrivacy( new LedgerTransaction() ),
				new AiCountersPrivacy( new LedgerTransaction(), $this->clock() ),
			),
			$logger,
			fn(): int => $this->now,
			$batch_size
		);
	}

	/**
	 * Controlled UTC clock.
	 *
	 * @return PeriodClock
	 */
	private function clock(): PeriodClock {
		return new PeriodClock( fn(): int => $this->now, static fn(): DateTimeZone => new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Ledger on the controlled clock.
	 *
	 * @return BudgetLedger
	 */
	private function ledger(): BudgetLedger {
		return new BudgetLedger( new BudgetConfigStore(), new CostCalculator(), new LedgerTransaction(), $this->clock() );
	}

	/**
	 * Builds a reservation request for a user.
	 *
	 * @param int         $user_id User id.
	 * @param string      $uuid    Request uuid.
	 * @param string|null $key     Idempotency key.
	 * @param bool        $costed  Whether costed.
	 * @return ReservationRequest
	 */
	private function reservation_request( int $user_id, string $uuid, ?string $key = null, bool $costed = true ): ReservationRequest {
		$price = $costed ? new Price( 1000000, 1000000, '2026-12-01' ) : null;
		$model = new ModelInfo( $costed ? 'ai-client' : 'fake', 'provider', 'model-a', array( 'text_generation' ), $price );

		return new ReservationRequest( $uuid, 1, 'core', new AiRequest( 'content.draft', $user_id, '', '', 1000, idempotencyKey: $key, context: array( 'post_id' => 1 ) ), $model, $costed, $price );
	}

	/**
	 * Seeds a job row directly and returns its uuid.
	 *
	 * @param int         $user_id     User id.
	 * @param string      $status      Job status.
	 * @param string      $created_at  Created UTC datetime.
	 * @param string|null $finished_at Finished UTC datetime.
	 * @return string
	 */
	private function seed_job( int $user_id, string $status, string $created_at, ?string $finished_at = null ): string {
		global $wpdb;

		$uuid = wp_generate_uuid4();
		$wpdb->insert(
			$wpdb->prefix . 'aiw_jobs',
			array(
				'uuid'         => $uuid,
				'module'       => 'core',
				'type'         => 'core.test_job',
				'args'         => '{}',
				'user_id'      => $user_id,
				'status'       => $status,
				'attempts'     => 'queued' === $status ? 0 : 1,
				'max_attempts' => 3,
				'lease_until'  => 'running' === $status ? '2026-12-29 13:00:00' : null,
				'cursor'       => null,
				'progress'     => 'succeeded' === $status ? 100 : 0,
				'error'        => 'failed' === $status ? 'Sample error' : null,
				'created_at'   => $created_at,
				'updated_at'   => $created_at,
				'finished_at'  => $finished_at,
			)
		);

		return $uuid;
	}

	/**
	 * Seeds a diagnostic log entry and returns its id.
	 *
	 * @param int    $user_id    User id.
	 * @param string $message    Message.
	 * @param string $created_at Created UTC datetime.
	 * @param string $expires_at Expires UTC datetime.
	 * @return int
	 */
	private function seed_diagnostic( int $user_id, string $message, string $created_at, string $expires_at = '2027-01-10 00:00:00' ): int {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'aiw_diagnostic_log',
			array(
				'created_at' => $created_at,
				'user_id'    => $user_id,
				'level'      => 'warning',
				'channel'    => 'test',
				'message'    => $message,
				'context'    => '{"info":"detail"}',
				'expires_at' => $expires_at,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Seeds a settled request and matching user/site/rate counters.
	 *
	 * @param int    $user_id    User id.
	 * @param string $uuid       Request uuid.
	 * @param string $key        Idempotency key.
	 * @param int    $cost       Cost in micro-USD.
	 * @param string $created_at UTC datetime.
	 * @return int Inserted attempt id.
	 */
	private function seed_settled_request( int $user_id, string $uuid, string $key, int $cost, string $created_at ): int {
		global $wpdb;

		$site_period = substr( $created_at, 0, 7 );
		$user_period = substr( $created_at, 0, 10 );
		$rate_period = substr( $created_at, 0, 16 );

		$wpdb->insert(
			$wpdb->prefix . 'aiw_ai_requests',
			array(
				'request_uuid'     => $uuid,
				'attempt_no'       => 1,
				'idempotency_key'  => $key,
				'user_id'          => $user_id,
				'module'           => 'core',
				'task'             => 'content.draft',
				'adapter'          => 'ai-client',
				'provider'         => 'provider',
				'model'            => 'model-a',
				'state'            => 'settled',
				'outcome'          => 'succeeded',
				'reserved_micros'  => $cost,
				'cost_micros'      => $cost,
				'cost_source'      => 'reported',
				'input_tokens'     => 100,
				'output_tokens'    => 200,
				'site_period'      => $site_period,
				'user_period'      => $user_period,
				'context_manifest' => '{"source":"editor"}',
				'latency_ms'       => 120,
				'created_at'       => $created_at,
				'sent_at'          => $created_at,
				'settled_at'       => $created_at,
				'expires_at'       => $created_at,
				'costed'           => 1,
				'blocking'         => 0,
			)
		);
		$id = (int) $wpdb->insert_id;

		$this->insert_counter( 'site', 0, $site_period, $cost, 0, 0, $created_at );
		$this->insert_counter( 'user', $user_id, $user_period, $cost, 0, 0, $created_at );
		$this->insert_counter( 'rate', $user_id, $rate_period, 0, 0, 1, $created_at );

		return $id;
	}

	/**
	 * Inserts a raw ai_requests row for purge matrix tests.
	 *
	 * @param int         $user_id     User id.
	 * @param string      $state       State.
	 * @param int         $blocking    Blocking flag (0 or 1).
	 * @param string      $site_period Site period.
	 * @param string      $user_period User period.
	 * @param string      $created_at  Created UTC datetime.
	 * @param string|null $settled_at  Settled UTC datetime.
	 * @return int Inserted id.
	 */
	private function insert_raw_request( int $user_id, string $state, int $blocking, string $site_period, string $user_period, string $created_at, ?string $settled_at ): int {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'aiw_ai_requests',
			array(
				'request_uuid'    => wp_generate_uuid4(),
				'attempt_no'      => 1,
				'user_id'         => $user_id,
				'module'          => 'core',
				'task'            => 'content.draft',
				'adapter'         => 'ai-client',
				'provider'        => 'provider',
				'model'           => 'model-a',
				'state'           => $state,
				'reserved_micros' => 1000,
				'cost_micros'     => 'settled' === $state || 'unresolved' === $state ? 1000 : null,
				'cost_source'     => 'unresolved' === $state ? 'provisional' : 'reported',
				'site_period'     => $site_period,
				'user_period'     => $user_period,
				'created_at'      => $created_at,
				'settled_at'      => $settled_at,
				'costed'          => 1,
				'blocking'        => $blocking,
				'block_reason'    => 1 === $blocking ? 'unrecorded_outcome' : null,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Inserts or replaces an ai_counters row.
	 *
	 * @param string $scope_type Scope type.
	 * @param int    $scope_id   Scope id.
	 * @param string $period_key Period key.
	 * @param int    $spent      Spent micros.
	 * @param int    $reserved   Reserved micros.
	 * @param int    $count      Request count.
	 * @param string $updated_at Updated UTC datetime.
	 * @return void
	 */
	private function insert_counter( string $scope_type, int $scope_id, string $period_key, int $spent, int $reserved, int $count, string $updated_at ): void {
		global $wpdb;

		$wpdb->replace(
			$wpdb->prefix . 'aiw_ai_counters',
			array(
				'scope_type'        => $scope_type,
				'scope_id'          => $scope_id,
				'period_key'        => $period_key,
				'spent_micros'      => $spent,
				'reserved_micros'   => $reserved,
				'request_count'     => $count,
				'holder_attempt_id' => 0,
				'updated_at'        => $updated_at,
			)
		);
	}

	/**
	 * Counts rows in a prefixed table matching one column value.
	 *
	 * @param string     $table  Unprefixed table name (with aiw_).
	 * @param string     $column Column name.
	 * @param int|string $value  Value to match.
	 * @return int
	 */
	private function count_where( string $table, string $column, int|string $value ): int {
		global $wpdb;

		if ( is_int( $value ) ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i = %d', $wpdb->prefix . $table, $column, $value ) );
		}

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i = %s', $wpdb->prefix . $table, $column, $value ) );
	}

	/**
	 * Counts a specific counter row.
	 *
	 * @param string $scope_type Scope type.
	 * @param int    $scope_id   Scope id.
	 * @param string $period_key Period key.
	 * @return int
	 */
	private function count_counter( string $scope_type, int $scope_id, string $period_key ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE scope_type = %s AND scope_id = %d AND period_key = %s',
				$wpdb->prefix . 'aiw_ai_counters',
				$scope_type,
				$scope_id,
				$period_key
			)
		);
	}

	/**
	 * Empties all five milestone tables.
	 *
	 * @return void
	 */
	private function wipe_tables(): void {
		global $wpdb;

		foreach ( array( 'aiw_jobs', 'aiw_audit_log', 'aiw_diagnostic_log', 'aiw_ai_requests', 'aiw_ai_counters' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . $table ) );
		}
	}
}
