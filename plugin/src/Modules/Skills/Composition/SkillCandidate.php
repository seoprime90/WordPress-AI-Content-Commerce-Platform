<?php
/**
 * A parsed Skill together with its version and lifecycle flags for composition.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Composition;

use Aiw\Modules\Skills\Format\ParsedSkill;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Only candidates that are enabled and active take part in Skill composition.
 */
final class SkillCandidate {

	/**
	 * Creates a Skill candidate.
	 *
	 * @param ParsedSkill $skill   Validated Skill.
	 * @param int         $version Positive version number assigned by storage.
	 * @param bool        $enabled Whether the Skill is enabled.
	 * @param bool        $active  Whether this version is active (not a draft or retired version).
	 * @throws InvalidArgumentException When version is less than 1.
	 */
	public function __construct(
		public readonly ParsedSkill $skill,
		public readonly int $version,
		public readonly bool $enabled = true,
		public readonly bool $active = true,
	) {
		if ( $version < 1 ) {
			throw new InvalidArgumentException( 'Skill version must be at least 1.' );
		}
	}
}
