<?php
/**
 * A separate PHP process with its own database connection, for concurrency and interruption tests.
 *
 * Usage: php migration-worker.php race|die|core|core-die|swap <start time> [<expected> <next>]
 *
 * @package Aiw
 */

use Aiw\Contracts\Database\SchemaBuilder;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\MigrationRunner;
use Aiw\Core\Database\SchemaStateStore;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Tests\Fixtures\FixtureMigration;
use Aiw\Tests\Fixtures\ItemSchema;

$_SERVER['HTTP_HOST'] = 'example.test';

require __DIR__ . '/wp-tests-config.php';
require ABSPATH . 'wp-settings.php';
require dirname( __DIR__, 2 ) . '/plugin/src/Autoloader.php';
Aiw\Autoloader::register( dirname( __DIR__, 2 ) . '/plugin/src/' );
require __DIR__ . '/../fixtures/ItemSchema.php';

list( , $aiw_mode, $aiw_start ) = $argv;

// Everyone starts together.
while ( microtime( true ) < (float) $aiw_start ) {
	usleep( 1000 );
}

if ( 'swap' === $aiw_mode ) {
	echo ( new SchemaStateStore() )->swap( $argv[3], $argv[4] ) ? 'won' : 'lost';
	exit( 0 );
}

if ( 'core' === $aiw_mode || 'core-die' === $aiw_mode ) {
	if ( 'core-die' === $aiw_mode ) {
		// The process ends after the first table, when the second is about to be created.
		add_filter(
			'query',
			static function ( $query ) {
				if ( preg_match( '/^CREATE TABLE \S*aiw_audit_log/', $query ) ) {
					exit( 3 );
				}
				return $query;
			}
		);
	}

	$aiw_runner = new MigrationRunner( new SchemaStateStore(), new WpSchemaBuilder(), new ErrorLogLogger( new SecretRedactor() ), '1.0.0' );
	$aiw_runner->add(
		'core',
		static function () {
			return array( new CoreTables() );
		}
	);
	$aiw_runner->run( 'core' );
	echo 'done';
	exit( 0 );
}

$aiw_steps = array();

foreach ( array( 1, 2 ) as $aiw_version ) {
	$aiw_steps[] = new FixtureMigration(
		'items',
		$aiw_version,
		static function ( SchemaBuilder $schema ) use ( $aiw_mode, $aiw_version ) {
			global $wpdb;

			$schema->apply( 'items', ItemSchema::sql( $schema, $aiw_version ) );
			$schema->seed( 'items', array( 'code' => 'lock' ), array() );

			if ( 'die' === $aiw_mode ) {
				// The process ends after the table and the row, before anything is recorded.
				exit( 3 );
			}

			$wpdb->insert( $wpdb->prefix . 'aiw_items', array( 'code' => 'step' . $aiw_version . '-' . getmypid() ) );
			usleep( 300000 );
		}
	);
}

$aiw_runner = new MigrationRunner( new SchemaStateStore(), new WpSchemaBuilder(), new ErrorLogLogger( new SecretRedactor() ), '1.0.0' );
$aiw_runner->add(
	'items',
	static function () use ( $aiw_steps ) {
		return $aiw_steps;
	}
);
$aiw_runner->run( 'items' );
echo 'done';
