<?php
/**
 * Where a cost figure comes from.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Where a cost figure comes from.
 */
enum CostSource: string {

	/**
	 * Reported by the provider.
	 */
	case Reported = 'reported';

	/**
	 * Calculated by us.
	 */
	case Estimated = 'estimated';

	/**
	 * No price is known.
	 */
	case Unknown = 'unknown';
}
