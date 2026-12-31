<?php
/**
 * The /skills routes, through the kernel (AIW2-304).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Core\Permissions\CapabilityGrants;
use Aiw\Core\Permissions\CapabilityMap;
use Aiw\Modules\Skills\SkillVersionsTable;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Import, validate, preview, activate, roll back, switch off, export and delete.
 */
final class SkillRoutesTest extends WP_UnitTestCase {

	/**
	 * A server, the table and an administrator.
	 */
	public function set_up() {
		global $wp_rest_server;

		parent::set_up();

		// Other tests drop every table of ours. This is real DDL, so it comes before any data.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		( new SkillVersionsTable() )->up( new WpSchemaBuilder() );
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		( new CapabilityGrants() )->apply( CapabilityMap::CORE );

		$wp_rest_server = null;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Forgets the server.
	 */
	public function tear_down() {
		global $wp_rest_server;

		$wp_rest_server = null;
		parent::tear_down();
	}

	/**
	 * Dispatches a request.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Path under aiw/v1.
	 * @param array<string, mixed> $body   Arguments.
	 * @return WP_REST_Response
	 */
	private function call( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/aiw/v1' . $path );

		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} elseif ( $body ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A Persian Skill file.
	 *
	 * @param string $body Body.
	 * @return string
	 */
	private function file( string $body ): string {
		return "---\nskill: 1\nid: tone\nname: لحن فارسی\ntype: global\nlanguage: fa\ntasks: [content.*]\n---\n## لحن {#tone}\n$body\n";
	}

	/**
	 * The journey of a Skill, with Persian text unchanged from import to export.
	 */
	public function test_a_skill_from_import_to_deletion() {
		$source = $this->file( 'ساده، دقیق و «بی‌اغراق» — ۱۲۳ \\ <script>' );

		$this->assertTrue( $this->call( 'POST', '/skills/validate', array( 'source' => $source ) )->get_data()['valid'] );
		$saved = $this->call( 'POST', '/skills', array( 'source' => $source ) )->get_data();
		$one   = '/skills/' . $saved['skill'];
		$case  = array(
			'task'     => 'content.draft',
			'language' => 'fa',
		);

		$this->assertSame( $source, $this->call( 'GET', "$one/versions/1" )->get_data()['source'] );

		// A draft can be previewed before it is live.
		$this->assertSame( '', $this->call( 'POST', '/skills/preview', $case )->get_data()['instructions'] );
		$this->assertStringContainsString(
			'بی‌اغراق',
			$this->call(
				'POST',
				'/skills/preview',
				$case + array(
					'skill'   => $saved['skill'],
					'version' => 1,
				)
			)->get_data()['instructions']
		);

		$this->assertSame( 1, $this->call( 'POST', "$one/activate", array( 'version' => 1 ) )->get_data()['active_version'] );
		$this->assertStringContainsString( 'بی‌اغراق', $this->call( 'POST', '/skills/preview', $case )->get_data()['instructions'] );

		$this->assertSame( 2, $this->call( 'POST', "$one/versions", array( 'source' => $this->file( 'تازه.' ) ) )->get_data()['version'] );
		$this->assertStringContainsString(
			'تازه',
			$this->call(
				'POST',
				'/skills/preview',
				$case + array(
					'skill'   => $saved['skill'],
					'version' => 2,
				)
			)->get_data()['instructions']
		);

		$list = $this->call( 'GET', '/skills' );
		$this->assertSame( '1', $list->get_headers()['X-WP-Total'] );
		$row = $list->get_data()[0];
		$this->assertSame( array( 'لحن فارسی', 'tone', 'global', 'fa', 1, 2, true ), array( $row['name'], $row['skill_id'], $row['type'], $row['language'], $row['active_version'], $row['latest_version'], $row['enabled'] ) );
		$this->assertSame( array( 2, 1 ), array_column( $this->call( 'GET', "$one/versions" )->get_data(), 'version' ) );

		$this->assertFalse( $this->call( 'PUT', "$one/enabled", array( 'enabled' => false ) )->get_data()['enabled'] );
		$this->assertSame( '', $this->call( 'POST', '/skills/preview', $case )->get_data()['instructions'] );

		$this->assertTrue( $this->call( 'DELETE', $one )->get_data()['deleted'] );
		$this->assertSame( 404, $this->call( 'GET', $one )->get_status() );
		$this->assertSame( array(), $this->call( 'GET', '/skills' )->get_data() );
	}

	/**
	 * Refusals have stable codes, and a broken draft says why.
	 */
	public function test_refusals() {
		$saved = $this->call( 'POST', '/skills', array( 'source' => 'no header' ) )->get_data();
		$this->assertFalse( $saved['valid'] );
		$this->assertNotEmpty( $saved['errors'] );

		$activate = $this->call( 'POST', '/skills/' . $saved['skill'] . '/activate', array( 'version' => 1 ) );
		$this->assertSame( array( 422, 'aiw_skill_invalid' ), array( $activate->get_status(), $activate->get_data()['code'] ) );
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'/skills/preview',
				array(
					'task'     => 'content.draft',
					'language' => 'fa',
					'skill'    => 1,
				)
			)->get_status()
		);
		// Within the character limit but over the byte limit.
		$this->assertSame( 422, $this->call( 'POST', '/skills', array( 'source' => str_repeat( 'ا', 20000 ) ) )->get_status() );
	}

	/**
	 * Without aiw_manage_skills nothing can be read, created, activated or imported.
	 */
	public function test_only_skill_managers() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		foreach ( array(
			array( 'GET', '/skills', array() ),
			array( 'POST', '/skills', array( 'source' => 'x' ) ),
			array( 'POST', '/skills/validate', array( 'source' => 'x' ) ),
			array(
				'POST',
				'/skills/preview',
				array(
					'task'     => 'a.b',
					'language' => 'fa',
				),
			),
			array( 'GET', '/skills/1', array() ),
			array( 'DELETE', '/skills/1', array() ),
			array( 'GET', '/skills/1/versions', array() ),
			array( 'POST', '/skills/1/versions', array( 'source' => 'x' ) ),
			array( 'GET', '/skills/1/versions/1', array() ),
			array( 'POST', '/skills/1/activate', array( 'version' => 1 ) ),
			array( 'PUT', '/skills/1/enabled', array( 'enabled' => true ) ),
		) as list( $method, $path, $body ) ) {
			$this->assertSame( 403, $this->call( $method, $path, $body )->get_status(), "$method $path" );
		}
	}
}
