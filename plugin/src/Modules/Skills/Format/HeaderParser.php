<?php
/**
 * Restricted YAML front-matter parser for Skill files.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Reads flat key-value headers (strings, integers, flow lists and block lists) without any library.
 */
final class HeaderParser {

	private const KEY_LINE_PATTERN   = '/^([A-Za-z_][A-Za-z0-9_-]*):(?:[ \t]+(.*)|[ \t]*)$/';
	private const BLOCK_ITEM_PATTERN = '/^[ \t]+-[ \t]+(.+)$/';
	private const DELIMITER_PATTERN  = '/^---[ \t]*$/';
	private const COMMENT_PATTERN    = '/^[ \t]*(?:#.*)?$/';

	/**
	 * Splits front matter from body and parses the header.
	 *
	 * @param string $normalized_source UTF-8 text with \n line endings and no BOM.
	 * @return array{
	 *     fields: array<string, int|string|array<int, int|string>>,
	 *     lines: array<string, int>,
	 *     body: string,
	 *     body_start_line: int,
	 *     errors: SkillIssue[]
	 * }
	 */
	public function parse( string $normalized_source ): array {
		$all_lines = explode( "\n", $normalized_source );
		$count     = count( $all_lines );

		if ( 1 !== preg_match( self::DELIMITER_PATTERN, $all_lines[0] ) ) {
			return array(
				'fields'          => array(),
				'lines'           => array(),
				'body'            => '',
				'body_start_line' => 1,
				'errors'          => array(
					SkillIssue::error( SkillIssueCode::UnreadableHeader, SkillMessages::missing_header_delimiters(), 1 ),
				),
			);
		}

		$closing_index = null;

		for ( $i = 1; $i < $count; $i++ ) {
			if ( 1 === preg_match( self::DELIMITER_PATTERN, $all_lines[ $i ] ) ) {
				$closing_index = $i;
				break;
			}
		}

		if ( null === $closing_index ) {
			return array(
				'fields'          => array(),
				'lines'           => array(),
				'body'            => '',
				'body_start_line' => 1,
				'errors'          => array(
					SkillIssue::error( SkillIssueCode::UnreadableHeader, SkillMessages::missing_header_delimiters(), 1 ),
				),
			);
		}

		$fields = array();
		$lines  = array();
		$errors = array();
		$index  = 1;

		while ( $index < $closing_index ) {
			$raw_line = $all_lines[ $index ];
			$line_no  = $index + 1;

			if ( 1 === preg_match( self::COMMENT_PATTERN, $raw_line ) ) {
				++$index;
				continue;
			}

			if ( 1 !== preg_match( self::KEY_LINE_PATTERN, $raw_line, $match ) ) {
				$errors[] = SkillIssue::error(
					SkillIssueCode::UnreadableHeader,
					SkillMessages::unreadable_header_line( $line_no ),
					$line_no
				);
				++$index;
				continue;
			}

			$key       = $match[1];
			$raw_value = isset( $match[2] ) ? trim( $match[2] ) : '';

			if ( array_key_exists( $key, $fields ) ) {
				$errors[] = SkillIssue::error(
					SkillIssueCode::UnreadableHeader,
					SkillMessages::duplicate_header_field( $key ),
					$line_no,
					$key
				);
				++$index;
				continue;
			}

			$lines[ $key ] = $line_no;

			// Empty value (or comment-only after colon): look for an indented block list.
			if ( '' === $raw_value || str_starts_with( $raw_value, '#' ) ) {
				$list_items = array();
				$lookahead  = $index + 1;

				while ( $lookahead < $closing_index ) {
					$next_line = $all_lines[ $lookahead ];

					if ( 1 === preg_match( self::COMMENT_PATTERN, $next_line ) ) {
						++$lookahead;
						continue;
					}

					if ( 1 === preg_match( self::BLOCK_ITEM_PATTERN, $next_line, $item_match ) ) {
						$parsed_item = $this->parse_scalar( trim( $item_match[1] ) );

						if ( null === $parsed_item ) {
							$errors[] = SkillIssue::error(
								SkillIssueCode::UnreadableHeader,
								SkillMessages::unreadable_header_line( $lookahead + 1 ),
								$lookahead + 1,
								$key
							);
						} else {
							$list_items[] = $parsed_item;
						}

						++$lookahead;
						continue;
					}

					// Indented non-list line (such as a nested map) is outside the restricted YAML subset.
					if ( 1 === preg_match( '/^[ \t]+/', $next_line ) ) {
						$errors[] = SkillIssue::error(
							SkillIssueCode::UnreadableHeader,
							SkillMessages::unreadable_header_line( $lookahead + 1 ),
							$lookahead + 1,
							$key
						);
						++$lookahead;
						continue;
					}

					break;
				}

				$fields[ $key ] = array() !== $list_items ? $list_items : '';
				$index          = $lookahead;
				continue;
			}

			if ( str_starts_with( $raw_value, '[' ) ) {
				$parsed_list = $this->parse_flow_list( $raw_value );

				if ( null === $parsed_list ) {
					$errors[] = SkillIssue::error(
						SkillIssueCode::UnreadableHeader,
						SkillMessages::unreadable_header_line( $line_no ),
						$line_no,
						$key
					);
				} else {
					$fields[ $key ] = $parsed_list;
				}

				++$index;
				continue;
			}

			$parsed_scalar = $this->parse_scalar( $raw_value );

			if ( null === $parsed_scalar ) {
				$errors[] = SkillIssue::error(
					SkillIssueCode::UnreadableHeader,
					SkillMessages::unreadable_header_line( $line_no ),
					$line_no,
					$key
				);
			} else {
				$fields[ $key ] = $parsed_scalar;
			}

			++$index;
		}

		$body_lines = array_slice( $all_lines, $closing_index + 1 );

		return array(
			'fields'          => $fields,
			'lines'           => $lines,
			'body'            => implode( "\n", $body_lines ),
			'body_start_line' => $closing_index + 2,
			'errors'          => $errors,
		);
	}

