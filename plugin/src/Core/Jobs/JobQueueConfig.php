<?php
/**
 * Immutable configuration for the job queue.
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Tunable limits for job execution, retries, leases, defer waiting and sweeping.
 */
final class JobQueueConfig {

	public const DEFAULT_MAX_ATTEMPTS       = 3;
	public const DEFAULT_LEASE_SECONDS      = 300;
	public const DEFAULT_MAX_WAIT_SECONDS   = 86400;
	public const DEFAULT_SWEEP_INTERVAL     = 300;
	public const DEFAULT_RETRY_BASE_SECONDS = 30;
	public const DEFAULT_RETRY_MAX_SECONDS  = 3600;
	public const DEFAULT_SWEEP_BATCH_SIZE   = 50;

	/**
	 * Creates a configuration.
	 *
	 * @param int $max_attempts       Maximum attempts before failing (>= 1).
	 * @param int $lease_seconds      Running lease duration in seconds (>= 1).
	 * @param int $max_wait_seconds   Maximum wait before a deferred job fails (>= 1).
	 * @param int $sweep_interval     Periodic sweep interval in seconds (>= 1).
	 * @param int $retry_base_seconds Base backoff delay after a handler exception (>= 0).
	 * @param int $retry_max_seconds  Maximum backoff delay after a handler exception (>= 0).
	 * @param int $sweep_batch_size   Maximum rows processed per sweep pass (>= 1).
	 * @throws InvalidArgumentException When any value is out of range.
	 */
	public function __construct(
		public readonly int $max_attempts = self::DEFAULT_MAX_ATTEMPTS,
		public readonly int $lease_seconds = self::DEFAULT_LEASE_SECONDS,
		public readonly int $max_wait_seconds = self::DEFAULT_MAX_WAIT_SECONDS,
		public readonly int $sweep_interval = self::DEFAULT_SWEEP_INTERVAL,
		public readonly int $retry_base_seconds = self::DEFAULT_RETRY_BASE_SECONDS,
		public readonly int $retry_max_seconds = self::DEFAULT_RETRY_MAX_SECONDS,
		public readonly int $sweep_batch_size = self::DEFAULT_SWEEP_BATCH_SIZE,
	) {
		if ( $max_attempts < 1 ) {
			throw new InvalidArgumentException( 'Max attempts must be at least 1.' );
		}

		if ( $lease_seconds < 1 ) {
			throw new InvalidArgumentException( 'Lease duration must be at least 1 second.' );
		}

		if ( $max_wait_seconds < 1 ) {
			throw new InvalidArgumentException( 'Max wait must be at least 1 second.' );
		}

		if ( $sweep_interval < 1 ) {
			throw new InvalidArgumentException( 'Sweep interval must be at least 1 second.' );
		}

		if ( $retry_base_seconds < 0 || $retry_max_seconds < $retry_base_seconds ) {
			throw new InvalidArgumentException( 'Retry backoff bounds are invalid.' );
		}

		if ( $sweep_batch_size < 1 ) {
			throw new InvalidArgumentException( 'Sweep batch size must be at least 1.' );
		}
	}

	/**
	 * Exponential backoff delay for a failed attempt number (1-based).
	 *
	 * @param int $attempt Attempt number that just failed.
	 * @return int Delay in seconds.
	 */
	public function retry_delay_for( int $attempt ): int {
		if ( 0 === $this->retry_base_seconds ) {
			return 0;
		}

		$shift = max( 0, min( 20, $attempt - 1 ) );
		$delay = $this->retry_base_seconds * ( 1 << $shift );

		return min( $this->retry_max_seconds, $delay );
	}
}
