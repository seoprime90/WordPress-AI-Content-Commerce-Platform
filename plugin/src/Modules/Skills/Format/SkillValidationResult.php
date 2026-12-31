<?php
/**
 * Result of parsing and validating one Skill file.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the parsed Skill (when error-free) together with all errors and warnings.
 */
final class SkillValidationResult {

	/**
	 * Creates a validation result.
	 *
	 * @param ?ParsedSkill $skill    Parsed Skill when valid, null when any error is present.
	 * @param SkillIssue[] $errors   Validation errors.
	 * @param SkillIssue[] $warnings Advisory warnings.
	 */
	public function __construct(
		public readonly ?ParsedSkill $skill,
		public readonly array $errors = array(),
		public readonly array $warnings = array(),
	) {
	}

	/**
	 * Whether the Skill file has no errors and may be activated.
	 *
	 * @return bool
	 */
	public function is_valid(): bool {
		return array() === $this->errors && null !== $this->skill;
	}

	/**
	 * Whether any advisory warning was emitted.
	 *
	 * @return bool
	 */
	public function has_warnings(): bool {
		return array() !== $this->warnings;
	}

	/**
	 * Distinct error codes in order of appearance.
	 *
	 * @return SkillIssueCode[]
	 */
	public function error_codes(): array {
		return array_map(
			static fn( SkillIssue $issue ): SkillIssueCode => $issue->code,
			$this->errors
		);
	}

	/**
	 * Distinct warning codes in order of appearance.
	 *
	 * @return SkillIssueCode[]
	 */
	public function warning_codes(): array {
		return array_map(
			static fn( SkillIssue $issue ): SkillIssueCode => $issue->code,
			$this->warnings
		);
	}
}
