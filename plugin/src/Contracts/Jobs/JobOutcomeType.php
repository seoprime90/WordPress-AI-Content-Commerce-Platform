<?php
/**
 * What a handler asks the queue to do.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * What a handler asks the queue to do.
 */
enum JobOutcomeType: string {

	/**
	 * Finished.
	 */
	case Done = 'done';

	/**
	 * Run again from a cursor.
	 */
	case Continue = 'continue';

	/**
	 * Failed for now; uses up an attempt.
	 */
	case Retry = 'retry';

	/**
	 * Could not start; uses no attempt.
	 */
	case Defer = 'defer';

	/**
	 * Give up.
	 */
	case Fail = 'fail';
}
