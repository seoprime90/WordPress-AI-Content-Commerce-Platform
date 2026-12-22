<?php
/**
 * Background work. Never signs in as the initiating user.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Jobs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

/**
 * Background work. Never signs in as the initiating user.
 */
interface JobQueue {

	/**
	 * Sets the handler for a job type.
	 *
	 * @param string     $type    Job type.
	 * @param JobHandler $handler The handler.
	 * @return void
	 */
	public function register( string $type, JobHandler $handler ): void;

	/**
	 * Queues a job.
	 *
	 * @param string               $type         Job type.
	 * @param array<string, mixed> $args         Ids only.
	 * @param int|null             $userId       Initiating user; null only for system maintenance.
	 * @param int                  $delaySeconds Delay.
	 * @return string Job uuid.
	 */
	public function dispatch( string $type, array $args, ?int $userId, int $delaySeconds = 0 ): string;

	/**
	 * Schedules system maintenance.
	 *
	 * @param string $type            Job type.
	 * @param int    $intervalSeconds Interval.
	 * @return void
	 */
	public function recurring( string $type, int $intervalSeconds ): void;

	/**
	 * Cancels a job that has not finished.
	 *
	 * @param string $uuid Job id.
	 * @return void
	 */
	public function cancel( string $uuid ): void;

	/**
	 * Looks a job up.
	 *
	 * @param string $uuid Job id.
	 * @return JobStatus|null The job, or null.
	 */
	public function find( string $uuid ): ?JobStatus;
}
