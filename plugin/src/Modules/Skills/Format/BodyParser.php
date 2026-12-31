<?php
/**
 * Markdown body parser for keyed, locked, and unkeyed Skill sections.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Splits Markdown plain text into keyed and unkeyed sections while ignoring fenced code blocks.
 * Never executes or transforms PHP tags, shortcodes, HTML, or links.
 */
final class BodyParser {

	private const FENCE_PATTERN            = '/^[ \t]{0,3}(`{3,}|~{3,})/';
	private const HEADING_PATTERN          = '/^(#{1,6})[ \t]+(.+?)[ \t]*$/';
	private const KEYED_ATTR_PATTERN       = '/^(.+?)[ \t]+\{#([a-z][a-z0-9_-]{0,63})(?:[ \t]+(locked))?\}[ \t]*$/';
	private const MALFORMED_ATTR_CANDIDATE = '/\{#[^}]*\}[ \t]*$/';

	/**
	 * Parses a Markdown body into sections.
	 *
	 * @param string $body            Normalized Markdown body (\n endings).
	 * @param int    $start_line      1-based line number of the first body line in the source file.
	 * @param bool   $strict_sections When true (Skill files), duplicate keys and malformed {#...} attributes are errors.
	 * @return array{sections: SkillSection[], errors: SkillIssue[]}
	 */
	public function parse( string $body, int $start_line = 1, bool $strict_sections = true ): array {
		if ( '' === trim( $body ) ) {
			return array(
				'sections' => array(),
				'errors'   => array(),
			);
		}

		$lines    = explode( "\n", $body );
		$sections = array();
		$errors   = array();
		$seen     = array();

		$fence_char = null;
		$fence_len  = 0;

		$current_key   = null;
		$current_lock  = false;
		$current_level = null;
		$current_title = null;
		$current_line  = $start_line;
		$buffer        = array();

		foreach ( $lines as $offset => $line ) {
			$line_no = $start_line + $offset;

			// Track fenced code blocks so headings inside examples are never parsed as sections.
			if ( null !== $fence_char ) {
				$buffer[] = $line;

				if ( 1 === preg_match( '/^[ \t]{0,3}' . preg_quote( $fence_char, '/' ) . '{' . $fence_len . ',}[ \t]*$/', $line ) ) {
					$fence_char = null;
					$fence_len  = 0;
				}

				continue;
			}

			if ( 1 === preg_match( self::FENCE_PATTERN, $line, $fence_match ) ) {
				$marker = $fence_match[1];

				// Backtick info strings may not contain backticks in CommonMark.
				if ( '`' !== $marker[0] || ! str_contains( substr( $line, strpos( $line, $marker ) + strlen( $marker ) ), '`' ) ) {
					$fence_char = $marker[0];
					$fence_len  = strlen( $marker );

					if ( null === $current_key && array() === $buffer ) {
						$current_line = $line_no;
					}

					$buffer[] = $line;
					continue;
				}
			}

			if ( 1 === preg_match( self::HEADING_PATTERN, $line, $heading_match ) ) {
				$level = strlen( $heading_match[1] );
				$rest  = $heading_match[2];

				if ( 1 === preg_match( self::KEYED_ATTR_PATTERN, $rest, $attr_match ) ) {
					self::append_section( $sections, $current_key, $current_lock, $current_level, $current_title, $current_line, $buffer );
					$buffer = array();

					$title  = rtrim( $attr_match[1] );
					$key    = $attr_match[2];
					$locked = isset( $attr_match[3] );

					if ( $strict_sections && isset( $seen[ $key ] ) ) {
						$errors[] = SkillIssue::error(
							SkillIssueCode::DuplicateSectionKey,
							SkillMessages::duplicate_section_key( $key ),
							$line_no,
							$key
						);
					}

					$seen[ $key ]  = true;
					$current_key   = $key;
					$current_lock  = $locked;
					$current_level = $level;
					$current_title = $title;
					$current_line  = $line_no;
					continue;
				}

				if ( $strict_sections && 1 === preg_match( self::MALFORMED_ATTR_CANDIDATE, $rest ) ) {
					$errors[] = SkillIssue::error(
						SkillIssueCode::InvalidSectionAttribute,
						SkillMessages::invalid_section_attribute( $line_no ),
						$line_no
					);
				}

				// An unkeyed heading at the same or shallower level closes the current keyed section.
				if ( null !== $current_key && $level <= $current_level ) {
					self::append_section( $sections, $current_key, $current_lock, $current_level, $current_title, $current_line, $buffer );
					$current_key   = null;
					$current_lock  = false;
					$current_level = null;
					$current_title = null;
					$buffer        = array();
					$current_line  = $line_no;
				} elseif ( null === $current_key && array() === $buffer ) {
					$current_line = $line_no;
				}

				$buffer[] = $line;
				continue;
			}

			if ( null === $current_key && array() === $buffer && '' !== trim( $line ) ) {
				$current_line = $line_no;
			}

			$buffer[] = $line;
		}

		self::append_section( $sections, $current_key, $current_lock, $current_level, $current_title, $current_line, $buffer );

		return array(
			'sections' => $sections,
			'errors'   => $errors,
		);
	}

	/**
	 * Appends the accumulated section or non-empty unkeyed block to the section list.
	 *
	 * @param SkillSection[] $sections Accumulated sections.
	 * @param ?string        $key      Section key or null.
	 * @param bool           $locked   Lock flag.
	 * @param ?int           $level    Heading level or null.
	 * @param ?string        $title    Heading title or null.
	 * @param int            $line     Starting line number.
	 * @param string[]       $buffer   Collected body lines.
	 * @return void
	 */
	private static function append_section(
		array &$sections,
		?string $key,
		bool $locked,
		?int $level,
		?string $title,
		int $line,
		array $buffer
	): void {
		$text = self::trim_blank_edges( $buffer );

		if ( null !== $key ) {
			$sections[] = new SkillSection( $key, $locked, $level, $title, $text, $line );
		} elseif ( '' !== $text ) {
			$sections[] = new SkillSection( null, false, null, null, $text, $line );
		}
	}

	/**
	 * Removes leading and trailing blank lines while keeping internal formatting intact.
	 *
	 * @param string[] $lines Lines of a section body.
	 * @return string
	 */
	private static function trim_blank_edges( array $lines ): string {
		$end   = count( $lines ) - 1;
		$start = 0;

		while ( $start <= $end && '' === trim( $lines[ $start ] ) ) {
			++$start;
		}

		while ( $end >= $start && '' === trim( $lines[ $end ] ) ) {
			--$end;
		}

		if ( $start > $end ) {
			return '';
		}

		return implode( "\n", array_slice( $lines, $start, $end - $start + 1 ) );
	}
}
