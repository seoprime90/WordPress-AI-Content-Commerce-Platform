<?php
/**
 * AIW-702: the WordPress AI Client adapter against fake providers.
 *
 * Every HTTP call is intercepted; no real endpoint is contacted.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\ErrorClass;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\ProviderError;
use Aiw\Contracts\Ai\ProviderResult;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Gateway\Adapters\WpAiClient\WpAiClientAdapter;
use Aiw\Tests\Fixtures\AiClient\FakeAiClientProvider;
use Aiw\Tests\Fixtures\AiClient\FakeAiClientTextGenerationModel;
use Aiw\Tests\Fixtures\AiClient\PaidCheckFakeAiClientProvider;
use WP_Error;
use WP_UnitTestCase;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;

// Contract properties are camelCase.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

require_once dirname( __DIR__ ) . '/fixtures/AiClient/FakeAiClientTextGenerationModel.php';
require_once dirname( __DIR__ ) . '/fixtures/AiClient/FakeAiClientModelMetadataDirectory.php';
require_once dirname( __DIR__ ) . '/fixtures/AiClient/FakeAiClientProvider.php';
require_once dirname( __DIR__ ) . '/fixtures/AiClient/PaidCheckFakeAiClientProvider.php';

/**
 * Exercises the adapter's requests, errors, usage and discovery.
 */
final class WpAiClientAdapterTest extends WP_UnitTestCase {

	/**
	 * Intercepted requests as "METHOD url".
	 *
	 * @var string[]
	 */
	private array $calls = array();

	/**
	 * Timeout of the last intercepted request, by method.
	 *
	 * @var array<string, float>
	 */
	private array $timeouts = array();

	/**
	 * Redirect limit of the last intercepted request, by method.
	 *
	 * @var array<string, int>
	 */
	private array $redirects = array();

	/**
	 * Decoded body of the last generation request.
	 *
	 * @var array<string, mixed>
	 */
	private array $sent = array();

	/**
	 * Reply to the model list call.
	 *
	 * @var array<string, mixed>|WP_Error
	 */
	private $models_reply;

	/**
	 * Reply to the generation call.
	 *
	 * @var array<string, mixed>|WP_Error
	 */
	private $chat_reply;

	/**
	 * Registers the fake providers and intercepts HTTP.
	 */
	public function set_up(): void {
		parent::set_up();

		FakeAiClientTextGenerationModel::reset();
		$registry = AiClient::defaultRegistry();

		foreach ( array( FakeAiClientProvider::class, PaidCheckFakeAiClientProvider::class ) as $class ) {
			if ( ! $registry->hasProvider( $class ) ) {
				$registry->registerProvider( $class );
			}
			$registry->setProviderRequestAuthentication( $class, new ApiKeyRequestAuthentication( 'aiw-fake-key-not-real' ) );
		}

		AiClient::getCache()->clear();
		wp_cache_flush();
		delete_transient( 'aiw_ai_models' );

		$this->calls        = array();
		$this->models_reply = $this->json(
			200,
			array(
				'data' => array(
					array(
						'id'            => 'fake-alpha',
						'name'          => 'Alpha',
						'supports_json' => true,
					),
					array(
						'id'            => 'fake-no-json',
						'name'          => 'Plain',
						'supports_json' => false,
					),
				),
			)
		);
		$this->chat_reply   = $this->chat( 'Hello back' );

		add_filter( 'pre_http_request', array( $this, 'intercept' ), 10, 3 );
	}

