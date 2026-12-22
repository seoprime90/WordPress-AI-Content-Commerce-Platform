<?php
/**
 * Base class for tests that need real, committed database tables.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use WP_UnitTestCase;

/**
 * WordPress' test case turns every table into a temporary one and wraps each test in a
 * transaction. Migrations and concurrency need tables that other connections can see,
 * so this class switches both off and drops what the test created.
 */
abstract class RealTablesTestCase extends WP_UnitTestCase {

	/**
	 * Unprefixed table names to drop after the test.
	 *
	 * @var string[]
	 */
	private $real_tables = array();

	/**
	 * Leaves the per-test transaction and the temporary-table rewriting.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );
	}

	/**
	 * Drops the registered tables.
	 */
	public function tear_down() {
		global $wpdb;

		foreach ( $this->real_tables as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
		}
		$this->real_tables = array();

		parent::tear_down();
	}

	/**
	 * Marks a table for removal after the test.
	 *
	 * @param string $table Unprefixed table name.
	 * @return string Prefixed table name.
	 */
	protected function real_table( $table ) {
		global $wpdb;

		$this->real_tables[] = $table;

		return $wpdb->prefix . $table;
	}
}
