<?php
/**
 * An AI task a module declares.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * An AI task a module declares.
 */
final class TaskDefinition {

	/**
	 * Creates a task.
	 *
	 * @param string     $id                     For example "content.draft".
	 * @param string     $module                 Owning module.
	 * @param string[]   $requiredCapabilities   Capabilities the model needs.
	 * @param OutputKind $outputKind             Output.
	 * @param int        $defaultMaxOutputTokens Default output limit.
	 * @param bool       $background             Runs as a job.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $module,
		public readonly array $requiredCapabilities, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly OutputKind $outputKind, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly int $defaultMaxOutputTokens, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly bool $background,
	) {
		if ( '' === $id || '' === $module ) {
			throw new InvalidArgumentException( 'A task needs an id and a module.' );
		}

		if ( $defaultMaxOutputTokens < 1 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'The output limit must be positive.' );
		}
	}
}
