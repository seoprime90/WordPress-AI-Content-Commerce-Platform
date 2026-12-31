<?php
/**
 * Validated, immutable representation of a parsed Skill file.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Guaranteed structurally valid Skill metadata and body sections.
 */
final class ParsedSkill {

	/**
	 * Creates a parsed Skill.
	 *
	 * @param int            $format_version Format version (1).
	 * @param string         $id             Canonical slug id.
	 * @param string         $name           Display name.
	 * @param SkillType      $type           Scope type.
	 * @param string[]       $targets        Target slugs or product type ids.
	 * @param SkillLanguage  $language       Target language.
	 * @param string[]       $tasks          Task ids or studio wildcards.
	 * @param int            $priority       Priority (0-100).
	 * @param SkillSection[] $sections       Parsed body sections in document order.
	 * @param string         $raw_body       Raw Markdown body (\n-normalized plain text).
	 */
	public function __construct(
		public readonly int $format_version,
		public readonly string $id,
		public readonly string $name,
		public readonly SkillType $type,
		public readonly array $targets,
		public readonly SkillLanguage $language,
		public readonly array $tasks,
		public readonly int $priority,
		public readonly array $sections,
		public readonly string $raw_body,
	) {
	}

	/**
	 * Whether this Skill applies to the given task id.
	 *
	 * @param string $task_id Task id, for example "product.description".
	 * @return bool
	 */
	public function matches_task( string $task_id ): bool {
		if ( '' === $task_id ) {
			return false;
		}

		foreach ( $this->tasks as $pattern ) {
			if ( $pattern === $task_id ) {
				return true;
			}

			if ( str_ends_with( $pattern, '.*' ) ) {
				$prefix = substr( $pattern, 0, -1 );

				if ( str_starts_with( $task_id, $prefix ) && strlen( $task_id ) > strlen( $prefix ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether this Skill applies to the given normalized language code.
	 *
	 * @param string $language Primary language code (for example "fa" or "en").
	 * @return bool
	 */
	public function matches_language( string $language ): bool {
		if ( SkillLanguage::Any === $this->language ) {
			return true;
		}

		return self::normalize_language( $language ) === $this->language->value;
	}

	/**
	 * Whether this Skill matches the language exactly (rather than via "any").
	 *
	 * @param string $language Primary language code or locale.
	 * @return bool
	 */
	public function is_exact_language( string $language ): bool {
		if ( SkillLanguage::Any === $this->language ) {
			return false;
		}

		return self::normalize_language( $language ) === $this->language->value;
	}

	/**
	 * Extracts the lowercase primary subtag from a language code or locale.
	 *
	 * @param string $language Language code or locale, for example "fa" or "fa_IR".
	 * @return string
	 */
	public static function normalize_language( string $language ): string {
		$trimmed = strtolower( trim( $language ) );

		if ( '' === $trimmed ) {
			return '';
		}

		$parts = explode( '_', str_replace( '-', '_', $trimmed ) );

		return $parts[0];
	}
}