	/**
	 * Parses a single-line flow list such as "[a, b]" with optional trailing comment.
	 *
	 * @param string $raw Raw value starting with "[".
	 * @return array<int, int|string>|null Null when malformed.
	 */
	private function parse_flow_list( string $raw ): ?array {
		$length = strlen( $raw );
		$pos    = 1; // Skip opening '['.
		$items  = array();

		$pos = $this->skip_spaces( $raw, $pos, $length );

		if ( $pos < $length && ']' === $raw[ $pos ] ) {
			return $this->is_valid_trailing( $raw, $pos + 1 ) ? array() : null;
		}

		while ( $pos < $length ) {
			$pos = $this->skip_spaces( $raw, $pos, $length );

			if ( $pos >= $length ) {
				return null;
			}

			$char = $raw[ $pos ];

			if ( '[' === $char || '{' === $char || ']' === $char || ',' === $char ) {
				return null;
			}

			if ( '"' === $char || "'" === $char ) {
				$quoted = $this->read_quoted( $raw, $pos, $length );

				if ( null === $quoted ) {
					return null;
				}

				$items[] = $quoted['value'];
				$pos     = $this->skip_spaces( $raw, $quoted['next'], $length );
			} else {
				$start = $pos;

				while ( $pos < $length && ',' !== $raw[ $pos ] && ']' !== $raw[ $pos ] ) {
					if ( '[' === $raw[ $pos ] || '{' === $raw[ $pos ] || '}' === $raw[ $pos ] || '"' === $raw[ $pos ] || "'" === $raw[ $pos ] ) {
						return null;
					}

					++$pos;
				}

				$token = trim( substr( $raw, $start, $pos - $start ) );

				if ( '' === $token ) {
					return null;
				}

				$parsed = $this->parse_unquoted_scalar( $token );

				if ( null === $parsed ) {
					return null;
				}

				$items[] = $parsed;
			}

			if ( $pos >= $length ) {
				return null;
			}

			if ( ']' === $raw[ $pos ] ) {
				return $this->is_valid_trailing( $raw, $pos + 1 ) ? $items : null;
			}

			if ( ',' !== $raw[ $pos ] ) {
				return null;
			}

			++$pos; // Advance past ','.
		}

		return null;
	}

