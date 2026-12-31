<?php
/**
 * Runs migrations.
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

use Aiw\Contracts\Database\Migration;
use Aiw\Contracts\Database\SchemaBuilder;
use Aiw\Contracts\Database\SchemaState;
use Aiw\Contracts\Database\SchemaStatus;
use Aiw\Contracts\Logging\Logger;
use Closure;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Brings each component's tables to the version its code expects (ADR-024). One component's failure
 * does not stop another. Nothing is rolled back; a partly applied step runs again later.
 */
final class MigrationRunner implements SchemaStatus {

	// Components that are not modules.
	public const PLATFORM = array( 'core', 'gateway' );

	// Seconds before a failed step is tried again, by number of attempts so far.
	private const RETRY_AFTER = array( 300, 3600, 86400 );

	/**
	 * Steps by component, in version order. Null marks an unusable list.
	 *
	 * @var array<string, Migration[]|null>
	 */
	private $components = array();

	/**
	 * Returns the current time.
	 *
	 * @var Closure
	 */
	private $clock;

	/**
	 * Creates a runner.
	 *
	 * @param SchemaStateStore $store          Versions and lock.
	 * @param SchemaBuilder    $schema         Given to migrations.
	 * @param Logger           $logger         Where failures are reported.
	 * @param string           $plugin_version A new one retries failed steps at once.
	 * @param Closure|null     $clock          Returns the current time; time() when null.
	 */
	public function __construct(
		private readonly SchemaStateStore $store,
		private readonly SchemaBuilder $schema,
		private readonly Logger $logger,
		private readonly string $plugin_version,
		?Closure $clock = null
	) {
		$this->clock = $clock ?? static function (): int {
			return time();
		};
	}

	/**
	 * Registers a component's steps. They must be numbered 1, 2, 3 and so on and name the component.
	 *
	 * @param string  $component "core", "gateway" or a module id.
	 * @param Closure $steps     Returns the component's Migration objects.
	 * @return void
	 */
	public function add( string $component, Closure $steps ): void {
		try {
			$ordered = array();

			foreach ( (array) $steps() as $step ) {
				if ( ! $step instanceof Migration || $step->component() !== $component || isset( $ordered[ $step->version() ] ) ) {
					$ordered = null;
					break;
				}

				$ordered[ $step->version() ] = $step;
			}

			if ( null !== $ordered ) {
				ksort( $ordered );

				if ( $ordered && array_keys( $ordered ) !== range( 1, count( $ordered ) ) ) {
					$ordered = null;
				}
			}
		} catch ( Throwable $error ) {
			$ordered = null;
		}

		if ( null === $ordered ) {
			$this->logger->log( 'error', 'database', 'The migration list is not usable.', array( 'component' => $component ) );
			$this->components[ $component ] = null;
			return;
		}

		$this->components[ $component ] = array_values( $ordered );
	}

	/**
	 * State of one component.
	 *
	 * @param string $component Component.
	 * @return SchemaState
	 */
	public function state( string $component ): SchemaState {
		if ( ! array_key_exists( $component, $this->components ) ) {
			return SchemaState::Unknown;
		}

		$steps = $this->components[ $component ];

		if ( null === $steps ) {
			return SchemaState::Failed;
		}

		if ( ! $steps && in_array( $component, self::PLATFORM, true ) ) {
			return SchemaState::Unknown;
		}

		$value = $this->store->cached();
		$data  = null === $value ? SchemaDocument::fresh() : SchemaDocument::decode( $value );

		if ( null === $data ) {
			return SchemaState::Failed;
		}

		$stored = $data['versions'][ $component ] ?? 0;

		if ( ! is_int( $stored ) || $stored < 0 ) {
			return SchemaState::Failed;
		}

		if ( $stored >= count( $steps ) ) {
			return count( $steps ) === $stored ? SchemaState::Ready : SchemaState::Newer;
		}

		$failure = $this->failure_of_step( $data['failures'][ $component ] ?? null, $stored + 1 );

		return null === $failure ? SchemaState::Pending : SchemaState::Failed;
	}

