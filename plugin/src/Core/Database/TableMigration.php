<?php
/**
 * Migrations that create tables from a description.
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

use Aiw\Contracts\Database\Migration;
use Aiw\Contracts\Database\SchemaBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Turns table descriptions into CREATE TABLE statements and checks the result.
 *
 * All times are UTC and written by PHP; no column defaults to the server's clock. JSON is kept in
 * longtext because MariaDB reports json as longtext, which would look like a type change on rerun.
 * Column types are written as MariaDB reports them; dbDelta ignores integer widths on current MySQL.
 */
abstract class TableMigration implements Migration {

	/**
	 * Tables by short name: columns (name => definition), indexes (name => unique, columns) and,
	 * unless it is "id", the primary key columns.
	 *
	 * @return array<string, array{columns: array<string, string>, indexes: array<string, array{bool, string[]}>, primary?: string[]}>
	 */
	abstract protected function tables(): array;

	/**
	 * Creates the tables, or adds what they lack.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return void
	 */
	public function up( SchemaBuilder $schema ): void {
		global $wpdb;

		foreach ( $this->tables() as $name => $table ) {
			$lines = array();

			foreach ( $table['columns'] as $column => $definition ) {
				$lines[] = "`{$column}` {$definition}";
			}

			// dbDelta needs the two spaces.
			$lines[] = 'PRIMARY KEY  (' . implode( ',', $table['primary'] ?? array( 'id' ) ) . ')';

			foreach ( $table['indexes'] as $index => list( $unique, $columns ) ) {
				$lines[] = ( $unique ? 'UNIQUE KEY ' : 'KEY ' ) . $index . ' (' . implode( ',', $columns ) . ')';
			}

			$schema->apply( $name, 'CREATE TABLE ' . $schema->table( $name ) . " (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB " . $wpdb->get_charset_collate() );
		}
	}

	/**
	 * Whether every table is InnoDB and has its columns and indexes. Column types of an existing
	 * table are checked by apply(); SchemaBuilder reports neither types nor nullability.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return bool
	 */
	public function verify( SchemaBuilder $schema ): bool {
		foreach ( $this->tables() as $name => $table ) {
			if ( 0 !== strcasecmp( 'InnoDB', (string) $schema->engine( $name ) ) ) {
				return false;
			}

			if ( array_diff( array_keys( $table['columns'] ), $schema->columns( $name ) ) ) {
				return false;
			}

			$indexes = $schema->indexes( $name );

			foreach ( array( 'PRIMARY' => array( true, $table['primary'] ?? array( 'id' ) ) ) + $table['indexes'] as $index => list( $unique, $columns ) ) {
				if ( ( $indexes[ $index ]['unique'] ?? null ) !== $unique || $indexes[ $index ]['columns'] !== $columns ) {
					return false;
				}
			}
		}

		return true;
	}
}
