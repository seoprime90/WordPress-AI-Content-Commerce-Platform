<?php
/**
 * AIW-701: Executable proofs of WordPress AI Client and Connectors behaviour.
 *
 * Every HTTP call is intercepted via pre_http_request; no real provider or network
 * endpoint is contacted and only obviously fake credentials are used.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Tests\Fixtures\AiClient\FakeAiClientProvider;
use Aiw\Tests\Fixtures\AiClient\FakeAiClientTextGenerationModel;
use Aiw\Tests\Fixtures\AiClient\PaidCheckFakeAiClientProvider;
use Error;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Events\AfterGenerateResultEvent;
use WordPress\AiClient\Events\BeforeGenerateResultEvent;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Http\Exception\NetworkException;
use WordPress\AiClient\Providers\Http\Exception\ResponseException;
use WordPress\AiClient\Providers\Http\Exception\ServerException;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\ProviderRegistry;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;

require_once dirname( __DIR__ ) . '/fixtures/AiClient/FakeAiClientTextGenerationModel.php';
require_once dirname( __DIR__ ) . '/fixtures/AiClient/FakeAiClientModelMetadataDirectory.php';
require_once dirname( __DIR__ ) . '/fixtures/AiClient/FakeAiClientProvider.php';
require_once dirname( __DIR__ ) . '/fixtures/AiClient/PaidCheckFakeAiClientProvider.php';

/**
 * Establishes WordPress AI Client behaviour on WordPress 7.0 and latest by execution.
 */
final class AiClientProofTest extends WP_UnitTestCase {

	private const FAKE_KEY = 'aiw-fake-key-not-real-0001';

	private const PAID_FAKE_KEY = 'aiw-paid-fake-key-not-real-0001';

	/**
	 * Recorded outgoing HTTP requests intercepted via pre_http_request.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $http_log = array();

	/**
	 * Scripted HTTP responder callback: fn( string $url, array $args ): array|WP_Error.
	 *
	 * @var callable|null
	 */
	private $http_responder = null;

	/**
	 * Active pre_http_request callback for clean removal in tear_down().
	 *
	 * @var callable|null
	 */
	private $pre_http_callback = null;

