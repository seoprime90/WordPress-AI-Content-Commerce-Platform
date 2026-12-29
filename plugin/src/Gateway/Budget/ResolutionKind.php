<?php
/**
 * Approved ways an administrator may resolve a blocking AI attempt.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

defined( 'ABSPATH' ) || exit;

/**
 * Resolution kind for SpendingLockResolver::resolve().
 */
enum ResolutionKind: string {

	/**
	 * Reconciled against the provider's billing record.
	 */
	case Reconciled = 'reconciled';

	/**
	 * Accepted recorded or provisional cost without provider proof.
	 */
	case Override = 'override';
}
