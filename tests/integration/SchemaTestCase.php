<?php
/**
 * Base class for migration tests.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Core\Database\MigrationRunner;
use Aiw\Core\Database\SchemaStateStore;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;

require_once __DIR__ . '/../fixtures/ItemSchema.php';

/**
 * Real tables, a controllable clock, captured log lines and a clean state row.
 */
abstract class SchemaTestCase extends RealTablesTestCase {

	/**
	 * The time the code under test sees.
	 *
	 * @var int
	 */
	protected $now = 1000000;

	/**
	 * Logged lines.
	 *
	 * @var string[]
	 */
	protected $lines = array();

	/**
	 * Starts without a state row.
	 */
	public function set_up() {
		parent::set_up();

		$this->now   = 1000000;
		$this->lines = array();
		$this->drop_state();
		$this->real_table( 'aiw_items' );
	}

	/**
	 * Removes the state row.
	 */
	public function tear_down() {
		$this->drop_state();

		parent::tear_down();
	}

	/**
	 * Deletes the row and its cached copies.
	 */
	protected function drop_state() {
		delete_option( SchemaStateStore::OPTION );
		wp_cache_flush();
	}

	/**
	 * The clock.
	 *
	 * @return \Closure
	 */
	protected function clock() {
		return function () {
			return $this->now;
		};
	}

	/**
	 * A runner as one request would build it.
	 *
	 * @param \Aiw\Contracts\Database\Migration[] $steps     Steps.
	 * @param string                              $component Component.
	 * @param string                              $version   Plugin version.
	 * @return MigrationRunner
	 */
	protected function runner( array $steps, $component = 'items', $version = '1.0.0' ) {
		$logger = new ErrorLogLogger(
			new SecretRedactor(),
			false,
			function ( $line ) {
				$this->lines[] = $line;
			}
		);
		$runner = new MigrationRunner( new SchemaStateStore(), new WpSchemaBuilder(), $logger, $version, $this->clock() );
		$runner->add(
			$component,
			static function () use ( $steps ) {
				return $steps;
			}
		);

		return $runner;
	}

	/**
	 * The stored state.
	 *
	 * @return array<string, mixed>
	 */
	protected function state_data() {
		return (array) json_decode( (string) ( new SchemaStateStore() )->read(), true );
	}

	/**
	 * Rows of the items table.
	 *
	 * @return array<int, array<string, string>>
	 */
	protected function items() {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $wpdb->prefix . 'aiw_items' ), ARRAY_A );
	}

	/**
	 * Runs something and returns the statements that could change data or schema.
	 *
	 * @param callable $work Work.
	 * @return string[]
	 */
	protected function writes( $work ) {
		$writes = array();
		$record = static function ( $query ) use ( &$writes ) {
			if ( preg_match( '/^\s*(CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|REPLACE)\b/i', $query ) ) {
				$writes[] = $query;
			}
			return $query;
		};

		add_filter( 'query', $record );
		$work();
		remove_filter( 'query', $record );

		return $writes;
	}
}