	/**
	 * Sets up fake providers, clean caches and the HTTP interceptor.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->http_log = array();
		FakeAiClientTextGenerationModel::reset();

		$registry = AiClient::defaultRegistry();
		if ( ! $registry->hasProvider( FakeAiClientProvider::PROVIDER_ID ) ) {
			$registry->registerProvider( FakeAiClientProvider::class );
		}
		if ( ! $registry->hasProvider( PaidCheckFakeAiClientProvider::PROVIDER_ID ) ) {
			$registry->registerProvider( PaidCheckFakeAiClientProvider::class );
		}

		$registry->setProviderRequestAuthentication(
			FakeAiClientProvider::PROVIDER_ID,
			new ApiKeyRequestAuthentication( self::FAKE_KEY )
		);
		$registry->setProviderRequestAuthentication(
			PaidCheckFakeAiClientProvider::PROVIDER_ID,
			new ApiKeyRequestAuthentication( self::PAID_FAKE_KEY )
		);

		$this->clear_ai_client_cache();

		$this->http_responder = function ( string $url, array $args ) {
			return $this->default_http_response( $url, $args );
		};

		$this->pre_http_callback = function ( $preempt, array $parsed_args, string $url ) {
			$this->http_log[] = array(
				'url'     => $url,
				'method'  => $parsed_args['method'] ?? 'GET',
				'headers' => $parsed_args['headers'] ?? array(),
				'body'    => $parsed_args['body'] ?? null,
				'timeout' => $parsed_args['timeout'] ?? null,
				'args'    => $parsed_args,
			);

			if ( null === $this->http_responder ) {
				return new WP_Error( 'aiw_test_unexpected_http', 'Unexpected HTTP call to ' . $url );
			}

			return ( $this->http_responder )( $url, $parsed_args );
		};

		add_filter( 'pre_http_request', $this->pre_http_callback, 10, 3 );
	}

	/**
	 * Restores filters, env vars, options, caches and current user.
	 */
	public function tear_down(): void {
		if ( null !== $this->pre_http_callback ) {
			remove_filter( 'pre_http_request', $this->pre_http_callback, 10 );
			$this->pre_http_callback = null;
		}

		$this->http_responder = null;
		FakeAiClientTextGenerationModel::reset();
		putenv( 'AIW_FAKE_API_KEY' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		delete_option( 'connectors_ai_aiw_fake_api_key' );
		wp_set_current_user( 0 );
		$this->clear_ai_client_cache();

		parent::tear_down();
	}

	/**
	 * Experiment 1: Provider registration, discovery, availability and 24h object-cache model listing.
	 */
	public function test_provider_registration_and_availability(): void {
		$registry = AiClient::defaultRegistry();

		$this->assertTrue( $registry->hasProvider( FakeAiClientProvider::PROVIDER_ID ) );
		$this->assertContains( FakeAiClientProvider::PROVIDER_ID, $registry->getRegisteredProviderIds() );
		$this->assertSame( FakeAiClientProvider::class, $registry->getProviderClassName( FakeAiClientProvider::PROVIDER_ID ) );

		// When the provider rejects the key (401 on GET /models), availability reports false.
		$this->http_responder = function ( string $url ): array {
			if ( FakeAiClientProvider::BASE_URL . '/models' === $url ) {
				return $this->json_response( 401, array( 'error' => array( 'message' => 'Invalid API key' ) ) );
			}
			return $this->json_response( 500, array( 'error' => array( 'message' => 'Unexpected URL' ) ) );
		};

		$this->assertFalse( $registry->isProviderConfigured( FakeAiClientProvider::PROVIDER_ID ) );
		$this->assertCount( 1, $this->http_log );
		$this->assertSame( 'GET', $this->http_log[0]['method'] );
		$this->assertSame( FakeAiClientProvider::BASE_URL . '/models', $this->http_log[0]['url'] );

		// With a valid response on GET /models, availability reports true and caches the model list.
		$this->http_log       = array();
		$this->http_responder = function ( string $url, array $args ) {
			return $this->default_http_response( $url, $args );
		};

		$this->assertTrue( $registry->isProviderConfigured( FakeAiClientProvider::PROVIDER_ID ) );
		$this->assertCount( 1, $this->http_log );

		$models = FakeAiClientProvider::modelMetadataDirectory()->listModelMetadata();
		$ids    = array_map(
			static function ( $meta ): string {
				return $meta->getId();
			},
			$models
		);

		$this->assertSame( array( 'fake-alpha', 'fake-beta', 'fake-no-json' ), $ids );
		// Served from WP_AI_Client_Cache (wp_cache) with no second GET /models call.
		$this->assertCount( 1, $this->http_log );
	}

	/**
	 * Experiment 2: Exact model selection via using_model() skips candidate search and never falls back,
	 * whereas using_model_preference() searches across providers and falls back to the first match.
	 */
	public function test_exact_model_selection_skips_candidate_search_and_fallback(): void {
		$registry = AiClient::defaultRegistry();

		// Warm aiw-fake model metadata once, then reset HTTP log.
		$beta           = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-beta' );
		$this->http_log = array();

		$result = wp_ai_client_prompt( 'Use exact model' )
			->using_model( $beta )
			->generate_text_result();

		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertCount( 1, $this->http_log );
		$this->assertSame( FakeAiClientProvider::BASE_URL . '/chat/completions', $this->http_log[0]['url'] );

		$payload = json_decode( (string) $this->http_log[0]['body'], true );
		$this->assertIsArray( $payload );
		$this->assertSame( 'fake-beta', $payload['model'] );
		$this->assertSame( 'fake-beta', $result->getModelMetadata()->getId() );

		// When the exact model fails (404 or 500), using_model() does NOT fall back to fake-alpha or aiw-paid-check.
		$this->http_log       = array();
		$this->http_responder = function (): array {
			return $this->json_response( 404, array( 'error' => array( 'message' => 'Model not found' ) ) );
		};

		$error = wp_ai_client_prompt( 'Exact failure' )
			->using_model( $beta )
			->generate_text_result();

		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'prompt_client_error', $error->get_error_code() );
		$this->assertCount( 1, $this->http_log );
		$this->assertSame( FakeAiClientProvider::BASE_URL . '/chat/completions', $this->http_log[0]['url'] );

		// Contrast: using_model_preference() with an unknown model searches candidates and silently falls back.
		$this->http_log       = array();
		$this->http_responder = function ( string $url, array $args ) {
			return $this->default_http_response( $url, $args );
		};

		$fallback_result = wp_ai_client_prompt( 'Prefer unknown model' )
			->using_model_preference( 'nonexistent-model-xyz' )
			->generate_text_result();

		$this->assertInstanceOf( GenerativeAiResult::class, $fallback_result );
		$this->assertSame( 'fake-alpha', $fallback_result->getModelMetadata()->getId() );

		// Using an explicit model that lacks a declared option (JSON schema): is_supported returns false
		// with 0 HTTP calls, whereas generate_text_result() skips metadata check and still calls the model.
		$no_json        = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-no-json' );
		$this->http_log = array();

		$schema = array(
			'type'       => 'object',
			'properties' => array(
				'ok' => array( 'type' => 'boolean' ),
			),
		);

		$is_supported = wp_ai_client_prompt( 'Return JSON' )
			->using_model( $no_json )
			->as_json_response( $schema )
			->is_supported_for_text_generation();

		$this->assertFalse( $is_supported );
		$this->assertCount( 0, $this->http_log );

		$unchecked = wp_ai_client_prompt( 'Return JSON anyway' )
			->using_model( $no_json )
			->as_json_response( $schema )
			->generate_text_result();

		$this->assertInstanceOf( GenerativeAiResult::class, $unchecked );
		$this->assertCount( 1, $this->http_log );
	}

