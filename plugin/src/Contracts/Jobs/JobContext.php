<?php
/**
 * What a handler is given.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Jobs;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

use InvalidArgumentException;

/**
 * What a handler is given.
 */
final class JobContext {

	/**
	 * Creates a context.
	 *
	 * @param string               $uuid    Job id.
	 * @param string               $type    Job type.
	 * @param array<string, mixed> $args    Ids, never secrets or large data.
	 * @param ?int                 $userId  User who started the work; null for system maintenance.
	 * @param int                  $attempt Attempt number, from 1.
	 * @param array<string, mixed> $cursor  Where to continue.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly string $uuid,
		public readonly string $type,
		public readonly array $args,
		public readonly ?int $userId,
		public readonly int $attempt,
		public readonly array $cursor = array(),
	) {
		if ( '' === $uuid || '' === $type ) {
			throw new InvalidArgumentException( 'A job needs an id and a type.' );
		}

		if ( $attempt < 1 ) {
			throw new InvalidArgumentException( 'Attempts start at 1.' );
		}
	}
}
