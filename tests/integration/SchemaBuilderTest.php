<?php
/**
 * The additive schema builder against a real database.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Database\SchemaState;
use Aiw\Core\Database\SchemaRefused;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Tests\Fixtures\ItemSchema;
use wpdb;

/**
 * Refusals, seeds and privileges.
 */
class SchemaBuilderTest extends SchemaTestCase {

	/**
	 * Under test.
	 *
	 * @var WpSchemaBuilder
	 */
	private $schema;

	/**
	 * Set up.
	 */
	public function set_up() {
		parent::set_up();

		$this->schema = new WpSchemaBuilder();
		$this->real_table( 'aiw_other' );
	}

	/**
	 * It creates and reports a table.
	 */
	public function test_it_creates_and_reports_a_table() {
		$this->assertNull( $this->schema->engine( 'items' ) );
		$this->assertSame( array(), $this->schema->columns( 'items' ) );
		$this->assertSame( array(), $this->schema->indexes( 'items' ) );

		$this->schema->apply( 'items', ItemSchema::sql( $this->schema, 3 ) . ';' );

		$this->assertSame( 'InnoDB', $this->schema->engine( 'items' ) );
		$this->assertSame( array( 'id', 'code', 'total' ), $this->schema->columns( 'items' ) );
		$this->assertSame(
			array(
				'unique'  => true,
				'columns' => array( 'code' ),
			),
			$this->schema->indexes( 'items' )['code']
		);
		$this->assertFalse( $this->schema->indexes( 'items' )['total']['unique'] );
	}

	/**
	 * Anything that is not additive is refused and changes nothing.
	 */
	public function test_anything_that_is_not_additive_is_refused_and_changes_nothing() {
		$this->schema->apply( 'items', ItemSchema::sql( $this->schema, 2 ) );
		$sql    = ItemSchema::sql( $this->schema, 3 );
		$before = $this->shape();

		$refused = array(
			'type'          => str_replace( 'code varchar(40)', 'code varchar(20)', $sql ),
			'default'       => str_replace( "DEFAULT '0'", "DEFAULT '5'", $sql ),
			'engine'        => str_replace( 'ENGINE=InnoDB', 'ENGINE=MyISAM', $sql ),
			'other table'   => ItemSchema::sql( $this->schema, 3, 'other' ),
			'two'           => $sql . '; DROP TABLE ' . $this->schema->table( 'items' ),
			'alter'         => 'ALTER TABLE ' . $this->schema->table( 'items' ) . ' DROP COLUMN total',
			'fulltext'      => str_replace( 'KEY total (total),', 'FULLTEXT KEY words (code),', $sql ),
			'if not exists' => str_replace( 'CREATE TABLE', 'CREATE TABLE IF NOT EXISTS', $sql ),
		);

		foreach ( $refused as $case => $statement ) {
			try {
				$this->schema->apply( 'items', $statement );
				$this->fail( $case . ' was accepted' );
			} catch ( SchemaRefused $error ) {
				$this->assertSame( $before, $this->shape(), $case );
			}
		}

		$this->assertNull( $this->schema->engine( 'other' ) );
	}

	/**
	 * A primary key is not added to an existing table.
	 */
	public function test_a_primary_key_is_not_added_to_an_existing_table() {
		global $wpdb;

		$table = $this->schema->table( 'items' );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id bigint(20) unsigned NOT NULL) ENGINE=InnoDB', $table ) );