	/**
	 * Parses a scalar (quoted string, integer, or unquoted string) with optional trailing comment.
	 *
	 * @param string $raw Trimmed value.
	 * @return int|string|null Null when malformed or using unsupported YAML syntax.
	 */
	private function parse_scalar( string $raw ): int|string|null {
		if ( '' === $raw ) {
			return null;
		}

		if ( '"' === $raw[0] || "'" === $raw[0] ) {
			$quoted = $this->read_quoted( $raw, 0, strlen( $raw ) );

			if ( null === $quoted || ! $this->is_valid_trailing( $raw, $quoted['next'] ) ) {
				return null;
			}

			return $quoted['value'];
		}

		$without_comment = $this->strip_inline_comment( $raw );

		if ( '' === $without_comment ) {
			return null;
		}

		return $this->parse_unquoted_scalar( $without_comment );
	}

	/**
	 * Parses an unquoted scalar token after comment stripping.
	 *
	 * @param string $token Trimmed token.
	 * @return int|string|null Null when unsupported YAML syntax is present.
	 */
	private function parse_unquoted_scalar( string $token ): int|string|null {
		// Reject YAML structures outside the restricted subset: maps, anchors, aliases, tags, block scalars, unclosed lists.
		$first = $token[0];

		if ( in_array( $first, array( '[', ']', '{', '}', '&', '*', '!', '|', '>', '@', '`', '%', '?', ',' ), true ) ) {
			return null;
		}

		if ( 1 === preg_match( '/^-?\d+$/', $token ) ) {
			$int_val = filter_var( $token, FILTER_VALIDATE_INT );

			if ( false === $int_val ) {
				return null;
			}

			return (int) $int_val;
		}

		return $token;
	}

	/**
	 * Reads a single- or double-quoted string starting at $pos.
	 *
	 * @param string $raw    Input string.
	 * @param int    $pos    Index of opening quote.
	 * @param int    $length Total string length.
	 * @return array{value: string, next: int}|null
	 */
	private function read_quoted( string $raw, int $pos, int $length ): ?array {
		$quote = $raw[ $pos ];
		++$pos;
		$value = '';

		if ( "'" === $quote ) {
			while ( $pos < $length ) {
				$char = $raw[ $pos ];

				if ( "'" === $char ) {
					if ( $pos + 1 < $length && "'" === $raw[ $pos + 1 ] ) {
						$value .= "'";
						$pos   += 2;
						continue;
					}

					return array(
						'value' => $value,
						'next'  => $pos + 1,
					);
				}

				$value .= $char;
				++$pos;
			}

			return null;
		}

		while ( $pos < $length ) {
			$char = $raw[ $pos ];

			if ( '\\' === $char ) {
				if ( $pos + 1 >= $length ) {
					return null;
				}

				$next   = $raw[ $pos + 1 ];
				$mapped = match ( $next ) {
					'"'  => '"',
					'\\' => '\\',
					'n'  => "\n",
					'r'  => "\r",
					't'  => "\t",
					'/'  => '/',
					default => null,
				};

				if ( null === $mapped ) {
					return null;
				}

				$value .= $mapped;
				$pos   += 2;
				continue;
			}

			if ( '"' === $char ) {
				return array(
					'value' => $value,
					'next'  => $pos + 1,
				);
			}

			$value .= $char;
			++$pos;
		}

		return null;
	}

	/**
	 * Strips an inline "# ..." comment preceded by whitespace from an unquoted value.
	 *
	 * @param string $value Unquoted value.
	 * @return string
	 */
	private function strip_inline_comment( string $value ): string {
		$result = preg_replace( '/[ \t]+#.*$/', '', $value );

		return null === $result ? '' : trim( $result );
	}

	/**
	 * Advances past spaces and tabs.
	 *
	 * @param string $raw    Source string.
	 * @param int    $pos    Current position.
	 * @param int    $length Total length.
	 * @return int
	 */
	private function skip_spaces( string $raw, int $pos, int $length ): int {
		while ( $pos < $length && ( ' ' === $raw[ $pos ] || "\t" === $raw[ $pos ] ) ) {
			++$pos;
		}

		return $pos;
	}

	/**
	 * Whether everything from $pos onward is empty or a valid "# ..." comment.
	 *
	 * @param string $raw Source string.
	 * @param int    $pos Position after closing quote or bracket.
	 * @return bool
	 */
	private function is_valid_trailing( string $raw, int $pos ): bool {
		$tail = substr( $raw, $pos );

		return '' === $tail || 1 === preg_match( '/^[ \t]*(?:#.*)?$/', $tail );
	}
}
