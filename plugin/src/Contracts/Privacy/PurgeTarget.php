<?php
/**
 * Contract for retention-based purging of one data store.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by each table owner participating in scheduled retention purges.
 */
interface PurgeTarget {

	/**
	 * Retention setting key in the privacy settings schema.
	 *
	 * @return string
	 */
	public function setting_key(): string;

	/**
	 * Purges at most one batch of expired rows strictly older than the cutoff timestamp.
	 *
	 * @param int $cutoff_timestamp UTC unix timestamp; rows older than this are eligible.
	 * @param int $now_timestamp    Current UTC unix timestamp.
	 * @param int $batch_size       Maximum rows to delete in this batch.
	 * @return PurgeResult
	 */
	public function purge_batch( int $cutoff_timestamp, int $now_timestamp, int $batch_size ): PurgeResult;
}