		$this->expectException( SchemaRefused::class );
		$this->schema->apply( 'items', "CREATE TABLE $table (\nid bigint(20) unsigned NOT NULL,\nPRIMARY KEY  (id)\n) ENGINE=InnoDB" );
	}

	/**
	 * A table that is not innodb is refused.
	 */
	public function test_a_table_that_is_not_innodb_is_refused() {
		global $wpdb;

		$table = $this->schema->table( 'items' );
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id bigint(20) unsigned NOT NULL) ENGINE=MyISAM', $table ) );

		$this->expectException( SchemaRefused::class );
		$this->schema->apply( 'items', "CREATE TABLE $table (\nid bigint(20) unsigned NOT NULL,\nname varchar(10) NOT NULL\n) ENGINE=InnoDB" );
	}

	/**
	 * An index that the data does not allow is reported.
	 */
	public function test_an_index_that_the_data_does_not_allow_is_reported() {
		global $wpdb;

		$table = $this->schema->table( 'items' );
		$this->schema->apply( 'items', ItemSchema::sql( $this->schema, 2 ) );
		$wpdb->insert( $table, array( 'code' => 'a' ) );
		$wpdb->insert( $table, array( 'code' => 'b' ) );

		$this->expectException( SchemaRefused::class );
		$this->schema->apply( 'items', str_replace( 'UNIQUE KEY code (code)', "UNIQUE KEY code (code),\nUNIQUE KEY one_total (total)", ItemSchema::sql( $this->schema, 2 ) ) );
	}

	/**
	 * Seed inserts once and never overwrites.
	 */
	public function test_seed_inserts_once_and_never_overwrites() {
		global $wpdb;

		$this->schema->apply( 'items', ItemSchema::sql( $this->schema, 2 ) );
		$this->schema->seed( 'items', array( 'code' => 'lock' ), array(), array( 'total' => 1 ) );
		$wpdb->update( $this->schema->table( 'items' ), array( 'total' => 7 ), array( 'code' => 'lock' ) );

		$this->schema->seed( 'items', array( 'code' => 'lock' ), array(), array( 'total' => 1 ) );
		$this->schema->seed( 'items', array( 'code' => 'lock' ), array( 'total' => 7 ) );
		$this->assertSame( array( '7' ), array_column( $this->items(), 'total' ) );

		$refused = array(
			'differing fixed value' => array( array( 'code' => 'lock' ), array( 'total' => 2 ) ),
			'not a unique key'      => array( array( 'total' => 7 ), array() ),
			'null key'              => array( array( 'code' => null ), array() ),
			'duplicate elsewhere'   => array( array( 'id' => 99 ), array( 'code' => 'lock' ) ),
		);

		foreach ( $refused as $case => $arguments ) {
			try {
				$this->schema->seed( 'items', $arguments[0], $arguments[1] );
				$this->fail( $case . ' was accepted' );
			} catch ( SchemaRefused $error ) {
				$this->assertCount( 1, $this->items(), $case );
			}
		}
	}

	/**
	 * Missing privileges fail the component only.
	 */
	public function test_missing_privileges_fail_the_component_only() {
		global $wpdb;

		$wpdb->query( "CREATE USER IF NOT EXISTS 'aiw_limited'@'%' IDENTIFIED BY 'local_test_only'" );
		$wpdb->query( $wpdb->prepare( "GRANT SELECT, INSERT, UPDATE, DELETE ON %i.* TO 'aiw_limited'@'%%'", DB_NAME ) );

		$root    = $wpdb;
		$limited = new wpdb( 'aiw_limited', 'local_test_only', DB_NAME, DB_HOST );
		$limited->set_prefix( $root->prefix );
		$limited->suppress_errors( true );

		try {
			$wpdb   = $limited; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
			$runner = $this->runner( ItemSchema::steps( 1 ) );
			$runner->run( 'items' );
			$state = $runner->state( 'items' );
		} finally {
			$wpdb = $root; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$limited->close();
			$root->query( "DROP USER IF EXISTS 'aiw_limited'@'%'" );
		}

		$this->assertSame( SchemaState::Failed, $state, implode( "\n", $this->lines ) );
		$this->assertNull( $this->schema->engine( 'items' ) );
	}

	/**
	 * Columns, types, defaults and indexes of the items table.
	 *
	 * @return array<int, mixed>
	 */
	private function shape() {
		global $wpdb;

		return array(
			$wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $this->schema->table( 'items' ) ), ARRAY_A ),
			$this->schema->indexes( 'items' ),
			$this->schema->engine( 'items' ),
		);
	}
}
