<?php
/**
 * Why the gateway refused or failed a request.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Why the gateway refused or failed a request.
 */
enum GatewayErrorCode: string {

	/**
	 * The user may not use AI.
	 */
	case Forbidden = 'aiw_forbidden';

	/**
	 * No model policy applies.
	 */
	case NoPolicy = 'aiw_no_policy';

	/**
	 * No usable model.
	 */
	case NoModel = 'aiw_no_model';

	/**
	 * The warning is not acknowledged.
	 */
	case DisclosureRequired = 'aiw_disclosure_required';

	/**
	 * No monthly budget is set.
	 */
	case BudgetRequired = 'aiw_budget_required';

	/**
	 * The budget is used up.
	 */
	case Budget = 'aiw_budget';

	/**
	 * Our rate limit.
	 */
	case Rate = 'aiw_rate';

	/**
	 * Another real request is running.
	 */
	case Busy = 'aiw_busy';

	/**
	 * An unresolved cost blocks requests.
	 */
	case SpendingLock = 'aiw_spending_lock';

	/**
	 * This request was already made.
	 */
	case Duplicate = 'aiw_duplicate';

	/**
	 * Every provider attempt failed.
	 */
	case Provider = 'aiw_provider';
}
