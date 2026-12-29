<?php
/**
 * GET /jobs/{uuid}.
 *
 * @package Aiw
 */

namespace Aiw\Core\Rest;

use Aiw\Contracts\Jobs\JobQueue;
use Aiw\Contracts\Rest\RestError;
use Aiw\Contracts\Rest\Route;

defined( 'ABSPATH' ) || exit;

/**
 * One job, for its owner or an administrator. Arguments of the job are never shown.
 */
final class JobRoute {

	/**
	 * Builds the route.
	 *
	 * @param JobQueue $jobs Job queue.
	 * @return Route
	 */
	public static function define( JobQueue $jobs ): Route {
		return new Route(
			'GET',
			'/jobs/(?P<uuid>[0-9a-fA-F-]{36})',
			array( 'uuid' => array( 'type' => 'string' ) ),
			array( 'aiw_manage' ),
			static function ( array $args ) use ( $jobs ): array {
				$job = $jobs->find( (string) $args['uuid'] );

				if ( null === $job ) {
					throw new RestError( 'aiw_not_found', __( 'There is no such job.', 'aiw-platform' ), 404 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Sent as JSON.
				}

				return array(
					'uuid'     => $job->uuid,
					'type'     => $job->type,
					'state'    => $job->state->value,
					'attempts' => $job->attempts,
					'progress' => $job->progress,
					'error'    => $job->error,
				);
			},
			static fn( array $args ): ?int => $jobs->find( (string) $args['uuid'] )?->userId // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		);
	}
}
