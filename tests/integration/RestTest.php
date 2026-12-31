<?php
/**
 * REST foundation (AIW-503).
 *
 * @package Aiw
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName, WordPress.Security.EscapeOutput.ExceptionNotEscaped, Squiz.Commenting.FunctionCommentThrowTag

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\GatewayError;
use Aiw\Contracts\Ai\GatewayErrorCode;
use Aiw\Contracts\Rest\Route;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Database\LedgerReportedModel;
use Aiw\Core\Database\LedgerTables;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Jobs\WpJobStore;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Core\Permissions\CapabilityGrants;
use Aiw\Core\Permissions\CapabilityMap;
use Aiw\Core\Permissions\UserPermissions;
use Aiw\Core\Rest\RestRoutes;
use InvalidArgumentException;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Permission matrix, argument handling and error shape on the real REST server.
 */
class RestTest extends RealTablesTestCase {

	/**
	 * Fresh server with the kernel's routes.
	 */
	public function set_up() {
		global $wp_rest_server;

		parent::set_up();

		$schema = new WpSchemaBuilder();
		( new CoreTables() )->up( $schema );
		( new LedgerTables() )->up( $schema );
		( new LedgerReportedModel() )->up( $schema );
		( new CapabilityGrants() )->apply( CapabilityMap::CORE );

		$wp_rest_server = null;
		rest_get_server();
	}

