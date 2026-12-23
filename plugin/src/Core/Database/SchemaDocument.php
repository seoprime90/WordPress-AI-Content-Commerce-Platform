<?php
/**
 * The contents of the state row.
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the stored text into data and back. The text is ASCII JSON.
 */
final class SchemaDocument {

	/**
	 * Data of a row that does not exist yet.
	 *
	 * @return array{revision: int, owner: string, expires: int, versions: array<string, mixed>, failures: array<string, mixed>}
	 */
	public static function fresh(): array {
		return array(
			'revision' => 0,
			'owner'    => '',
			'expires'  => 0,
			'versions' => array(),
			'failures' => array(),
		);
	}

	/**
	 * Data of a stored value.
	 *
	 * @param string $value Stored text.
	 * @return array{revision: int, owner: string, expires: int, versions: array<string, mixed>, failures: array<string, mixed>}|null Null when unreadable.
	 */
	public static function decode( string $value ): ?array {
		$data = json_decode( $value, true );

		if ( ! is_array( $data )
			|| ! is_int( $data['revision'] ?? null )
			|| ! is_string( $data['owner'] ?? null )
			|| ! is_int( $data['expires'] ?? null )
			|| ! is_array( $data['versions'] ?? null )
			|| ! is_array( $data['failures'] ?? null )
		) {
			return null;
		}

		return array(
			'revision' => $data['revision'],
			'owner'    => $data['owner'],
			'expires'  => $data['expires'],
			'versions' => $data['versions'],
			'failures' => $data['failures'],
		);
	}

	/**
	 * Text of a row. Default flags escape everything outside ASCII.
	 *
	 * @param array<string, mixed> $data Data.
	 * @return string
	 */
	public static function encode( array $data ): string {
		return (string) wp_json_encode( $data );
	}
}
