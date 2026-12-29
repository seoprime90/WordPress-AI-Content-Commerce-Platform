<?php
/**
 * Outcome of one bounded purge batch.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Reports how many rows were removed in one purge batch and whether more remain.
 */
final class PurgeResult {

	/**
	 * Creates a purge batch result.
	 *
	 * @param int  $deleted  Number of rows deleted in this batch.
	 * @param bool $has_more Whether another batch should run.
	 */
	public function __construct(
		public readonly int $deleted,
		public readonly bool $has_more,
	) {
	}
}
