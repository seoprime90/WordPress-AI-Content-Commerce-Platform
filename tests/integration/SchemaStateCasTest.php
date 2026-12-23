<?php
/**
 * The compare-and-swap on the state row, against the database itself.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Core\Database\SchemaLease;
use Aiw\Core\Database\SchemaStateStore;

/**
 * Byte exactness and ownership.
 */
class SchemaStateCasTest extends SchemaTestCase {

	private const EMPTY_STATE = '{"revision":0,"owner":"","expires":0,"versions":[],"failures":[]}';

	/**
	 * Swap needs the same letter case.
	 */
	public function test_swap_needs_the_same_letter_case() {
		global $wpdb;

		$store = new SchemaStateStore();
		$store->create( '{"a":"x"}' );
		$loose = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, SchemaStateStore::OPTION, '{"A":"X"}' ) );

		$this->assertSame( '1', $loose, 'the column itself ignores case, so this test means something' );
		$this->assertFalse( $store->swap( '{"A":"X"}', '{"a":"y"}' ) );
		$this->assertSame( '{"a":"x"}', $store->read() );
		$this->assertTrue( $store->swap( '{"a":"x"}', '{"a":"y"}' ) );
		$this->assertSame( '{"a":"y"}', $store->read() );
	}

	/**
	 * Swap needs the same trailing spaces either way.
	 */
	public function test_swap_needs_the_same_trailing_spaces_either_way() {
		$store = new SchemaStateStore();
		$store->create( '{"a":"x"}' );

		$this->assertFalse( $store->swap( '{"a":"x"} ', '{"a":"y"}' ) );
		$this->assertTrue( $store->swap( '{"a":"x"}', '{"a":"x"} ' ) );
		$this->assertFalse( $store->swap( '{"a":"x"}', '{"a":"y"}' ) );
		$this->assertSame( '{"a":"x"} ', $store->read() );
	}

	/**
	 * No owner operation accepts a value that differs only in case or spaces.
	 */
	public function test_no_owner_operation_accepts_a_value_that_differs_only_in_case_or_spaces() {
		$changes = array(
			'case'  => 'strtoupper',
			'space' => static function ( $value ) {
				return $value . ' ';
			},
		);

		foreach ( $changes as $name => $change ) {
			$this->drop_state();
			$lease = $this->acquire( 'abcd' );
			$other = $change( (string) ( new SchemaStateStore() )->read() );
			$this->overwrite( $other );

			$this->assertFalse( $lease->renew(), $name );
			$this->assertFalse( $lease->commit( 'items', 1 ), $name );
			$this->assertFalse( $lease->fail( 'items', array( 'step' => 1 ) ), $name );
			$this->assertFalse( $lease->release(), $name );
			$this->assertSame( $other, ( new SchemaStateStore() )->read(), $name );
		}
	}

	/**
	 * Acquire and takeover do not accept a value that changed only in case or spaces.
	 */
	public function test_acquire_and_takeover_do_not_accept_a_value_that_changed_only_in_case_or_spaces() {
		$held = '{"revision":1,"owner":"abcd","expires":1,"versions":[],"failures":[]}';

		foreach ( array( self::EMPTY_STATE, $held ) as $start ) {
			foreach ( array( str_replace( 'owner', 'OWNER', $start ), $start . ' ' ) as $changed ) {
				$this->drop_state();
				( new SchemaStateStore() )->create( $start );

				// The clock is read between acquire's read and its swap.
				$lease = SchemaLease::acquire(
					new SchemaStateStore(),
					function () use ( $changed ) {
						$this->overwrite( $changed );
						return $this->now;
					},
					'eeee'
				);

				$this->assertNull( $lease );
				$this->assertSame( $changed, ( new SchemaStateStore() )->read() );
			}
		}
	}

	/**
	 * A replaced owner can change nothing.
	 */
	public function test_a_replaced_owner_can_change_nothing() {
		$first          = $this->acquire( 'aaaa' );
		$this->now     += SchemaLease::LIFETIME;
		$second         = $this->acquire( 'bbbb' );
		$after_takeover = ( new SchemaStateStore() )->read();

		$this->assertNotNull( $second );
		$this->assertFalse( $first->commit( 'items', 1 ) );
		$this->assertFalse( $first->fail( 'items', array( 'step' => 1 ) ) );
		$this->assertFalse( $first->renew() );
		$this->assertFalse( $first->release() );
		$this->assertSame( $after_takeover, ( new SchemaStateStore() )->read() );
		$this->assertTrue( $second->commit( 'items', 1 ) );
	}

	/**
	 * Expiry alone does not revoke ownership.
	 */
	public function test_expiry_alone_does_not_revoke_ownership() {
		$first      = $this->acquire( 'aaaa' );
		$old        = (string) ( new SchemaStateStore() )->read();
		$this->now += SchemaLease::LIFETIME * 2;

		$this->assertTrue( $first->commit( 'items', 1 ) );
		$this->assertFalse( ( new SchemaStateStore() )->swap( $old, self::EMPTY_STATE ), 'a takeover prepared from the old value' );
		$this->assertSame( 1, $this->state_data()['versions']['items'] );
	}

	/**
	 * A commit that wins the race defeats the takeover.
	 */
	public function test_a_commit_that_wins_the_race_defeats_the_takeover() {
		$first      = $this->acquire( 'aaaa' );
		$this->now += SchemaLease::LIFETIME;

		// The second worker has read the row; the first commits before the second swaps.
		$committed = false;
		$second    = SchemaLease::acquire(
			new SchemaStateStore(),
			function () use ( $first, &$committed ) {
				$committed = $committed || $first->commit( 'items', 1 );
				return $this->now;
			},
			'bbbb'
		);

		$this->assertTrue( $committed );
		$this->assertNull( $second );
		$this->assertSame( 'aaaa', $this->state_data()['owner'] );
	}

	/**
	 * Release lets the next worker in and every value differs.
	 */
	public function test_release_lets_the_next_worker_in_and_every_value_differs() {
		$first = $this->acquire( 'aaaa' );
		$this->assertNull( $this->acquire( 'bbbb' ) );

		$values = array( ( new SchemaStateStore() )->read() );
		$this->assertTrue( $first->renew() );
		$values[] = ( new SchemaStateStore() )->read();
		$this->assertTrue( $first->release() );
		$values[] = ( new SchemaStateStore() )->read();

		$this->assertCount( 3, array_unique( $values ) );
		$this->assertNotNull( $this->acquire( 'bbbb' ) );
	}

	/**
	 * Takes the row with the test clock.
	 *
	 * @param string $token Token.
	 * @return SchemaLease|null
	 */
	private function acquire( $token ) {
		return SchemaLease::acquire( new SchemaStateStore(), $this->clock(), $token );
	}

	/**
	 * Changes the row behind the back of the code under test.
	 *
	 * @param string $value Value.
	 */
	private function overwrite( $value ) {
		global $wpdb;

		$wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_name' => SchemaStateStore::OPTION ) );
		wp_cache_flush();
	}
}
