<?php
/**
 * Instructions that apply to one request.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Skills;

defined( 'ABSPATH' ) || exit;

/**
 * Instructions that apply to one request.
 */
final class ResolvedSkills {

	/**
	 * Creates a result.
	 *
	 * @param string             $instructions Merged instructions.
	 * @param array<string, int> $versions     Skill id mapped to version.
	 * @param string             $checksum     Checksum of the instructions.
	 * @param string[]           $warnings     Problems found.
	 */
	public function __construct(
		public readonly string $instructions,
		public readonly array $versions,
		public readonly string $checksum,
		public readonly array $warnings = array(),
	) {
	}
}
