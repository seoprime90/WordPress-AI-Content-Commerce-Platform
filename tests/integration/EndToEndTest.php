<?php
/**
 * AIW-802: install, configure, request, record, erase.
 *
 * Everything is the kernel's own wiring: REST server, job queue on Action Scheduler, gateway, ledger,
 * AI Client adapter, recovery job and privacy callbacks. The only stand-ins are the fake AI Client
 * provider, whose HTTP calls are intercepted, and the job handler an add-on would supply.
 *
 * @package Aiw
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName, WordPress.DB.DirectDatabaseQuery

namespace Aiw\Tests\Integration;

use ActionScheduler;
use Aiw\Contracts\Ai\AiGateway;
use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobHandler;
use Aiw\Contracts\Jobs\JobOutcome;
use Aiw\Contracts\Jobs\JobQueue;
use Aiw\Core\Jobs\ActionSchedulerDriver;
use Aiw\Core\Jobs\JobDriver;
use Aiw\Gateway\Budget\RecoveryJob;
use Aiw\Kernel;
use Aiw\Tests\Fixtures\AiClient\FakeAiClientProvider;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WP_REST_Request;
use WP_REST_Response;

/**
 * One request through its whole life, and the ways it must stop.
 */
final class EndToEndTest extends RealTablesTestCase {

	private const KEY    = 'aiw-fake-key-not-real';
	private const PROMPT = 'CANARY-PROMPT-9f3a';
	private const ANSWER = 'CANARY-ANSWER-7c1d';
	private const JOB    = 'demo.summarize';
	private const TABLES = array( 'jobs', 'audit_log', 'diagnostic_log', 'ai_requests', 'ai_counters' );

	/**
	 * Generation requests the fake provider received.
	 *
	 * @var int
	 */
	private int $sent = 0;

	/**
	 * What the ledger held at the moment of each generation request.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $at_dispatch = array();

	/**
	 * HTTP status of the fake provider's generation reply.
	 *
	 * @var int
	 */
	private int $status = 200;

	/**
	 * Token usage it reports, or null for none.
	 *
	 * @var array{int, int}|null
	 */
	private ?array $usage = array( 7, 3 );

	/**
	 * While true, every query on the request ledger fails, as if the database went away after the provider answered.
	 *
	 * @var bool
	 */
	private bool $database_lost = false;

