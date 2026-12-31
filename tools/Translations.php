<?php
/**
 * Reads the translatable strings of the plugin and the Persian catalogue.
 *
 * @package Aiw
 */

namespace Aiw\Tools;

/**
 * Stands in for gettext, which the toolchain does not have. Only single strings are supported.
 */
final class Translations {

	private const FUNCTIONS = array( '__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e' );

	/**
	 * Every literal string translated under our text domain.
	 *
	 * @param string $directory Plugin directory.
	 * @return array<string, string> Message to the first file that uses it, sorted by message.
	 */
	public static function source_strings( string $directory ): array {
		$strings = array();
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			$path = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $directory ) + 1 ) );

			if ( 'php' !== $file->getExtension() || str_starts_with( $path, 'libraries/' ) || str_starts_with( $path, 'languages/' ) ) {
				continue;
			}

			$tokens = array_values(
				array_filter(
					\PhpToken::tokenize( (string) file_get_contents( $file->getPathname() ) ),
					static fn( \PhpToken $token ): bool => ! $token->is( array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ) )
				)
			);

			foreach ( $tokens as $index => $token ) {
				if ( $token->is( T_STRING ) && in_array( $token->text, self::FUNCTIONS, true )
					&& isset( $tokens[ $index + 4 ] ) && $tokens[ $index + 2 ]->is( T_CONSTANT_ENCAPSED_STRING )
					&& "'aiw-platform'" === $tokens[ $index + 4 ]->text ) {
					$message             = str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), substr( $tokens[ $index + 2 ]->text, 1, -1 ) );
					$strings[ $message ] = min( $strings[ $message ] ?? $path, $path );
				}
			}
		}

		foreach ( self::script_strings( $directory ) as $script => $messages ) {
			foreach ( $messages as $message ) {
				$strings[ $message ] ??= "assets/$script.js";
			}
		}

		ksort( $strings );

		return $strings;
	}

	/**
	 * Literal strings each screen script translates under our text domain.
	 *
	 * @param string $directory Plugin directory.
	 * @return array<string, string[]> Script name without extension to its messages.
	 */
	public static function script_strings( string $directory ): array {
		$strings = array();

		foreach ( (array) glob( $directory . '/assets/*.js' ) as $file ) {
			preg_match_all( "/\\b__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*,\\s*'aiw-platform'\\s*\\)/", (string) file_get_contents( $file ), $found );

			$strings[ basename( $file, '.js' ) ] = array_values( array_unique( array_map( 'stripslashes', $found[1] ) ) );
		}

		return $strings;
	}

	/**
	 * The translation file WordPress loads for a script.
	 *
	 * @param string[]              $messages Messages of the script.
	 * @param array<string, string> $persian  Translations.
	 * @return string JSON.
	 */
	public static function script_catalogue( array $messages, array $persian ): string {
		$data = array(
			'' => array(
				'domain'       => 'messages',
				'lang'         => 'fa_IR',
				'plural-forms' => 'nplurals=2; plural=(n > 1);',
			),
		);

		foreach ( $messages as $message ) {
			$data[ $message ] = array( $persian[ $message ] ?? '' );
		}

		return json_encode( array( 'locale_data' => array( 'messages' => $data ) ), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n";
	}

	/**
	 * Single-line msgid and msgstr pairs of a .po file, without the header.
	 *
	 * @param string $file File.
	 * @return array<string, string>
	 */
	public static function catalogue( string $file ): array {
		preg_match_all( '/^msgid "(.+)"\nmsgstr "(.*)"$/m', (string) file_get_contents( $file ), $pairs, PREG_SET_ORDER );

		$catalogue = array();

		foreach ( $pairs as $pair ) {
			$catalogue[ stripcslashes( $pair[1] ) ] = stripcslashes( $pair[2] );
		}

		return $catalogue;
	}
}
