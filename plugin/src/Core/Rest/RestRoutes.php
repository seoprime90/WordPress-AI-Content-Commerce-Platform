<?php
/**
 * Registers platform REST routes.
 *
 * @package Aiw
 */

namespace Aiw\Core\Rest;

use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Exception\Forbidden;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Permissions\Permissions;
use Aiw\Contracts\Rest\RestError;
use Aiw\Contracts\Rest\Route;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * One place for permissions, unknown arguments and errors, so no route does them itself.
 */
final class RestRoutes {

	public const API_NAMESPACE = 'aiw/v1';

	/**
	 * Query parameters WordPress itself reads.
	 */
	private const CORE_PARAMETERS = array( 'rest_route', '_fields', '_embed', '_method', '_envelope', '_jsonp', '_locale', '_wpnonce' );

	/**
	 * Constructor.
	 *
	 * @param Permissions $permissions Capability checks.
	 * @param Logger      $logger      Detail of unexpected failures.
	 */
	public function __construct( private readonly Permissions $permissions, private readonly Logger $logger ) {
	}

	/**
	 * Registers a route. Call on rest_api_init.
	 *
	 * @param Route $route Route.
	 * @return void
	 */
	public function register( Route $route ): void {
		$args = array();

		foreach ( $route->args as $name => $schema ) {
			$args[ $name ] = $schema + array(
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'rest_sanitize_request_arg',
			);
		}

		register_rest_route(
			self::API_NAMESPACE,
			$route->path, // @phpstan-ignore argument.type
			array(
				'methods'             => $route->method,
				'args'                => $args,
				'permission_callback' => fn( WP_REST_Request $request ) => $this->authorize( $route, $request ),
				'callback'            => fn( WP_REST_Request $request ) => $this->handle( $route, $request ),
			)
		);
	}

	/**
	 * Permission callback.
	 *
	 * @param Route           $route   Route.
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	private function authorize( Route $route, WP_REST_Request $request ): bool|WP_Error {
		$user_id = get_current_user_id();

		try {
			if ( $user_id > 0 ) {
				if ( null !== $route->owner && ( $route->owner )( $this->arguments( $route, $request ) ) === $user_id ) {
					return true;
				}

				$missing = array_filter( $route->capabilities, fn( string $capability ): bool => ! $this->permissions->allows( $user_id, $capability ) );

				if ( ! $missing ) {
					return true;
				}
			}
		} catch ( Throwable $error ) {
			return $this->internal( $route, $error );
		}

		return new WP_Error( 'aiw_forbidden', __( 'You are not allowed to do this.', 'aiw-platform' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Route callback.
	 *
	 * @param Route           $route   Route.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	private function handle( Route $route, WP_REST_Request $request ): mixed {
		// An argument taken from the path may not also come from the query or the body.
		$allowed = array_diff( array_keys( $route->args ), array_keys( $request->get_url_params() ) );
		$query   = array_diff( array_keys( $request->get_query_params() ), self::CORE_PARAMETERS );
		$body    = array_keys( $request->get_body_params() + (array) $request->get_json_params() );
		$unknown = array_diff( array_map( 'strval', array_merge( $query, $body ) ), $allowed );

		if ( $unknown ) {
			return new WP_Error( 'aiw_invalid_request', __( 'The request has arguments this route does not accept.', 'aiw-platform' ), array( 'status' => 400 ) );
		}

		try {
			return rest_ensure_response( ( $route->handler )( $this->arguments( $route, $request ), get_current_user_id() ) );
		} catch ( RestError $error ) {
			return new WP_Error( $error->error, $error->getMessage(), array( 'status' => $error->status ) );
		} catch ( GatewayError $error ) {
			return $this->gateway_error( $error );
		} catch ( Forbidden ) {
			return new WP_Error( 'aiw_forbidden', __( 'You are not allowed to do this.', 'aiw-platform' ), array( 'status' => 403 ) );
		} catch ( Throwable $error ) {
			return $this->internal( $route, $error );
		}
	}

	/**
	 * Only the declared arguments that were given.
	 *
	 * @param Route           $route   Route.
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function arguments( Route $route, WP_REST_Request $request ): array {
		$arguments = array();
		$path      = $request->get_url_params();

		foreach ( array_keys( $route->args ) as $name ) {
			// get_param() would let the body or the query replace a path argument.
			if ( isset( $path[ $name ] ) ) {
				$arguments[ $name ] = $path[ $name ];
			} elseif ( $request->has_param( $name ) ) {
				$arguments[ $name ] = $request->get_param( $name );
			}
		}

		return $arguments;
	}

	/**
	 * The refusal in the reader's language; the gateway's own sentence travels as data.detail.
	 *
	 * @param GatewayError $error Refusal.
	 * @return string
	 */
	private function gateway_message( GatewayError $error ): string {
		return match ( $error->error ) {
			// The warning text is already translated and is what the user must read.
			GatewayErrorCode::DisclosureRequired => $error->getMessage(),
			GatewayErrorCode::Forbidden => __( 'You are not allowed to do this.', 'aiw-platform' ),
			GatewayErrorCode::NoPolicy => __( 'No AI policy allows this request.', 'aiw-platform' ),
			GatewayErrorCode::NoModel => __( 'No allowed model can do this task.', 'aiw-platform' ),
			GatewayErrorCode::BudgetRequired => __( 'A budget must be set before this request can run.', 'aiw-platform' ),
			GatewayErrorCode::Budget => __( 'The request does not fit in the remaining budget.', 'aiw-platform' ),
			GatewayErrorCode::SpendingLock => __( 'AI spending is locked until an administrator resolves an uncertain request.', 'aiw-platform' ),
			GatewayErrorCode::Duplicate => __( 'This request was already received.', 'aiw-platform' ),
			GatewayErrorCode::Rate => __( 'Too many AI requests. Try again later.', 'aiw-platform' ),
			GatewayErrorCode::Busy => __( 'Another AI request is in progress. Try again shortly.', 'aiw-platform' ),
			GatewayErrorCode::Provider => __( 'The AI provider could not complete the request.', 'aiw-platform' ),
		};
	}

