<?php
/**
 * The only way a migration touches the schema.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Database;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

/**
 * The only way a migration touches the schema.
 *
 * PROVISIONAL (risk R23): this shape is a proposal, not approved architecture. AIW-401 must
 * confirm or replace it before building on it.
 */
interface SchemaBuilder {

	/**
	 * Full table name for a plugin table.
	 *
	 * @param string $name Name without prefixes.
	 * @return string Prefixed name.
	 */
	public function table( string $name ): string;

	/**
	 * Creates or extends a table. Never drops anything.
	 *
	 * @param string $createSql A CREATE TABLE statement in the format dbDelta accepts.
	 * @return void
	 */
	public function apply( string $createSql ): void;

	/**
	 * Column names of a table.
	 *
	 * @param string $table Full table name.
	 * @return string[] Names.
	 */
	public function columns( string $table ): array;

	/**
	 * Index names of a table.
	 *
	 * @param string $table Full table name.
	 * @return string[] Names.
	 */
	public function indexes( string $table ): array;

	/**
	 * Storage engine of a table.
	 *
	 * @param string $table Full table name.
	 * @return string|null Engine, or null when the table is missing.
	 */
	public function engine( string $table ): ?string;
}
