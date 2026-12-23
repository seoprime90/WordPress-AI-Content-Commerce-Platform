<?php
/**
 * A migration whose work is given by the test.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures;

use Aiw\Contracts\Database\Migration;
use Aiw\Contracts\Database\SchemaBuilder;
use Closure;

/**
 * Configurable migration.
 */
final class FixtureMigration implements Migration {

	/**
	 * Creates a step.
	 *
	 * @param string       $component Component.
	 * @param int          $version   Version.
	 * @param Closure      $up        Does the work.
	 * @param Closure|null $verify    Checks it; true when null.
	 */
	public function __construct(
		private readonly string $component,
		private readonly int $version,
		private readonly Closure $up,
		private readonly ?Closure $verify = null
	) {
	}

	/**
	 * Component.
	 *
	 * @return string
	 */
	public function component(): string {
		return $this->component;
	}

	/**
	 * Version.
	 *
	 * @return int
	 */
	public function version(): int {
		return $this->version;
	}

	/**
	 * Applies the step.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return void
	 */
	public function up( SchemaBuilder $schema ): void {
		( $this->up )( $schema );
	}

	/**
	 * Checks the step.
	 *
	 * @param SchemaBuilder $schema Schema access.
	 * @return bool
	 */
	public function verify( SchemaBuilder $schema ): bool {
		return null === $this->verify || ( $this->verify )( $schema );
	}
}