	/**
	 * A gateway refusal with its HTTP status, and Retry-After when it has one.
	 *
	 * @param GatewayError $error Refusal.
	 * @return WP_REST_Response
	 */
	private function gateway_error( GatewayError $error ): WP_REST_Response {
		$status = match ( $error->error ) {
			GatewayErrorCode::Forbidden, GatewayErrorCode::DisclosureRequired => 403,
			GatewayErrorCode::Rate => 429,
			GatewayErrorCode::Busy => 503,
			GatewayErrorCode::Provider => 502,
			GatewayErrorCode::NoPolicy, GatewayErrorCode::NoModel, GatewayErrorCode::BudgetRequired,
			GatewayErrorCode::Budget, GatewayErrorCode::SpendingLock, GatewayErrorCode::Duplicate => 409,
		};

		$response = rest_convert_error_to_response(
			new WP_Error(
				$error->error->value,
				$this->gateway_message( $error ),
				array(
					'status' => $status,
					'detail' => $error->getMessage(),
				)
			)
		);

		if ( null !== $error->retryAfterSeconds ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$response->header( 'Retry-After', (string) $error->retryAfterSeconds ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		return $response;
	}

	/**
	 * An unexpected failure: the caller gets a reference, the log gets the detail.
	 *
	 * @param Route     $route Route.
	 * @param Throwable $error Failure.
	 * @return WP_Error
	 */
	private function internal( Route $route, Throwable $error ): WP_Error {
		$reference = wp_generate_uuid4();

		$this->logger->log(
			'error',
			'rest',
			'A REST request failed.',
			array(
				'reference' => $reference,
				'route'     => $route->path,
				'error'     => get_class( $error ),
				'message'   => $error->getMessage(),
				'at'        => $error->getFile() . ':' . $error->getLine(),
			)
		);

		return new WP_Error(
			'aiw_internal',
			__( 'Something went wrong. The reference identifies it in the log.', 'aiw-platform' ),
			array(
				'status'    => 500,
				'reference' => $reference,
			)
		);
	}
}
