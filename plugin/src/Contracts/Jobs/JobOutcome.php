<?php
/**
 * Result of one handler run.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Jobs;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * Result of one handler run.
 */
final class JobOutcome {

	/**
	 * Use the named constructors.
	 *
	 * @param JobOutcomeType       $type         Requested action.
	 * @param int                  $delaySeconds Wait before the next run.
	 * @param array<string, mixed> $cursor       Where to continue.
	 * @param string               $reason       Why it failed, without secrets.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	private function __construct(
		public readonly JobOutcomeType $type,
		public readonly int $delaySeconds = 0, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly array $cursor = array(),
		public readonly string $reason = '',
	) {
		if ( $delaySeconds < 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'A delay cannot be negative.' );
		}
	}

	/**
	 * The job is finished.
	 *
	 * @return self The outcome.
	 */
	public static function done(): self {
		return new self( JobOutcomeType::Done );
	}

	/**
	 * Run again from a cursor.
	 *
	 * @param array<string, mixed> $cursor Position reached.
	 * @return self The outcome.
	 */
	public static function continueFrom( array $cursor ): self { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new self( JobOutcomeType::Continue, 0, $cursor );
	}

	/**
	 * Try again later.
	 *
	 * @param int $seconds Delay.
	 * @return self The outcome.
	 */
	public static function retryAfter( int $seconds ): self { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new self( JobOutcomeType::Retry, $seconds );
	}

	/**
	 * Wait without using up an attempt.
	 *
	 * @param int $seconds Delay.
	 * @return self The outcome.
	 */
	public static function deferFor( int $seconds ): self { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return new self( JobOutcomeType::Defer, $seconds );
	}

	/**
	 * Give up.
	 *
	 * @param string $reason Why, without secrets.
	 * @return self The outcome.
	 */
	public static function fail( string $reason ): self {
		return new self( JobOutcomeType::Fail, 0, array(), $reason );
	}
}
