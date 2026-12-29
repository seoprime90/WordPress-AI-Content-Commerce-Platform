<?php
/**
 * Input parameters for reserving budget for one gateway attempt.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\Price;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Carries everything BudgetLedger::reserve() needs for one attempt of an AI request.
 */
final class ReservationRequest {

	/**
	 * Default lifetime of an unsent reservation before recovery may release it.
	 */
	public const DEFAULT_TTL_SECONDS = 60;

	/**
	 * Creates a reservation request.
	 *
	 * @param string     $request_uuid            Stable UUID for the logical AI request (<= 36 chars).
	 * @param int        $attempt_no              1-based attempt number (rate count rises only on attempt 1).
	 * @param string     $module                  Owning module id (<= 64 chars).
	 * @param AiRequest  $ai_request              The AI request being run.
	 * @param ModelInfo  $model                   Resolved model for this attempt.
	 * @param bool       $costed                  Whether the adapter incurs real cost (ProviderAdapter::incursCost()).
	 * @param Price|null $price                   Resolved price in force for this model, or null if unknown.
	 * @param int|null   $max_request_cost_micros Optional per-request ceiling from policy, in micro-dollars.
	 * @param int        $ttl_seconds             Seconds before an unsent reservation expires.
	 * @throws InvalidArgumentException When any value violates schema bounds.
	 */
	public function __construct(
		public readonly string $request_uuid,
		public readonly int $attempt_no,
		public readonly string $module,
		public readonly AiRequest $ai_request,
		public readonly ModelInfo $model,
		public readonly bool $costed,
		public readonly ?Price $price = null,
		public readonly ?int $max_request_cost_micros = null,
		public readonly int $ttl_seconds = self::DEFAULT_TTL_SECONDS,
	) {
		if ( '' === $request_uuid || strlen( $request_uuid ) > 36 ) {
			throw new InvalidArgumentException( 'Request UUID must be between 1 and 36 bytes.' );
		}

		if ( $attempt_no < 1 ) {
			throw new InvalidArgumentException( 'Attempt number must be at least 1.' );
		}

		if ( '' === $module || self::text_length( $module ) > 64 ) {
			throw new InvalidArgumentException( 'Module id must be between 1 and 64 characters.' );
		}

		if ( self::text_length( $ai_request->taskId ) > 128 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			throw new InvalidArgumentException( 'Task id exceeds 128 characters.' );
		}

		if ( self::text_length( $model->adapter ) > 64 || self::text_length( $model->provider ) > 64 || self::text_length( $model->model ) > 191 ) {
			throw new InvalidArgumentException( 'Model identifiers exceed ledger column limits.' );
		}

		if ( null !== $ai_request->idempotencyKey && self::text_length( $ai_request->idempotencyKey ) > 191 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			throw new InvalidArgumentException( 'Idempotency key exceeds 191 characters.' );
		}

		if ( null !== $max_request_cost_micros && $max_request_cost_micros < 0 ) {
			throw new InvalidArgumentException( 'Maximum request cost cannot be negative.' );
		}

		if ( $ttl_seconds < 1 ) {
			throw new InvalidArgumentException( 'Reservation TTL must be at least 1 second.' );
		}
	}

	/**
	 * Effective price snapshot (explicit price takes precedence over ModelInfo::$price).
	 *
	 * @return Price|null
	 */
	public function effective_price(): ?Price {
		return $this->price ?? $this->model->price;
	}

	/**
	 * Character count for varchar column validation (WordPress disables strict SQL mode).
	 *
	 * @param string $value Text to measure.
	 * @return int
	 */
	private static function text_length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
	}
}
