<?php
/**
 * Boots WordPress' own test suite with the plugin loaded.
 *
 * @package Aiw
 */

$aiw_root = dirname( __DIR__, 2 );

require $aiw_root . '/vendor/autoload.php';

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $aiw_root . '/vendor/yoast/phpunit-polyfills' );

require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/functions.php';

// Set in the WooCommerce CI job: the path of a WooCommerce copy inside the test site.
$aiw_woocommerce = (string) getenv( 'AIW_WOOCOMMERCE_DIR' );

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $aiw_root, $aiw_woocommerce ) {
		if ( '' !== $aiw_woocommerce ) {
			require $aiw_woocommerce . '/woocommerce.php';
		}
		require $aiw_root . '/plugin/aiw-platform.php';
		// The fixture module joins the way an add-on would.
		add_filter(
			'aiw_register_modules',
			static function ( $modules ) {
				require_once __DIR__ . '/../fixtures/FixtureModule.php';
				$modules[] = new Aiw\Tests\Fixtures\FixtureModule();
				return $modules;
			}
		);
	}
);

if ( '' !== $aiw_woocommerce ) {
	tests_add_filter(
		'setup_theme',
		static function () {
			WC_Install::install();
		}
	);
}

// Asks for Action Scheduler work before it is ready, as a module booting early would.
// ActionSchedulerTest checks what happened.
$GLOBALS['aiw_early'] = array(
	'misuse' => array(),
);

tests_add_filter(
	'doing_it_wrong_run',
	static function ( $name ) {
		if ( 0 === strpos( (string) $name, 'as_' ) ) {
			$GLOBALS['aiw_early']['misuse'][] = $name;
		}
	}
);

tests_add_filter(
	'plugins_loaded',
	static function () {
		$readiness = new Aiw\Core\Jobs\ActionSchedulerReadiness();

		$GLOBALS['aiw_early']['ready_at_plugins_loaded'] = $readiness->is_ready();
		$readiness->when_ready(
			static function () {
				$GLOBALS['aiw_early']['action_id'] = as_schedule_single_action( time() + HOUR_IN_SECONDS, 'aiw_test_early' );
			}
		);
		$GLOBALS['aiw_early']['ran_immediately'] = isset( $GLOBALS['aiw_early']['action_id'] );
	},
	20
);

tests_add_filter(
	'init',
	static function () {
		require_once __DIR__ . '/../fixtures/AiClient/FakeAiClientTextGenerationModel.php';
		require_once __DIR__ . '/../fixtures/AiClient/FakeAiClientModelMetadataDirectory.php';
		require_once __DIR__ . '/../fixtures/AiClient/FakeAiClientProvider.php';

		$registry = WordPress\AiClient\AiClient::defaultRegistry();
		if ( ! $registry->hasProvider( Aiw\Tests\Fixtures\AiClient\FakeAiClientProvider::PROVIDER_ID ) ) {
			$registry->registerProvider( Aiw\Tests\Fixtures\AiClient\FakeAiClientProvider::class );
		}
	},
	10
);

require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/bootstrap.php';
require __DIR__ . '/RealTablesTestCase.php';
require __DIR__ . '/SchemaTestCase.php';
