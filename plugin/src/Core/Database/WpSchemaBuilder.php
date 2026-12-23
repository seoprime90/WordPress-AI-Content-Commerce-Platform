<?php
/**
 * Schema access through dbDelta.
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

use Aiw\Contracts\Database\SchemaBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Additive schema changes only (ADR-024).
 */
final class WpSchemaBuilder implements SchemaBuilder {

	/**
	 * Full table name for a plugin table.
	 *
	 * @param string $name Name without prefixes.
	 * @return string
	 * @throws SchemaRefused When the name is not a plain identifier.
	 */
	public function table( string $name ): string {
		global $wpdb;

		$table = $wpdb->prefix . 'aiw_' . $name;

		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]*\z/', $name ) || strlen( $table ) > 64 ) {
			throw new SchemaRefused( 'The table name is not valid.' );
		}

		return $table;
	}

	/**
	 * Creates the table, or adds what it lacks.
	 *
	 * @param string $name      Name without prefixes.
	 * @param string $createSql One CREATE TABLE statement for that table.
	 * @return void
	 * @throws SchemaRefused When the change is not additive or did not complete.
	 */
	public function apply( string $name, string $createSql ): void { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		global $wpdb;

		$table  = $this->table( $name );
		$sql    = CreateStatement::checked( $table, $createSql ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		$engine = $this->engine( $name );

		if ( null !== $engine && 0 !== strcasecmp( 'InnoDB', $engine ) ) {
			throw new SchemaRefused( 'Table ' . $table . ' is not InnoDB.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed as HTML.
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$quiet = $wpdb->suppress_errors( true );

		try {
			$plan = dbDelta( array( $sql ), false );

			foreach ( $plan as $change ) {
				if ( ! self::is_additive( $table, null === $engine, (string) $change ) ) {
					throw new SchemaRefused( 'Refused a change that is not additive: ' . $change ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed as HTML.
				}
			}

			if ( $plan ) {
				dbDelta( array( $sql ) );
			}

			// dbDelta does not report failed statements, so ask what is still missing.
			$left  = dbDelta( array( $sql ), false );
			$after = $this->engine( $name );

			if ( $left || null === $after || 0 !== strcasecmp( 'InnoDB', $after ) ) {
				throw new SchemaRefused( 'Table ' . $table . ' could not be brought up to date. ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed as HTML.
			}
		} finally {
			$wpdb->suppress_errors( $quiet );
		}
	}

	/**
	 * Inserts a row unless its key already has one.
	 *
	 * @param string               $name    Name without prefixes.
	 * @param array<string, mixed> $key     Primary key or one unique index.
	 * @param array<string, mixed> $fixed   Values an existing row must also have.
	 * @param array<string, mixed> $initial Values used only on insert.
	 * @return void
	 * @throws SchemaRefused When the key is not unique, the row differs or it cannot be inserted.
	 */
	public function seed( string $name, array $key, array $fixed, array $initial = array() ): void {
		global $wpdb;

		$table = $this->table( $name );
		$this->require_unique_key( $name, $key );

		if ( array_intersect_key( $key, $fixed ) || array_intersect_key( $key + $fixed, $initial ) ) {
			throw new SchemaRefused( 'A column may be given only once.' );
		}

		$quiet = $wpdb->suppress_errors( true );

		try {
			$row = $this->row( $table, $key );

			if ( null === $row ) {
				// Never an update: a duplicate on any index makes the insert fail.
				$wpdb->insert( $table, $key + $fixed + $initial ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$row = $this->row( $table, $key );
			}

			if ( null === $row ) {
				throw new SchemaRefused( 'A row could not be seeded into ' . $table . '. ' . $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed as HTML.
			}
		} finally {
			$wpdb->suppress_errors( $quiet );
		}

		foreach ( $fixed as $column => $value ) {
			$expected = is_bool( $value ) ? (string) (int) $value : $value;
			$stored   = $row[ $column ] ?? null;

			if ( null === $expected ? null !== $stored : (string) $expected !== $stored ) {
				throw new SchemaRefused( 'A seeded row in ' . $table . ' differs in column ' . $column . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed as HTML.
			}
		}
	}

	/**
	 * Column names of a table.
	 *
	 * @param string $name Name without prefixes.
	 * @return string[]
	 */
	public function columns( string $name ): array {
		global $wpdb;

		if ( null === $this->engine( $name ) ) {
			return array();
		}

		return $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $this->table( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Indexes of a table.
	 *
	 * @param string $name Name without prefixes.
	 * @return array<string, array{unique: bool, columns: string[]}>
	 */
	public function indexes( string $name ): array {
		global $wpdb;

		if ( null === $this->engine( $name ) ) {
			return array();
		}

		$rows    = (array) $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $this->table( $name ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$indexes = array();

		foreach ( $rows as $row ) {
			$index = (string) $row['Key_name'];

			if ( ! isset( $indexes[ $index ] ) ) {
				$indexes[ $index ] = array(
					'unique'  => 0 === (int) $row['Non_unique'],
					'columns' => array(),
				);
			}

			$indexes[ $index ]['columns'][ (int) $row['Seq_in_index'] - 1 ] = (string) $row['Column_name'];
		}

		foreach ( $indexes as $index => $data ) {
			ksort( $data['columns'] );
			$indexes[ $index ]['columns'] = array_values( $data['columns'] );
		}

		return $indexes;
	}

	/**
	 * Storage engine of a table.
	 *
	 * @param string $name Name without prefixes.
	 * @return string|null
	 */
	public function engine( string $name ): ?string {
		global $wpdb;

		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $this->table( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return null === $engine ? null : (string) $engine;
	}

	/**
	 * Whether one entry of a dbDelta plan only adds something.
	 *
	 * @param string $table   Full table name.
	 * @param bool   $missing Whether the table does not exist yet.
	 * @param string $change  Plan entry.
	 * @return bool
	 */
	private static function is_additive( string $table, bool $missing, string $change ): bool {
		$quoted = preg_quote( $table, '/' );

		if ( $missing ) {
			return 'Created table ' . $table === $change;
		}

		return 1 === preg_match( '/^Added column ' . $quoted . '\.[A-Za-z0-9_]+\z/', $change )
			|| 1 === preg_match( '/^Added index ' . $quoted . ' (UNIQUE )?KEY `[A-Za-z0-9_]+` \(/', $change );
	}

	/**
	 * Refuses a key that no unique index matches.
	 *
	 * @param string               $name Name without prefixes.
	 * @param array<string, mixed> $key  Columns and values.
	 * @return void
	 * @throws SchemaRefused When it does not match.
	 */
	private function require_unique_key( string $name, array $key ): void {
		$wanted = array_map( 'strtolower', array_keys( $key ) );
		sort( $wanted );

		foreach ( $this->indexes( $name ) as $index ) {
			$columns = array_map( 'strtolower', $index['columns'] );
			sort( $columns );

			if ( $index['unique'] && $columns === $wanted && ! in_array( null, $key, true ) ) {
				return;
			}
		}

		throw new SchemaRefused( 'A seed needs non-null values for the primary key or one unique index.' );
	}

	/**
	 * The row with this key.
	 *
	 * @param string               $table Full table name.
	 * @param array<string, mixed> $key   Columns and values.
	 * @return array<string, string|null>|null
	 */
	private function row( string $table, array $key ): ?array {
		global $wpdb;

		$where  = array();
		$values = array( $table );

		foreach ( $key as $column => $value ) {
			$where[]  = '%i = %s';
			$values[] = $column;
			$values[] = is_bool( $value ) ? (int) $value : $value;
		}

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where ), $values ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders

		return is_array( $row ) ? $row : null;
	}
}
