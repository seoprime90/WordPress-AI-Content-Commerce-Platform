<?php
/**
 * Diagnostic and audit storage against real tables (AIW-501).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Settings\Schema;
use Aiw\Contracts\Settings\SettingField;
use Aiw\Contracts\Settings\Settings;
use Aiw\Contracts\Settings\SettingType;
use Aiw\Core\Audit\DatabaseAuditLog;
use Aiw\Core\Database\CoreTables;
use Aiw\Core\Logging\DatabaseLogger;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Logging\SecretRedactor;
use Aiw\Kernel;
use RuntimeException;

/**
 * Covers the database logger, the audit log and the kernel wiring.
 */
final class LoggingTest extends SchemaTestCase {

	/**
	 * Planted secret; it must never reach storage or the error log.
	 */
	private const CANARY = 'CANARY9f3a';

	/**
	 * File receiving error_log() output.
	 *
	 * @var string
	 */
	private $error_log;

	/**
	 * The previous error_log setting.
	 *
	 * @var string
	 */
	private $previous_log;

	/**
	 * Empty core tables and a captured error log.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		foreach ( array( 'jobs', 'audit_log', 'diagnostic_log' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->real_table( 'aiw_' . $table ) ) );
		}
		$this->runner( array( new CoreTables() ), 'core' )->run( 'core' );

		$this->error_log    = (string) tempnam( get_temp_dir(), 'aiw' );
		$this->previous_log = (string) ini_set( 'error_log', $this->error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
	}

	/**
	 * Restores the error log.
	 */
	public function tear_down() {
		ini_set( 'error_log', $this->previous_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		unlink( $this->error_log );

		parent::tear_down();
	}

	/**
	 * An entry is stored redacted, with its user and expiry, and nothing goes to the error log.
	 */
	public function test_an_entry_is_stored_redacted() {
		$user = self::factory()->user->create();
		wp_set_current_user( $user );

		Kernel::container()->get( Logger::class )->log(
			'error',
			'test',
			'request failed at https://x.test/a?key=' . self::CANARY,
			array(
				'api_key' => self::CANARY,
				'nested'  => array( 'password' => self::CANARY ),
				'error'   => new RuntimeException( 'Authorization: Bearer ' . self::CANARY . 'abcdefgh' ),
			)
		);

		$rows = $this->rows( 'diagnostic_log' );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'error', 'test', (string) $user ), array( $rows[0]['level'], $rows[0]['channel'], $rows[0]['user_id'] ) );
		$this->assertStringContainsString( 'request failed', $rows[0]['message'] );
		$this->assertStringContainsString( 'RuntimeException', $rows[0]['context'] );
		$this->assertSame( 14 * DAY_IN_SECONDS, strtotime( $rows[0]['expires_at'] ) - strtotime( $rows[0]['created_at'] ) );
		$this->assertStringNotContainsString( self::CANARY, (string) wp_json_encode( $rows ) );
		$this->assertSame( '', $this->written() );
	}

	/**
	 * Text cut in the middle of a character is still stored.
	 */
	public function test_a_long_multibyte_message_is_stored() {
		Kernel::container()->get( Logger::class )->log( 'error', 'test', 'a' . str_repeat( 'س', 3000 ) );

		$this->assertCount( 1, $this->rows( 'diagnostic_log' ) );
		$this->assertSame( '', $this->written() );
	}

	/**
	 * Without a usable table the redacted line goes to the error log and nothing is thrown.
	 */
	public function test_logging_falls_back_to_the_error_log() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $wpdb->prefix . 'aiw_diagnostic_log' ) );

		ob_start();
		Kernel::container()->get( Logger::class )->log( 'error', 'test', 'request failed', array( 'api_key' => self::CANARY ) );
		$printed = ob_get_clean();

		$this->assertSame( '', $printed );
		$this->assertStringContainsString( 'aiw-platform.test.error: request failed', $this->written() );
		$this->assertStringNotContainsString( self::CANARY, $this->written() );
	}

	/**
	 * A failure anywhere inside the logger stays inside it.
	 */
	public function test_logging_never_throws() {
		$broken = static function () {
			throw new RuntimeException( 'database gone' );
		};

		add_filter( 'query', $broken );
		try {
			Kernel::container()->get( Logger::class )->log( 'error', 'test', 'still here' );
		} finally {
			remove_filter( 'query', $broken );
		}

		$this->assertStringContainsString( 'still here', $this->written() );
	}

	/**
	 * Logging between a caller's query and its use of the result changes nothing for the caller.
	 */
	public function test_logging_leaves_the_callers_query_state() {
		global $wpdb;

		$wpdb->insert_id  = 4321;
		$wpdb->last_error = 'the callers error';

		Kernel::container()->get( Logger::class )->log( 'error', 'test', 'x' );

		$this->assertSame( 4321, $wpdb->insert_id );
		$this->assertSame( 'the callers error', $wpdb->last_error );
	}

	/**
	 * Debug entries are stored only in debug mode.
	 */
	public function test_debug_entries_need_debug_mode() {
		$redactor = new SecretRedactor();
		$logger   = new DatabaseLogger( $redactor, new ErrorLogLogger( $redactor ), false );

		$logger->log( 'debug', 'test', 'detail' );

		$this->assertSame( array(), $this->rows( 'diagnostic_log' ) );
	}

	/**
	 * An audit record holds who, what and the redacted values.
	 */
	public function test_an_audit_record_is_stored_redacted() {
		Kernel::container()->get( AuditLog::class )->record(
			7,
			'settings.updated',
			new ObjectRef( 'settings', 'demo' ),
			array( 'limit' => 1 ),
			array(
				'limit'   => 2,
				'api_key' => self::CANARY,
			)
		);

		$rows = $this->rows( 'audit_log' );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( '7', 'settings.updated', 'settings', 'demo' ), array( $rows[0]['actor_id'], $rows[0]['action'], $rows[0]['object_type'], $rows[0]['object_id'] ) );
		$this->assertSame( '{"limit":1}', $rows[0]['before'] );
		$this->assertStringContainsString( '"limit":2', $rows[0]['after'] );
		$this->assertStringNotContainsString( self::CANARY, (string) wp_json_encode( $rows ) );
	}

	/**
	 * A value the database would cut is refused: WordPress turns off strict mode.
	 */
	public function test_an_audit_value_that_would_be_cut_is_refused() {
		$audit = new DatabaseAuditLog( new SecretRedactor() );

		foreach ( array( array( str_repeat( 'a', 65 ), 'settings', 'demo' ), array( 'a', str_repeat( 't', 41 ), 'demo' ), array( 'a', 'settings', str_repeat( 'i', 192 ) ) ) as list( $action, $type, $id ) ) {
			try {
				$audit->record( 1, $action, new ObjectRef( $type, $id ) );
				$this->fail( 'accepted' );
			} catch ( RuntimeException $error ) {
				$this->assertSame( array(), $this->rows( 'audit_log' ) );
			}
		}
	}

	/**
	 * A settings change made through the kernel is audited.
	 */
	public function test_a_settings_change_is_audited() {
		$this->assertTrue( $this->change_setting( 'aiw501a', 2 ) );

		$rows = $this->rows( 'audit_log' );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'aiw501a', $rows[0]['object_id'] );
	}

	/**
	 * When the record cannot be written the setting is not changed.
	 */
	public function test_a_failed_audit_write_stops_the_change() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $wpdb->prefix . 'aiw_audit_log' ) );

		ob_start();
		$saved   = $this->change_setting( 'aiw501b', 2 );
		$printed = ob_get_clean();

		$this->assertFalse( $saved );
		$this->assertFalse( get_option( 'aiw_aiw501b_settings' ) );
		$this->assertSame( '', $printed );
	}

	/**
	 * Declares and changes one setting as an administrator, through the kernel's services.
	 *
	 * @param string $module Unused module id; a declaration cannot be repeated.
	 * @param int    $value  New value.
	 * @return bool False when the change was refused.
	 */
	private function change_setting( $module, $value ) {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		Kernel::grant_capabilities();

		$settings = Kernel::container()->get( Settings::class );
		$settings->declare( $module, new Schema( array( new SettingField( 'limit', SettingType::Integer, 1 ) ), 'aiw_manage' ) );

		try {
			$settings->update( $module, array( 'limit' => $value ), $admin );
		} catch ( RuntimeException $error ) {
			return false;
		}

		return true;
	}

	/**
	 * Everything in a table.
	 *
	 * @param string $table Short name.
	 * @return array<int, array<string, string|null>>
	 */
	private function rows( $table ) {
		global $wpdb;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $wpdb->prefix . 'aiw_' . $table ), ARRAY_A );
	}

	/**
	 * What reached error_log().
	 *
	 * @return string
	 */
	private function written() {
		return (string) file_get_contents( $this->error_log );
	}
}
