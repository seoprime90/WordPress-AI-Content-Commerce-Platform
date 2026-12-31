<?php
/**
 * A scripted provider adapter. No network, no cost. Never shipped.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\Ai;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\ErrorClass;
use Aiw\Contracts\Ai\ModelInfo;
use Aiw\Contracts\Ai\ProviderAdapter;
use Aiw\Contracts\Ai\ProviderError;
use Aiw\Contracts\Ai\ProviderResult;
use Aiw\Contracts\Ai\ProviderWarning;
use Aiw\Contracts\Ai\TokenUsage;
use Closure;
use LogicException;

/**
 * Plays one scripted step per call, in the order they were added.
 */
final class FakeAdapter implements ProviderAdapter {

	/**
	 * Every call made, as model and request.
	 *
	 * @var array<int, array{ModelInfo, AiRequest}>
	 */
	public array $calls = array();

	/**
	 * The timeout given to each call.
	 *
	 * @var int[]
	 */
	public array $timeouts = array();

	/**
	 * Runs during each call, for a test that moves its clock.
	 *
	 * @var Closure|null
	 */
	public ?Closure $on_execute = null;

	/**
	 * Whether isConfigured() says yes.
	 *
	 * @var bool
	 */
	public bool $configured = true;

	/**
	 * Set to make the script stand for a paid provider.
	 *
	 * @var bool
	 */
	public bool $costed = false;

	/**
	 * Set to require a warning.
	 *
	 * @var string|null
	 */
	public ?ProviderWarning $warning = null;

	/**
	 * Steps still to play.
	 *
	 * @var Closure[]
	 */
	private array $script = array();

	/**
	 * Where to die, if anywhere.
	 *
	 * @var CrashPoint|null
	 */
	private ?CrashPoint $crash = null;

	/**
	 * How to die. A process test passes one that really ends the process.
	 *
	 * @var Closure|null
	 */
	private ?Closure $die = null;

	/**
	 * Scripts a reply.
	 *
	 * @param string          $output       Output; give broken text for an invalid JSON reply.
	 * @param TokenUsage|null $usage        Null for a reply without usage.
	 * @param int             $delay_millis Time the provider takes.
	 * @return self
	 */
	public function will_return( string $output, ?TokenUsage $usage = null, int $delay_millis = 0 ): self {
		$this->script[] = static function () use ( $output, $usage, $delay_millis ): ProviderResult {
			usleep( 1000 * $delay_millis );

			return new ProviderResult( $output, $usage, 'fake-model-reported', 'fake-request' );
		};

		return $this;
	}

	/**
	 * Scripts a reply that names a model.
	 *
	 * @param string|null $model Reported model.
	 * @return self
	 */
	public function will_report( ?string $model ): self {
		$this->script[] = static function () use ( $model ): ProviderResult {
			return new ProviderResult( 'hello', null, $model );
		};

		return $this;
	}

	/**
	 * Scripts a failure.
	 *
	 * @param ErrorClass $error_class Class.
	 * @param bool       $billed      Whether it may have been billed.
	 * @param int|null   $status      HTTP status.
	 * @return self
	 */
	public function will_fail( ErrorClass $error_class, bool $billed = false, ?int $status = null ): self {
		$this->script[] = static function () use ( $error_class, $billed, $status ): never {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A test value, never printed.
			throw new ProviderError( $error_class, $billed, 'Scripted failure: ' . $error_class->value, $status );
		};

		return $this;
	}

	/**
	 * Sets the point at which the request dies.
	 *
	 * @param CrashPoint   $point Point.
	 * @param Closure|null $end   What dying means; throws SimulatedCrash by default.
	 * @return self
	 */
	public function crash_at( CrashPoint $point, ?Closure $end = null ): self {
		$this->crash = $point;
		$this->die   = $end;

		return $this;
	}

	/**
	 * Dies if this is the scripted point.
	 *
	 * @param CrashPoint $point Point reached.
	 * @return void
	 * @throws SimulatedCrash At the scripted point.
	 */
	public function reached( CrashPoint $point ): void {
		if ( $point !== $this->crash ) {
			return;
		}

		$this->crash = null;

		if ( null !== $this->die ) {
			( $this->die )();
			return;
		}

		throw new SimulatedCrash( 'Scripted crash.' );
	}

	/**
	 * Adapter id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'fake';
	}

	/**
	 * As set.
	 *
	 * @return bool
	 */
	public function isConfigured(): bool {
		return $this->configured;
	}

	/**
	 * Never costs money; says it does when a test sets it.
	 *
	 * @return bool
	 */
	public function incursCost(): bool {
		return $this->costed;
	}

	/**
	 * Nothing to warn about unless a test sets it.
	 *
	 * @param string $provider Provider id.
	 * @return ProviderWarning|null
	 */
	public function warning( string $provider ): ?ProviderWarning {
		return $this->warning;
	}

	/**
	 * Two models, so that fallback can be tested.
	 *
	 * @return ModelInfo[]
	 */
	public function models(): array {
		return array(
			new ModelInfo( 'fake', 'fake', 'primary', array( 'text_generation' ) ),
			new ModelInfo( 'fake', 'fake', 'fallback', array( 'text_generation' ) ),
		);
	}

	/**
	 * Plays the next step.
	 *
	 * @param ModelInfo $model   Model.
	 * @param AiRequest $request Request.
	 * @param int       $timeout_seconds Seconds allowed.
	 * @return ProviderResult
	 * @throws LogicException When the script has run out, which is a mistake in the test.
	 */
	public function execute( ModelInfo $model, AiRequest $request, int $timeout_seconds ): ProviderResult {
		$this->calls[]    = array( $model, $request );
		$this->timeouts[] = $timeout_seconds;

		if ( null !== $this->on_execute ) {
			( $this->on_execute )();
		}

		$step = array_shift( $this->script );

		if ( null === $step ) {
			throw new LogicException( 'The fake adapter has no step left.' );
		}

		$this->reached( CrashPoint::AfterSent );

		try {
			return $step();
		} finally {
			// A provider that answered with an error has returned too.
			$this->reached( CrashPoint::AfterReturn );
		}
	}
}
