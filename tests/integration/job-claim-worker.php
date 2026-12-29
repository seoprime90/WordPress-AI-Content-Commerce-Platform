<?php
/**
 * Separate PHP worker process with its own database connection for job claim race tests (AIW-502).
 *
 * Usage: php job-claim-worker.php claim|stale <start_time> <uuid>
 *
 * @package Aiw
 */

use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobHandler;
use Aiw\Contracts\Jobs\JobOutcome;
use Aiw\Core\Jobs\ActionSchedulerDriver;
use Aiw\Core\Jobs\DatabaseJobQueue;
use Aiw\Core\Jobs\JobQueueConfig;
use Aiw\Core\Jobs\WpCronDriver;
use Aiw\Core\Jobs\WpJobStore;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;

$_SERVER['HTTP_HOST'] = 'example.test';

require __DIR__ . '/wp-tests-config.php';
require ABSPATH . 'wp-settings.php';
require dirname( __DIR__, 2 ) . '/plugin/src/Autoloader.php';
Aiw\Autoloader::register( dirname( __DIR__, 2 ) . '/plugin/src/' );

list( , $aiw_mode, $aiw_start, $aiw_uuid ) = $argv;

$aiw_redactor = new SecretRedactor();
$aiw_logger   = new ErrorLogLogger( $aiw_redactor, false );
$aiw_ready    = static fn (): bool => true;
$aiw_queue    = new DatabaseJobQueue(
	new WpJobStore(),
	new ActionSchedulerDriver( $aiw_ready ),
	new WpCronDriver(),
	$aiw_logger,
	$aiw_redactor,
	$aiw_ready,
	new JobQueueConfig( max_attempts: 3, lease_seconds: 60 )
);

$aiw_ran = false;
$aiw_queue->register(
	'race.job',
	new class( $aiw_ran ) implements JobHandler {
		/**
		 * Reference flag set when handler executes.
		 *
		 * @var bool
		 */
		private bool $ran;

		/**
		 * Constructor.
		 *
		 * @param bool $ran Reference flag.
		 */
		public function __construct( bool &$ran ) {
			$this->ran = &$ran;
		}

		/**
		 * Runs the job.
		 *
		 * @param JobContext $job Job context.
		 * @return JobOutcome
		 */
		public function handle( JobContext $job ): JobOutcome {
			if ( '' !== $job->uuid ) {
				$this->ran = true;
			}
			usleep( 50000 );
			return JobOutcome::done();
		}
	}
);

// Synchronize all worker processes to collide on the same row.
while ( microtime( true ) < (float) $aiw_start ) {
	usleep( 1000 );
}

try {
	if ( 'stale' === $aiw_mode ) {
		$aiw_summary = $aiw_queue->sweep();
		$aiw_claimed = $aiw_queue->run_job( $aiw_uuid );
		echo 'requeued:' . (int) $aiw_summary['requeued_stale'] . '|claimed:' . ( $aiw_claimed && $aiw_ran ? '1' : '0' );
		exit( 0 );
	}

	if ( 'claim' === $aiw_mode ) {
		$aiw_claimed = $aiw_queue->run_job( $aiw_uuid );
		echo $aiw_claimed && $aiw_ran ? 'claimed' : 'skipped';
		exit( 0 );
	}

	echo 'unknown_mode';
	exit( 2 );
} catch ( Throwable $aiw_thrown ) {
	echo 'exception:' . esc_html( get_class( $aiw_thrown ) . ':' . $aiw_thrown->getMessage() );
	exit( 1 );
}
