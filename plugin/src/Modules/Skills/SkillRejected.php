<?php
/**
 * A Skill change that was refused.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * A Skill change that was refused. The reason is a fixed word routes can turn into an answer.
 */
final class SkillRejected extends RuntimeException {

	public const NOT_FOUND = 'not_found';
	public const INVALID   = 'invalid';
	public const ID_TAKEN  = 'id_taken';
	public const CONFLICT  = 'conflict';

	/**
	 * Creates the refusal.
	 *
	 * @param string                            $reason One of the constants.
	 * @param Format\SkillValidationResult|null $result What validation found, for an invalid Skill.
	 */
	public function __construct( public readonly string $reason, public readonly ?Format\SkillValidationResult $result = null ) {
		parent::__construct( 'Skill change refused: ' . $reason );
	}
}