	/**
	 * Whether to lose the database as soon as the provider is called.
	 *
	 * @var bool
	 */
	private bool $lose_database_on_dispatch = false;

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * A fresh installation: no plugin tables, options or capabilities beforehand.
	 */
	public function set_up() {
		global $wpdb, $wp_rest_server;

		parent::set_up();

		foreach ( self::TABLES as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'aiw_' . $table ) );
		}
		delete_option( 'aiw_schema_state' );
		Kernel::activate();

		AiClient::defaultRegistry()->setProviderRequestAuthentication( FakeAiClientProvider::class, new ApiKeyRequestAuthentication( self::KEY ) );
		AiClient::getCache()->clear();
		delete_transient( 'aiw_ai_models' );

		$this->sent                      = 0;
		$this->at_dispatch               = array();
		$this->status                    = 200;
		$this->usage                     = array( 7, 3 );
		$this->database_lost             = false;
		$this->lose_database_on_dispatch = false;
		add_filter( 'pre_http_request', array( $this, 'provider' ), 10, 3 );
		add_filter( 'query', array( $this, 'database' ) );

		Kernel::container()->get( JobQueue::class )->register( self::JOB, $this->handler() );

		$wp_rest_server = null;
		rest_get_server();
		$this->admin = $this->login( 'administrator' );
	}

	/**
	 * Accepts every warning shown, as a screen would.
	 */
	private function acknowledge_warnings(): void {
		foreach ( $this->call( 'GET', '/ai/disclosure' )->get_data()['warnings'] as $warning ) {
			$this->assertSame( 200, $this->call( 'POST', '/ai/disclosure/acknowledge', array_intersect_key( $warning, array_flip( array( 'adapter', 'provider', 'revision' ) ) ) )->get_status() );
		}
	}

	/**
	 * Leaves the tables installed and empty, and no settings.
	 */
	public function tear_down() {
		global $wpdb, $wp_rest_server;

		remove_filter( 'pre_http_request', array( $this, 'provider' ), 10 );
		remove_filter( 'query', array( $this, 'database' ) );

		foreach ( array( 'jobs', 'audit_log', 'diagnostic_log', 'ai_requests' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_' . $table ) );
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE scope_type <> %s', $wpdb->prefix . 'aiw_ai_counters', 'lock' ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET holder_attempt_id = 0, holder_token = NULL, held_since = NULL', $wpdb->prefix . 'aiw_ai_counters' ) );

		foreach ( array( 'aiw_ai_policy', 'aiw_ai_prices', 'aiw_ai_budgets', 'aiw_pending_erasures' ) as $option ) {
			delete_option( $option );
		}

		delete_transient( 'aiw_ai_models' );
		AiClient::getCache()->clear();
		$wp_rest_server = null;
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Configure over REST, run a queued job and a test request, read the records, then erase the user.
	 */
	public function test_full_lifecycle() {
		$this->configure();

		$post = self::factory()->post->create( array( 'post_content' => self::PROMPT ) );
		$uuid = $this->dispatch_job( $post, $this->admin );

		$this->assertSame( 'queued', $this->call( 'GET', '/jobs/' . $uuid )->get_data()['state'] );
		$this->assertSame( 0, $this->sent, 'Dispatching must not call the provider.' );

		$this->work( $uuid );

		// Reserved and locked before the provider heard anything.
		$this->assertCount( 1, $this->at_dispatch );
		$before = $this->at_dispatch[0];
		$this->assertSame( 'sent', $before['row']['state'] );
		$this->assertGreaterThan( 0, (int) $before['row']['reserved_micros'] );
		$this->assertSame( $before['row']['reserved_micros'], $before['site']['reserved_micros'] );
		$this->assertSame( '0', $before['site']['spent_micros'] );
		$this->assertSame( $before['row']['id'], $before['lock']['holder_attempt_id'] );

		// The normalized answer reached the job's owner of the work.
		$this->assertSame( self::ANSWER, get_post_meta( $post, '_demo_summary', true ) );

		// Settled at the reported usage: 7 input at $1 and 3 output at $2 per million.
		$row = $this->rows( 'ai_requests' )[0];
		$this->assertSame( array( 'settled', 'succeeded', '13', 'reported', '7', '3' ), array( $row['state'], $row['outcome'], $row['cost_micros'], $row['cost_source'], $row['input_tokens'], $row['output_tokens'] ) );
		$this->assert_money( 13 );

		// The same job delivered again does nothing.
		do_action( JobDriver::JOB_HOOK, $uuid );
		$this->assertSame( 1, $this->sent );

		// The synchronous route, once per idempotency key.
		$body     = array(
			'input'           => self::PROMPT,
			'idempotency_key' => 'e2e',
		);
		$response = $this->call( 'POST', '/ai/test-requests', $body );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::ANSWER, $response->get_data()['output'] );
		$this->assertSame( 'aiw_duplicate', $this->call( 'POST', '/ai/test-requests', $body )->get_data()['code'] );
		$this->assertSame( 2, $this->sent );
		$this->assert_money( 26 );

		// Final state over REST.
		$job = $this->call( 'GET', '/jobs/' . $uuid )->get_data();
		$this->assertSame( array( 'succeeded', 1, '' ), array( $job['state'], $job['attempts'], $job['error'] ) );
		$this->assertSame( array( 13, 13 ), array_column( $this->call( 'GET', '/ai/requests' )->get_data(), 'cost_micros' ) );
		$this->assertSame( 26, $this->call( 'GET', '/ai/budgets' )->get_data()['current']['spent_micros'] );
		$this->assertFalse( $this->call( 'GET', '/status' )->get_data()['spending_lock']['held'] );

		// Records exist, and none holds the prompt, the answer or the key.
		$audit = array_column( $this->rows( 'audit_log' ), 'action' );
		foreach ( array( 'ai_policy_updated', 'ai_prices_updated', 'ai_disclosure_acknowledged', 'ai_budgets_updated' ) as $action ) {
			$this->assertContains( $action, $audit );
		}
		$this->assertStringContainsString( $response->get_data()['request_uuid'], (string) wp_json_encode( $this->rows( 'diagnostic_log' ) ) );
		foreach ( self::TABLES as $table ) {
			$stored = (string) wp_json_encode( $this->rows( $table ) );
			foreach ( array( self::PROMPT, self::ANSWER, self::KEY ) as $secret ) {
				$this->assertStringNotContainsString( $secret, $stored, $table );
			}
		}

		$this->erase( get_userdata( $this->admin )->user_email );

		$rows = $this->rows( 'ai_requests' );
		$this->assertSame( array( '0', '0' ), array_column( $rows, 'user_id' ) );
		$this->assertSame( array( '13', '13' ), array_column( $rows, 'cost_micros' ) );
		$this->assertFalse( $this->call( 'GET', '/ai/disclosure' )->get_data()['acknowledged'] );
		$this->assert_money( 26 );
	}

	/**
	 * Each missing or broken gate stops the request before anything is reserved or sent.
	 */
	public function test_gates_refuse_before_any_reservation() {
		$send = fn(): string => (string) ( $this->call( 'POST', '/ai/test-requests', array( 'input' => self::PROMPT ) )->get_data()['code'] ?? 'sent' );

		$this->assertSame( 'aiw_no_policy', $send() );

		update_option( 'aiw_ai_policy', array( 'global' => array( 'models' => 'broken' ) ) );
		$this->assertSame( 'aiw_no_policy', $send() );

		$this->call( 'PUT', '/ai/policy', $this->policy() );
		$this->call( 'PUT', '/ai/prices', $this->prices() );
		$this->assertSame( 'aiw_disclosure_required', $send() );

		$this->acknowledge_warnings();
		$this->assertSame( 'aiw_budget_required', $send() );

		$this->budget( 1 );
		$this->assertSame( 'aiw_budget', $send() );

		$this->budget( 5000000 );
		foreach ( array( 0, $this->user( 'editor' ), $this->user( 'subscriber' ) ) as $user ) {
			wp_set_current_user( $user );
			$this->assertSame( 'aiw_forbidden', $send() );
		}

		// The queue is no way around the warning: this editor never accepted it.
		$uuid = $this->dispatch_job( self::factory()->post->create(), $this->user( 'editor' ) );
		$this->work( $uuid );
		wp_set_current_user( $this->admin );
		$job = $this->call( 'GET', '/jobs/' . $uuid )->get_data();
		$this->assertSame( array( 'failed', 'aiw_disclosure_required' ), array( $job['state'], $job['error'] ) );

		$this->assertSame( 0, $this->sent );
		$this->assertSame( array(), $this->rows( 'ai_requests' ) );
		$this->assert_money( 0 );
	}

	/**
	 * A provider error that may have been billed is charged its reservation and frees the lock.
	 */
	public function test_provider_failure_is_charged_and_releases_the_lock() {
		$this->configure();
		$this->status = 500;

		$response = $this->call( 'POST', '/ai/test-requests', array( 'input' => self::PROMPT ) );

		$this->assertSame( array( 502, 'aiw_provider' ), array( $response->get_status(), $response->get_data()['code'] ) );
		$row = $this->rows( 'ai_requests' )[0];
		$this->assertSame( array( 'settled', 'failed' ), array( $row['state'], $row['outcome'] ) );
		$this->assertGreaterThan( 0, (int) $row['reserved_micros'] );
		$this->assertSame( $row['reserved_micros'], $row['cost_micros'] );
		$this->assert_money( (int) $row['reserved_micros'] );

		// Neither the reply nor any record repeats what the provider echoed.
		$stored = (string) wp_json_encode( array( $response->get_data(), array_map( $this->rows( ... ), self::TABLES ) ) );
		$this->assertStringNotContainsString( self::KEY, $stored );
		$this->assertStringNotContainsString( self::PROMPT, $stored );
	}

	/**
	 * Without token counts the whole reservation is charged, never zero.
	 */
	public function test_unknown_usage_is_charged_the_reservation() {
		$this->configure();
		$this->usage = null;

		$data = $this->call( 'POST', '/ai/test-requests', array( 'input' => self::PROMPT ) )->get_data();

		$row = $this->rows( 'ai_requests' )[0];
		$this->assertNull( $data['usage'] );
		$this->assertSame( 'estimated', $data['cost_source'] );
		$this->assertGreaterThan( 0, $data['cost_micros'] );
		$this->assertSame( (string) $data['cost_micros'], $row['reserved_micros'] );
		$this->assertSame( array( 'settled', $row['reserved_micros'], 'estimated' ), array( $row['state'], $row['cost_micros'], $row['cost_source'] ) );
		$this->assert_money( $data['cost_micros'] );
	}

	/**
	 * A result that cannot be recorded keeps the lock; the scheduled recovery then charges and blocks.
	 */
	public function test_interrupted_settlement_is_recovered_and_blocks_until_resolved() {
		global $wpdb;

		$this->configure();
		$this->lose_database_on_dispatch = true;
		$interrupted                     = $this->call( 'POST', '/ai/test-requests', array( 'input' => self::PROMPT ) );
		$this->database_lost             = false;
		$this->lose_database_on_dispatch = false;

		$row = $this->rows( 'ai_requests' )[0];
		$this->assertSame( 'sent', $row['state'] );
		$this->assertSame( 200, $interrupted->get_status() );
		$this->assertNotEmpty( $interrupted->get_data()['warnings'] );
		$this->assertSame( 1, $this->sent );
		$this->assertSame( $row['id'], $this->ledger_snapshot()['lock']['holder_attempt_id'] );
		$send = fn(): WP_REST_Response => $this->call( 'POST', '/ai/test-requests', array( 'input' => self::PROMPT ) );
		$this->assertSame( 'aiw_busy', $send()->get_data()['code'] );

		// The deadline passes, then the kernel's recurring job runs.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s WHERE id = %d', $wpdb->prefix . 'aiw_ai_requests', gmdate( 'Y-m-d H:i:s', time() - 600 ), $row['id'] ) );
		do_action( JobDriver::RECURRING_HOOK, RecoveryJob::TYPE );

		$row      = $this->rows( 'ai_requests' )[0];
		$reserved = $row['reserved_micros'];
		$this->assertGreaterThan( 0, (int) $reserved );
		$this->assertSame( array( 'unresolved', 'provisional', '1', $reserved ), array( $row['state'], $row['cost_source'], $row['blocking'], $row['cost_micros'] ) );
		$this->assert_money( (int) $reserved );
		$this->assertSame( 'aiw_spending_lock', $send()->get_data()['code'] );
		$this->assertSame( 1, $this->sent, 'The uncertain request is never sent again.' );

		$resolved = $this->call(
			'POST',
			'/ai/reconciliations/' . $row['id'] . '/resolve',
			array(
				'resolution' => 'override',
				'note'       => 'Checked.',
			)
		);
		$this->assertTrue( $resolved->get_data()['unlocked'] );
		$row = $this->rows( 'ai_requests' )[0];
		$this->assertSame( array( 'settled', '0', $reserved ), array( $row['state'], $row['blocking'], $row['cost_micros'] ) );
		$this->assertSame( 200, $send()->get_status() );
		$this->assertSame( 2, $this->sent );
		$this->assert_money( (int) $reserved + 13 );
	}

	/**
	 * The fake provider's HTTP replies. Nothing leaves the process.
	 *
	 * @param mixed                $pre  Unused.
	 * @param array<string, mixed> $args Request.
	 * @param string               $url  Address.
	 * @return array<string, mixed>
	 */
	public function provider( $pre, array $args, string $url ): array {
		if ( str_ends_with( $url, '/models' ) ) {
			return $this->reply(
				200,
				array(
					'data' => array(
						array(
							'id'            => 'fake-alpha',
							'name'          => 'Alpha',
							'supports_json' => true,
						),
					),
				)
			);
		}

		++$this->sent;
		$this->at_dispatch[] = $this->ledger_snapshot();
		$this->database_lost = $this->lose_database_on_dispatch;

		$body = array(
			'id'      => 'chatcmpl-1',
			'model'   => 'fake-alpha',
			'choices' => array(
				array(
					'message'       => array(
						'role'    => 'assistant',
						'content' => self::ANSWER,
					),
					'finish_reason' => 'stop',
				),
			),
		);

		if ( null !== $this->usage ) {
			$body['usage'] = array(
				'prompt_tokens'     => $this->usage[0],
				'completion_tokens' => $this->usage[1],
				'total_tokens'      => array_sum( $this->usage ),
			);
		}

		// A provider that repeats the key and the prompt in its error.
		if ( $this->status >= 400 ) {
			$body = array( 'error' => array( 'message' => 'Rejected ' . self::KEY . ' for ' . self::PROMPT ) );
		}

		return $this->reply( $this->status, $body );
	}

	/**
	 * Breaks request-ledger queries while the database is "lost".
	 *
	 * @param string $sql Query.
	 * @return string
	 */
	public function database( string $sql ): string {
		global $wpdb;

		if ( $this->database_lost && str_contains( $sql, 'aiw_ai_requests' ) ) {
			$wpdb->suppress_errors( true );

			return 'SELECT * FROM aiw_lost_connection';
		}

		return $sql;
	}

	/**
	 * A job as an add-on module would write it: ids in the arguments, the gateway for the call.
	 *
	 * @return JobHandler
	 */
	private function handler(): JobHandler {
		return new class( Kernel::container()->get( AiGateway::class ) ) implements JobHandler {
			/**
			 * Keeps the gateway.
			 *
			 * @param AiGateway $gateway Gateway.
			 */
			public function __construct( private readonly AiGateway $gateway ) {
			}

			/**
			 * Summarizes a post.
			 *
			 * @param JobContext $job Job.
			 * @return JobOutcome
			 */
			public function handle( JobContext $job ): JobOutcome {
				$post = get_post( $job->args['post_id'] );

				try {
					$result = $this->gateway->run( new AiRequest( 'core.test', (int) $job->userId, 'Summarize.', $post->post_content . ' .', 256, idempotencyKey: $job->uuid ) );
				} catch ( GatewayError $error ) {
					return JobOutcome::fail( $error->error->value );
				}

				update_post_meta( $post->ID, '_demo_summary', $result->output );

				return JobOutcome::done();
			}
		};
	}

	/**
	 * Queues the job on the real queue.
	 *
	 * @param int $post Post.
	 * @param int $user Initiating user.
	 * @return string Job uuid.
	 */
	private function dispatch_job( int $post, int $user ): string {
		return Kernel::container()->get( JobQueue::class )->dispatch( self::JOB, array( 'post_id' => $post ), $user );
	}

	/**
	 * Has Action Scheduler run the one action scheduled for the job.
	 *
	 * @param string $uuid Job uuid.
	 */
	private function work( string $uuid ): void {
		$actions = as_get_scheduled_actions(
			array(
				'hook'   => JobDriver::JOB_HOOK,
				'args'   => array( $uuid ),
				'group'  => ActionSchedulerDriver::GROUP,
				'status' => 'pending',
			),
			'ids'
		);
		$this->assertCount( 1, $actions );

		ActionScheduler::runner()->process_action( reset( $actions ) );
	}

	/**
	 * Runs every registered exporter, then every eraser, as WordPress does.
	 *
	 * @param string $email Address.
	 */
	private function erase( string $email ): void {
		$exported = array();

		foreach ( array( 'exporters', 'erasers' ) as $kind ) {
			foreach ( apply_filters( 'wp_privacy_personal_data_' . $kind, array() ) as $id => $entry ) {
				if ( ! str_starts_with( $id, 'aiw-' ) ) {
					continue;
				}

				$page = 1;
				do {
					$result = $entry['callback']( $email, $page++ );
					$this->assertLessThan( 20, $page, $id . ' never finishes' );

					if ( 'exporters' === $kind && $result['data'] ) {
						$exported[ $id ] = true;
					}
				} while ( ! $result['done'] );
			}
		}

		$this->assertArrayHasKey( 'aiw-ai-requests', $exported );
	}

	/**
	 * Warning, policy, price and budget, over REST.
	 */
	private function configure(): void {
		$this->assertSame( 200, $this->call( 'PUT', '/ai/policy', $this->policy() )->get_status() );
		$this->acknowledge_warnings();
		$this->assertSame( 200, $this->call( 'PUT', '/ai/prices', $this->prices() )->get_status() );
		$this->budget( 5000000 );
	}

	/**
	 * A global policy naming the fake model.
	 *
	 * @return array<string, mixed>
	 */
	private function policy(): array {
		return array(
			'global' => array(
				'models' => array(
					array(
						'adapter'  => 'ai-client',
						'provider' => FakeAiClientProvider::PROVIDER_ID,
						'model'    => 'fake-alpha',
					),
				),
			),
		);
	}

	/**
	 * A price for the fake model.
	 *
	 * @return array<string, mixed>
	 */
	private function prices(): array {
		return array(
			'prices' => array(
				array(
					'adapter'  => 'ai-client',
					'provider' => FakeAiClientProvider::PROVIDER_ID,
					'model'    => 'fake-alpha',
					'input'    => 1000000,
					'output'   => 2000000,
					'date'     => '2026-01-01',
				),
			),
		);
	}

	/**
	 * Sets the monthly site budget.
	 *
	 * @param int $site Limit.
	 */
	private function budget( int $site ): void {
		$response = $this->call(
			'PUT',
			'/ai/budgets',
			array(
				'site_monthly_micros'      => $site,
				'user_daily_micros'        => null,
				'user_requests_per_minute' => null,
				'allow_unknown_price'      => false,
			)
		);
		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * The site has spent this much, holds no reservation and no lock.
	 *
	 * @param int $spent Micro-dollars.
	 */
	private function assert_money( int $spent ): void {
		$state = $this->ledger_snapshot();

		$this->assertSame( $spent, (int) ( $state['site']['spent_micros'] ?? 0 ) );
		$this->assertSame( 0, (int) ( $state['site']['reserved_micros'] ?? 0 ) );
		$this->assertSame( 0, (int) $state['lock']['holder_attempt_id'] );
	}

	/**
	 * The newest attempt, the site counter and the execution lock.
	 *
	 * @return array<string, mixed>
	 */
	private function ledger_snapshot(): array {
		$counters = array_column( $this->rows( 'ai_counters' ), null, 'scope_type' );
		$attempts = $this->rows( 'ai_requests' );

		return array(
			'row'  => $attempts ? end( $attempts ) : null,
			'site' => $counters['site'] ?? null,
			'lock' => $counters['lock'],
		);
	}

	/**
	 * Every row of a plugin table.
	 *
	 * @param string $table Name after aiw_.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( string $table ): array {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $wpdb->prefix . 'aiw_' . $table ), ARRAY_A );
	}

	/**
	 * An HTTP reply for pre_http_request.
	 *
	 * @param int                  $status Status.
	 * @param array<string, mixed> $body   Body.
	 * @return array<string, mixed>
	 */
	private function reply( int $status, array $body ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Creates a user with a role.
	 *
	 * @param string $role Role.
	 * @return int
	 */
	private function user( string $role ): int {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	/**
	 * Becomes a new user with a role.
	 *
	 * @param string $role Role.
	 * @return int
	 */
	private function login( string $role ): int {
		$user = $this->user( $role );
		wp_set_current_user( $user );

		return $user;
	}

	/**
	 * Dispatches a request: GET arguments in the query, others as JSON.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path below aiw/v1.
	 * @param array<string, mixed> $body   Arguments.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $path, array $body = array() ): WP_REST_Response {
		// Send the version a screen would have loaded, unless the test gives one.
		if ( 'PUT' === $method && $body && ! isset( $body['version'] ) && in_array( $path, array( '/ai/policy', '/ai/prices', '/ai/budgets' ), true ) ) {
			$loaded          = (array) $this->call( 'GET', $path )->get_data();
			$body['version'] = $loaded['version'] ?? '';
		}

		$request = new WP_REST_Request( $method, '/aiw/v1' . $path );

		if ( 'GET' !== $method && $body ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_get_server()->dispatch( $request );
	}
}
