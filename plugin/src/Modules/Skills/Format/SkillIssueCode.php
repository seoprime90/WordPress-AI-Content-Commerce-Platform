<?php
/**
 * Machine-readable codes for Skill format errors and warnings.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Stable codes emitted by SkillParser.
 */
enum SkillIssueCode: string {
	case FileTooLarge            = 'over_size_limit';
	case UnreadableHeader        = 'unreadable_header';
	case InvalidFormatVersion    = 'invalid_format_version';
	case BadId                   = 'bad_id';
	case MissingName             = 'missing_name';
	case MissingType             = 'missing_type';
	case UnknownType             = 'unknown_type';
	case InvalidTargets          = 'invalid_targets';
	case InvalidLanguage         = 'invalid_language';
	case InvalidTasks            = 'invalid_tasks';
	case InvalidPriority         = 'invalid_priority';
	case DuplicateSectionKey     = 'duplicate_section_key';
	case InvalidSectionAttribute = 'invalid_section_attribute';
	case UnknownTarget           = 'unknown_target';
	case UnknownTask             = 'unknown_task';
	case UnknownHeaderField      = 'unknown_header_field';
	case SecretLikeText          = 'secret_like_text';
}
