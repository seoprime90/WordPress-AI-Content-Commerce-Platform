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
	}
);

require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/bootstrap.php';
require __DIR__ . '/RealTablesTestCase.php';
