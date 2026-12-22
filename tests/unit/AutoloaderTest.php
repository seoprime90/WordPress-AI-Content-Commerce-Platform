<?php
/**
 * Autoloader mapping.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Autoloader;
use PHPUnit\Framework\TestCase;

/**
 * Covers Autoloader.
 */
final class AutoloaderTest extends TestCase {

	/**
	 * Namespaces map to directories.
	 */
	public function test_maps_nested_namespaces(): void {
		$this->assertSame( '/src/Core/Modules/Registry.php', Autoloader::file_for( 'Aiw\\Core\\Modules\\Registry', '/src/' ) );
	}

	/**
	 * Foreign and malformed names are ignored.
	 */
	public function test_ignores_other_names(): void {
		foreach ( array( 'Aiw', 'AiwX\\Kernel', 'Other\\Kernel', 'Aiw\\..\\Secret', 'Aiw\\a/b', 'Aiw\\\\Kernel' ) as $name ) {
			$this->assertNull( Autoloader::file_for( $name, '/src/' ), $name );
		}
	}

	/**
	 * A plugin class loads through the registered autoloader.
	 */
	public function test_loads_the_kernel(): void {
		$this->assertTrue( class_exists( 'Aiw\\Kernel' ) );
	}
}
