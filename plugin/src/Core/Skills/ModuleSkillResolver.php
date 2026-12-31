<?php
/**
 * The resolver studios are given.
 *
 * @package Aiw
 */

namespace Aiw\Core\Skills;

use Aiw\Contracts\Skills\ResolvedSkills;
use Aiw\Contracts\Skills\SkillContext;
use Aiw\Contracts\Skills\SkillResolver;
use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * The resolver studios are given: the running Skills module's, or none. It is looked up per call,
 * because the container is built before modules start.
 */
final class ModuleSkillResolver implements SkillResolver {

	/**
	 * Creates the resolver.
	 *
	 * @param Closure $find Returns the module's resolver, or null.
	 */
	public function __construct( private readonly Closure $find ) {
	}

	/**
	 * Resolves through the module, or to nothing.
	 *
	 * @param SkillContext $context Context.
	 * @return ResolvedSkills
	 */
	public function resolve( SkillContext $context ): ResolvedSkills {
		return ( ( $this->find )() ?? new NullSkillResolver() )->resolve( $context );
	}
}
