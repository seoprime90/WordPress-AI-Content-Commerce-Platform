<?php
/**
 * AIW-801: the /ai routes, through the kernel, the real gateway and the AI Client adapter.
 *
 * The provider is a fake registered with the AI Client; every HTTP call is intercepted.
 *
 * @package Aiw
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName, WordPress.DB.DirectDatabaseQuery

namespace Aiw\Tests\Integration;

use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\LedgerReportedModel;
use Aiw\Core\Database\LedgerTables;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Permissions\CapabilityGrants;
use Aiw\Core\Permissions\CapabilityMap;
use Aiw\Tests\Fixtures\AiClient\FakeAiClientProvider;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Setup, gates, a request, its record and its reconciliation.
 */
final class AiRoutesTest extends RealTablesTestCase {

	private const KEY = 'aiw-fake-key-not-real';

	/**
	 * Provider requests as "METHOD url".
	 *
	 * @var string[]
	 */
	private array $calls = array();

	/**
	 * Token usage the fake provider reports.
	 *
	 * @var array{int, int}
	 */
	private array $usage = array( 7, 3 );

	/**
	 * Why the fake provider says it stopped.
	 *
	 * @var string
	 */
	private string $finish = 'stop';

	/**
	 * Text the fake provider answers with.
	 *
	 * @var string
	 */
	private string $answer = 'Hello back';

	/**
	 * Body of the last generation request.
	 *
	 * @var string
	 */
	private string $sent_body = '';

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Fresh tables and server, the fake provider and an administrator.
	 */
	public function set_up() {
		global $wp_rest_server;

		parent::set_up();

		$schema = new WpSchemaBuilder();
		( new CoreTables() )->up( $schema );
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );
		$this->real_table( 'aiw_ai_requests' );
		$this->real_table( 'aiw_ai_counters' );
		( new CapabilityGrants() )->apply( CapabilityMap::CORE );

		$registry = AiClient::defaultRegistry();
		$registry->setProviderRequestAuthentication( FakeAiClientProvider::class, new ApiKeyRequestAuthentication( self::KEY ) );
		AiClient::getCache()->clear();
		delete_transient( 'aiw_ai_models' );

		$this->calls  = array();
		$this->usage  = array( 7, 3 );
		$this->answer = 'Hello back';
		$this->finish = 'stop';
		add_filter( 'pre_http_request', array( $this, 'intercept' ), 10, 3 );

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
	 * The arguments that accept the first warning shown.
	 *
	 * @return array<string, string>
	 */
	private function first_warning(): array {
		return array_intersect_key( $this->call( 'GET', '/ai/disclosure' )->get_data()['warnings'][0], array_flip( array( 'adapter', 'provider', 'revision' ) ) );
	}

