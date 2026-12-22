<?php
/**
 * The role matrix.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Modules\Requirements;
use Aiw\Core\Container\ServiceContainer;
use Aiw\Core\Modules\ModuleRunner;
use Aiw\Core\Permissions\CapabilityMap;
use Aiw\Tests\Fixtures\FixtureModule;
use PHPUnit\Framework\TestCase;

/**
 * Covers the matrix and what modules may add to it.
 */
final class CapabilityMapTest extends TestCase {

	/**
	 * The core matrix is the table in docs/architecture.md.
	 */
	public function test_core_matrix_matches_the_architecture_document(): void {
		$document = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/architecture.md' );
		preg_match_all( '/^\| `(aiw_[a-z_]+)` \|[^|]+\| ([^|]+) \|$/m', $document, $rows, PREG_SET_ORDER );
		$documented = array();

		foreach ( $rows as $row ) {
			$documented[ $row[1] ] = array_map(
				static fn( string $role ): string => str_replace( ' ', '_', strtolower( trim( $role ) ) ),
				explode( ',', $row[2] )
			);
		}

		$this->assertCount( 8, $documented );
		$this->assertSame( $documented, CapabilityMap::CORE );
	}

	/**
	 * Modules add their own capabilities and nothing else.
	 */
	public function test_module_declarations_are_limited(): void {
		$map = new CapabilityMap(
			static fn(): array => array(
				array(
					'aiw_use_ai'     => array( 'subscriber' ),
					'manage_options' => array( 'subscriber' ),
					'aiw_Bad Name'   => array( 'editor' ),
					'aiw_extra'      => array( 'editor', '', 7, 'editor' ),
					0                => array( 'editor' ),
				),
				array( 'aiw_extra' => array( 'author' ) ),
				'not a declaration',
			)
		);

		$this->assertSame( CapabilityMap::CORE + array( 'aiw_extra' => array( 'editor', 'author' ) ), $map->all() );
	}

	/**
	 * Only running modules count, and one that cannot list its capabilities adds none.
	 */
	public function test_only_running_modules_declare(): void {
		$runner = new ModuleRunner( new ServiceContainer(), static fn() => array( 'off' ), static fn() => true, '7.0' );
		$caps   = static fn( string $name ): array => array( $name => array( 'editor' ) );
		$runner->add( new FixtureModule( 'on', null, '', 1, $caps( 'aiw_on' ) ) );
		$runner->add( new FixtureModule( 'off', null, '', 1, $caps( 'aiw_off' ) ) );
		$runner->add( new FixtureModule( 'broken', null, 'boot', 1, $caps( 'aiw_broken' ) ) );
		$runner->add( new FixtureModule( 'silent', null, 'capabilities' ) );
		$runner->add( new FixtureModule( 'orphan', new Requirements( array( 'missing' ) ), '', 1, $caps( 'aiw_orphan' ) ) );

		$this->assertSame( array(), $runner->declared_capabilities() );

		$runner->register_all();
		$runner->boot_all();

		$this->assertSame( array( $caps( 'aiw_on' ) ), $runner->declared_capabilities() );
	}
}
