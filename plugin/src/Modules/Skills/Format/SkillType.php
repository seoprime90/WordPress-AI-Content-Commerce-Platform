<?php
/**
 * Supported Skill scope types.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Scope type declared in a Skill file header.
 */
enum SkillType: string {
	case GlobalScope     = 'global';
	case ContentCategory = 'content_category';
	case ProductType     = 'product_type';
	case ProductCategory = 'product_category';
	case Brand           = 'brand';
}
