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

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $aiw_root ) {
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

require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/bootstrap.php';
require __DIR__ . '/RealTablesTestCase.php';
