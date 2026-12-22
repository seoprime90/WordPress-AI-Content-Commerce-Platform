<?php
/**
 * Configuration for a disposable test database. Never point this at real data: the test
 * suite drops and recreates its tables.
 *
 * @package Aiw
 */

define( 'ABSPATH', rtrim( getenv( 'WP_CORE_DIR' ), '/' ) . '/' );

define( 'DB_NAME', getenv( 'AIW_TEST_DB_NAME' ) );
define( 'DB_USER', getenv( 'AIW_TEST_DB_USER' ) );
define( 'DB_PASSWORD', getenv( 'AIW_TEST_DB_PASSWORD' ) );
define( 'DB_HOST', getenv( 'AIW_TEST_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

define( 'WP_TESTS_DOMAIN', 'example.test' );
define( 'WP_TESTS_EMAIL', 'admin@example.test' );
define( 'WP_TESTS_TITLE', 'Test' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WP_DEBUG', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
