<?php
/**
 * The Skill versions table.
 *
 * @package Aiw
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Our own table and posts, read live so that switching a Skill off counts at once.

namespace Aiw\Modules\Skills;

use Aiw\Contracts\Database\Migration;
use Aiw\Contracts\Database\SchemaBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Bodies live in a table of their own, so WordPress HTML filtering cannot alter the Markdown and
 * history cannot be pruned.
 */
final class SkillVersionsTable implements Migration {

	public const TABLE = 'skill_versions';

	private const COLUMNS = array(
		'id'         => 'bigint(20) unsigned NOT NULL AUTO_INCREMENT',
		'post_id'    => 'bigint(20) unsigned NOT NULL',
		'version'    => 'int(10) unsigned NOT NULL',
		'body'       => 'longtext NOT NULL',
		'checksum'   => 'char(64) NOT NULL',
		'created_by' => "bigint(20) unsigned NOT NULL DEFAULT '0'",
		'created_at' => 'datetime NOT NULL',
	);

	/**
	 * Component.
	 *
	 * @return string
	 */
	public function component(): string {
		return 'skills';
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
	 * Creates the table.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return void
	 */
	public function up( SchemaBuilder $schema ): void {
		global $wpdb;

		$lines = array();

		foreach ( self::COLUMNS as $column => $definition ) {
			$lines[] = "`{$column}` {$definition}";
		}

		// dbDelta needs the two spaces.
		$lines[] = 'PRIMARY KEY  (id)';
		$lines[] = 'UNIQUE KEY skill_version (post_id,version)';
		$lines[] = 'KEY author (created_by)';

		$schema->apply( self::TABLE, 'CREATE TABLE ' . $schema->table( self::TABLE ) . " (\n" . implode( ",\n", $lines ) . "\n) ENGINE=InnoDB " . $wpdb->get_charset_collate() );
	}

	/**
	 * The table must have every column and the unique index.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return bool
	 */
	public function verify( SchemaBuilder $schema ): bool {
		return 0 === strcasecmp( 'InnoDB', (string) $schema->engine( self::TABLE ) )
			&& ! array_diff( array_keys( self::COLUMNS ), $schema->columns( self::TABLE ) )
			&& ( $schema->indexes( self::TABLE )['skill_version']['unique'] ?? false );
	}
}
