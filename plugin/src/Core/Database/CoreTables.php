<?php
/**
 * The jobs, audit and diagnostic tables (AIW-402).
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

use Aiw\Contracts\Database\Migration;
use Aiw\Contracts\Database\SchemaBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Core schema version 1. Blueprint section 2.8 names the tables, columns and indexes.
 *
 * All times are UTC and written by PHP; no column defaults to the server's clock. JSON is kept in
 * longtext because MariaDB reports json as longtext, which would look like a type change on rerun.
 * "cursor" and "before" are reserved words: quote them in SQL, or use %i.
 */
final class CoreTables implements Migration {

	// Types are written as MariaDB reports them; dbDelta ignores integer widths on current MySQL.
	private const TABLES = array(
		'jobs'           => array(
			'columns' => array(
				'id'           => 'bigint(20) unsigned NOT NULL AUTO_INCREMENT',
				'uuid'         => 'char(36) NOT NULL',
				'module'       => 'varchar(64) NOT NULL',
				'type'         => 'varchar(64) NOT NULL',
				'args'         => 'longtext NOT NULL',
				'user_id'      => 'bigint(20) unsigned NULL',
				'status'       => "varchar(20) NOT NULL DEFAULT 'queued'",
				'attempts'     => "int(10) unsigned NOT NULL DEFAULT '0'",
				'max_attempts' => 'int(10) unsigned NOT NULL',
				'lease_until'  => 'datetime NULL',
				'cursor'       => 'longtext NULL',
				'progress'     => "tinyint(3) unsigned NOT NULL DEFAULT '0'",
				'error'        => 'text NULL',
				'created_at'   => 'datetime NOT NULL',
				'updated_at'   => 'datetime NOT NULL',
				'finished_at'  => 'datetime NULL',
			),
			'indexes' => array(
				'uuid'         => array( true, array( 'uuid' ) ),
				'status_lease' => array( false, array( 'status', 'lease_until' ) ),
				'user_id'      => array( false, array( 'user_id' ) ),
			),
		),
		'audit_log'      => array(
			'columns' => array(
				'id'          => 'bigint(20) unsigned NOT NULL AUTO_INCREMENT',
				'created_at'  => 'datetime NOT NULL',
				'actor_id'    => "bigint(20) unsigned NOT NULL DEFAULT '0'",
				'action'      => 'varchar(64) NOT NULL',
				'object_type' => 'varchar(40) NOT NULL',
				'object_id'   => 'varchar(191) NOT NULL',
				'before'      => 'longtext NULL',
				'after'       => 'longtext NULL',
			),
			'indexes' => array(
				'created_at' => array( false, array( 'created_at' ) ),
				'actor_id'   => array( false, array( 'actor_id' ) ),
				'object'     => array( false, array( 'object_type', 'object_id' ) ),
			),
		),
		'diagnostic_log' => array(
			'columns' => array(
				'id'         => 'bigint(20) unsigned NOT NULL AUTO_INCREMENT',
				'created_at' => 'datetime NOT NULL',
				'user_id'    => 'bigint(20) unsigned NULL',
				'level'      => 'varchar(10) NOT NULL',
				'channel'    => 'varchar(40) NOT NULL',
				'message'    => 'text NOT NULL',
				'context'    => 'longtext NULL',
				'expires_at' => 'datetime NOT NULL',
			),
			'indexes' => array(
				'created_at'    => array( false, array( 'created_at' ) ),
				'channel_level' => array( false, array( 'channel', 'level' ) ),
				'expires_at'    => array( false, array( 'expires_at' ) ),
				'user_id'       => array( false, array( 'user_id' ) ),
			),
		),
	);

	/**
	 * Component.
	 *
	 * @return string
	 */
	public function component(): string {
		return 'core';
	}

	/**
	 * Version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 1;
	}

	/**
	 * Creates the tables, or adds what they lack.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return void
	 */
	public function up( SchemaBuilder $schema ): void {
		global $wpdb;

		foreach ( self::TABLES as $name => $table ) {
			$lines = array();

			foreach ( $table['columns'] as $column => $definition ) {
				$lines[] = "`{$column}` {$definition}";
			}

			// dbDelta needs the two spaces.
			$lines[] = 'PRIMARY KEY  (id)';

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
		foreach ( self::TABLES as $name => $table ) {
			if ( 0 !== strcasecmp( 'InnoDB', (string) $schema->engine( $name ) ) ) {
				return false;
			}

			if ( array_diff( array_keys( $table['columns'] ), $schema->columns( $name ) ) ) {
				return false;
			}

			$indexes = $schema->indexes( $name );

			foreach ( array( 'PRIMARY' => array( true, array( 'id' ) ) ) + $table['indexes'] as $index => list( $unique, $columns ) ) {
				if ( ( $indexes[ $index ]['unique'] ?? null ) !== $unique || $indexes[ $index ]['columns'] !== $columns ) {
					return false;
				}
			}
		}

		return true;
	}
}
