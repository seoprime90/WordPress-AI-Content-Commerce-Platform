<?php
/**
 * The one way a request reaches a model.
 *
 * @package Aiw
 */

namespace Aiw\Gateway;

use Aiw\Contracts\Ai\AdapterRegistry;
use Aiw\Contracts\Ai\AiGateway;
use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\AiResult;
use Aiw\Contracts\Ai\CostEstimate;
use Aiw\Contracts\Ai\ErrorClass;
use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\OutputKind;
use Aiw\Contracts\Ai\ProviderAdapter;
use Aiw\Contracts\Ai\ProviderError;
use Aiw\Contracts\Ai\TaskDefinition;
use Aiw\Contracts\Ai\TaskRegistry;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Permissions\Permissions;
use Aiw\Gateway\Budget\BudgetLedger;
use Aiw\Gateway\Budget\CostCalculator;
use Aiw\Gateway\Budget\PeriodClock;
use Aiw\Gateway\Budget\ReservationRequest;
use Aiw\Gateway\Budget\SettlementInput;
use Aiw\Gateway\Policy\ModelResolver;
use Closure;
use Exception;
use InvalidArgumentException;
use OutOfBoundsException;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Permission, task, policy, warning, then for each model: reserve, send, settle, record.
 *
 * The primary and each fallback are tried once; nothing waits. A process that dies part way leaves
 * its ledger row as it is, and an Error is not caught, so a sent attempt keeps the execution lock.
 */
final class Pipeline implements AiGateway {

	/**
	 * Seconds for one request, model lookup and fallbacks included. Below a 30-second host limit.
	 */
	private const BUDGET_SECONDS = 22;

	/**
	 * Seconds kept back to record the outcome.
	 */
	private const SETTLE_SECONDS = 2;

	/**
	 * A call is not started with less than this.
	 */
	private const MIN_CALL_SECONDS = 5;

	/**
	 * Suggested wait after a failure that may pass.
	 */
	private const RETRY_SECONDS = 60;

	/**
	 * Creates the gateway.
	 *
	 * @param TaskRegistry    $tasks         Declared tasks.
	 * @param AdapterRegistry $adapters      Adapters.
	 * @param Permissions     $permissions   Permission checks.
	 * @param BudgetLedger    $ledger        Ledger.
	 * @param CostCalculator  $calculator    Estimates.
	 * @param PeriodClock     $clock         Clock the ledger uses.
	 * @param Disclosure      $disclosure    Warning.
	 * @param Logger          $logger        Diagnostics.
	 * @param Closure|null    $after_reserve Only for tests: runs between reserving and sending, to interrupt there.
	 * @param Closure|null    $monotonic     Clock in seconds for the time budget; tests only.
	 */
	public function __construct(
		private readonly TaskRegistry $tasks,
		private readonly AdapterRegistry $adapters,
		private readonly Permissions $permissions,
		private readonly BudgetLedger $ledger,
		private readonly CostCalculator $calculator,
		private readonly PeriodClock $clock,
		private readonly Disclosure $disclosure,
		private readonly Logger $logger,
		private readonly ?Closure $after_reserve = null,
		private readonly ?Closure $monotonic = null
	) {
	}

