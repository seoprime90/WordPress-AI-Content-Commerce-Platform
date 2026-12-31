<?php
/**
 * Used while the Skills module is off: no instructions.
 *
 * @package Aiw
 */

namespace Aiw\Core\Skills;

defined( 'ABSPATH' ) || exit;

use Aiw\Contracts\Skills\ResolvedSkills;
use Aiw\Contracts\Skills\SkillContext;
use Aiw\Contracts\Skills\SkillResolver;

/**
 * Used while the Skills module is off: no instructions.
 */
final class NullSkillResolver implements SkillResolver {

	/**
	 * Returns an empty result.
	 *
	 * @param SkillContext $context Ignored.
	 * @return ResolvedSkills Empty result.
	 */
	public function resolve( SkillContext $context ): ResolvedSkills {
		// Without the module, only what the request itself asks for.
		return new ResolvedSkills( $context->requestInstructions, array(), hash( 'sha256', $context->requestInstructions ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}
}
