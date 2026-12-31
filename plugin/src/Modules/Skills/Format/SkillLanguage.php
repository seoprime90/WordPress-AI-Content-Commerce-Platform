<?php
/**
 * Supported Skill languages.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Language declared in a Skill file header.
 */
enum SkillLanguage: string {
	case Fa  = 'fa';
	case En  = 'en';
	case Any = 'any';
}
