<?php
/**
 * Checks the text of a CREATE TABLE statement.
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Accepts exactly one plain CREATE TABLE statement for one table. It does not parse the column
 * definitions; the dbDelta plan decides what may run against an existing table.
 */
final class CreateStatement {

	private const OPTIONS = '/^\s*ENGINE\s*=\s*InnoDB(\s+DEFAULT)?(\s+(CHARACTER\s+SET|CHARSET)(\s*=\s*|\s+)\w+)?(\s+(DEFAULT\s+)?COLLATE(\s*=\s*|\s+)\w+)?\s*\z/i';

	/**
	 * The statement without its final semicolon.
	 *
	 * @param string $table Full table name the statement must create.
	 * @param string $sql   Statement.
	 * @return string
	 * @throws SchemaRefused When it is anything else.
	 */
	public static function checked( string $table, string $sql ): string {
		$sql = trim( $sql );

		if ( ';' === substr( $sql, -1 ) ) {
			$sql = rtrim( substr( $sql, 0, -1 ) );
		}

		$head = 'CREATE TABLE ' . $table . ' (';

		if ( 0 !== strpos( $sql, $head ) ) {
			throw new SchemaRefused( 'The statement must begin with "' . $head . '".' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Never printed as HTML.
		}

		if ( false !== strpos( $sql, ';' ) ) {
			throw new SchemaRefused( 'Only one statement is accepted, without semicolons inside it.' );
		}

		$end = self::closing( $sql, strlen( $head ) - 1 );

		if ( 1 === preg_match( '/^\s*LIKE\b/i', substr( $sql, strlen( $head ) ) ) ) {
			throw new SchemaRefused( 'Copying another table is not accepted.' );
		}

		if ( 1 !== preg_match( self::OPTIONS, substr( $sql, $end + 1 ) ) ) {
			throw new SchemaRefused( 'After the columns only ENGINE=InnoDB, charset and collation are accepted.' );
		}

		return $sql;
	}

	/**
	 * Position of the bracket that closes the one at $open. Quoted text is skipped.
	 *
	 * @param string $sql  Statement.
	 * @param int    $open Position of the opening bracket.
	 * @return int
	 * @throws SchemaRefused When there is a comment or the brackets do not match.
	 */
	private static function closing( string $sql, int $open ): int {
		$depth  = 0;
		$quote  = '';
		$length = strlen( $sql );

		for ( $i = $open; $i < $length; $i++ ) {
			$char = $sql[ $i ];

			if ( '' !== $quote ) {
				if ( '\\' === $char ) {
					++$i;
				} elseif ( $char === $quote ) {
					$quote = '';
				}
			} elseif ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote = $char;
			} elseif ( '#' === $char || '--' === substr( $sql, $i, 2 ) || '/*' === substr( $sql, $i, 2 ) ) {
				throw new SchemaRefused( 'Comments are not accepted.' );
			} elseif ( '(' === $char ) {
				++$depth;
			} elseif ( ')' === $char ) {
				--$depth;

				if ( 0 === $depth ) {
					return $i;
				}
			}
		}

		throw new SchemaRefused( 'The brackets do not match.' );
	}
}
