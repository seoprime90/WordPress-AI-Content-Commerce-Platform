<?php
/**
 * Migrations across separate PHP processes.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Database\SchemaState;
use Aiw\Core\Database\SchemaLease;
use Aiw\Core\Database\SchemaStateStore;
use Aiw\Tests\Fixtures\ItemSchema;

/**
 * Concurrency and interruption.
 */
class MigrationProcessTest extends SchemaTestCase {

	/**
	 * Concurrent workers apply each step once.
	 */
	public function test_concurrent_workers_apply_each_step_once() {
		$start   = (string) ( microtime( true ) + 3 );
		$workers = array();

		for ( $i = 0; $i < 5; $i++ ) {
			$workers[] = $this->start( array( 'race', $start ) );
		}

		foreach ( $workers as $worker ) {
			$this->assertSame( array( 0, 'done' ), $this->finish( $worker ) );
		}

		$steps = preg_replace( '/-\d+$/', '', array_column( $this->items(), 'code' ) );
		sort( $steps );

		$this->assertSame( array( 'lock', 'step1', 'step2' ), $steps );
		$this->assertSame( 2, $this->state_data()['versions']['items'] );
	}

	/**
	 * Concurrent swaps from the same value have exactly one winner.
	 */
	public function test_concurrent_swaps_from_the_same_value_have_exactly_one_winner() {
		$store = new SchemaStateStore();
		$store->create( 'start' );
		$start   = (string) ( microtime( true ) + 3 );
		$workers = array();

		for ( $i = 0; $i < 6; $i++ ) {
			$workers[ 'next' . $i ] = $this->start( array( 'swap', $start, 'start', 'next' . $i ) );
		}

		$winners = array();

		foreach ( $workers as $next => $worker ) {
			list( $code, $output ) = $this->finish( $worker );
			$this->assertSame( 0, $code );

			if ( 'won' === $output ) {
				$winners[] = $next;
			}
		}

		$this->assertCount( 1, $winners );
		$this->assertSame( $winners[0], $store->read() );
	}

	/**
	 * A killed process is recovered after the lease expires.
	 */
	public function test_a_killed_process_is_recovered_after_the_lease_expires() {
		list( $code ) = $this->finish( $this->start( array( 'die', '0' ) ) );

		$this->assertSame( 3, $code );
		$this->assertCount( 1, $this->items() );
		$this->assertArrayNotHasKey( 'items', $this->state_data()['versions'] );
		$this->assertNotSame( '', $this->state_data()['owner'], 'the dead process still holds the lock' );

		$this->now = time();
		$runner    = $this->runner( ItemSchema::steps( 2 ) );
		$runner->run( 'items' );
		$this->assertSame( SchemaState::Pending, $runner->state( 'items' ) );

		$this->now = time() + SchemaLease::LIFETIME;
		$runner->run( 'items' );
		wp_cache_flush();

		$this->assertSame( SchemaState::Ready, $runner->state( 'items' ), implode( "\n", $this->lines ) );
		$this->assertCount( 1, $this->items() );
	}

	/**
	 * Starts a worker.
	 *
	 * @param string[] $arguments Arguments.
	 * @return array{0: resource, 1: resource[]}
	 */
	private function start( array $arguments ) {
		$process = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Tests need real second processes.
			array_merge( array( PHP_BINARY, __DIR__ . '/migration-worker.php' ), $arguments ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'file', '/dev/null', 'a' ),
			),
			$pipes
		);
		$this->assertIsResource( $process );

		return array( $process, $pipes );
	}

	/**
	 * Waits for a worker.
	 *
	 * @param array{0: resource, 1: resource[]} $worker Worker.
	 * @return array{0: int, 1: string} Exit code and output.
	 */
	private function finish( array $worker ) {
		$output = (string) stream_get_contents( $worker[1][1] );
		fclose( $worker[1][1] );
		$code = proc_close( $worker[0] );
		wp_cache_flush();

		return array( $code, $output );
	}
}
