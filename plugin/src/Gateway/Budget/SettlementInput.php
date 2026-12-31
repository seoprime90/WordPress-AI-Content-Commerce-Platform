<?php
/**
 * Input describing the provider outcome to settle a sent attempt.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\ErrorClass;
use Aiw\Contracts\Ai\TokenUsage;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Carries outcome, usage, billing flag, error class, flags and latency into BudgetLedger::settle().
 */
final class SettlementInput {

	/**
	 * Outcome for a completed provider call.
	 */
	public const OUTCOME_SUCCEEDED = 'succeeded';

	/**
	 * Outcome for a failed provider call.
	 */
	public const OUTCOME_FAILED = 'failed';

	/**
	 * Creates a settlement input.
	 *
	 * @param string          $outcome             'succeeded' or 'failed'.
	 * @param TokenUsage|null $usage               Reported token usage, or null when unknown.
	 * @param bool            $may_have_been_billed False only when the provider certainly did not bill.
	 * @param ErrorClass|null $error_class         Error class when failed, or null on success.
	 * @param string[]        $flags               Optional short flag tokens.
	 * @param int|null        $latency_ms          Call duration in milliseconds, or null.
	 * @param string|null     $reported_model      Model the provider named, when it is not the requested one.
	 * @throws InvalidArgumentException When arguments are inconsistent or out of range.
	 */
	public function __construct(
		public readonly string $outcome,
		public readonly ?TokenUsage $usage = null,
		public readonly bool $may_have_been_billed = true,
		public readonly ?ErrorClass $error_class = null,
		public readonly array $flags = array(),
		public readonly ?int $latency_ms = null,
		public readonly ?string $reported_model = null,
	) {
		if ( self::OUTCOME_SUCCEEDED !== $outcome && self::OUTCOME_FAILED !== $outcome ) {
			throw new InvalidArgumentException( 'Settlement outcome must be succeeded or failed.' );
		}

		if ( null !== $latency_ms && $latency_ms < 0 ) {
			throw new InvalidArgumentException( 'Latency cannot be negative.' );
		}
	}

	/**
	 * Convenience constructor for a successful provider call.
	 *
	 * @param TokenUsage|null $usage      Reported usage, or null when unknown.
	 * @param int|null        $latency_ms Latency in milliseconds.
	 * @param string[]        $flags      Additional flags.
	 * @param string|null     $reported_model Other model the provider named.
	 * @return self
	 */
	public static function succeeded( ?TokenUsage $usage, ?int $latency_ms = null, array $flags = array(), ?string $reported_model = null ): self {
		return new self(
			self::OUTCOME_SUCCEEDED,
			$usage,
			true,
			null,
			$flags,
			$latency_ms,
			$reported_model
		);
	}

	/**
	 * Convenience constructor for a failed provider call.
	 *
	 * @param ErrorClass      $error_class         Classified provider error.
	 * @param bool            $may_have_been_billed False only when certainly not billed.
	 * @param int|null        $latency_ms          Latency in milliseconds.
	 * @param string[]        $flags               Additional flags.
	 * @param TokenUsage|null $usage         Tokens the failed reply reported, or null.
	 * @return self
	 */
	public static function failed(
		ErrorClass $error_class,
		bool $may_have_been_billed,
		?int $latency_ms = null,
		array $flags = array(),
		?TokenUsage $usage = null,
	): self {
		return new self(
			self::OUTCOME_FAILED,
			$usage,
			$may_have_been_billed,
			$error_class,
			$flags,
			$latency_ms
		);
	}
}
