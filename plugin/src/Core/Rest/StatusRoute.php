<?php
/**
 * GET /status.
 *
 * @package Aiw
 */

namespace Aiw\Core\Rest;

use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Rest\Route;
use Closure;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The state of the platform, one section per source. A broken source must not hide the others.
 */
final class StatusRoute {

	/**
	 * Builds the route.
	 *
	 * @param array<string, Closure> $sections Response key to what produces it.
	 * @param Logger                 $logger   Logger.
	 * @return Route
	 */
	public static function define( array $sections, Logger $logger ): Route {
		return new Route(
			'GET',
			'/status',
			array(),
			array( 'aiw_manage' ),
			static function () use ( $sections, $logger ): array {
				$status = array();

				foreach ( $sections as $name => $section ) {
					try {
						$status[ $name ] = $section();
					} catch ( Throwable $error ) {
						$status[ $name ] = null;
						$logger->log(
							'error',
							'rest',
							'A status section could not be read.',
							array(
								'section' => $name,
								'error'   => get_class( $error ),
							)
						);
					}
				}

				return $status;
			}
		);
	}
}