	/**
	 * Removes the interceptor and cached models.
	 */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'intercept' ), 10 );
		AiClient::getCache()->clear();
		delete_transient( 'aiw_ai_models' );
		parent::tear_down();
	}

	/**
	 * Answers every outgoing request.
	 *
	 * @param mixed                $pre  Unused.
	 * @param array<string, mixed> $args Request.
	 * @param string               $url  Address.
	 * @return array<string, mixed>|WP_Error
	 */
	public function intercept( $pre, array $args, string $url ) {
		$this->calls[]                      = $args['method'] . ' ' . $url;
		$this->timeouts[ $args['method'] ]  = (float) $args['timeout'];
		$this->redirects[ $args['method'] ] = (int) $args['redirection'];

		if ( str_ends_with( $url, '/models' ) ) {
			return $this->models_reply;
		}

		$this->sent = (array) json_decode( (string) $args['body'], true );

		return $this->chat_reply;
	}

	/**
	 * One POST to the named model, with the request's settings, and a normalized reply.
	 */
	public function test_request_goes_to_the_exact_model_only(): void {
		$result = $this->run_request( new AiRequest( 'demo', 1, 'Be brief.', 'Hello', 50, temperature: 0.2 ) );

		$this->assertSame( 'Hello back', $result->output );
		$this->assertSame( 'fake-alpha-0101', $result->reportedModel );
		$this->assertSame( 'chatcmpl-1', $result->providerRequestId );
		$this->assertSame( array( 7, 3, 0 ), array( $result->usage->inputTokens, $result->usage->outputTokens, $result->usage->thoughtTokens ) );
		$this->assertSame(
			array(
				'GET ' . FakeAiClientProvider::BASE_URL . '/models',
				'POST ' . FakeAiClientProvider::BASE_URL . '/chat/completions',
			),
			$this->calls
		);
		$this->assertSame( 'fake-alpha', $this->sent['model'] );
		$this->assertSame( 50, $this->sent['max_tokens'] );
		$this->assertSame( 0.2, $this->sent['temperature'] );
		$this->assertStringContainsString( 'Be brief.', (string) wp_json_encode( $this->sent['messages'] ) );
	}

	/**
	 * A site's longer default does not apply: the lock deadline counts from 30 s.
	 */
	public function test_request_timeout_is_fixed(): void {
		add_filter( 'wp_ai_client_default_request_timeout', static fn () => 600 );

		try {
			$this->run_request();
		} catch ( ProviderError ) {
			// No reply is queued; only the request that was built matters.
			unset( $ignored );
		}

		$this->assertEqualsWithDelta( 20.0, FakeAiClientTextGenerationModel::$last_timeout, 1.0 );
	}

	/**
	 * A provider add-on that raises the timeout on the request itself is held to the time given, for this call only.
	 */
	public function test_a_provider_cannot_lengthen_the_call(): void {
		add_filter(
			'http_request_args',
			static function ( array $args ): array {
				$args['timeout'] = 120;

				return $args;
			}
		);

		// The model lookup runs under the execution lock too, so it is held as well.
		$this->run_request();
		$this->assertEqualsWithDelta( 20.0, $this->timeouts['GET'], 1.0 );
		$this->assertEqualsWithDelta( 20.0, $this->timeouts['POST'], 1.0 );
		// Each redirect would get its own 30 s.
		$this->assertSame( array( 0, 0 ), array( $this->redirects['GET'], $this->redirects['POST'] ) );

		wp_remote_post( 'https://example.com/other', array( 'body' => '{}' ) );
		$this->assertSame( 120.0, $this->timeouts['POST'] );
	}

	/**
	 * Listing models happens inside a request's time budget, so it is held to a few seconds.
	 */
	public function test_model_listing_is_held_to_a_short_time(): void {
		$this->adapter()->models();

		$this->assertEqualsWithDelta( 5.0, $this->timeouts['GET'], 1.0 );
	}

	/**
	 * Missing and all-zero usage are unknown, never zero consumption.
	 */
	public function test_missing_or_zero_usage_is_unknown(): void {
		$this->chat_reply = $this->chat( 'x', null );
		$this->assertNull( $this->run_request()->usage );

		$this->chat_reply = $this->chat(
			'x',
			array(
				'prompt_tokens'     => 0,
				'completion_tokens' => 0,
				'total_tokens'      => 0,
			)
		);
		$this->assertNull( $this->run_request()->usage );

		// One known count may already prove an overage, so it is kept; the ledger never bills below the reservation.
		$this->chat_reply = $this->chat( 'x', array( 'prompt_tokens' => 9 ) );
		$usage            = $this->run_request()->usage;
		$this->assertSame( array( 9, 0 ), array( $usage?->inputTokens, $usage?->outputTokens ) );
	}

	/**
	 * JSON output is checked; a refusal and a bad reply may have been billed.
	 */
	public function test_unusable_replies(): void {
		$json = new AiRequest( 'demo', 1, '', 'Hi', 50, OutputKind::Json, array( 'type' => 'object' ) );

		$this->chat_reply = $this->chat( '{"ok":true}' );
		$this->assertSame( '{"ok":true}', $this->run_request( $json )->output );

		// The pipeline rejects broken JSON; the adapter keeps the token counts the money follows.
		$this->chat_reply = $this->chat(
			'not json',
			array(
				'prompt_tokens'     => 4,
				'completion_tokens' => 6,
				'total_tokens'      => 10,
			)
		);
		$this->assertSame( 6, $this->run_request( $json )->usage?->outputTokens );

		$this->chat_reply = $this->chat( 'no', finish: 'content_filter' );
		$this->assert_failure( ErrorClass::ContentRefused, true );

		$this->chat_reply = $this->json( 200, array( 'nonsense' => true ) );
		$this->assert_failure( ErrorClass::BadOutput, true );

		// A reply with no text keeps its token counts.
		$this->chat_reply = $this->json(
			200,
			array(
				'id'      => 'chatcmpl-2',
				'model'   => 'fake-alpha-0101',
				'choices' => array(
					array(
						'message'       => array(
							'role'       => 'assistant',
							'tool_calls' => array(
								array(
									'id'       => 'call-1',
									'type'     => 'function',
									'function' => array(
										'name'      => 'noop',
										'arguments' => '{}',
									),
								),
							),
						),
						'finish_reason' => 'tool_calls',
					),
				),
				'usage'   => array(
					'prompt_tokens'     => 4,
					'completion_tokens' => 6,
					'total_tokens'      => 10,
				),
			)
		);
		$this->assertSame( 6, $this->assert_failure( ErrorClass::BadOutput, true )->usage?->outputTokens );
	}

	/**
	 * Generation errors carry the class and billing flag the gateway settles by.
	 */
	public function test_generation_errors(): void {
		$cases = array(
			array( 401, ErrorClass::SignIn, false ),
			array( 400, ErrorClass::InvalidRequest, false ),
			array( 429, ErrorClass::RateLimited, true ),
			array( 503, ErrorClass::ProviderDown, true ),
		);

		foreach ( $cases as list( $status, $class, $billed ) ) {
			$this->chat_reply = $this->json( $status, array( 'error' => array( 'message' => 'bad sk-abcdefghijklmnopqrstuvwx' ) ) );
			$error            = $this->assert_failure( $class, $billed );
			$this->assertSame( $status, $error->httpStatus );
			$this->assertStringNotContainsString( 'sk-abcdefghijklmnopqrstuvwx', $error->getMessage() );
		}

		$this->chat_reply = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		$this->assert_failure( ErrorClass::Timeout, true );

		$this->chat_reply = new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' );
		$this->assert_failure( ErrorClass::Network, false );

		FakeAiClientTextGenerationModel::$next_php_error = new \Error( 'boom' );
		$this->assert_failure( ErrorClass::Unknown, true );
	}

	/**
	 * A failed model list call without a persistent cache throws in the SDK; nothing was billed.
	 */
	public function test_model_lookup_failures(): void {
		$cases = array(
			array( $this->json( 401, array() ), ErrorClass::SignIn ),
			array( $this->json( 429, array() ), ErrorClass::RateLimited ),
			array( $this->json( 500, array() ), ErrorClass::ProviderDown ),
			array( new WP_Error( 'http_request_failed', 'Failed to connect' ), ErrorClass::Network ),
		);

		foreach ( $cases as list( $reply, $class ) ) {
			AiClient::getCache()->clear();
			$this->models_reply = $reply;
			$this->assert_failure( $class, false );
		}

		$this->assertNotContains( 'POST ' . FakeAiClientProvider::BASE_URL . '/chat/completions', $this->calls );

		$this->models_reply = $this->json( 200, array( 'data' => array() ) );
		$this->assert_failure( ErrorClass::InvalidRequest, false );

		AiClient::getCache()->clear();
		$this->models_reply = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		$this->assert_failure( ErrorClass::Timeout, false );

		$this->assert_failure( ErrorClass::InvalidRequest, false, null, new ModelInfo( 'fake', FakeAiClientProvider::PROVIDER_ID, 'fake-alpha', array() ) );

		$this->assert_failure( ErrorClass::SignIn, false, null, new ModelInfo( 'ai-client', 'aiw-gone', 'x', array() ) );
	}

	/**
	 * Unsupported options and a blocked site are refused before anything is sent.
	 */
	public function test_refused_before_sending(): void {
		$json = new AiRequest( 'demo', 1, '', 'Hi', 50, OutputKind::Json, array( 'type' => 'object' ) );
		$this->assert_failure( ErrorClass::CapabilityNotSupported, false, $json, new ModelInfo( 'ai-client', FakeAiClientProvider::PROVIDER_ID, 'fake-no-json', array() ) );

		add_filter( 'wp_ai_client_prevent_prompt', '__return_true' );
		$this->assert_failure( ErrorClass::SignIn, false );

		foreach ( $this->calls as $call ) {
			$this->assertStringStartsWith( 'GET ', $call );
		}
	}

	/**
	 * Discovery uses only free model lists, keeps them, and survives a failing provider.
	 */
	public function test_discovery_never_makes_a_paid_check(): void {
		$adapter = $this->adapter();

		$this->assertTrue( $adapter->isConfigured() );
		$found = array_map(
			static function ( ModelInfo $model ): string {
				return $model->provider . '/' . $model->model;
			},
			$adapter->models()
		);
		$this->assertContains( FakeAiClientProvider::PROVIDER_ID . '/fake-alpha', $found );
		$this->assertNull( $adapter->models()[0]->price );

		foreach ( $this->calls as $call ) {
			$this->assertStringStartsWith( 'GET ', $call );
		}

		$count = count( $this->calls );
		AiClient::getCache()->clear();
		$adapter->models();
		$this->assertCount( $count, $this->calls );

		delete_transient( 'aiw_ai_models' );
		AiClient::getCache()->clear();
		$this->models_reply = $this->json( 500, array() );
		$this->assertFalse( $adapter->isConfigured() );

		$count = count( $this->calls );
		AiClient::getCache()->clear();
		$adapter->models();
		$this->assertCount( $count, $this->calls );
	}

	/**
	 * F17: while a request is in flight, asking what is available makes no paid call, even with a cold cache.
	 */
	public function test_f17_availability_during_a_request_makes_no_paid_call(): void {
		$adapter = $this->adapter();
		$during  = null;
		$probe   = function ( $reply, array $args, string $url ) use ( $adapter, &$during ) {
			if ( null === $during && str_ends_with( $url, '/chat/completions' ) ) {
				$before = count( $this->calls );
				delete_transient( 'aiw_ai_models' );
				AiClient::getCache()->clear();
				$adapter->isConfigured();
				$adapter->models();
				$during = array_slice( $this->calls, $before );
			}

			return $reply;
		};
		add_filter( 'pre_http_request', $probe, 20, 3 );

		try {
			$this->run_request();
		} finally {
			remove_filter( 'pre_http_request', $probe, 20 );
		}

		$this->assertNotEmpty( $during );

		foreach ( $during as $call ) {
			$this->assertStringStartsWith( 'GET ', $call );
		}
	}

	/**
	 * The adapter listens to no AI Client event, so it can store none of their content.
	 */
	public function test_no_event_listeners(): void {
		$this->run_request();

		$this->assertFalse( has_action( 'wp_ai_client_before_generate_result' ) );
		$this->assertFalse( has_action( 'wp_ai_client_after_generate_result' ) );
	}

	/**
	 * A new adapter.
	 */
	private function adapter(): WpAiClientAdapter {
		$redactor = new SecretRedactor();

		return new WpAiClientAdapter( $redactor, new ErrorLogLogger( $redactor, false, static function (): void {} ) );
	}

	/**
	 * Runs a request against the first fake model.
	 *
	 * @param AiRequest|null $request Request.
	 * @param ModelInfo|null $model   Model.
	 */
	private function run_request( ?AiRequest $request = null, ?ModelInfo $model = null ): ProviderResult {
		return $this->adapter()->execute(
			$model ?? new ModelInfo( 'ai-client', FakeAiClientProvider::PROVIDER_ID, 'fake-alpha', array() ),
			$request ?? new AiRequest( 'demo', 1, '', 'Hello', 50 ),
			20
		);
	}

	/**
	 * Expects a ProviderError of one class and billing flag.
	 *
	 * @param ErrorClass     $expected Expected class.
	 * @param bool           $billed  Expected flag.
	 * @param AiRequest|null $request Request.
	 * @param ModelInfo|null $model   Model.
	 */
	private function assert_failure( ErrorClass $expected, bool $billed, ?AiRequest $request = null, ?ModelInfo $model = null ): ProviderError {
		try {
			$this->run_request( $request, $model );
		} catch ( ProviderError $error ) {
			$this->assertSame( $expected, $error->errorClass, $error->getMessage() );
			$this->assertSame( $billed, $error->mayHaveBeenBilled, $error->getMessage() );
			return $error;
		}

		$this->fail( 'No ProviderError for ' . $expected->value );
	}

	/**
	 * A chat completion reply.
	 *
	 * @param string                  $text   Content.
	 * @param array<string, int>|null $usage  Token usage, or null to leave it out.
	 * @param string                  $finish Finish reason.
	 * @return array<string, mixed>
	 */
	private function chat( string $text, ?array $usage = array(
		'prompt_tokens'     => 7,
		'completion_tokens' => 3,
		'total_tokens'      => 10,
	), string $finish = 'stop' ): array {
		$body = array(
			'id'      => 'chatcmpl-1',
			'model'   => 'fake-alpha-0101',
			'choices' => array(
				array(
					'message'       => array(
						'role'    => 'assistant',
						'content' => $text,
					),
					'finish_reason' => $finish,
				),
			),
		);

		if ( null !== $usage ) {
			$body['usage'] = $usage;
		}

		return $this->json( 200, $body );
	}

	/**
	 * An HTTP reply for pre_http_request.
	 *
	 * @param int                  $status Status.
	 * @param array<string, mixed> $body   Body.
	 * @return array<string, mixed>
	 */
	private function json( int $status, array $body ): array {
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
}
