<?php
/**
 * Unit tests for privacy retention settings, PurgeRunner and PurgeJob (AIW-505).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Jobs\JobContext;
use Aiw\Contracts\Jobs\JobOutcomeType;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Privacy\PurgeResult;
use Aiw\Contracts\Privacy\PurgeTarget;
use Aiw\Contracts\Settings\Schema;
use Aiw\Contracts\Settings\Settings;
use Aiw\Core\Privacy\PurgeJob;
use Aiw\Core\Privacy\PurgeRunner;
use Aiw\Core\Privacy\RetentionSettings;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Covers retention schema defaults, unset-does-nothing rule, failure isolation and batching.
 */
final class PrivacyPurgeTest extends TestCase {

	/**
	 * Every retention setting defaults to 0 (unset) so ADR-021 proposed numbers are never active by default.
	 */
	public function test_retention_schema_defaults_all_periods_to_unset(): void {
		$schema = RetentionSettings::schema();

		$this->assertSame( 'aiw_manage', $schema->capability );
		$this->assertFalse( $schema->autoload );

		$expected_keys = array(
			RetentionSettings::JOBS_DAYS,
			RetentionSettings::AUDIT_LOG_DAYS,
			RetentionSettings::DIAGNOSTIC_LOG_DAYS,
			RetentionSettings::AI_REQUESTS_DAYS,
			RetentionSettings::AI_COUNTERS_DAYS,
		);

		$this->assertSame( $expected_keys, array_keys( $schema->fields() ) );

		foreach ( $schema->fields() as $field ) {
			$this->assertSame( 0, $field->defaultValue ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$this->assertTrue( $field->accepts( 0 ) );
			$this->assertTrue( $field->accepts( 30 ) );
			$this->assertFalse( $field->accepts( -1 ) );
			$this->assertFalse( $field->accepts( '30' ) );
			$this->assertFalse( $field->accepts( RetentionSettings::MAX_DAYS + 1 ) );
		}
	}

	/**
	 * Unset retention periods (0) never invoke purge targets.
	 */
	public function test_unset_retention_periods_purge_nothing(): void {
		$settings = $this->in_memory_settings( array() );
		$called   = array();
		$target   = $this->stub_target(
			RetentionSettings::JOBS_DAYS,
			static function () use ( &$called ): PurgeResult {
				$called[] = true;
				return new PurgeResult( 10, false );
			}
		);

		$runner  = new PurgeRunner(
			new RetentionSettings( $settings ),
			array( $target ),
			$this->null_logger(),
			static fn(): int => 1766000000
		);
		$summary = $runner->run_batch();

		$this->assertSame( array(), $called );
		$this->assertSame( array( RetentionSettings::JOBS_DAYS => 0 ), $summary['deleted'] );
		$this->assertFalse( $summary['has_more'] );
	}

	/**
	 * Positive retention computes the exact UTC cutoff, isolates failures and rethrows for retry.
	 */
	public function test_runner_computes_cutoff_and_isolates_target_failures(): void {
		$now      = 1766000000;
		$settings = $this->in_memory_settings(
			array(
				RetentionSettings::JOBS_DAYS      => 30,
				RetentionSettings::AUDIT_LOG_DAYS => 90,
			)
		);
		$seen     = array();

		$failing = $this->stub_target(
			RetentionSettings::JOBS_DAYS,
			static function ( int $cutoff, int $now_ts, int $batch_size ) use ( &$seen ): PurgeResult {
				$seen['jobs'] = array( $cutoff, $now_ts, $batch_size );
				throw new RuntimeException( 'transient failure' );
			}
		);
		$ok      = $this->stub_target(
			RetentionSettings::AUDIT_LOG_DAYS,
			static function ( int $cutoff, int $now_ts, int $batch_size ) use ( &$seen ): PurgeResult {
				$seen['audit'] = array( $cutoff, $now_ts, $batch_size );
				return new PurgeResult( 5, false );
			}
		);

		$runner = new PurgeRunner(
			new RetentionSettings( $settings ),
			array( $failing, $ok ),
			$this->null_logger(),
			static fn(): int => $now,
			50
		);

		try {
			$runner->run_batch();
			$this->fail( 'Expected RuntimeException.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'transient failure', $error->getMessage() );
		}

		// Both targets ran with exact cutoffs even though the first threw.
		$this->assertSame( array( $now - ( 30 * 86400 ), $now, 50 ), $seen['jobs'] );
		$this->assertSame( array( $now - ( 90 * 86400 ), $now, 50 ), $seen['audit'] );
	}

	/**
	 * A module's target that cannot even name its period fails alone; the others are still purged.
	 */
	public function test_a_broken_setting_key_does_not_stop_other_targets(): void {
		$broken = $this->createStub( PurgeTarget::class );
		$broken->method( 'setting_key' )->willThrowException( new RuntimeException( 'bad key' ) );
		$ran    = false;
		$ok     = $this->stub_target(
			RetentionSettings::JOBS_DAYS,
			static function () use ( &$ran ): PurgeResult {
				$ran = true;
				return new PurgeResult( 1, false );
			}
		);
		$runner = new PurgeRunner(
			new RetentionSettings( $this->in_memory_settings( array( RetentionSettings::JOBS_DAYS => 30 ) ) ),
			array( $broken, $ok ),
			$this->null_logger(),
			static fn(): int => 1766000000
		);

		try {
			$runner->run_batch();
			$this->fail( 'Expected RuntimeException.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'bad key', $error->getMessage() );
		}

		$this->assertTrue( $ran );
	}

	/**
	 * PurgeJob continues when more rows remain and finishes when caught up.
	 */
	public function test_purge_job_continues_until_done(): void {
		$settings = $this->in_memory_settings( array( RetentionSettings::DIAGNOSTIC_LOG_DAYS => 14 ) );
		$passes   = 0;

		$target = $this->stub_target(
			RetentionSettings::DIAGNOSTIC_LOG_DAYS,
			static function () use ( &$passes ): PurgeResult {
				++$passes;
				return new PurgeResult( 10, 1 === $passes );
			}
		);

		$job = new PurgeJob(
			new PurgeRunner(
				new RetentionSettings( $settings ),
				array( $target ),
				$this->null_logger(),
				static fn(): int => 1766000000,
				10
			)
		);

		$first = $job->handle( new JobContext( '00000000-0000-4000-8000-000000000001', PurgeJob::TYPE, array(), null, 1 ) );
		$this->assertSame( JobOutcomeType::Continue, $first->type );
		$this->assertSame( array( 'pass' => 1 ), $first->cursor );

		$second = $job->handle( new JobContext( '00000000-0000-4000-8000-000000000001', PurgeJob::TYPE, array(), null, 1, $first->cursor ) );
		$this->assertSame( JobOutcomeType::Done, $second->type );
	}

	/**
	 * Builds an in-memory Settings stub.
	 *
	 * @param array<string, int> $values Stored privacy values.
	 * @return Settings
	 */
	private function in_memory_settings( array $values ): Settings {
		return new class( $values ) implements Settings {

			/**
			 * Stored values.
			 *
			 * @var array<string, int>
			 */
			private array $values;

			/**
			 * Constructor.
			 *
			 * @param array<string, int> $values Values.
			 */
			public function __construct( array $values ) {
				$this->values = $values;
			}

			/**
			 * Reads a value or 0.
			 *
			 * @param string $module Module.
			 * @param string $key    Key.
			 * @return mixed
			 */
			public function get( string $module, string $key ): mixed {
				return $this->values[ $key ] ?? 0;
			}

			/**
			 * Unused in unit test.
			 *
			 * @param string               $module   Module.
			 * @param array<string, mixed> $values   Values.
			 * @param int                  $actor_id Actor.
			 * @return void
			 */
			public function update( string $module, array $values, int $actor_id ): void {
				foreach ( $values as $k => $v ) {
					if ( is_int( $v ) ) {
						$this->values[ $k ] = $v;
					}
				}
			}

			/**
			 * Unused in unit test.
			 *
			 * @param string $module Module.
			 * @param Schema $schema Schema.
			 * @return void
			 */
			public function declare( string $module, Schema $schema ): void {
			}
		};
	}

	/**
	 * Builds a stub PurgeTarget.
	 *
	 * @param string   $key      Setting key.
	 * @param callable $callback Batch callback.
	 * @return PurgeTarget
	 */
	private function stub_target( string $key, callable $callback ): PurgeTarget {
		return new class( $key, $callback ) implements PurgeTarget {

			/**
			 * Callback.
			 *
			 * @var callable
			 */
			private $callback;

			/**
			 * Constructor.
			 *
			 * @param string   $key      Key.
			 * @param callable $callback Callback.
			 */
			public function __construct( private readonly string $key, callable $callback ) {
				$this->callback = $callback;
			}

			/**
			 * Setting key.
			 *
			 * @return string
			 */
			public function setting_key(): string {
				return $this->key;
			}

			/**
			 * Runs callback.
			 *
			 * @param int $cutoff_timestamp Cutoff.
			 * @param int $now_timestamp    Now.
			 * @param int $batch_size       Batch size.
			 * @return PurgeResult
			 */
			public function purge_batch( int $cutoff_timestamp, int $now_timestamp, int $batch_size ): PurgeResult {
				return ( $this->callback )( $cutoff_timestamp, $now_timestamp, $batch_size );
			}
		};
	}

	/**
	 * No-op logger.
	 *
	 * @return Logger
	 */
	private function null_logger(): Logger {
		return new class() implements Logger {
			/**
			 * Ignores log calls.
			 *
			 * @param string               $level   Level.
			 * @param string               $channel Channel.
			 * @param string               $message Message.
			 * @param array<string, mixed> $context Context.
			 * @return void
			 */
			public function log( string $level, string $channel, string $message, array $context = array() ): void {
			}
		};
	}
}
