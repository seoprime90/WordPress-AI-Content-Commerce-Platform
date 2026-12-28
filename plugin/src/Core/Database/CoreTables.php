<?php
/**
 * The jobs, audit and diagnostic tables (AIW-402).
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Core schema version 1. Blueprint section 2.8 names the tables, columns and indexes.
 *
 * "cursor" and "before" are reserved words: quote them in SQL, or use %i.
 */
final class CoreTables extends TableMigration {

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
	 * The tables.
	 *
	 * @return array<string, array{columns: array<string, string>, indexes: array<string, array{bool, string[]}>}>
	 */
	protected function tables(): array {
		return self::TABLES;
	}
}
