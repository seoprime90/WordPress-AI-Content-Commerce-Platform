<?php
/**
 * Logging as the kernel wires it.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Logging\Redactor;
use Aiw\Kernel;
use WP_UnitTestCase;

/**
 * Covers the logger service.
 */
final class LoggingTest extends WP_UnitTestCase {

	/**
	 * The entry reaches the PHP error log without its secrets, with no table involved.
	 */
	public function test_logger_writes_redacted_lines_to_the_error_log(): void {
		$file     = (string) tempnam( get_temp_dir(), 'aiw' );
		$previous = ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$queries  = $GLOBALS['wpdb']->num_queries;

		Kernel::container()->get( Logger::class )->log( 'error', 'test', 'request failed', array( 'api_key' => 'CANARY9' ) );

		ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		$written = (string) file_get_contents( $file );
		unlink( $file );

		$this->assertStringContainsString( 'aiw-platform.test.error: request failed', $written );
		$this->assertStringNotContainsString( 'CANARY9', $written );
		$this->assertSame( $queries, $GLOBALS['wpdb']->num_queries );
		$this->assertInstanceOf( Redactor::class, Kernel::container()->get( Redactor::class ) );
	}
}
