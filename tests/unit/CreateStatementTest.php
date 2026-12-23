<?php
/**
 * Which statements apply() will even consider.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Core\Database\CreateStatement;
use Aiw\Core\Database\SchemaRefused;
use PHPUnit\Framework\TestCase;

/**
 * Statement checks.
 */
class CreateStatementTest extends TestCase {

	/**
	 * One create table with innodb is accepted.
	 */
	public function test_one_create_table_with_innodb_is_accepted() {
		$sql = "CREATE TABLE wp_aiw_a (\nid int NOT NULL,\nnote varchar(20) NOT NULL DEFAULT ') -- x',\nPRIMARY KEY  (id)\n) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci";

		$this->assertSame( $sql, CreateStatement::checked( 'wp_aiw_a', " $sql ; " ) );
		$this->assertSame( 'CREATE TABLE wp_aiw_a (id int) ENGINE = InnoDB', CreateStatement::checked( 'wp_aiw_a', 'CREATE TABLE wp_aiw_a (id int) ENGINE = InnoDB' ) );
	}

	/**
	 * Everything else is refused.
	 *
	 * @dataProvider refused
	 *
	 * @param string $sql Statement.
	 */
	public function test_everything_else_is_refused( $sql ) {
		$this->expectException( SchemaRefused::class );

		CreateStatement::checked( 'wp_aiw_a', $sql );
	}

	/**
	 * Statements that must not pass.
	 *
	 * @return array<string, string[]>
	 */
	public function refused() {
		return array(
			'other table'      => array( 'CREATE TABLE wp_users (id int) ENGINE=InnoDB' ),
			'prefix of target' => array( 'CREATE TABLE wp_aiw_ab (id int) ENGINE=InnoDB' ),
			'second statement' => array( 'CREATE TABLE wp_aiw_a (id int) ENGINE=InnoDB; DROP TABLE wp_users' ),
			'semicolon inside' => array( "CREATE TABLE wp_aiw_a (id int COMMENT ';') ENGINE=InnoDB" ),
			'as select'        => array( 'CREATE TABLE wp_aiw_a (id int) AS SELECT * FROM wp_users ENGINE=InnoDB' ),
			'select after'     => array( 'CREATE TABLE wp_aiw_a (id int) ENGINE=InnoDB AS SELECT (1)' ),
			'like'             => array( 'CREATE TABLE wp_aiw_a (LIKE wp_users) ENGINE=InnoDB' ),
			'other engine'     => array( 'CREATE TABLE wp_aiw_a (id int) ENGINE=MyISAM' ),
			'no engine'        => array( 'CREATE TABLE wp_aiw_a (id int)' ),
			'comment'          => array( 'CREATE TABLE wp_aiw_a (id int /* x */) ENGINE=InnoDB' ),
			'unbalanced'       => array( 'CREATE TABLE wp_aiw_a (id int ENGINE=InnoDB' ),
			'drop'             => array( 'DROP TABLE wp_aiw_a' ),
		);
	}
}