	/**
	 * Experiment 3: Credentials routing through WordPress Connectors (DB, env var, REST masking)
	 * and proving what plugin code can and cannot read.
	 */
	public function test_connectors_credential_routing_and_readability(): void {
		$fake_db_key  = 'aiw-fake-db-key-not-real-0002';
		$fake_env_key = 'aiw-fake-env-key-not-real-0003';

		// FakeAiClientProvider registered at init priority 10; core's init priority 15 and 20
		// auto-discovered its connector and registered its setting without any manual Connectors call.
		$this->assertTrue( wp_is_connector_registered( FakeAiClientProvider::PROVIDER_ID ) );
		$connector = wp_get_connector( FakeAiClientProvider::PROVIDER_ID );
		$this->assertIsArray( $connector );
		$this->assertSame( 'ai_provider', $connector['type'] );
		$this->assertSame( 'api_key', $connector['authentication']['method'] );
		$this->assertSame( 'connectors_ai_aiw_fake_api_key', $connector['authentication']['setting_name'] );
		$this->assertSame( 'AIW_FAKE_API_KEY', $connector['authentication']['env_var_name'] );
		$this->assertSame( 'AIW_FAKE_API_KEY', $connector['authentication']['constant_name'] );

		// Store obviously fake key in the Connectors option and run core's init priority-20 handoff.
		update_option( 'connectors_ai_aiw_fake_api_key', $fake_db_key );
		_wp_connectors_pass_default_keys_to_ai_client();

		// Public Connectors API never exposes the secret value.
		$connector_after = wp_get_connector( FakeAiClientProvider::PROVIDER_ID );
		$this->assertStringNotContainsString( $fake_db_key, (string) wp_json_encode( $connector_after ) );
		$this->assertStringNotContainsString( $fake_db_key, (string) wp_json_encode( wp_get_connectors() ) );

		// Outgoing HTTP request carries the DB key routed by Connectors.
		$registry       = AiClient::defaultRegistry();
		$model          = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );
		$this->http_log = array();

		$result = wp_ai_client_prompt( 'Auth check' )
			->using_model( $model )
			->generate_text_result();

		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertCount( 1, $this->http_log );
		$this->assertSame( 'Bearer ' . $fake_db_key, $this->http_log[0]['headers']['Authorization'] ?? '' );

		// External REST /wp/v2/settings passes through rest_post_dispatch and masks the stored key.
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$rest_request  = new WP_REST_Request( 'GET', '/wp/v2/settings' );
		$rest_response = rest_do_request( $rest_request );
		$masked        = apply_filters( 'rest_post_dispatch', rest_ensure_response( $rest_response ), rest_get_server(), $rest_request );
		$rest_data     = $masked->get_data();
		$this->assertIsArray( $rest_data );
		$this->assertArrayHasKey( 'connectors_ai_aiw_fake_api_key', $rest_data );
		$this->assertNotSame( $fake_db_key, $rest_data['connectors_ai_aiw_fake_api_key'] );
		$this->assertStringEndsWith( '0002', (string) $rest_data['connectors_ai_aiw_fake_api_key'] );

		// Prove plugin-code readability routes (both explicitly forbidden for our plugin to use):
		// 1) Plain-text WordPress option.
		$this->assertSame( $fake_db_key, get_option( 'connectors_ai_aiw_fake_api_key' ) );
		// 2) Public SDK accessor on ProviderRegistry.
		$auth = $registry->getProviderRequestAuthentication( FakeAiClientProvider::PROVIDER_ID );
		$this->assertInstanceOf( ApiKeyRequestAuthentication::class, $auth );
		$this->assertSame( $fake_db_key, $auth->getApiKey() );

		// Prove environment-variable precedence: SDK picks up AIW_FAKE_API_KEY on registerProvider()
		// and core's _wp_connectors_pass_default_keys_to_ai_client() leaves it alone.
		putenv( 'AIW_FAKE_API_KEY=' . $fake_env_key ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		$fresh_registry = new ProviderRegistry();
		$fresh_registry->registerProvider( FakeAiClientProvider::class );
		$env_auth = $fresh_registry->getProviderRequestAuthentication( FakeAiClientProvider::PROVIDER_ID );
		$this->assertInstanceOf( ApiKeyRequestAuthentication::class, $env_auth );
		$this->assertSame( $fake_env_key, $env_auth->getApiKey() );
		$this->assertSame(
			'env',
			_wp_connectors_get_api_key_source( 'connectors_ai_aiw_fake_api_key', 'AIW_FAKE_API_KEY', 'AIW_FAKE_API_KEY' )
		);
	}

	/**
	 * Experiment 4: Result content, reported model, request parameters, token usage when present,
	 * zeroed token usage when absent, and thought tokens behaviour.
	 */
	public function test_result_and_token_usage_present_absent_and_thoughts(): void {
		$registry       = AiClient::defaultRegistry();
		$model          = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );
		$this->http_log = array();

		// Case A: Usage present, response returns a dated model id different from the requested id,
		// plus system instruction, max tokens, temperature and JSON schema.
		$this->http_responder = function ( string $url ): array {
			if ( FakeAiClientProvider::BASE_URL . '/chat/completions' === $url ) {
				return $this->json_response(
					200,
					array(
						'id'      => 'chatcmpl_proof_001',
						'model'   => 'fake-alpha-2026-09',
						'choices' => array(
							array(
								'message'       => array(
									'role'    => 'assistant',
									'content' => '{"answer":"ok"}',
								),
								'finish_reason' => 'stop',
							),
						),
						'usage'   => array(
							'prompt_tokens'             => 12,
							'completion_tokens'         => 9,
							'total_tokens'              => 21,
							'completion_tokens_details' => array(
								'reasoning_tokens' => 4,
							),
						),
					)
				);
			}
			return $this->json_response( 404, array() );
		};

		$schema = array(
			'type'       => 'object',
			'properties' => array(
				'answer' => array( 'type' => 'string' ),
			),
		);

