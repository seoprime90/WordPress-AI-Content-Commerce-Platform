<?php
/**
 * The only way a migration touches the schema.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The only way a migration touches the schema (ADR-024). Tables are named by their short name, so a
 * migration cannot reach another table by accident. Nothing here drops, renames or changes a column.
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
	 * Creates the table, or adds the columns and indexes it lacks. Anything else is refused before
	 * a statement runs.
	 *
	 * @param string $name      Name without prefixes.
	 * @param string $createSql One CREATE TABLE statement for that table, in the format dbDelta
	 *                          accepts, ending in ENGINE=InnoDB and optionally charset and collation.
	 * @return void
	 */
	public function apply( string $name, string $createSql ): void; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase

	/**
	 * Inserts a row unless its key already has one. An existing row is never changed.
	 *
	 * @param string               $name    Name without prefixes.
	 * @param array<string, mixed> $key     Columns and values of the primary key or one unique index.
	 * @param array<string, mixed> $fixed   Values an existing row must also have.
	 * @param array<string, mixed> $initial Values used only when the row is inserted.
	 * @return void
	 */
	public function seed( string $name, array $key, array $fixed, array $initial = array() ): void;

	/**
	 * Column names of a table.
	 *
	 * @param string $name Name without prefixes.
	 * @return string[] Names; none when the table is missing.
	 */
	public function columns( string $name ): array;

	/**
	 * Indexes of a table, by index name.
	 *
	 * @param string $name Name without prefixes.
	 * @return array<string, array{unique: bool, columns: string[]}> None when the table is missing.
	 */
	public function indexes( string $name ): array;

	/**
	 * Storage engine of a table.
	 *
	 * @param string $name Name without prefixes.
	 * @return string|null Engine, or null when the table is missing.
	 */
	public function engine( string $name ): ?string;
}
