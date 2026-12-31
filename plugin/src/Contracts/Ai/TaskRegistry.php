<?php
/**
 * Tasks declared by modules.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Tasks declared by modules.
 */
interface TaskRegistry {

	/**
	 * Declares a task.
	 *
	 * @param TaskDefinition $task The task.
	 * @return void
	 */
	public function add( TaskDefinition $task ): void;

	/**
	 * Every declared task.
	 *
	 * @return TaskDefinition[]
	 */
	public function all(): array;

	/**
	 * A task by id.
	 *
	 * @param string $id Task id.
	 * @return TaskDefinition The task.
	 * @throws \OutOfBoundsException When no task has the id.
	 */
	public function get( string $id ): TaskDefinition;
}