	/**
	 * Runs one request.
	 *
	 * @param AiRequest $request Request.
	 * @return AiResult
	 * @throws GatewayError When refused, or when no model could answer.
	 */
	public function run( AiRequest $request ): AiResult {
		$deadline  = $this->seconds() + self::BUDGET_SECONDS;
		$task      = $this->task_for( $request );
		$selection = ModelResolver::from_options( $this->adapters )->resolve( $task );

		// Before any reservation, for every model that might be used.
		foreach ( $selection->models as $model ) {
			$warning = $this->adapter( $model )->warning( $model->provider );

			if ( null !== $warning && ! $this->disclosure->acknowledged( $request->userId, $model->adapter, $model->provider, $warning->revision ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				throw new GatewayError( GatewayErrorCode::DisclosureRequired, $warning->text ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The adapter's own warning text.
			}
		}

		$uuid    = wp_generate_uuid4();
		$failure = ErrorClass::Unknown; // A selection always has a model, so this is overwritten.

		foreach ( $selection->models as $index => $model ) {
			$timeout = (int) floor( $deadline - $this->seconds() ) - self::SETTLE_SECONDS;

			if ( $timeout < self::MIN_CALL_SECONDS ) {
				// With a fallback left, the last failure stands; with none tried yet, this is one.
				$failure = 0 === $index ? ErrorClass::Timeout : $failure;
				break;
			}

			$outcome = $this->attempt( $task, $request, $model, $uuid, $index + 1, $selection->max_cost_micros, $timeout );

			if ( $outcome instanceof AiResult ) {
				return $outcome;
			}

			$failure = $outcome;

			if ( ! $this->may_fall_back( $failure ) ) {
				break;
			}
		}

		$retry = in_array( $failure, array( ErrorClass::RateLimited, ErrorClass::Network, ErrorClass::ProviderDown, ErrorClass::Timeout ), true );

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message and an enum value.
		throw new GatewayError( GatewayErrorCode::Provider, 'The provider could not complete the request (' . $failure->value . ').', $retry ? self::RETRY_SECONDS : null );
	}

	/**
	 * Worst-case cost on the primary model; null when its price is unknown.
	 *
	 * @param AiRequest $request Request.
	 * @return CostEstimate
	 * @throws GatewayError When refused.
	 */
	public function estimate( AiRequest $request ): CostEstimate {
		$selection = ModelResolver::from_options( $this->adapters )->resolve( $this->task_for( $request ) );

		return $this->calculator->estimate( $request, $selection->models[0]->price );
	}

	/**
	 * Whether a model is set up for the task. Never a paid check.
	 *
	 * @param string $taskId Task.
	 * @return bool
	 */
	public function isAvailable( string $taskId ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		try {
			ModelResolver::from_options( $this->adapters )->resolve( $this->tasks->get( $taskId ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		} catch ( GatewayError | OutOfBoundsException ) {
			return false;
		}

		return true;
	}

	/**
	 * Checks who asks and for what.
	 *
	 * @param AiRequest $request Request.
	 * @return TaskDefinition
	 * @throws GatewayError             When not allowed, or the task is unknown.
	 * @throws InvalidArgumentException When the output kind is not the task's (also out of run()).
	 */
	private function task_for( AiRequest $request ): TaskDefinition {
		// User 0 is refused too: no maintenance job that may act without a user exists yet.
		if ( ! $this->permissions->allows( $request->userId, 'aiw_use_ai' ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			throw new GatewayError( GatewayErrorCode::Forbidden, 'You may not use AI features.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A code and a fixed message.
		}

		try {
			$task = $this->tasks->get( $request->taskId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		} catch ( OutOfBoundsException ) {
			throw new GatewayError( GatewayErrorCode::NoPolicy, 'No such AI task.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A code and a fixed message.
		}

		if ( $task->outputKind !== $request->outputKind ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			throw new InvalidArgumentException( 'The output kind does not match the task.' );
		}

		return $task;
	}

	/**
	 * Seconds on a clock that only moves forward.
	 *
	 * @return float
	 */
	private function seconds(): float {
		return null === $this->monotonic ? hrtime( true ) / 1000000000 : ( $this->monotonic )();
	}

	/**
	 * The adapter of a resolved model.
	 *
	 * @param ModelInfo $model Model.
	 * @return ProviderAdapter
	 */
	private function adapter( ModelInfo $model ): ProviderAdapter {
		$adapter = $this->adapters->get( $model->adapter );
		assert( null !== $adapter ); // The resolver only returns models of registered adapters.

		return $adapter;
	}

	/**
	 * One reservation, one call, one settlement.
	 *
	 * @param TaskDefinition $task     Task.
	 * @param AiRequest      $request  Request.
	 * @param ModelInfo      $model    Exactly this model.
	 * @param string         $uuid     Request id.
	 * @param int            $number   Attempt number.
	 * @param int|null       $max_cost Per-request maximum.
	 * @param int            $timeout  Seconds for the call.
	 * @return AiResult|ErrorClass The answer, or why there is none.
	 * @throws GatewayError When the ledger refuses; nothing was sent.
	 * @throws Throwable    A PHP Error from the adapter.
	 */
	private function attempt( TaskDefinition $task, AiRequest $request, ModelInfo $model, string $uuid, int $number, ?int $max_cost, int $timeout ): AiResult|ErrorClass {
		$adapter     = $this->adapter( $model );
		$reservation = $this->ledger->reserve(
			new ReservationRequest( $uuid, $number, $task->module, $request, $model, $adapter->incursCost(), $model->price, $max_cost )
		);

		if ( null !== $this->after_reserve ) {
			( $this->after_reserve )();
		}

		$lease = $this->ledger->acquire_and_mark_sent( $reservation, $timeout );

		if ( $this->clock->now() > $lease->send_by_timestamp ) {
			$this->ledger->release_unsent_lease( $lease );

			throw new GatewayError( GatewayErrorCode::Busy, 'The request could not be sent in time.', BudgetLedger::BUSY_RETRY_AFTER_SECONDS ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A code and a fixed message.
		}

		$result  = null;
		$error   = null;
		$billed  = true;
		$usage   = null;
		$started = hrtime( true );

		try {
			$result = $adapter->execute( $model, $request, $timeout );
		} catch ( ProviderError $failure ) {
			$error  = $failure->errorClass; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$usage  = $failure->usage;
			$billed = $failure->mayHaveBeenBilled || in_array( $error, array( ErrorClass::RateLimited, ErrorClass::Timeout, ErrorClass::Unknown ), true ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		} catch ( Throwable $failure ) {
			// A PHP Error is left alone: the attempt stays sent and keeps the execution lock.
			if ( ! $failure instanceof Exception ) {
				throw $failure;
			}

			$error = ErrorClass::Unknown;
		}

		$latency = intdiv( hrtime( true ) - $started, 1000000 );

		// Untrusted provider text, noted only when it differs (V4). It never replaces the requested model.
		$reported = mb_substr( sanitize_text_field( (string) $result?->reportedModel ), 0, 191 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$reported = '' === $reported || $reported === $model->model ? null : $reported;

		// shortcut: only checks that JSON parses; validate against the schema when the first task depends on it.
		if ( null !== $result && OutputKind::Json === $request->outputKind && ! is_array( json_decode( $result->output, true ) ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$error = ErrorClass::BadOutput;
		}

		if ( null === $result ) {
			$input = SettlementInput::failed( $error ?? ErrorClass::Unknown, $billed, $latency, usage: $usage );
		} elseif ( null === $error ) {
			$input = SettlementInput::succeeded( $result->usage, $latency, reported_model: $reported );
		} else {
			// The provider answered, so the money follows its token counts.
			$input = new SettlementInput( SettlementInput::OUTCOME_SUCCEEDED, $result->usage, true, $error, array( $error->value ), $latency, $reported );
		}

		$settled = $this->ledger->settle( $lease, $input );

		$this->record(
			null === $error ? 'completed' : 'failed',
			array(
				'request_uuid' => $uuid,
				'attempt'      => $number,
				'task'         => $task->id,
				'user_id'      => $request->userId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				'adapter'      => $model->adapter,
				'provider'     => $model->provider,
				'model'        => $model->model,
				'error_class'  => $error?->value,
				'cost_micros'  => $settled->cost_micros,
				'cost_source'  => $settled->cost_source->value,
				'recorded'     => $settled->applied,
				'latency_ms'   => $latency,
			)
		);

		if ( null !== $error || null === $result ) {
			return $error ?? ErrorClass::Unknown;
		}

		$warnings = array_filter( array( $settled->warning, $settled->applied || $settled->settlement_failed ? null : __( 'The cost of this request was not recorded.', 'aiw-platform' ) ) );

		return new AiResult( $uuid, $result->output, $model->provider, $model->model, $result->usage, $settled->cost_micros, $settled->cost_source, $number, array_values( $warnings ) );
	}

	/**
	 * Whether another model may be tried (AI Control Center, errors table).
	 *
	 * @param ErrorClass $error Why the last one failed.
	 * @return bool
	 */
	private function may_fall_back( ErrorClass $error ): bool {
		return ! in_array( $error, array( ErrorClass::InvalidRequest, ErrorClass::ContentRefused, ErrorClass::OwnLimit, ErrorClass::Unknown ), true );
	}

	/**
	 * Tells listeners and the log. No prompt or output; a failure here changes nothing.
	 *
	 * @param string               $outcome "completed" or "failed".
	 * @param array<string, mixed> $data    Facts about the attempt.
	 * @return void
	 */
	private function record( string $outcome, array $data ): void {
		$this->logger->log( 'failed' === $outcome ? 'warning' : 'info', 'gateway', 'AI request ' . $outcome . '.', $data );

		try {
			do_action( 'aiw_ai_request_' . $outcome, $data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Prefixed above.
		} catch ( Throwable $error ) {
			$this->logger->log( 'warning', 'gateway', 'A listener of an AI request event failed.', array( 'error' => get_class( $error ) ) );
		}
	}
}
