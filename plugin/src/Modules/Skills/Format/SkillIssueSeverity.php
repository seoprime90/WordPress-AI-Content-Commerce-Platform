<?php
/**
 * Severity of a Skill validation issue.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a validation finding blocks activation or is advisory.
 */
enum SkillIssueSeverity: string {
	case Error   = 'error';
	case Warning = 'warning';
}
