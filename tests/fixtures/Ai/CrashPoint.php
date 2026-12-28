<?php
/**
 * Where a test can stop a request. Never shipped.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\Ai;

/**
 * The points of the pipeline at which a process can die.
 */
enum CrashPoint {
	// The adapter is not called between reserving and sending: the gateway test triggers this one.
	case AfterReserve;
	case AfterSent;
	case AfterReturn;
}
