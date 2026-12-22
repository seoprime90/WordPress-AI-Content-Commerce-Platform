<?php
/**
 * Finds the Skills for a request. Implemented by the Skills module.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the Skills for a request. Implemented by the Skills module.
 */
interface SkillResolver {

	/**
	 * Resolves Skills.
	 *
	 * @param SkillContext $context The context.
	 * @return ResolvedSkills Possibly empty.
	 */
	public function resolve( SkillContext $context ): ResolvedSkills;
}
