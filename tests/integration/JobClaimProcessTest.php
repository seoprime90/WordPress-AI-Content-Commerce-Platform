<?php
/**
 * Real multi-process concurrency tests for job claim and stale-lease recovery (AIW-502).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Jobs\JobState;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Jobs\WpJobStore;

/**
 * Spawns parallel PHP processes with independent database connections to verify atomic job claims.
 */
final class JobClaimProcessTest extends RealTablesTestCase {

	/**
	 * Prepares clean real InnoDB aiw_jobs table before each test.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		$schema = new WpSchemaBuilder();
		( new CoreTables() )->up( $schema );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_jobs' ) );
	}

	/**
	 * Cleans rows after each test.
	 */
	public function tear_down() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_jobs' ) );

		parent::tear_down();
	}

	/**
	 * 12 parallel processes racing to claim the same queued job execute the handler strictly once.
	 */
	public function test_twelve_parallel_processes_claim_queued_job_strictly_once(): void {
		$store = new WpJobStore();
		$uuid  = wp_generate_uuid4();
		$store->insert( $uuid, 'race', 'race.job', array( 'item_id' => 1 ), null, 3, null, time() );

		$results = $this->run_workers( 12, 'claim', $uuid );
		$claimed = 0;
		$skipped = 0;

		foreach ( $results as $output ) {
			if ( 'claimed' === $output ) {
				++$claimed;
			} elseif ( 'skipped' === $output ) {
				++$skipped;
			} else {
				$this->fail( 'Unexpected worker output: ' . $output );
			}
		}

		$this->assertSame( 1, $claimed );
		$this->assertSame( 11, $skipped );

		$record = $store->find( $uuid );
		$this->assertNotNull( $record );
		$this->assertSame( JobState::Succeeded, $record->status );
		$this->assertSame( 1, $record->attempts );
		$this->assertSame( 100, $record->progress );
	}

	/**
	 * 12 parallel processes sweeping and claiming an expired running lease recover and run strictly once.
	 */
	public function test_twelve_parallel_processes_recover_stale_lease_strictly_once(): void {
		$store = new WpJobStore();
		$uuid  = wp_generate_uuid4();
		$past  = time() - 300;
		$store->insert( $uuid, 'race', 'race.job', array( 'item_id' => 2 ), null, 3, null, $past );

		// Simulate a crashed worker whose 60s lease already expired 240 seconds ago.
		$stale_claim = $store->claim( $uuid, 60, $past );
		$this->assertNotNull( $stale_claim );

		$results  = $this->run_workers( 12, 'stale', $uuid );
		$requeued = 0;
		$claimed  = 0;

		foreach ( $results as $output ) {
			if ( 1 !== preg_match( '/^requeued:(\d+)\|claimed:(\d+)$/', $output, $matches ) ) {
				$this->fail( 'Unexpected worker output: ' . $output );
			}

			$requeued += (int) $matches[1];
			$claimed  += (int) $matches[2];
		}

		$this->assertSame( 1, $requeued );
		$this->assertSame( 1, $claimed );

		$record = $store->find( $uuid );
		$this->assertNotNull( $record );
		$this->assertSame( JobState::Succeeded, $record->status );
		$this->assertSame( 2, $record->attempts );
		$this->assertSame( 100, $record->progress );
	}

	/**
	 * Spawns parallel PHP worker processes synchronized to start simultaneously.
	 *
	 * @param int    $count Number of processes.
	 * @param string $mode  'claim' or 'stale'.
	 * @param string $uuid  Job uuid.
	 * @return string[] Trimmed stdout from each worker.
	 */
	private function run_workers( int $count, string $mode, string $uuid ): array {
		$start = sprintf( '%.3f', microtime( true ) + 0.8 );
		$procs = array();
		$pipes = array();

		for ( $i = 0; $i < $count; ++$i ) {
			$cmd = array(
				PHP_BINARY,
				__DIR__ . '/job-claim-worker.php',
				$mode,
				$start,
				$uuid,
			);

			$spec = array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			);

			$proc = proc_open( $cmd, $spec, $proc_pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Parallel worker test.
			$this->assertIsResource( $proc );
			fclose( $proc_pipes[0] );

			$procs[] = $proc;
			$pipes[] = $proc_pipes;
		}

		$outputs = array();

		foreach ( $procs as $idx => $proc ) {
			$stdout = trim( (string) stream_get_contents( $pipes[ $idx ][1] ) );
			$stderr = trim( (string) stream_get_contents( $pipes[ $idx ][2] ) );
			fclose( $pipes[ $idx ][1] );
			fclose( $pipes[ $idx ][2] );
			$code = proc_close( $proc );

			$this->assertSame( 0, $code, 'Worker failed with stderr: ' . $stderr . ' stdout: ' . $stdout );
			$outputs[] = $stdout;
		}

		return $outputs;
	}
}
