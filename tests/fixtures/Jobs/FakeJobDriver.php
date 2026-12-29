<?php
/**
 * In-memory JobDriver fixture.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\Jobs;

use Aiw\Core\Jobs\JobDriver;

/**
 * Records driver calls and simulates scheduling failures for deterministic unit tests.
 */
final class FakeJobDriver implements JobDriver {

	/**
	 * Recorded call names.
	 *
	 * @var string[]
	 */
	public array $calls = array();

	/**
	 * Scheduled jobs mapped to delay seconds.
	 *
	 * @var array<string, int>
	 */
	public array $scheduled_jobs = array();

	/**
	 * Scheduled recurring jobs mapped to interval seconds.
	 *
	 * @var array<string, int>
	 */
	public array $recurring = array();

	/**
	 * Scheduled sweep interval.
	 *
	 * @var int|null
	 */
	public ?int $sweep_interval = null;

	/**
	 * When true, the next schedule_job() call fails and resets this flag.
	 *
	 * @var bool
	 */
	public bool $fail_next_schedule = false;

	/**
	 * Constructor.
	 *
	 * @param string $driver_name Driver identifier.
	 */
	public function __construct( private readonly string $driver_name ) {
	}

	/**
	 * Driver name.
	 *
	 * @return string
	 */
	public function name(): string {
		return $this->driver_name;
	}

	/**
	 * Schedules a job.
	 *
	 * @param string $uuid          Uuid.
	 * @param int    $delay_seconds Delay.
	 * @param int    $now           Now.
	 * @return bool
	 */
	public function schedule_job( string $uuid, int $delay_seconds, int $now ): bool {
		$this->calls[] = 'schedule_job:' . $uuid;

		if ( $this->fail_next_schedule ) {
			$this->fail_next_schedule = false;
			return false;
		}

		$this->scheduled_jobs[ $uuid ] = $delay_seconds;
		return true;
	}

	/**
	 * Whether scheduled.
	 *
	 * @param string $uuid Uuid.
	 * @return bool
	 */
	public function has_scheduled_job( string $uuid ): bool {
		$this->calls[] = 'has_scheduled_job:' . $uuid;
		return array_key_exists( $uuid, $this->scheduled_jobs );
	}

	/**
	 * Unschedules a job.
	 *
	 * @param string $uuid Uuid.
	 * @return void
	 */
	public function unschedule_job( string $uuid ): void {
		$this->calls[] = 'unschedule_job:' . $uuid;
		unset( $this->scheduled_jobs[ $uuid ] );
	}

	/**
	 * Schedules recurring job.
	 *
	 * @param string $type             Type.
	 * @param int    $interval_seconds Interval.
	 * @param int    $now              Now.
	 * @return bool
	 */
	public function schedule_recurring( string $type, int $interval_seconds, int $now ): bool {
		$this->calls[]            = 'schedule_recurring:' . $type;
		$this->recurring[ $type ] = $interval_seconds;
		return true;
	}

	/**
	 * Schedules sweep.
	 *
	 * @param int $interval_seconds Interval.
	 * @param int $now              Now.
	 * @return bool
	 */
	public function schedule_sweep( int $interval_seconds, int $now ): bool {
		$this->calls[]        = 'schedule_sweep';
		$this->sweep_interval = $interval_seconds;
		return true;
	}
}
