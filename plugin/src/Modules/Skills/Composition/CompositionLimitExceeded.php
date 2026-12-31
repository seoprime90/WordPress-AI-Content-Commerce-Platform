<?php
/**
 * Raised when composed Skill instructions exceed the maximum size limit.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Composition;

use Aiw\Modules\Skills\Format\SkillMessages;
use Aiw\Contracts\Skills\SkillsTooLarge;

defined( 'ABSPATH' ) || exit;

/**
 * Exceeding the composed size limit is an error, never silent truncation.
 */
final class CompositionLimitExceeded extends SkillsTooLarge {

	/**
	 * Creates the exception.
	 *
	 * @param int $actual_bytes Actual composed size in UTF-8 bytes.
	 * @param int $max_bytes    Maximum allowed size in UTF-8 bytes.
	 */
	public function __construct(
		public readonly int $actual_bytes,
		public readonly int $max_bytes,
	) {
		parent::__construct( SkillMessages::composed_too_large( $actual_bytes, $max_bytes ) );
	}
}
