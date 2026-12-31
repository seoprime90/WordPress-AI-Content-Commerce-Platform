<?php
/**
 * One validation error or warning for a Skill file.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable finding returned by SkillParser.
 */
final class SkillIssue {

	/**
	 * Creates a validation finding.
	 *
	 * @param SkillIssueSeverity $severity Error or warning.
	 * @param SkillIssueCode     $code     Stable issue code.
	 * @param string             $message  Human-readable explanation (never contains secret values).
	 * @param ?int               $line     1-based line number when known.
	 * @param ?string            $field    Related header key, target, task, or section key when known.
	 */
	public function __construct(
		public readonly SkillIssueSeverity $severity,
		public readonly SkillIssueCode $code,
		public readonly string $message,
		public readonly ?int $line = null,
		public readonly ?string $field = null,
	) {
	}

	/**
	 * Creates an error finding.
	 *
	 * @param SkillIssueCode $code    Stable issue code.
	 * @param string         $message Human-readable explanation.
	 * @param ?int           $line    1-based line number when known.
	 * @param ?string        $field   Related field or key when known.
	 * @return self
	 */
	public static function error( SkillIssueCode $code, string $message, ?int $line = null, ?string $field = null ): self {
		return new self( SkillIssueSeverity::Error, $code, $message, $line, $field );
	}

	/**
	 * Creates a warning finding.
	 *
	 * @param SkillIssueCode $code    Stable issue code.
	 * @param string         $message Human-readable explanation.
	 * @param ?int           $line    1-based line number when known.
	 * @param ?string        $field   Related field or key when known.
	 * @return self
	 */
	public static function warning( SkillIssueCode $code, string $message, ?int $line = null, ?string $field = null ): self {
		return new self( SkillIssueSeverity::Warning, $code, $message, $line, $field );
	}
}
