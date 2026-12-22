<?php
/**
 * PSR-4 autoloader for the Aiw namespace.
 *
 * @package Aiw
 */

namespace Aiw;

defined( 'ABSPATH' ) || exit;

/**
 * Loads plugin classes without Composer.
 */
final class Autoloader {

	/**
	 * Registers the autoloader.
	 *
	 * @param string $base_dir Directory that holds the Aiw namespace, with a trailing slash.
	 * @return void
	 */
	public static function register( string $base_dir ): void {
		spl_autoload_register(
			static function ( string $class_name ) use ( $base_dir ): void {
				$file = self::file_for( $class_name, $base_dir );

				if ( null !== $file && is_readable( $file ) ) {
					require_once $file;
				}
			}
		);
	}

	/**
	 * Maps a class name to the file that should define it.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @param string $base_dir   Directory that holds the Aiw namespace, with a trailing slash.
	 * @return string|null Null when the class is not ours or the name is not a valid class name.
	 */
	public static function file_for( string $class_name, string $base_dir ): ?string {
		if ( 1 !== preg_match( '/^Aiw(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/', $class_name ) ) {
			return null;
		}

		return $base_dir . str_replace( '\\', '/', substr( $class_name, 4 ) ) . '.php';
	}
}
