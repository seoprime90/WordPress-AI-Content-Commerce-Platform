<?php
/**
 * Optional: the module that resolves Skills.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Modules;

use Aiw\Contracts\Skills\SkillResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Optional: the module that resolves Skills. Asked only while the module is running.
 */
interface ProvidesSkillResolver {

	/**
	 * The resolver.
	 *
	 * @return SkillResolver|null
	 */
	public function skill_resolver(): ?SkillResolver;
}