		$result = wp_ai_client_prompt( 'Reply in JSON' )
			->using_model( $model )
			->using_system_instruction( 'Be concise.' )
			->using_max_tokens( 64 )
			->using_temperature( 0.2 )
			->as_json_response( $schema )
			->generate_text_result();

		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertSame( '{"answer":"ok"}', $result->toText() );
		$this->assertSame( 'chatcmpl_proof_001', $result->getId() );
		$this->assertSame( 12, $result->getTokenUsage()->getPromptTokens() );
		$this->assertSame( 9, $result->getTokenUsage()->getCompletionTokens() );
		$this->assertSame( 21, $result->getTokenUsage()->getTotalTokens() );
		// OpenAI-compatible base class does not parse completion_tokens_details.reasoning_tokens.
		$this->assertNull( $result->getTokenUsage()->getThoughtTokens() );
		// ModelMetadata reflects the requested model; the response's model string lands in additionalData.
		$this->assertSame( 'fake-alpha', $result->getModelMetadata()->getId() );
		$additional = $result->getAdditionalData();
		$this->assertSame( 'fake-alpha-2026-09', $additional['model'] ?? null );

		// Confirm request payload forwarded system instruction, max_tokens, temperature and JSON schema.
		$sent_body = json_decode( (string) $this->http_log[0]['body'], true );
		$this->assertSame( 'system', $sent_body['messages'][0]['role'] ?? null );
		$this->assertSame( 64, $sent_body['max_tokens'] ?? null );
		$this->assertSame( 0.2, $sent_body['temperature'] ?? null );
		$this->assertSame( 'json_schema', $sent_body['response_format']['type'] ?? null );

		// Case B: Usage completely absent from response -> OpenAI-compatible base class returns 0/0/0, NOT null.
		$this->http_responder = function (): array {
			return $this->json_response(
				200,
				array(
					'id'      => 'chatcmpl_no_usage',
					'choices' => array(
						array(
							'message'       => array(
								'role'    => 'assistant',
								'content' => 'No usage field here.',
							),
							'finish_reason' => 'stop',
						),
					),
				)
			);
		};

		$no_usage_result = wp_ai_client_prompt( 'No usage' )
			->using_model( $model )
			->generate_text_result();

		$this->assertInstanceOf( GenerativeAiResult::class, $no_usage_result );
		$this->assertSame( 0, $no_usage_result->getTokenUsage()->getPromptTokens() );
		$this->assertSame( 0, $no_usage_result->getTokenUsage()->getCompletionTokens() );
		$this->assertSame( 0, $no_usage_result->getTokenUsage()->getTotalTokens() );
		$this->assertNull( $no_usage_result->getTokenUsage()->getThoughtTokens() );

		// Case C: When a provider explicitly supplies thought tokens, GenerativeAiResult preserves them.
		FakeAiClientTextGenerationModel::$next_thought_tokens = 5;
		$this->http_responder                                 = function ( string $url, array $args ) {
			return $this->default_http_response( $url, $args );
		};

		$thought_result = wp_ai_client_prompt( 'Think first' )
			->using_model( $model )
			->generate_text_result();

