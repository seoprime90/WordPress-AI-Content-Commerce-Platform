<?php
/**
 * One keyed section or unkeyed block in a Skill body.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable Markdown block parsed from a Skill body.
 */
final class SkillSection {

	/**
	 * Creates a parsed section or unkeyed block.
	 *
	 * @param ?string $key           Section key (without #), or null for unkeyed text.
	 * @param bool    $locked        Whether the section is locked against overrides.
	 * @param ?int    $heading_level ATX heading level (1-6) for keyed sections, null for unkeyed text.
	 * @param ?string $heading_title Heading text without # prefix or {#...} attributes.
	 * @param string  $body          Section body text (plain text, \n-normalized).
	 * @param int     $line          1-based starting line number.
	 * @throws InvalidArgumentException When keyed/unkeyed fields are inconsistent.
	 */
	public function __construct(
		public readonly ?string $key,
		public readonly bool $locked,
		public readonly ?int $heading_level,
		public readonly ?string $heading_title,
		public readonly string $body,
		public readonly int $line,
	) {
		if ( $line < 1 ) {
			throw new InvalidArgumentException( 'Section line number must be positive.' );
		}

		if ( null === $key ) {
			if ( $locked || null !== $heading_level || null !== $heading_title ) {
				throw new InvalidArgumentException( 'Unkeyed blocks cannot carry a lock or keyed heading metadata.' );
			}
		} elseif ( null === $heading_level || $heading_level < 1 || $heading_level > 6 || null === $heading_title || '' === $heading_title ) {
			throw new InvalidArgumentException( 'Keyed sections require a valid heading level and title.' );
		}
	}

	/**
	 * Renders this section as plain Markdown text without internal {#key} annotations.
	 *
	 * @return string
	 */
	public function render(): string {
		if ( null === $this->key ) {
			return $this->body;
		}

		$heading = str_repeat( '#', (int) $this->heading_level ) . ' ' . (string) $this->heading_title;

		if ( '' === $this->body ) {
			return $heading;
		}

		return $heading . "\n" . $this->body;
	}
}