	/**
	 * Every component that has steps registered.
	 *
	 * @return string[]
	 */
	public function components(): array {
		return array_keys( $this->components );
	}

	/**
	 * Registered components that need the site owner's attention.
	 *
	 * @return array<string, SchemaState>
	 */
	public function problems(): array {
		$problems = array();

		foreach ( array_keys( $this->components ) as $component ) {
			$state = $this->state( $component );

			if ( SchemaState::Failed === $state || SchemaState::Newer === $state ) {
				$problems[ $component ] = $state;
			}
		}

		return $problems;
	}

	/**
	 * Applies a component's pending steps. Writes nothing when there are none. Never throws.
	 *
	 * @param string $component Component.
	 * @return void
	 */
	public function run( string $component ): void {
		try {
			$state = $this->state( $component );

			if ( SchemaState::Newer === $state ) {
				$this->logger->log( 'warning', 'database', 'The database is newer than this code.', array( 'component' => $component ) );
				return;
			}

			if ( SchemaState::Pending !== $state && SchemaState::Failed !== $state ) {
				return;
			}

			$steps = $this->components[ $component ];

			if ( null === $steps || ! $this->retry_is_due( $component ) ) {
				return;
			}

			$lease = SchemaLease::acquire( $this->store, $this->clock, bin2hex( random_bytes( 16 ) ) );

			if ( null === $lease ) {
				$this->report_no_lease( $component );
				return;
			}

			try {
				$this->apply( $lease, $component, $steps );
			} finally {
				$lease->release();
			}
		} catch ( Throwable $error ) {
			$this->logger->log( 'error', 'database', 'Migrations could not run.', self::details( $component, $error ) );
		}
	}

	/**
	 * Applies all of a component's steps now, ignoring a recorded failure and its wait.
	 *
	 * For repairing rows that only a step creates. Steps are additive and safe to repeat.
	 *
	 * @param string $component Component.
	 * @return void
	 */
	public function rerun( string $component ): void {
		$steps = $this->components[ $component ] ?? null;

		if ( ! $steps ) {
			return;
		}

		$lease = SchemaLease::acquire( $this->store, $this->clock, bin2hex( random_bytes( 16 ) ) );

		if ( null === $lease ) {
			return;
		}

		try {
			$stored = $lease->version( $component );

			// Read under the lease: a newer version's tables are not ours to touch.
			if ( ! is_int( $stored ) || $stored > count( $steps ) ) {
				return;
			}

			foreach ( $steps as $step ) {
				$step->up( $this->schema );

				if ( ! $step->verify( $this->schema ) ) {
					$this->logger->log( 'error', 'database', 'A schema repair did not verify.', array( 'component' => $component ) );
					return;
				}
			}

			// The stored version never goes down, so other requests do not see the component as pending.
			$lease->commit( $component, count( $steps ) );
		} catch ( Throwable $error ) {
			$this->logger->log( 'error', 'database', 'A schema repair failed.', self::details( $component, $error ) );
		} finally {
			$lease->release();
		}
	}

	/**
	 * Applies steps one at a time while this worker owns the row.
	 *
	 * @param SchemaLease $lease     Ownership.
	 * @param string      $component Component.
	 * @param Migration[] $steps     Its steps.
	 * @return void
	 */
	private function apply( SchemaLease $lease, string $component, array $steps ): void {
		$stored = $lease->version( $component );
		$latest = count( $steps );

		while ( is_int( $stored ) && $stored >= 0 && $stored < $latest ) {
			$version = $stored + 1;
			$failure = $this->failure_of_step( $lease->failure( $component ), $version );

			if ( null !== $failure && ! $this->is_due( $failure ) ) {
				return;
			}

			if ( ! $lease->renew() ) {
				$this->lost( $component, $version );
				return;
			}

			try {
				$steps[ $stored ]->up( $this->schema );
				$error = $steps[ $stored ]->verify( $this->schema ) ? null : new SchemaRefused( 'Verification failed.' );
			} catch ( Throwable $thrown ) {
				$error = $thrown;
			}

			if ( null !== $error ) {
				$record = array(
					'step'     => $version,
					'plugin'   => $this->plugin_version,
					'error'    => get_class( $error ),
					'time'     => (int) ( $this->clock )(),
					'attempts' => ( null === $failure ? 0 : (int) $failure['attempts'] ) + 1,
				);

				$this->logger->log( 'error', 'database', 'A migration step failed.', self::details( $component, $error ) + array( 'step' => $version ) );

				if ( ! $lease->fail( $component, $record ) ) {
					$this->lost( $component, $version );
				}
				return;
			}

			if ( ! $lease->commit( $component, $version ) ) {
				$this->lost( $component, $version );
				return;
			}

			$stored = $version;
		}
	}

