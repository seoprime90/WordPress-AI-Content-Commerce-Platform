<?php
/**
 * The tasks declared in this request.
 *
 * @package Aiw
 */

namespace Aiw\Gateway;

use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Contracts\Ai\TaskRegistry;
use InvalidArgumentException;
use OutOfBoundsException;

defined( 'ABSPATH' ) || exit;

/**
 * The tasks declared in this request. An id is declared once: a second declaration cannot replace it.
 */
final class TaskList implements TaskRegistry {

	/**
	 * Tasks by id.
	 *
	 * @var array<string, TaskDefinition>
	 */
	private array $tasks = array();

	/**
	 * Declares a task.
	 *
	 * @param TaskDefinition $task The task.
	 * @return void
	 * @throws InvalidArgumentException When the id is taken.
	 */
	public function add( TaskDefinition $task ): void {
		if ( isset( $this->tasks[ $task->id ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the id is from code.
			throw new InvalidArgumentException( 'The task is already declared: ' . $task->id );
		}

		$this->tasks[ $task->id ] = $task;
	}

	/**
	 * Every declared task.
	 *
	 * @return TaskDefinition[]
	 */
	public function all(): array {
		return array_values( $this->tasks );
	}

	/**
	 * A task by id.
	 *
	 * @param string $id Task id.
	 * @return TaskDefinition The task.
	 * @throws OutOfBoundsException When no task has the id.
	 */
	public function get( string $id ): TaskDefinition {
		if ( ! isset( $this->tasks[ $id ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; callers turn it into a gateway error.
			throw new OutOfBoundsException( 'No task is declared: ' . $id );
		}

		return $this->tasks[ $id ];
	}
}