		$this->assertInstanceOf( GenerativeAiResult::class, $thought_result );
		$this->assertSame( 5, $thought_result->getTokenUsage()->getThoughtTokens() );
	}

	/**
	 * Experiment 5: Error codes, HTTP statuses, exception classes and missing headers per failure class,
	 * plus WP 7.0 vs 7.2 Throwable handling.
	 */
	public function test_error_information_per_failure_class(): void {
		$registry = AiClient::defaultRegistry();
		$model    = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );

		// 429 rate limit with Retry-After header -> prompt_client_error (429), Retry-After lost.
		$this->http_responder = function (): array {
			return $this->json_response(
				429,
				array( 'error' => array( 'message' => 'Rate limit exceeded' ) ),
				array( 'retry-after' => '87' )
			);
		};
		$rate_error           = wp_ai_client_prompt( '429 rate' )->using_model( $model )->generate_text_result();
		$this->assertInstanceOf( WP_Error::class, $rate_error );
		$this->assertSame( 'prompt_client_error', $rate_error->get_error_code() );
		$this->assertSame( 429, $rate_error->get_error_data()['status'] ?? null );
		$this->assertSame( ClientException::class, $rate_error->get_error_data()['exception_class'] ?? null );
		$this->assertStringContainsString( 'Rate limit exceeded', $rate_error->get_error_message() );
		$this->assertArrayNotHasKey( 'headers', $rate_error->get_error_data() );
		$this->assertStringNotContainsString( '87', $rate_error->get_error_message() );

		// 429 quota exhausted -> indistinguishable code and status from rate limit.
		$this->http_responder = function (): array {
			return $this->json_response(
				429,
				array( 'error' => array( 'message' => 'You exceeded your current quota' ) )
			);
		};
		$quota_error          = wp_ai_client_prompt( '429 quota' )->using_model( $model )->generate_text_result();
		$this->assertInstanceOf( WP_Error::class, $quota_error );
		$this->assertSame( 'prompt_client_error', $quota_error->get_error_code() );
		$this->assertSame( 429, $quota_error->get_error_data()['status'] ?? null );

		// Client errors: 400 (bad request) and auth failures 401 and 403.
		foreach ( array( 400, 401, 403 ) as $client_status ) {
			$this->http_responder = function () use ( $client_status ): array {
				return $this->json_response(
					$client_status,
					array( 'error' => array( 'message' => 'Client rejected ' . $client_status ) )
				);
			};
			$client_error         = wp_ai_client_prompt( 'client ' . $client_status )->using_model( $model )->generate_text_result();
			$this->assertInstanceOf( WP_Error::class, $client_error );
			$this->assertSame( 'prompt_client_error', $client_error->get_error_code() );
			$this->assertSame( $client_status, $client_error->get_error_data()['status'] ?? null );
			$this->assertSame( ClientException::class, $client_error->get_error_data()['exception_class'] ?? null );
		}

		// Server errors: 500 and 503 (headers lost).
		foreach ( array( 500, 503 ) as $server_status ) {
			$this->http_responder = function () use ( $server_status ): array {
				return $this->json_response(
					$server_status,
					array( 'error' => array( 'message' => 'Upstream failure ' . $server_status ) ),
					array( 'retry-after' => '90' )
				);
			};
			$server_error         = wp_ai_client_prompt( 'server ' . $server_status )->using_model( $model )->generate_text_result();
			$this->assertInstanceOf( WP_Error::class, $server_error );
			$this->assertSame( 'prompt_upstream_server_error', $server_error->get_error_code() );
			$this->assertSame( $server_status, $server_error->get_error_data()['status'] ?? null );
			$this->assertSame( ServerException::class, $server_error->get_error_data()['exception_class'] ?? null );
			$this->assertArrayNotHasKey( 'headers', $server_error->get_error_data() );
		}

		// Timeout -> prompt_network_error (503), only distinguishable by message text.
		$this->http_responder = static function (): WP_Error {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5001 milliseconds with 0 bytes received' );
		};
		$timeout_error        = wp_ai_client_prompt( 'timeout' )->using_model( $model )->generate_text_result();
		$this->assertInstanceOf( WP_Error::class, $timeout_error );
		$this->assertSame( 'prompt_network_error', $timeout_error->get_error_code() );
		$this->assertSame( 503, $timeout_error->get_error_data()['status'] ?? null );
		$this->assertSame( NetworkException::class, $timeout_error->get_error_data()['exception_class'] ?? null );
		$this->assertStringContainsString( 'timed out', $timeout_error->get_error_message() );

		// Network DNS / connect failure -> identical WP_Error code (prompt_network_error) and status (503).
		$this->http_responder = static function (): WP_Error {
			return new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: fake-ai.example.test' );
		};
		$network_error        = wp_ai_client_prompt( 'dns' )->using_model( $model )->generate_text_result();
		$this->assertInstanceOf( WP_Error::class, $network_error );
		$this->assertSame( 'prompt_network_error', $network_error->get_error_code() );
		$this->assertSame( 503, $network_error->get_error_data()['status'] ?? null );
		$this->assertSame( NetworkException::class, $network_error->get_error_data()['exception_class'] ?? null );
		$this->assertStringContainsString( 'Could not resolve host', $network_error->get_error_message() );

		// Malformed 200 payload missing "choices" -> ResponseException mapped to prompt_builder_error (500).
		$this->http_responder = function (): array {
			return $this->json_response( 200, array( 'id' => 'broken_payload' ) );
		};
		$bad_output_error     = wp_ai_client_prompt( 'malformed' )->using_model( $model )->generate_text_result();
		$this->assertInstanceOf( WP_Error::class, $bad_output_error );
		$this->assertSame( 'prompt_builder_error', $bad_output_error->get_error_code() );
		$this->assertSame( 500, $bad_output_error->get_error_data()['status'] ?? null );
		$this->assertSame( ResponseException::class, $bad_output_error->get_error_data()['exception_class'] ?? null );

		// Empty prompt -> prompt_invalid_argument (400) before any HTTP call.
		$this->http_log = array();
		$empty_error    = wp_ai_client_prompt()->using_model( $model )->generate_text_result();
		$this->assertInstanceOf( WP_Error::class, $empty_error );
		$this->assertSame( 'prompt_invalid_argument', $empty_error->get_error_code() );
		$this->assertSame( 400, $empty_error->get_error_data()['status'] ?? null );
		$this->assertCount( 0, $this->http_log );

		// Prevented prompt via wp_ai_client_prevent_prompt and wp_supports_ai -> prompt_prevented (503) and zero HTTP calls.
		$this->http_log = array();
		$prevent        = static function (): bool {
			return true;
		};
		add_filter( 'wp_ai_client_prevent_prompt', $prevent );
		try {
			$prevented = wp_ai_client_prompt( 'blocked' )->using_model( $model )->generate_text_result();
		} finally {
			remove_filter( 'wp_ai_client_prevent_prompt', $prevent );
		}
		$this->assertInstanceOf( WP_Error::class, $prevented );
		$this->assertSame( 'prompt_prevented', $prevented->get_error_code() );
		$this->assertSame( 503, $prevented->get_error_data()['status'] ?? null );
		$this->assertCount( 0, $this->http_log );

		$disable_ai = static function (): bool {
			return false;
		};
		add_filter( 'wp_supports_ai', $disable_ai );
		try {
			$disabled_err = wp_ai_client_prompt( 'disabled' )->using_model( $model )->generate_text_result();
		} finally {
			remove_filter( 'wp_supports_ai', $disable_ai );
		}
		$this->assertInstanceOf( WP_Error::class, $disabled_err );
		$this->assertSame( 'prompt_prevented', $disabled_err->get_error_code() );
		$this->assertSame( 503, $disabled_err->get_error_data()['status'] ?? null );
		$this->assertCount( 0, $this->http_log );

		// PHP Error (non-Exception Throwable): escapes on WP 7.0, caught as prompt_builder_error on WP 7.2+.
		FakeAiClientTextGenerationModel::$next_php_error = new Error( 'Simulated PHP Error in provider' );
		if ( class_exists( 'WP_AI_Client_Builder' ) ) {
			$caught = wp_ai_client_prompt( 'php error' )->using_model( $model )->generate_text_result();
			$this->assertInstanceOf( WP_Error::class, $caught );
			$this->assertSame( 'prompt_builder_error', $caught->get_error_code() );
			$this->assertSame( Error::class, $caught->get_error_data()['exception_class'] ?? null );
		} else {
			$escaped = null;
			try {
				wp_ai_client_prompt( 'php error' )->using_model( $model )->generate_text_result();
			} catch ( Error $e ) {
				$escaped = $e;
			}
			$this->assertInstanceOf( Error::class, $escaped );
		}
	}

	/**
	 * Experiment 6: Request timeout default (30 s), wp_ai_client_default_request_timeout filter,
	 * and per-request using_request_options() override.
	 */
	public function test_request_timeout_default_filter_and_per_request_override(): void {
		$registry = AiClient::defaultRegistry();
		$model    = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );

		// Default timeout is 30.0 s.
		$this->http_log = array();
		$result         = wp_ai_client_prompt( 'default timeout' )->using_model( $model )->generate_text_result();
		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertEquals( 30.0, $this->http_log[0]['timeout'] );

		// Filter changes default timeout.
		$this->http_log = array();
		$timeout_filter = static function (): float {
			return 12.5;
		};
		add_filter( 'wp_ai_client_default_request_timeout', $timeout_filter );
		try {
			$result = wp_ai_client_prompt( 'filtered timeout' )->using_model( $model )->generate_text_result();
		} finally {
			remove_filter( 'wp_ai_client_default_request_timeout', $timeout_filter );
		}
		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertEquals( 12.5, $this->http_log[0]['timeout'] );

		// Per-request RequestOptions overrides both default and filter.
		$this->http_log = array();
		add_filter( 'wp_ai_client_default_request_timeout', $timeout_filter );
		try {
			$options = RequestOptions::fromArray(
				array(
					RequestOptions::KEY_TIMEOUT => 7.0,
				)
			);
			$result  = wp_ai_client_prompt( 'per-request timeout' )
				->using_model( $model )
				->using_request_options( $options )
				->generate_text_result();
		} finally {
			remove_filter( 'wp_ai_client_default_request_timeout', $timeout_filter );
		}
		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertEquals( 7.0, $this->http_log[0]['timeout'] );
	}

	/**
	 * Experiment 7: Generation succeeds with no signed-in user (user id 0), and can still be blocked
	 * by another plugin's wp_ai_client_prevent_prompt filter.
	 */
	public function test_generation_succeeds_with_no_signed_in_user(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertFalse( is_user_logged_in() );

		$registry       = AiClient::defaultRegistry();
		$model          = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );
		$this->http_log = array();

		$result = wp_ai_client_prompt( 'background job prompt' )
			->using_model( $model )
			->generate_text_result();

		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertSame( 'Fake reply', $result->toText() );
		$this->assertCount( 1, $this->http_log );

		// A third-party prevent filter requiring a signed-in user blocks the call before any HTTP request.
		$this->http_log    = array();
		$require_logged_in = static function ( bool $prevent ): bool {
			return $prevent || ! is_user_logged_in();
		};
		add_filter( 'wp_ai_client_prevent_prompt', $require_logged_in );
		try {
			$blocked = wp_ai_client_prompt( 'background blocked' )
				->using_model( $model )
				->generate_text_result();
		} finally {
			remove_filter( 'wp_ai_client_prevent_prompt', $require_logged_in );
		}

		$this->assertInstanceOf( WP_Error::class, $blocked );
		$this->assertSame( 'prompt_prevented', $blocked->get_error_code() );
		$this->assertCount( 0, $this->http_log );
	}

	/**
	 * Experiment 8: Before and after actions fire publicly and carry prompt messages, system instruction
	 * (via model config), capability and full result to any listener.
	 */
	public function test_before_and_after_events_carry_prompt_and_result(): void {
		$registry = AiClient::defaultRegistry();
		$model    = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );

		$sequence     = array();
		$before_event = null;
		$after_event  = null;

		$on_before = static function ( $event ) use ( &$sequence, &$before_event ): void {
			$sequence[]   = 'before';
			$before_event = $event;
		};
		$on_after  = static function ( $event ) use ( &$sequence, &$after_event ): void {
			$sequence[]  = 'after';
			$after_event = $event;
		};

		add_action( 'wp_ai_client_before_generate_result', $on_before );
		add_action( 'wp_ai_client_after_generate_result', $on_after );

		$this->http_responder = function ( string $url, array $args ) use ( &$sequence ) {
			$sequence[] = 'http';
			return $this->default_http_response( $url, $args );
		};

		try {
			$result = wp_ai_client_prompt( 'prompt-payload-canary-701' )
				->using_model( $model )
				->using_system_instruction( 'system-instruction-canary-701' )
				->generate_text_result();
		} finally {
			remove_action( 'wp_ai_client_before_generate_result', $on_before );
			remove_action( 'wp_ai_client_after_generate_result', $on_after );
		}

		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertSame( array( 'before', 'http', 'after' ), $sequence );

		$this->assertInstanceOf( BeforeGenerateResultEvent::class, $before_event );
		$this->assertSame( CapabilityEnum::textGeneration(), $before_event->getCapability() );
		$this->assertSame( 'prompt-payload-canary-701', $before_event->getMessages()[0]->getParts()[0]->getText() );
		$this->assertSame( 'system-instruction-canary-701', $before_event->getModel()->getConfig()->getSystemInstruction() );

		$this->assertInstanceOf( AfterGenerateResultEvent::class, $after_event );
		$this->assertSame( CapabilityEnum::textGeneration(), $after_event->getCapability() );
		$this->assertSame( 'prompt-payload-canary-701', $after_event->getMessages()[0]->getParts()[0]->getText() );
		$this->assertSame( 'Fake reply', $after_event->getResult()->toText() );
		$this->assertSame( 10, $after_event->getResult()->getTokenUsage()->getPromptTokens() );

		// On provider HTTP failure, before fires and after does NOT fire.
		$error_sequence = array();
		$on_before_err  = static function () use ( &$error_sequence ): void {
			$error_sequence[] = 'before';
		};
		$on_after_err   = static function () use ( &$error_sequence ): void {
			$error_sequence[] = 'after';
		};

		add_action( 'wp_ai_client_before_generate_result', $on_before_err );
		add_action( 'wp_ai_client_after_generate_result', $on_after_err );
		$this->http_responder = function (): array {
			return $this->json_response( 500, array( 'error' => array( 'message' => 'Boom' ) ) );
		};

		try {
			$failed = wp_ai_client_prompt( 'fail event test' )->using_model( $model )->generate_text_result();
		} finally {
			remove_action( 'wp_ai_client_before_generate_result', $on_before_err );
			remove_action( 'wp_ai_client_after_generate_result', $on_after_err );
		}

		$this->assertInstanceOf( WP_Error::class, $failed );
		$this->assertSame( array( 'before' ), $error_sequence );
	}

	/**
	 * Experiment 9: Exactly one HTTP call per generation (and zero SDK retries on 429/503/network),
	 * while exposing that getProviderModel() makes a GET /models call when object cache is cold.
	 */
	public function test_exactly_one_http_call_per_generation_and_no_retries(): void {
		$registry = AiClient::defaultRegistry();

		// Cold object cache: getProviderModel() makes 1 GET /models; generation makes 1 POST /chat/completions.
		$this->clear_ai_client_cache();
		$this->http_log = array();

		$model = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );
		$this->assertCount( 1, $this->http_log );
		$this->assertSame( 'GET', $this->http_log[0]['method'] );
		$this->assertSame( FakeAiClientProvider::BASE_URL . '/models', $this->http_log[0]['url'] );

		$result = wp_ai_client_prompt( 'cold cache generation' )->using_model( $model )->generate_text_result();
		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertCount( 2, $this->http_log );
		$this->assertSame( 'POST', $this->http_log[1]['method'] );
		$this->assertSame( FakeAiClientProvider::BASE_URL . '/chat/completions', $this->http_log[1]['url'] );

		// Warm object cache: getProviderModel() + generate_text_result() makes exactly 1 HTTP call total.
		$this->http_log = array();
		$warm_model     = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );
		$warm_result    = wp_ai_client_prompt( 'warm cache generation' )->using_model( $warm_model )->generate_text_result();
		$this->assertInstanceOf( GenerativeAiResult::class, $warm_result );
		$this->assertCount( 1, $this->http_log );
		$this->assertSame( 'POST', $this->http_log[0]['method'] );
		$this->assertSame( FakeAiClientProvider::BASE_URL . '/chat/completions', $this->http_log[0]['url'] );

		// No hidden retries on 429, 503 or transport errors.
		$failure_responders = array(
			'429'     => function (): array {
				return $this->json_response( 429, array( 'error' => array( 'message' => 'Slow down' ) ), array( 'retry-after' => '1' ) );
			},
			'503'     => function (): array {
				return $this->json_response( 503, array( 'error' => array( 'message' => 'Unavailable' ) ), array( 'retry-after' => '1' ) );
			},
			'network' => static function (): WP_Error {
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			},
		);

		foreach ( $failure_responders as $label => $responder ) {
			$this->http_log       = array();
			$this->http_responder = $responder;
			$err                  = wp_ai_client_prompt( 'retry check ' . $label )->using_model( $warm_model )->generate_text_result();
			$this->assertInstanceOf( WP_Error::class, $err, 'Expected WP_Error for ' . $label );
			$this->assertCount( 1, $this->http_log, 'Expected exactly 1 HTTP call (no retry) for ' . $label );
		}

		// Cold cache GET /models failure throws directly from getProviderModel() (not wrapped in WP_Error).
		$this->clear_ai_client_cache();
		$this->http_responder = function (): array {
			return $this->json_response( 503, array( 'error' => array( 'message' => 'Models endpoint down' ) ) );
		};

		$thrown = null;
		try {
			$registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );
		} catch ( RuntimeException $e ) {
			$thrown = $e;
		}
		$this->assertInstanceOf( ServerException::class, $thrown );
	}

	/**
	 * Experiment 10: Proves GenerateTextApiBasedProviderAvailability sends a paid 1-token generation POST
	 * when isProviderConfigured() or unscoped is_supported_*() runs, and proves that using_model()
	 * performs zero hidden paid availability checks.
	 */
	public function test_no_hidden_paid_availability_check_with_exact_model(): void {
		$registry = AiClient::defaultRegistry();

		// Part A: Prove the SDK paid-check hazard on aiw-paid-check.
		$this->http_log = array();
		$this->assertTrue( $registry->isProviderConfigured( PaidCheckFakeAiClientProvider::PROVIDER_ID ) );
		$this->assertCount( 1, $this->http_log );
		$this->assertSame( 'POST', $this->http_log[0]['method'] );
		$this->assertSame( PaidCheckFakeAiClientProvider::BASE_URL . '/chat/completions', $this->http_log[0]['url'] );
		$probe_body = json_decode( (string) $this->http_log[0]['body'], true );
		$this->assertSame( 1, $probe_body['max_tokens'] ?? null );

		// Unscoped is_supported_for_text_generation() ALSO triggers availability checks across providers.
		$this->http_log = array();
		$this->assertTrue( wp_ai_client_prompt( 'any provider' )->is_supported_for_text_generation() );
		$paid_post_calls = array_values(
			array_filter(
				$this->http_log,
				static function ( array $entry ): bool {
					return PaidCheckFakeAiClientProvider::BASE_URL . '/chat/completions' === $entry['url'];
				}
			)
		);
		$this->assertNotEmpty( $paid_post_calls, 'Unscoped support check must trigger paid-check provider availability.' );

		// Part B: Exact model on aiw-fake triggers ZERO calls to aiw-paid-check for both support check and generation.
		$fake_model     = $registry->getProviderModel( FakeAiClientProvider::PROVIDER_ID, 'fake-alpha' );
		$this->http_log = array();

		$this->assertTrue(
			wp_ai_client_prompt( 'exact support check' )
				->using_model( $fake_model )
				->is_supported_for_text_generation()
		);
		$this->assertCount( 0, $this->http_log );

		$result = wp_ai_client_prompt( 'exact generation' )
			->using_model( $fake_model )
			->generate_text_result();

		$this->assertInstanceOf( GenerativeAiResult::class, $result );
		$this->assertCount( 1, $this->http_log );
		$this->assertSame( FakeAiClientProvider::BASE_URL . '/chat/completions', $this->http_log[0]['url'] );
	}

	/**
	 * Default intercepted HTTP responder for fake provider /models and /chat/completions endpoints.
	 *
	 * @param string               $url  Request URL.
	 * @param array<string, mixed> $args WordPress HTTP args.
	 * @return array<string, mixed>|WP_Error
	 */
	private function default_http_response( string $url, array $args ) {
		if ( FakeAiClientProvider::BASE_URL . '/models' === $url ) {
			return $this->json_response(
				200,
				array(
					'data' => array(
						array(
							'id'            => 'fake-alpha',
							'name'          => 'Fake Alpha',
							'supports_json' => true,
						),
						array(
							'id'            => 'fake-beta',
							'name'          => 'Fake Beta',
							'supports_json' => true,
						),
						array(
							'id'            => 'fake-no-json',
							'name'          => 'Fake Plain Text',
							'supports_json' => false,
						),
					),
				)
			);
		}

		if ( PaidCheckFakeAiClientProvider::BASE_URL . '/models' === $url ) {
			return $this->json_response(
				200,
				array(
					'data' => array(
						array(
							'id'            => 'paid-alpha',
							'name'          => 'Paid Alpha',
							'supports_json' => true,
						),
					),
				)
			);
		}

		if (
			FakeAiClientProvider::BASE_URL . '/chat/completions' === $url ||
			PaidCheckFakeAiClientProvider::BASE_URL . '/chat/completions' === $url
		) {
			$decoded = json_decode( (string) ( $args['body'] ?? '' ), true );
			$model   = is_array( $decoded ) && isset( $decoded['model'] ) ? (string) $decoded['model'] : 'fake-alpha';

			return $this->json_response(
				200,
				array(
					'id'      => 'chatcmpl_default',
					'model'   => $model,
					'choices' => array(
						array(
							'message'       => array(
								'role'    => 'assistant',
								'content' => 'Fake reply',
							),
							'finish_reason' => 'stop',
						),
					),
					'usage'   => array(
						'prompt_tokens'     => 10,
						'completion_tokens' => 4,
						'total_tokens'      => 14,
					),
				)
			);
		}

		return new WP_Error( 'aiw_test_unexpected_url', 'Blocked unexpected URL: ' . $url );
	}

	/**
	 * Builds a WordPress HTTP API response array with JSON body.
	 *
	 * @param int                   $status  HTTP status code.
	 * @param array<string, mixed>  $payload JSON-serializable body.
	 * @param array<string, string> $headers Extra response headers.
	 * @return array<string, mixed>
	 */
	private function json_response( int $status, array $payload, array $headers = array() ): array {
		return array(
			'headers'  => array_merge(
				array( 'content-type' => 'application/json' ),
				$headers
			),
			'body'     => (string) wp_json_encode( $payload ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Flushes the WordPress object cache used by WP_AI_Client_Cache.
	 *
	 * @return void
	 */
	private function clear_ai_client_cache(): void {
		AiClient::getCache()->clear();
		wp_cache_flush();
	}
}
