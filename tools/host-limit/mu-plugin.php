<?php
/**
 * Test-site only: registers the fake provider and two ways to reach it. Never shipped.
 *
 * @package Aiw
 */

use Aiw\Contracts\Ai\AiGateway;
use Aiw\Contracts\Ai\AiRequest;
use Aiw\Tests\Fixtures\AiClient\FakeAiClientProvider;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;

// The provider is on a private Docker network, which WordPress would otherwise refuse.
add_filter( 'http_request_host_is_external', '__return_true' );
add_filter( 'http_allowed_safe_ports', static fn( $ports ) => array_merge( $ports, array( 8080 ) ) );

add_action(
	'init',
	static function () {
		foreach ( array( 'ModelMetadataDirectory', 'TextGenerationModel', 'Provider' ) as $class ) {
			require_once '/fixtures/FakeAiClient' . $class . '.php';
		}

		// The fake classes name their sibling provider.
		require_once '/fixtures/PaidCheckFakeAiClientProvider.php';

		$registry = AiClient::defaultRegistry();
		$registry->registerProvider( FakeAiClientProvider::class );
		$registry->setProviderRequestAuthentication( FakeAiClientProvider::class, new ApiKeyRequestAuthentication( 'not-a-secret' ) );
	},
	1
);

// The "job" path: a gateway call made by WP-Cron.
add_action(
	'aiw_host_limit_job',
	static function ( int $user ) {
		try {
			Aiw\Kernel::container()->get( AiGateway::class )->run( new AiRequest( 'core.test', $user, 'Reply briefly.', 'hi', 16 ) );
		} catch ( Exception $error ) {
			error_log( 'host-limit job: ' . $error->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
);

// The control: proves that the host really kills a request that runs too long.
if ( isset( $_GET['aiw_sleep'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test site only.
	sleep( (int) $_GET['aiw_sleep'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test site only.
	exit( 'survived' );
}
