<?php
/**
 * The models a task may use.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Policy;

use Aiw\Contracts\Ai\ModelInfo;

defined( 'ABSPATH' ) || exit;

/**
 * The models a task may use, primary first, with the policy's cost limit.
 */
final class Selection {

	/**
	 * Creates a selection.
	 *
	 * @param ModelInfo[] $models          Usable models in order; never empty.
	 * @param int|null    $max_cost_micros Most one request may cost, or null for no limit of its own.
	 */
	public function __construct(
		public readonly array $models,
		public readonly ?int $max_cost_micros = null
	) {
	}
}
