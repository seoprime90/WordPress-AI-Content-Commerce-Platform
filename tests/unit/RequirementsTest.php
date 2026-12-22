<?php
/**
 * Version matrix for the requirement guard.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Covers aiw_platform_unmet_requirements().
 */
final class RequirementsTest extends TestCase {

	/**
	 * Supported and unsupported version pairs.
	 *
	 * @return array<string, array{string, string, array<string, string>}>
	 */
	public static function versions(): array {
		return array(
			'minimum'              => array( '8.2.0', '7.0', array() ),
			'newer'                => array( '8.5.1', '7.2', array() ),
			'patch release'        => array( '8.3.6', '7.0.4', array() ),
			'WordPress beta'       => array( '8.2.0', '7.0-beta1', array() ),
			'old PHP'              => array( '8.1.29', '7.0', array( 'php' => '8.2' ) ),
			'very old PHP'         => array( '7.4.33', '7.2', array( 'php' => '8.2' ) ),
			'old WordPress'        => array( '8.2.0', '6.9.4', array( 'wp' => '7.0' ) ),
			'old WordPress branch' => array( '8.2.0', '6.9-RC1', array( 'wp' => '7.0' ) ),
			'both old'             => array(
				'8.0.0',
				'6.8',
				array(
					'php' => '8.2',
					'wp'  => '7.0',
				),
			),
		);
	}

	/**
	 * Each pair reports exactly what is missing.
	 *
	 * @dataProvider versions
	 *
	 * @param string                $php      PHP version.
	 * @param string                $wp       WordPress version.
	 * @param array<string, string> $expected Unmet requirements.
	 */
	public function test_reports_unmet_requirements( string $php, string $wp, array $expected ): void {
		$this->assertSame( $expected, aiw_platform_unmet_requirements( $php, $wp ) );
	}
}
