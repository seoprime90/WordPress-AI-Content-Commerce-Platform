<?php
/**
 * Proves that tables created in tests are visible to other connections.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use wpdb;

/**
 * Covers RealTablesTestCase.
 */
final class RealTablesTest extends RealTablesTestCase {

	/**
	 * A second connection reads the row written by the first.
	 */
	public function test_other_connections_see_committed_rows(): void {
		global $wpdb;

		$table = $this->real_table( 'aiw_harness_probe' );

		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id INT PRIMARY KEY) ENGINE=InnoDB', $table ) );
		$wpdb->insert( $table, array( 'id' => 7 ) );

		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$value = $other->get_var( $other->prepare( 'SELECT id FROM %i', $table ) );
		$other->close();

		$this->assertSame( '7', $value );
	}
}