	/**
	 * Removes options, which are committed here.
	 */
	public function tear_down() {
		global $wp_rest_server;

		remove_filter( 'pre_http_request', array( $this, 'intercept' ), 10 );

		foreach ( array( 'aiw_ai_policy', 'aiw_ai_prices', 'aiw_ai_budgets' ) as $option ) {
			delete_option( $option );
		}

		delete_transient( 'aiw_ai_models' );
		AiClient::getCache()->clear();
		$wp_rest_server = null;
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * The fake provider's replies.
	 *
	 * @param mixed                $pre  Unused.
	 * @param array<string, mixed> $args Request.
	 * @param string               $url  Address.
	 * @return array<string, mixed>
	 */
	public function intercept( $pre, array $args, string $url ): array {
		$this->calls[] = $args['method'] . ' ' . $url;

		if ( 'POST' === $args['method'] ) {
			$this->sent_body = (string) $args['body'];
		}

		$body = str_ends_with( $url, '/models' )
			? array(
				'data' => array(
					array(
						'id'            => 'fake-alpha',
						'name'          => 'Alpha',
						'supports_json' => true,
					),
				),
			)
			: array(
				'id'      => 'chatcmpl-1',
				'model'   => 'fake-alpha',
				'choices' => array(
					array(
						'message'       => array(
							'role'    => 'assistant',
							'content' => $this->answer,
						),
						'finish_reason' => $this->finish,
					),
				),
				'usage'   => array(
					'prompt_tokens'     => $this->usage[0],
					'completion_tokens' => $this->usage[1],
					'total_tokens'      => array_sum( $this->usage ),
				),
			);

		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Each route refuses anonymous callers and roles without its capability.
	 */
	public function test_capability_matrix() {
		$routes = array(
			'GET /ai/models',
			'GET /ai/policy',
			'PUT /ai/policy',
			'GET /ai/budgets',
			'PUT /ai/budgets',
			'PUT /ai/prices',
			'POST /ai/test-requests',
			'GET /ai/requests',
			'POST /ai/reconciliations/1/resolve',
			'GET /ai/disclosure',
			'POST /ai/disclosure/acknowledge',
			'GET /ai/prices',
			'GET /ai/tasks',
			'GET /ai/providers',
			'GET /ai/usage',
		);
		$bodies = array(
			'PUT /ai/policy'                     => array( 'version' => 'x' ),
			'PUT /ai/budgets'                    => $this->budget( 1 ) + array( 'version' => 'x' ),
			'PUT /ai/prices'                     => array(
				'prices'  => array(),
				'version' => 'x',
			),
			'POST /ai/test-requests'             => array( 'input' => 'x' ),
			'POST /ai/disclosure/acknowledge'    => array(
				'adapter'  => 'ai-client',
				'provider' => 'none',
				'revision' => '1',
			),
			'POST /ai/reconciliations/1/resolve' => array(
				'resolution' => 'override',
				'note'       => 'x',
			),
		);

		foreach ( array( '', 'subscriber', 'editor' ) as $role ) {
			'' === $role ? wp_set_current_user( 0 ) : $this->login( $role );

			foreach ( $routes as $route ) {
				list( $method, $path ) = explode( ' ', $route );
				$status                = $this->call( $method, $path, $bodies[ $route ] ?? array() )->get_status();
				// Editors may use AI, so only the warning routes are theirs.
				$expected = '' === $role ? 401 : ( 'editor' === $role && str_contains( $path, 'disclosure' ) ? 200 : 403 );
				// An editor passes the permission check; there is just no such warning.
				$expected = 200 === $expected && str_contains( $path, 'acknowledge' ) ? 404 : $expected;

				$this->assertSame( $expected, $status, $role . ' ' . $route );
			}
		}

		$this->assertFalse( get_option( 'aiw_ai_budgets' ) );
		$this->assertSame( array(), $this->calls );
	}

	/**
	 * Listing models uses the free list only and never shows a key.
	 */
	public function test_models_are_listed_without_a_paid_call() {
		$this->configure();

		$response = $this->call( 'GET', '/ai/models' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains(
			array(
				'adapter'      => 'ai-client',
				'provider'     => FakeAiClientProvider::PROVIDER_ID,
				'model'        => 'fake-alpha',
				'capabilities' => $response->get_data()[0]['capabilities'],
				'price'        => array(
					'input'  => 1000000,
					'output' => 2000000,
					'date'   => '2026-01-01',
				),
			),
			$response->get_data()
		);
		$this->assertStringNotContainsString( self::KEY, (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), preg_grep( '/^POST /', $this->calls ) );
	}

	/**
	 * A real adapter is refused until policy, warning and budget are all in place.
	 */
	public function test_a_request_runs_only_after_every_gate_is_passed() {
		$send = fn(): WP_REST_Response => $this->call( 'POST', '/ai/test-requests', array( 'input' => 'Hello' ) );

		$this->assertSame( 'aiw_no_policy', $send()->get_data()['code'] );

		$this->assertSame( 200, $this->call( 'PUT', '/ai/policy', $this->policy() )->get_status() );
		$this->assertSame( 200, $this->call( 'PUT', '/ai/prices', $this->prices() )->get_status() );

		$refused = $send();
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'aiw_disclosure_required', $refused->get_data()['code'] );
		$this->assertFalse( $this->call( 'GET', '/ai/disclosure' )->get_data()['acknowledged'] );
		$this->assertSame( 409, $this->call( 'POST', '/ai/disclosure/acknowledge', array_merge( $this->first_warning(), array( 'revision' => '0' ) ) )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/ai/disclosure/acknowledge', array_merge( $this->first_warning(), array( 'provider' => 'none' ) ) )->get_status() );
		$this->acknowledge_warnings();
		$this->assertTrue( $this->call( 'GET', '/ai/disclosure' )->get_data()['acknowledged'] );

		$this->assertSame( 'aiw_budget_required', $send()->get_data()['code'] );
		$this->assertSame( array(), preg_grep( '/^POST /', $this->calls ) );

		$this->assertSame( 200, $this->call( 'PUT', '/ai/budgets', $this->budget( 5000000 ) )->get_status() );

		$response = $send();
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Hello back', $data['output'] );
		$this->assertSame( 13, $data['cost_micros'] );
		$this->assertFalse( $data['verified'] );
		$this->assertCount( 1, preg_grep( '/^POST /', $this->calls ) );

		$budgets = $this->call( 'GET', '/ai/budgets' )->get_data();
		$this->assertSame( 13, $budgets['current']['spent_micros'] );
		$this->assertSame( 0, $budgets['current']['reserved_micros'] );

		$usage = $this->call( 'GET', '/ai/requests', array( 'per_page' => 1 ) );
		$this->assertSame( '1', $usage->get_headers()['X-WP-Total'] );
		$this->assertSame( 'core.test', $usage->get_data()[0]['task'] );
		$this->assertSame( $this->admin, $usage->get_data()[0]['user_id'] );
		$this->assertSame( 13, $usage->get_data()[0]['cost_micros'] );
		$this->assertStringNotContainsString( 'Hello', (string) wp_json_encode( $usage->get_data() ) );
		$this->assertSame( array(), $this->call( 'GET', '/ai/requests', array( 'page' => 2 ) )->get_data() );
	}

	/**
	 * Persian text, with a half-space, Arabic letter forms and both digit sets, is not altered.
	 */
	public function test_persian_text_is_sent_and_returned_unchanged() {
		$this->configure();
		$input        = "می‌خواهم «کتاب» ي ك ۱۲۳ ٤٥٦\nخط دوم / half";
		$this->answer = 'پاسخ: نیم‌فاصله و ۷۸۹';

		$response = $this->call( 'POST', '/ai/test-requests', array( 'input' => $input ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->answer, $response->get_data()['output'] );
		$sent = json_decode( $this->sent_body, true );
		$this->assertStringContainsString( $input, implode( '', array_column( array_merge( ...array_column( $sent['messages'], 'content' ) ), 'text' ) ) );
	}

	/**
	 * A refusal reads in Persian on a Persian site; the code stays and the English detail is kept.
	 */
	public function test_a_refusal_is_translated() {
		$this->assertTrue( load_textdomain( 'aiw-platform', AIW_PLUGIN_DIR . 'languages/aiw-platform-fa_IR.l10n.php', 'fa_IR' ) );

		$data = $this->call( 'POST', '/ai/test-requests', array( 'input' => 'Hello' ) )->get_data();
		unload_textdomain( 'aiw-platform', true );

		$this->assertSame( 'aiw_no_policy', $data['code'] );
		$this->assertSame( 'هیچ خط‌مشی هوش مصنوعی این درخواست را مجاز نمی‌کند.', $data['message'] );
		$this->assertSame( 'No AI policy covers this task.', $data['data']['detail'] );
	}

	/**
	 * Tokens reported with a filtered reply reach the ledger, so an overage locks spending.
	 */
	public function test_a_filtered_reply_over_the_reservation_locks_spending() {
		$this->configure();
		$this->finish = 'content_filter';
		$this->usage  = array( 7, 100000 );

		$this->assertSame( 'aiw_provider', $this->call( 'POST', '/ai/test-requests', array( 'input' => 'Hello' ) )->get_data()['code'] );
		$this->assertSame( 'aiw_spending_lock', $this->call( 'POST', '/ai/test-requests', array( 'input' => 'Hello' ) )->get_data()['code'] );
	}

	/**
	 * A spent budget refuses, and the same idempotency key is not sent twice.
	 */
	public function test_budget_and_idempotency_are_enforced() {
		$this->configure();
		$this->call( 'PUT', '/ai/budgets', $this->budget( 0 ) );

		$this->assertSame( 'aiw_budget', $this->call( 'POST', '/ai/test-requests', array( 'input' => 'Hello' ) )->get_data()['code'] );
		$this->assertSame( array(), preg_grep( '/^POST /', $this->calls ) );

		$this->call( 'PUT', '/ai/budgets', $this->budget( 5000000 ) );
		$body = array(
			'input'           => 'Hello',
			'idempotency_key' => 'once',
		);
		$this->assertSame( 200, $this->call( 'POST', '/ai/test-requests', $body )->get_status() );
		$this->assertSame( 'aiw_duplicate', $this->call( 'POST', '/ai/test-requests', $body )->get_data()['code'] );
		$this->assertCount( 1, preg_grep( '/^POST /', $this->calls ) );
	}

	/**
	 * Of two administrators saving what they both loaded, the second is refused and nothing of
	 * theirs is stored or audited.
	 */
	public function test_a_stale_save_is_refused() {
		global $wpdb;

		$audited = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aiw_audit_log' ) );
		$bodies  = array(
			'/ai/policy'  => $this->policy(),
			'/ai/prices'  => $this->prices(),
			'/ai/budgets' => $this->budget( 100 ),
		);

		foreach ( $bodies as $path => $body ) {
			$body['version'] = ( (array) $this->call( 'GET', $path )->get_data() )['version'];
			$this->assertSame( 200, $this->call( 'PUT', $path, $body )->get_status(), $path );

			$before = $audited();
			$stale  = $this->call( 'PUT', $path, $body );
			$this->assertSame( 409, $stale->get_status(), $path );
			$this->assertSame( 'aiw_conflict', $stale->get_data()['code'], $path );
			$this->assertSame( $before, $audited(), $path );

			// The version returned by a save is good for the next one.
			$body['version'] = ( (array) $this->call( 'GET', $path )->get_data() )['version'];
			$this->assertSame( 200, $this->call( 'PUT', $path, $body )->get_status(), $path );
		}
	}

	/**
	 * Saving the prices on screen keeps those of a provider that is not there now.
	 */
	public function test_prices_of_an_unconfigured_provider_are_kept() {
		$kept = array(
			'input'  => 5,
			'output' => 6,
			'date'   => '2026-01-01',
		);
		update_option( 'aiw_ai_prices', array( 'ai-client' => array( 'gone' => array( 'old-model' => $kept ) ) ), false );

		$this->assertSame( 200, $this->call( 'PUT', '/ai/prices', $this->prices() )->get_status() );
		$this->assertSame( array( 'old-model' => $kept ), get_option( 'aiw_ai_prices' )['ai-client']['gone'] );
		$this->assertContains( 'old-model', array_column( $this->call( 'GET', '/ai/prices' )->get_data()['prices'], 'model' ) );

		// A configured provider left out of the list loses its prices.
		$this->call( 'PUT', '/ai/prices', array( 'prices' => array() ) );
		$this->assertSame( array( 'gone' ), array_keys( get_option( 'aiw_ai_prices' )['ai-client'] ) );
	}

	/**
	 * The screens learn which tasks and providers exist and what a month cost.
	 */
	public function test_tasks_providers_and_usage() {
		$this->assertContains( 'core.test', array_column( $this->call( 'GET', '/ai/tasks' )->get_data(), 'id' ) );

		$providers = $this->call( 'GET', '/ai/providers' )->get_data();
		$this->assertSame( 'ai-client', $providers[0]['adapter'] );
		$this->assertTrue( $providers[0]['configured'] );
		$this->assertContains( FakeAiClientProvider::PROVIDER_ID, array_column( $providers[0]['providers'], 'id' ) );

		$this->assertSame( array(), $this->call( 'GET', '/ai/usage' )->get_data()['studios'] );
		$this->configure();
		$this->assertSame( 200, $this->call( 'POST', '/ai/test-requests', array( 'input' => 'Hello' ) )->get_status() );

		$usage = $this->call( 'GET', '/ai/usage' )->get_data();
		$this->assertSame( 'core', $usage['studios'][0]['module'] );
		$this->assertSame( 13, $usage['studios'][0]['cost_micros'] );
		$this->assertSame( 0, $usage['studios'][0]['unknown_cost_attempts'] );
		$this->assertSame( 'fake-alpha', $usage['models'][0]['model'] );
		$this->assertSame( $this->admin, $usage['users'][0]['user_id'] );
		$this->assertSame( array(), $this->call( 'GET', '/ai/usage', array( 'period' => '2000-01' ) )->get_data()['tasks'] );
		$this->assertSame( 400, $this->call( 'GET', '/ai/usage', array( 'period' => '2000-13' ) )->get_status() );
	}

	/**
	 * One person's acknowledgement does not serve another, and cannot be made for them.
	 */
	public function test_acknowledgement_is_the_callers_own() {
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->call( 'PUT', '/ai/policy', $this->policy() );

		$this->assertSame( 400, $this->call( 'POST', '/ai/disclosure/acknowledge', $this->first_warning() + array( 'user_id' => $other ) )->get_status() );
		$this->acknowledge_warnings();

		wp_set_current_user( $other );
		$this->assertFalse( $this->call( 'GET', '/ai/disclosure' )->get_data()['acknowledged'] );
	}

	/**
	 * Settings that are incomplete or malformed change nothing.
	 */
	public function test_invalid_settings_are_rejected() {
		$entry = $this->prices()['prices'][0];
		$bad   = array(
			array( '/ai/policy', array() ),
			array( '/ai/policy', array( 'global' => array( 'models' => array() ) ) ),
			array( '/ai/policy', array( 'global' => array( 'models' => array( array( 'adapter' => 'ai-client' ) ) ) ) ),
			array( '/ai/policy', array( 'tasks' => array( 'core.test' => array( 'max_cost_micros' => 1 ) ) ) ),
			array( '/ai/budgets', array( 'site_monthly_micros' => 1 ) ),
			array(
				'/ai/budgets',
				array(
					'site_monthly_micros' => 1,
					'allow_unknown_price' => false,
				),
			),
			array( '/ai/budgets', array( 'site_monthly_micros' => -1 ) + $this->budget( 1 ) ),
			array( '/ai/prices', array( 'prices' => array( array( 'date' => '2026-02-30' ) + $entry ) ) ),
			array( '/ai/prices', array( 'prices' => array( $entry, $entry ) ) ),
			array( '/ai/prices', array( 'prices' => array( array( 'input' => -1 ) + $entry ) ) ),
		);

		foreach ( $bad as $index => list( $path, $body ) ) {
			$this->assertSame( 400, $this->call( 'PUT', $path, $body )->get_status(), (string) $index );
		}

		foreach ( array( 'aiw_ai_policy', 'aiw_ai_prices', 'aiw_ai_budgets' ) as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}

		$this->assertSame( 400, $this->call( 'POST', '/ai/test-requests', array( 'input' => '' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'GET', '/ai/requests', array( 'per_page' => 101 ) )->get_status() );
	}

	/**
	 * A charge above its reservation blocks real requests until an administrator resolves it with a note.
	 */
	public function test_reconciliation_clears_a_block() {
		$this->configure();
		$this->usage = array( 7, 1000000 );
		$this->call( 'POST', '/ai/test-requests', array( 'input' => 'Hello' ) );

		$blocking = $this->call( 'GET', '/status' )->get_data()['spending_lock']['blocking'];
		$this->assertCount( 1, $blocking );
		$this->assertSame( 'aiw_spending_lock', $this->call( 'POST', '/ai/test-requests', array( 'input' => 'Again' ) )->get_data()['code'] );

		$path = '/ai/reconciliations/' . $blocking[0]['id'] . '/resolve';
		$body = array(
			'resolution' => 'override',
			'note'       => '  ',
		);
		$this->assertSame( 400, $this->call( 'POST', $path, $body )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', $path, array( 'resolution' => 'ignore' ) + $body )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/ai/reconciliations/999999/resolve', array( 'note' => 'n' ) + $body )->get_status() );

		$this->login( 'editor' );
		$this->assertSame( 403, $this->call( 'POST', $path, array( 'note' => 'n' ) + $body )->get_status() );
		wp_set_current_user( $this->admin );

		$resolved = $this->call( 'POST', $path, array( 'note' => 'Checked.' ) + $body );
		$this->assertSame( 200, $resolved->get_status() );
		$this->assertTrue( $resolved->get_data()['unlocked'] );
		$this->assertSame( 404, $this->call( 'POST', $path, array( 'note' => 'n' ) + $body )->get_status() );

		$this->usage = array( 7, 3 );
		$this->assertSame( 200, $this->call( 'POST', '/ai/test-requests', array( 'input' => 'Hello' ) )->get_status() );
	}

	/**
	 * Policy, prices, warning and budget, as the administrator.
	 */
	private function configure(): void {
		$this->call( 'PUT', '/ai/policy', $this->policy() );
		$this->call( 'PUT', '/ai/prices', $this->prices() );
		$this->acknowledge_warnings();
		$this->call( 'PUT', '/ai/budgets', $this->budget( 5000000 ) );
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
	 * A complete budget body.
	 *
	 * @param int $site Monthly site limit.
	 * @return array<string, mixed>
	 */
	private function budget( int $site ): array {
		return array(
			'site_monthly_micros'      => $site,
			'user_daily_micros'        => null,
			'user_requests_per_minute' => null,
			'allow_unknown_price'      => false,
		);
	}

	/**
	 * Becomes a new user with a role.
	 *
	 * @param string $role Role.
	 * @return int
	 */
	private function login( string $role ): int {
		$user = self::factory()->user->create( array( 'role' => $role ) );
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

		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} elseif ( $body ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_get_server()->dispatch( $request );
	}
}
