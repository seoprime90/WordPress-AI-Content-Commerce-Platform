<?php
/**
 * Unit tests run without WordPress.
 *
 * @package Aiw
 */

define( 'ABSPATH', __DIR__ . '/' );

require dirname( __DIR__, 2 ) . '/plugin/requirements.php';
require dirname( __DIR__, 2 ) . '/plugin/src/Autoloader.php';

\Aiw\Autoloader::register( dirname( __DIR__, 2 ) . '/plugin/src/' );

require dirname( __DIR__ ) . '/fixtures/FixtureModule.php';
foreach ( array( 'CrashPoint', 'SimulatedCrash', 'FakeAdapter' ) as $aiw_fixture ) {
	require dirname( __DIR__ ) . '/fixtures/Ai/' . $aiw_fixture . '.php';
}
