<?php
/**
 * The bundled libraries are exactly what was recorded.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Covers plugin/libraries.
 */
final class BundledLibraryTest extends TestCase {

	private const VERSION = '4.2.0';

	/**
	 * SHA-256 over every file's path and SHA-256, in path order.
	 */
	private const CHECKSUM = '8f8d80c53cec1a66286a448558d063b442c4eded4b9797a4cb3c29c26465f337';

	/**
	 * Any edit, added file or removed file changes the checksum.
	 */
	public function test_action_scheduler_is_unmodified(): void {
		$root  = dirname( __DIR__, 2 ) . '/plugin/libraries/action-scheduler';
		$files = array();

		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$files[ './' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) ) ] = hash_file( 'sha256', $file->getPathname() );
		}

		ksort( $files, SORT_STRING );
		$lines = '';

		foreach ( $files as $path => $hash ) {
			$lines .= $hash . '  ' . $path . "\n";
		}

		$this->assertSame( self::CHECKSUM, hash( 'sha256', $lines ) );
	}

	/**
	 * The recorded version is the one the library declares, and its licence ships with it.
	 */
	public function test_recorded_version_and_licence(): void {
		$root = dirname( __DIR__, 2 ) . '/plugin/libraries';

		$this->assertStringContainsString( ' * Version: ' . self::VERSION . "\n", (string) file_get_contents( $root . '/action-scheduler/action-scheduler.php' ) );
		$this->assertStringContainsString( 'Version: **' . self::VERSION . '**', (string) file_get_contents( $root . '/README.md' ) );
		$this->assertStringContainsString( 'GNU GENERAL PUBLIC LICENSE', (string) file_get_contents( $root . '/action-scheduler/license.txt' ) );
	}
}
