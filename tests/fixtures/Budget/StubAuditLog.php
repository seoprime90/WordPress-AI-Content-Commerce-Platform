<?php
/**
 * Test double for AuditLog that records writes or throws on demand.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Fixtures\Budget;

use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use RuntimeException;

/**
 * Records audit entries in memory, or throws when configured to simulate a failed audit write.
 */
final class StubAuditLog implements AuditLog {

	/**
	 * Recorded entries.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $entries = array();

	/**
	 * When true, record() throws RuntimeException.
	 *
	 * @var bool
	 */
	public bool $should_fail = false;

	/**
	 * Optional real audit log to delegate to (for testing database audit writes).
	 *
	 * @var AuditLog|null
	 */
	private ?AuditLog $delegate;

	/**
	 * Creates the stub.
	 *
	 * @param AuditLog|null $delegate Optional delegate.
	 */
	public function __construct( ?AuditLog $delegate = null ) {
		$this->delegate = $delegate;
	}

	/**
	 * Records one entry or throws.
	 *
	 * @param int                  $actorId Acting user.
	 * @param string               $action  Action name.
	 * @param ObjectRef            $target  Target object.
	 * @param array<string, mixed> $before  Values before.
	 * @param array<string, mixed> $after   Values after.
	 * @return void
	 * @throws RuntimeException When configured to fail.
	 */
	public function record(
		int $actorId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		string $action,
		ObjectRef $target,
		array $before = array(),
		array $after = array(),
	): void {
		if ( $this->should_fail ) {
			throw new RuntimeException( 'Simulated audit write failure.' );
		}

		$this->entries[] = array(
			'actor_id' => $actorId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			'action'   => $action,
			'target'   => $target,
			'before'   => $before,
			'after'    => $after,
		);

		if ( null !== $this->delegate ) {
			$this->delegate->record( $actorId, $action, $target, $before, $after ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		}
	}
}
