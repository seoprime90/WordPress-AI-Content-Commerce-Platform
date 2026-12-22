<?php
/**
 * A job as shown to callers.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Jobs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

use InvalidArgumentException;

/**
 * A job as shown to callers.
 */
final class JobStatus {

	/**
	 * Creates a status.
	 *
	 * @param string   $uuid     Job id.
	 * @param string   $type     Job type.
	 * @param JobState $state    Status.
	 * @param ?int     $userId   User who started it.
	 * @param int      $attempts Attempts used.
	 * @param int      $progress Percent, 0 to 100.
	 * @param string   $error    Redacted failure message.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly string $uuid,
		public readonly string $type,
		public readonly JobState $state,
		public readonly ?int $userId,
		public readonly int $attempts,
		public readonly int $progress,
		public readonly string $error = '',
	) {
		if ( $attempts < 0 ) {
			throw new InvalidArgumentException( 'Attempts cannot be negative.' );
		}

		if ( $progress < 0 || $progress > 100 ) {
			throw new InvalidArgumentException( 'Progress is a percentage.' );
		}
	}
}