	/**
	 * Whether the cached state allows another attempt, so that a broken step does not take the lock
	 * on every request.
	 *
	 * @param string $component Component.
	 * @return bool
	 */
	private function retry_is_due( string $component ): bool {
		$value = $this->store->cached();
		$data  = null === $value ? SchemaDocument::fresh() : SchemaDocument::decode( $value );

		if ( null === $data ) {
			$this->logger->log( 'error', 'database', 'The stored schema state is unreadable and needs repair.', array( 'component' => $component ) );
			return false;
		}

		$stored = $data['versions'][ $component ] ?? 0;

		if ( ! is_int( $stored ) || $stored < 0 ) {
			$this->logger->log( 'error', 'database', 'The stored version is unusable and needs repair.', array( 'component' => $component ) );
			return false;
		}

		$failure = $this->failure_of_step( $data['failures'][ $component ] ?? null, $stored + 1 );

		return null === $failure || $this->is_due( $failure );
	}

	/**
	 * A failure record, if it is about this step and this plugin version.
	 *
	 * @param mixed $failure Record.
	 * @param int   $step    Step.
	 * @return array{time: int, attempts: int}|null
	 */
	private function failure_of_step( mixed $failure, int $step ): ?array {
		if ( ! is_array( $failure ) || ( $failure['step'] ?? null ) !== $step || ( $failure['plugin'] ?? null ) !== $this->plugin_version ) {
			return null;
		}

		return array(
			'time'     => (int) ( $failure['time'] ?? 0 ),
			'attempts' => max( 1, (int) ( $failure['attempts'] ?? 1 ) ),
		);
	}

	/**
	 * Whether enough time has passed.
	 *
	 * @param array{time: int, attempts: int} $failure Record.
	 * @return bool
	 */
	private function is_due( array $failure ): bool {
		$wait = self::RETRY_AFTER[ min( $failure['attempts'], count( self::RETRY_AFTER ) ) - 1 ];

		return (int) ( $this->clock )() >= $failure['time'] + $wait;
	}

	/**
	 * Says why nothing ran, when it is not simply another worker.
	 *
	 * @param string $component Component.
	 * @return void
	 */
	private function report_no_lease( string $component ): void {
		$value = $this->store->read();

		if ( null === $value || null === SchemaDocument::decode( $value ) ) {
			$this->logger->log( 'error', 'database', 'The schema state row cannot be created or read.', array( 'component' => $component ) );
			return;
		}

		$this->logger->log( 'info', 'database', 'Another request is running migrations.', array( 'component' => $component ) );
	}

	/**
	 * Reports that nothing could be recorded.
	 *
	 * @param string $component Component.
	 * @param int    $version   Step.
	 * @return void
	 */
	private function lost( string $component, int $version ): void {
		$this->logger->log(
			'warning',
			'database',
			'The migration lock was lost or could not be written; nothing was recorded.',
			array(
				'component' => $component,
				'step'      => $version,
			)
		);
	}

	/**
	 * What to log about an error. Only the plugin's own messages are repeated.
	 *
	 * @param string    $component Component.
	 * @param Throwable $error     What was thrown.
	 * @return array<string, string>
	 */
	private static function details( string $component, Throwable $error ): array {
		$details = array(
			'component' => $component,
			'error'     => get_class( $error ),
		);

		if ( $error instanceof SchemaRefused ) {
			$details['reason'] = $error->getMessage();
		}

		return $details;
	}
}
