<?php
/**
 * Coordinates retention-based purging across all registered purge targets (AIW-505).
 *
 * @package Aiw
 */

namespace Aiw\Core\Privacy;

use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Privacy\PurgeTarget;
use Closure;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Runs one bounded purge batch per configured target. Targets whose retention period is unset (0)
 * are skipped so no unapproved default retention ever deletes data.
 */
final class PurgeRunner {

	/**
	 * Seconds per calendar day.
	 */
	public const SECONDS_PER_DAY = 86400;

	/**
	 * Default maximum rows deleted per target per batch.
	 */
	public const DEFAULT_BATCH_SIZE = 500;

	/**
	 * Clock returning the current UTC unix timestamp.
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $clock;

	/**
	 * Creates the purge runner.
	 *
	 * @param RetentionSettings    $retention  Retention settings reader.
	 * @param PurgeTarget[]        $targets    Purge targets to run.
	 * @param Logger               $logger     Diagnostic logger.
	 * @param (Closure():int)|null $clock      Optional UTC clock; defaults to time().
	 * @param int                  $batch_size Maximum rows per target per batch.
	 */
	public function __construct(
		private readonly RetentionSettings $retention,
		private readonly array $targets,
		private readonly Logger $logger,
		?Closure $clock = null,
		private readonly int $batch_size = self::DEFAULT_BATCH_SIZE,
	) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Runs one bounded batch across all targets with an active retention period.
	 * A failure in one target does not stop the others; the first failure is rethrown so the
	 * job queue retries cleanly.
	 *
	 * @return array{deleted: array<string, int>, has_more: bool}
	 * @throws Throwable The first target failure encountered.
	 */
	public function run_batch(): array {
		$now        = ( $this->clock )();
		$batch_size = max( 1, $this->batch_size );
		$deleted    = array();
		$has_more   = false;
		$failure    = null;

		foreach ( $this->targets as $target ) {
			$key = '';

			try {
				$key  = $target->setting_key();
				$days = $this->retention->days_for( $key );

				if ( $days <= 0 ) {
					$deleted[ $key ] = 0;
					continue;
				}

				$cutoff          = $now - ( $days * self::SECONDS_PER_DAY );
				$result          = $target->purge_batch( $cutoff, $now, $batch_size );
				$deleted[ $key ] = $result->deleted;

				if ( $result->has_more ) {
					$has_more = true;
				}
			} catch ( Throwable $error ) {
				$this->logger->log(
					'error',
					'privacy',
					'Purge batch failed for a retention target.',
					array(
						'setting' => $key,
						'error'   => get_class( $error ),
					)
				);
				$failure ??= $error;
			}
		}

		if ( null !== $failure ) {
			throw $failure;
		}

		return array(
			'deleted'  => $deleted,
			'has_more' => $has_more,
		);
	}
}