	/**
	 * Removes jobs and users made here.
	 */
	public function tear_down() {
		global $wpdb, $wp_rest_server;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->prefix . 'aiw_jobs' ) );
		$wp_rest_server = null;
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Every route of the namespace is closed to anonymous callers.
	 */
	public function test_no_route_is_open_to_anonymous_callers() {
		$uuid   = wp_generate_uuid4();
		$routes = rest_get_server()->get_routes( RestRoutes::API_NAMESPACE );
		$closed = 0;

		foreach ( $routes as $route => $endpoints ) {
			// The namespace index is WordPress's own.
			if ( '/' . RestRoutes::API_NAMESPACE === $route ) {
				continue;
			}

			$path = preg_replace( array( '/\(\?P<uuid>[^)]*\)/', '/\(\?P<id>[^)]*\)/', '/\(\?P<version>[^)]*\)/' ), array( $uuid, '1', '1' ), $route );

			foreach ( $endpoints as $endpoint ) {
				foreach ( array_keys( $endpoint['methods'] ) as $method ) {
					$status = rest_get_server()->dispatch( new WP_REST_Request( $method, $path ) )->get_status();
					// Required arguments are checked before the permission, and reveal nothing.
					$this->assertContains( $status, array( 400, 401 ), $method . ' ' . $route );
					++$closed;
				}
			}
		}

		$this->assertSame( 28, $closed );
	}

	/**
	 * Status is for aiw_manage only and says nothing secret.
	 */
	public function test_status_permission_matrix_and_shape() {
		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			$this->login( $role );
			$response = $this->get( '/aiw/v1/status' );
			$this->assertSame( 403, $response->get_status(), $role );
			$this->assertSame( 'aiw_forbidden', $response->get_data()['code'], $role );
		}

		$this->login( 'administrator' );
		$response = $this->get( '/aiw/v1/status' );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'modules', 'schema', 'queue', 'providers', 'database', 'spending_lock', 'ai_warning' ), array_keys( $data ) );
		$this->assertSame( array( 'core', 'gateway', 'skills', 'fixture' ), array_keys( $data['schema'] ) );
		$this->assertSame( 'ai-client', $data['providers'][0]['id'] );
		$this->assertTrue( $data['spending_lock']['lock_row'] );
		$this->assertSame( array(), $data['spending_lock']['blocking'] );
		$this->assertNotSame( '', $data['ai_warning'] );
	}

	/**
	 * Arguments the route does not declare are rejected; WordPress's own are not.
	 */
	public function test_unknown_arguments_are_rejected() {
		$this->login( 'administrator' );

		$response = $this->get( '/aiw/v1/status', array( 'debug' => '1' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'aiw_invalid_request', $response->get_data()['code'] );

		$this->assertSame( 200, $this->get( '/aiw/v1/status', array( '_locale' => 'user' ) )->get_status() );
	}

	/**
	 * The path decides which object is meant, and underscores do not smuggle arguments in.
	 */
	public function test_path_arguments_cannot_be_overridden() {
		$this->add_route( '/things/(?P<id>\d+)', static fn( array $args ): array => $args, array( 'id' => array( 'type' => 'integer' ) ) );
		$this->login( 'administrator' );

		$this->assertSame( array( 'id' => 123 ), $this->get( '/aiw/v1/things/123' )->get_data() );
		$this->assertSame( 400, $this->get( '/aiw/v1/things/123', array( 'id' => '456' ) )->get_status() );
		$this->assertSame( 400, $this->get( '/aiw/v1/status', array( '_debug' => '1' ) )->get_status() );

		$request = new WP_REST_Request( 'GET', '/aiw/v1/things/123' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( '{"id":456}' );
		$this->assertSame( 400, rest_get_server()->dispatch( $request )->get_status() );
	}

	/**
	 * Status warns when a crash could lose the record of a call, and prints no database errors.
	 */
	public function test_status_reports_durability_and_survives_a_missing_table() {
		global $wpdb;

		$this->login( 'administrator' );
		$database = $this->get( '/aiw/v1/status' )->get_data()['database'];
		$this->assertSame( '1' !== $database['innodb_flush_log_at_trx_commit'], null !== $database['warning'] );

		$break = static fn( string $sql ): string => str_contains( $sql, 'GROUP BY status' ) ? 'SELECT * FROM aiw_missing' : $sql;
		add_filter( 'query', $break );
		$show  = $wpdb->show_errors( true );
		$this->expectOutputString( '' );
		$this->assertNull( $this->get( '/aiw/v1/status' )->get_data()['queue'] );
		$wpdb->show_errors( $show );
		remove_filter( 'query', $break );
	}

	/**
	 * A job is shown to its owner and to an administrator, without its arguments.
	 */
	public function test_job_route_is_for_the_owner_or_an_administrator() {
		$owner = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$uuid  = wp_generate_uuid4();
		( new WpJobStore() )->insert( $uuid, 'core', 'core.test', array( 'secret' => 'value' ), $owner, 3, null, time() );
		$path = '/aiw/v1/jobs/' . $uuid;

		wp_set_current_user( $owner );
		$response = $this->get( $path );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'uuid', 'type', 'state', 'attempts', 'progress', 'error' ), array_keys( $response->get_data() ) );
		$this->assertSame( 'queued', $response->get_data()['state'] );

		// Another user learns nothing, whether or not the job exists.
		$this->login( 'subscriber' );
		$this->assertSame( 403, $this->get( $path )->get_status() );
		$this->assertSame( 403, $this->get( '/aiw/v1/jobs/' . wp_generate_uuid4() )->get_status() );

		$this->login( 'administrator' );
		$this->assertSame( 200, $this->get( $path )->get_status() );
		$missing = $this->get( '/aiw/v1/jobs/' . wp_generate_uuid4() );
		$this->assertSame( 404, $missing->get_status() );
		$this->assertSame( 'aiw_not_found', $missing->get_data()['code'] );
		$this->assertSame( 404, $this->get( '/aiw/v1/jobs/not-a-uuid' )->get_status() );
	}

	/**
	 * Gateway refusals keep their code and get a status; unexpected errors reveal only a reference.
	 */
	public function test_errors_have_stable_codes_and_hide_internals() {
		$this->add_route( '/busy', static fn() => throw new GatewayError( GatewayErrorCode::Busy, 'Another request is running.', 5 ) );
		$this->add_route( '/broken', static fn() => throw new RuntimeException( 'password=hunter2' ) );
		$this->login( 'administrator' );

		$busy = $this->get( '/aiw/v1/busy' );
		$this->assertSame( 503, $busy->get_status() );
		$this->assertSame( 'aiw_busy', $busy->get_data()['code'] );
		$this->assertSame( '5', $busy->get_headers()['Retry-After'] );

		$broken = $this->get( '/aiw/v1/broken' );
		$this->assertSame( 500, $broken->get_status() );
		$this->assertSame( 'aiw_internal', $broken->get_data()['code'] );
		$this->assertNotEmpty( $broken->get_data()['data']['reference'] );
		$this->assertStringNotContainsString( 'hunter2', (string) wp_json_encode( $broken->get_data() ) );
	}

	/**
	 * Arguments are validated against the schema, and every listed capability is required.
	 */
	public function test_schema_validation_and_all_capabilities_required() {
		$this->add_route(
			'/double',
			static fn( array $args ): array => array( 'result' => 2 * $args['number'] ),
			array(
				'number' => array(
					'type'     => 'integer',
					'required' => true,
				),
			),
			array( 'aiw_manage_ai', 'aiw_use_ai' )
		);

		$this->login( 'editor' );
		$this->assertSame( 403, $this->get( '/aiw/v1/double', array( 'number' => '4' ) )->get_status() );

		$this->login( 'administrator' );
		$this->assertSame( 400, $this->get( '/aiw/v1/double' )->get_status() );
		$this->assertSame( 400, $this->get( '/aiw/v1/double', array( 'number' => 'four' ) )->get_status() );
		$this->assertSame( array( 'result' => 8 ), $this->get( '/aiw/v1/double', array( 'number' => '4' ) )->get_data() );
	}

	/**
	 * A route cannot be described without a platform capability.
	 */
	public function test_route_needs_a_capability() {
		foreach ( array( array(), array( 'read' ), array( '' ) ) as $capabilities ) {
			try {
				new Route( 'GET', '/open', array(), $capabilities, static fn() => null );
				$this->fail( 'A route was described without a platform capability.' );
			} catch ( InvalidArgumentException $error ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	/**
	 * Registers a route as the kernel would.
	 *
	 * @param string   $path         Path.
	 * @param \Closure $handler      Handler.
	 * @param array    $args         Schema.
	 * @param string[] $capabilities Capabilities.
	 */
	private function add_route( string $path, \Closure $handler, array $args = array(), array $capabilities = array( 'aiw_manage' ) ): void {
		$redactor = new SecretRedactor();
		$routes   = new RestRoutes( new UserPermissions( new CapabilityMap( static fn(): array => array() ) ), new ErrorLogLogger( $redactor ) );

		add_action( 'rest_api_init', static fn() => $routes->register( new Route( 'GET', $path, $args, $capabilities, $handler ) ) );

		global $wp_rest_server;
		$wp_rest_server = null;
		rest_get_server();
	}

	/**
	 * Becomes a new user with a role.
	 *
	 * @param string $role Role.
	 */
	private function login( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * Dispatches a GET.
	 *
	 * @param string               $path  Path.
	 * @param array<string, mixed> $query Query arguments.
	 * @return WP_REST_Response
	 */
	private function get( string $path, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $path );
		$request->set_query_params( $query );

		return rest_get_server()->dispatch( $request );
	}
}
