<?php
/**
 * Stands for a dead process. Never shipped.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\Ai;

use Error;

/**
 * An Error, so that code catching Exception does not treat a crash as a provider failure.
 */
final class SimulatedCrash extends Error {
}
