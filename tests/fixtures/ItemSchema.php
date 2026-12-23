<?php
/**
 * A small table that grows over three versions. Never shipped.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures;

use Aiw\Contracts\Database\SchemaBuilder;

require_once __DIR__ . '/FixtureMigration.php';

/**
 * Table definitions and steps used by the migration tests.
 */
final class ItemSchema {

	/**
	 * CREATE TABLE for a version of the items table.
	 *
	 * @param SchemaBuilder $schema  Schema access.
	 * @param int           $version 1, 2 or 3.
	 * @param string        $name    Short table name.
	 * @return string
	 */
	public static function sql( SchemaBuilder $schema, int $version, string $name = 'items' ): string {
		global $wpdb;

		$lines = array(
			'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,',
			'code varchar(40) NOT NULL,',
		);

		if ( $version >= 2 ) {
			$lines[] = "total bigint(20) unsigned NOT NULL DEFAULT '0',";
		}

		$lines[] = 'PRIMARY KEY  (id),';

		if ( $version >= 3 ) {
			$lines[] = 'KEY total (total),';
		}

		$lines[] = 'UNIQUE KEY code (code)';

		return 'CREATE TABLE ' . $schema->table( $name ) . " (\n" . implode( "\n", $lines ) . "\n) ENGINE=InnoDB " . $wpdb->get_charset_collate();
	}

	/**
	 * The first steps of the items component.
	 *
	 * @param int    $count     How many versions.
	 * @param string $component Component.
	 * @return FixtureMigration[]
	 */
	public static function steps( int $count, string $component = 'items' ): array {
		$steps = array();

		for ( $version = 1; $version <= $count; $version++ ) {
			$steps[] = new FixtureMigration(
				$component,
				$version,
				static function ( SchemaBuilder $schema ) use ( $version ) {
					$schema->apply( 'items', self::sql( $schema, $version ) );

					if ( 1 === $version ) {
						$schema->seed( 'items', array( 'code' => 'lock' ), array() );
					}
				},
				static function ( SchemaBuilder $schema ) use ( $version ) {
					$indexes = $schema->indexes( 'items' );

					return 'InnoDB' === $schema->engine( 'items' )
						&& true === ( $indexes['code']['unique'] ?? null )
						&& ( $version < 2 || in_array( 'total', $schema->columns( 'items' ), true ) )
						&& ( $version < 3 || isset( $indexes['total'] ) );
				}
			);
		}

		return $steps;
	}
}
