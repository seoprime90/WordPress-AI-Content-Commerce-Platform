<?php
/**
 * Fixture self-tests: every outcome the gateway tests rely on can be produced.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Ai\AiRequest;
use Aiw\Contracts\Ai\ErrorClass;
use Aiw\Contracts\Ai\ProviderError;
use Aiw\Contracts\Ai\ProviderResult;
use Aiw\Contracts\Ai\TokenUsage;
use Aiw\Tests\Fixtures\Ai\CrashPoint;
use Aiw\Tests\Fixtures\Ai\FakeAdapter;
use Aiw\Tests\Fixtures\Ai\SimulatedCrash;
use LogicException;
use PHPUnit\Framework\TestCase;

// Contract properties are camelCase.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

/**
 * Covers FakeAdapter.
 */
final class FakeAdapterTest extends TestCase {

	/**
	 * Steps play in order and calls are recorded.
	 */
	public function test_steps_play_in_order_and_calls_are_recorded(): void {
		$fake  = new FakeAdapter();
		$usage = new TokenUsage( 7, 3 );
		$fake->will_return( 'first', $usage )->will_return( '{broken', null, 5 );

		$first  = $this->call( $fake );
		$start  = hrtime( true );
		$second = $this->call( $fake );

		$this->assertGreaterThanOrEqual( 5000000, hrtime( true ) - $start );
		$this->assertSame( array( 'first', $usage ), array( $first->output, $first->usage ) );
		$this->assertSame( array( '{broken', null ), array( $second->output, $second->usage ) );
		$this->assertCount( 2, $fake->calls );
		$this->assertFalse( $fake->incursCost() );
		$this->assertNull( $fake->warning( 'fake' ) );
	}

	/**
	 * Every error class can be produced.
	 */
	public function test_every_error_class_can_be_produced(): void {
		foreach ( ErrorClass::cases() as $case ) {
			foreach ( array( true, false ) as $billed ) {
				$fake = ( new FakeAdapter() )->will_fail( $case, $billed, 500 );

				try {
					$this->call( $fake );
					$this->fail( 'No error for ' . $case->value );
				} catch ( ProviderError $error ) {
					$this->assertSame( array( $case, $billed, 500 ), array( $error->errorClass, $error->mayHaveBeenBilled, $error->httpStatus ) );
				}
			}
		}
	}

	/**
	 * Every crash point can be produced.
	 */
	public function test_every_crash_point_can_be_produced(): void {
		foreach ( CrashPoint::cases() as $point ) {
			$fake = ( new FakeAdapter() )->will_return( 'x' )->crash_at( $point );

			try {
				$fake->reached( CrashPoint::AfterReserve );
				$this->call( $fake );
				$this->fail( 'No crash at ' . $point->name );
			} catch ( SimulatedCrash $crash ) {
				$this->assertCount( CrashPoint::AfterReserve === $point ? 0 : 1, $fake->calls );
			}
		}
	}

	/**
	 * A crash after sending stops before the provider works; after return, once it has answered or failed.
	 */
	public function test_sent_and_return_crashes_differ(): void {
		foreach ( array( array( CrashPoint::AfterSent, false ), array( CrashPoint::AfterReturn, true ) ) as list( $point, $worked ) ) {
			$fake  = ( new FakeAdapter() )->will_return( 'slow', null, 50 )->will_fail( ErrorClass::Timeout, true )->crash_at( $point );
			$start = hrtime( true );

			try {
				$this->call( $fake );
				$this->fail( 'No crash at ' . $point->name );
			} catch ( SimulatedCrash $crash ) {
				$this->assertSame( $worked, hrtime( true ) - $start >= 50000000 );
			}

			// The crashed call used its step, and a failing step can crash on return as well.
			$fake->crash_at( CrashPoint::AfterReturn );

			try {
				$this->call( $fake );
				$this->fail( 'No crash after a failure.' );
			} catch ( SimulatedCrash $crash ) {
				$this->assertCount( 2, $fake->calls );
			}
		}
	}

	/**
	 * A crash can be replaced by the test.
	 */
	public function test_a_crash_can_be_replaced_by_the_test(): void {
		$died = 0;
		$fake = ( new FakeAdapter() )->will_return( 'x' )->crash_at(
			CrashPoint::AfterSent,
			static function () use ( &$died ): void {
				++$died;
			}
		);

		$this->call( $fake );
		$this->assertSame( 1, $died );
	}

	/**
	 * An unscripted call is a mistake.
	 */
	public function test_an_unscripted_call_is_a_test_mistake(): void {
		$this->expectException( LogicException::class );
		$this->call( new FakeAdapter() );
	}

	/**
	 * One call to the first model.
	 *
	 * @param FakeAdapter $fake Adapter.
	 */
	private function call( FakeAdapter $fake ): ProviderResult {
		return $fake->execute( $fake->models()[0], new AiRequest( 'demo.write', 1, '', 'Hi', 10 ), 20 );
	}
}
