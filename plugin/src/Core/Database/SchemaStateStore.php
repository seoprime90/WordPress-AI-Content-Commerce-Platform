<?php
/**
 * The one options row that holds schema versions and the migration lock.
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the `aiw_schema_state` row. After it is created, the only write is a
 * compare-and-swap on the exact bytes of the previous value (ADR-024). Never use update_option()
 * on this row.
 */
final class SchemaStateStore {

	public const OPTION = 'aiw_schema_state';

	/**
	 * The value as cached by WordPress; may be behind the database.
	 *
	 * @return string|null Null when there is no row.
	 */
	public function cached(): ?string {
		$value = get_option( self::OPTION, null );

		if ( null === $value ) {
			return null;
		}

		return is_string( $value ) ? $value : '';
	}

	/**
	 * The value in the database now.
	 *
	 * @return string|null Null when there is no row.
	 */
	public function read(): ?string {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Must not be cached.

		return null === $value ? null : (string) $value;
	}

	/**
	 * Creates the row unless it exists.
	 *
	 * @param string $value First value.
	 * @return void
	 */
	public function create( string $value ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, self::OPTION, $value, 'on' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->forget();
	}

	/**
	 * Replaces the value only if it is still byte for byte the expected one. The column's collation
	 * would ignore letter case and trailing spaces, so both sides are compared as binary strings.
	 *
	 * @param string $expected Previous value.
	 * @param string $next     New value; must differ from the previous one.
	 * @return bool True when exactly this call replaced it.
	 */
	public function swap( string $expected, string $next ): bool {
		global $wpdb;

		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)',
				$wpdb->options,
				$next,
				self::OPTION,
				$expected
			)
		);
		$this->forget();

		return 1 === $changed;
	}

	/**
	 * Drops WordPress' cached copies.
	 *
	 * @return void
	 */
	private function forget(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
