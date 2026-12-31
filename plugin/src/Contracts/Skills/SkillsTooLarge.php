<?php
/**
 * The composed instructions exceed the limit.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Skills;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * The Skills that apply are longer together than the limit. Nothing is cut silently.
 */
class SkillsTooLarge extends RuntimeException {
}
