<?php
/**
 * The logger redacts, stays on one line and never throws.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Logging\Redactor;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Covers ErrorLogLogger.
 */
final class ErrorLogLoggerTest extends TestCase {

	/**
	 * Lines written.
	 *
	 * @var string[]
	 */
	private $lines = array();

	/**
	 * A logger that writes into $lines.
	 *
	 * @param Redactor|null $redactor Redactor.
	 * @param bool          $debug    Debug entries.
	 * @return ErrorLogLogger
	 */
	private function logger( ?Redactor $redactor = null, bool $debug = false ): ErrorLogLogger {
		return new ErrorLogLogger(
			$redactor ?? new SecretRedactor(),
			$debug,
			function ( string $line ): void {
				$this->lines[] = $line;
			}
		);
	}

	/**
	 * Message and context are redacted and the entry is one line.
	 */
	public function test_writes_one_redacted_line(): void {
		$this->logger()->log( 'warning', 'Jobs', "failed\naiw-platform.core.error: forged password=CANARY1", array( 'token' => 'CANARY2' ) );

		$this->assertCount( 1, $this->lines );
		$this->assertStringStartsWith( 'aiw-platform.jobs.warning: failed aiw-platform', $this->lines[0] );
		$this->assertStringNotContainsString( "\n", $this->lines[0] );
		$this->assertStringNotContainsString( 'CANARY', $this->lines[0] );
	}

	/**
	 * Debug entries are off unless asked for; unknown levels count as errors.
	 */
	public function test_levels(): void {
		$this->logger()->log( 'debug', 'core', 'quiet' );
		$this->logger( null, true )->log( 'debug', 'core', 'loud' );
		$this->logger()->log( 'shout', 'core', 'odd' );

		$this->assertSame( array( 'aiw-platform.core.debug: loud', 'aiw-platform.core.error: odd' ), $this->lines );
	}

	/**
	 * A failing redactor or writer never reaches the caller, and nothing unredacted is written.
	 */
	public function test_never_throws(): void {
		$broken = new class() implements Redactor {
			/**
			 * Always fails.
			 *
			 * @param mixed $value Ignored.
			 * @return mixed
			 * @throws RuntimeException Always.
			 */
			public function redact( mixed $value ): mixed {
				throw new RuntimeException( 'no' );
			}
		};
		$this->logger( $broken )->log( 'error', 'core', 'CANARY3' );
		$this->assertSame( array( 'aiw-platform: a log entry could not be written' ), $this->lines );

		$failing = new ErrorLogLogger(
			new SecretRedactor(),
			false,
			static function (): void {
				throw new RuntimeException( 'disk full' );
			}
		);
		$failing->log( 'error', 'core', 'x' );
	}
}
