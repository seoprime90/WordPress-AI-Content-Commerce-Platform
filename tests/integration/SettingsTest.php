<?php
/**
 * Settings against real options, users and capabilities.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;
use Aiw\Contracts\Exception\Forbidden;
use Aiw\Contracts\Exception\InvalidSetting;
use Aiw\Contracts\Logging\Redactor;
use Aiw\Contracts\Permissions\Permissions;
use Aiw\Contracts\Settings\Schema;
use Aiw\Contracts\Settings\SettingField;
use Aiw\Contracts\Settings\Settings;
use Aiw\Contracts\Settings\SettingType;
use Aiw\Core\Logging\ErrorLogLogger;
use Aiw\Core\Settings\OptionSettings;
use Aiw\Kernel;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers defaults, persistence, refusal, permissions and auditing.
 */
final class SettingsTest extends WP_UnitTestCase {

	/**
	 * A value that must not show up anywhere.
	 */
	private const CANARY = 'sk-canary000111222333444555';

	/**
	 * Administrator id.
	 *
	 * @var int
	 */
	private $admin = 0;

	/**
	 * Where PHP errors go during the test.
	 *
	 * @var string
	 */
	private $log_file = '';

	/**
	 * Previous error log target.
	 *
	 * @var string
	 */
	private $previous_log = '';

	/**
	 * Makes an administrator and captures the error log.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->admin        = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->log_file     = (string) tempnam( sys_get_temp_dir(), 'aiw' );
		$this->previous_log = (string) ini_set( 'error_log', $this->log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky
	}

	/**
	 * Restores the error log.
	 */
	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		unlink( $this->log_file );
		wp_set_current_user( 0 );
		parent::tear_down();
		// The uninstall test removes grants; reload roles from the restored database.
		wp_cache_flush();
		wp_roles()->for_site();
	}

	/**
	 * A service with one declared module.
	 *
	 * @param AuditLog|null $audit    Audit log.
	 * @param bool          $autoload Autoload flag.
	 */
	private function settings( ?AuditLog $audit = null, bool $autoload = true ): OptionSettings {
		$services = Kernel::container();
		$settings = new OptionSettings(
			$services->get( Permissions::class ),
			$services->get( Redactor::class ),
			new ErrorLogLogger( $services->get( Redactor::class ) ),
			$audit
		);
		$settings->declare(
			'demo',
			new Schema(
				array(
					new SettingField( 'title', SettingType::Text, 'Hello' ),
					new SettingField( 'limit', SettingType::Integer, 5, min: 1, max: 10 ),
					new SettingField( 'enabled', SettingType::Boolean, false ),
					new SettingField( 'languages', SettingType::TextList, array( 'en' ) ),
				),
				'aiw_manage',
				$autoload
			)
		);

		return $settings;
	}

	/**
	 * An audit log that remembers, or fails when told to.
	 */
	private function audit(): AuditLog {
		return new class() implements AuditLog {
			/**
			 * Records written.
			 *
			 * @var array<int, array<int, mixed>>
			 */
			public $records = array();

			/**
			 * Whether to fail.
			 *
			 * @var bool
			 */
			public $fails = false;

			/**
			 * Remembers one record.
			 *
			 * @param int                  $actor_id Acting user.
			 * @param string               $action  What happened.
			 * @param ObjectRef            $target  The object.
			 * @param array<string, mixed> $before  Before.
			 * @param array<string, mixed> $after   After.
			 * @throws RuntimeException When told to fail.
			 */
			public function record( int $actor_id, string $action, ObjectRef $target, array $before = array(), array $after = array() ): void {
				if ( $this->fails ) {
					throw new RuntimeException( 'audit down' );
				}
				$this->records[] = array( $actor_id, $action, $target->type, $target->id, $before, $after );
			}
		};
	}

	/**
	 * Unset settings answer with their defaults and nothing is written.
	 */
	public function test_defaults(): void {
		$settings = $this->settings();

		$this->assertSame( 'Hello', $settings->get( 'demo', 'title' ) );
		$this->assertSame( 5, $settings->get( 'demo', 'limit' ) );
		$this->assertFalse( $settings->get( 'demo', 'enabled' ) );
		$this->assertSame( array( 'en' ), $settings->get( 'demo', 'languages' ) );
		$this->assertFalse( get_option( 'aiw_demo_settings' ) );
	}

	/**
	 * Saved values keep their types, and later changes leave the others alone.
	 */
	public function test_persistence(): void {
		$this->settings()->update(
			'demo',
			array(
				'title'     => 'سلام "x" \\ <b>',
				'limit'     => 7,
				'enabled'   => true,
				'languages' => array( 'fa', 'en' ),
			),
			$this->admin
		);
		$this->settings()->update( 'demo', array( 'limit' => 2 ), $this->admin );
		wp_cache_flush();

		$fresh = $this->settings();
		$this->assertSame( 'سلام "x" \\ <b>', $fresh->get( 'demo', 'title' ) );
		$this->assertSame( 2, $fresh->get( 'demo', 'limit' ) );
		$this->assertTrue( $fresh->get( 'demo', 'enabled' ) );
		$this->assertSame( array( 'fa', 'en' ), $fresh->get( 'demo', 'languages' ) );
	}

	/**
	 * The schema decides whether the option loads on every request.
	 */
	public function test_autoload_flag(): void {
		$this->settings( null, false )->update( 'demo', array( 'limit' => 2 ), $this->admin );
		wp_cache_flush();
		$this->assertArrayNotHasKey( 'aiw_demo_settings', wp_load_alloptions() );

		delete_option( 'aiw_demo_settings' );
		$this->settings()->update( 'demo', array( 'limit' => 2 ), $this->admin );
		wp_cache_flush();
		$this->assertArrayHasKey( 'aiw_demo_settings', wp_load_alloptions() );
	}

	/**
	 * One bad entry refuses the whole change.
	 */
	public function test_invalid_input_is_refused_whole(): void {
		$settings = $this->settings();

		try {
			$settings->update(
				'demo',
				array(
					'title'   => 'kept out',
					'limit'   => 99,
					'enabled' => 'yes',
				),
				$this->admin
			);
			$this->fail( 'Accepted.' );
		} catch ( InvalidSetting $error ) {
			$this->assertSame( array( 'limit', 'enabled' ), $error->fields );
		}

		$this->assertFalse( get_option( 'aiw_demo_settings' ) );
	}

	/**
	 * Unknown keys and modules are refused without repeating them.
	 */
	public function test_unknown_is_refused_without_echo(): void {
		$settings = $this->settings();

		$attempts = array(
			fn() => $settings->update( 'demo', array( self::CANARY => 'x' ), $this->admin ),
			fn() => $settings->update( 'demo', array( 'limit' => self::CANARY ), $this->admin ),
			fn() => $settings->update( self::CANARY, array(), $this->admin ),
			fn() => $settings->get( 'demo', self::CANARY ),
			fn() => $settings->declare( 'demo', new Schema( array() ) ),
			fn() => $settings->declare( 'Bad Id', new Schema( array() ) ),
		);

		foreach ( $attempts as $attempt ) {
			try {
				$attempt();
				$this->fail( 'Accepted.' );
			} catch ( InvalidSetting $error ) {
				$this->assertStringNotContainsString( 'canary', $error->getMessage() . implode( $error->fields ) );
			}
		}

		$this->assertStringNotContainsString( 'canary', (string) file_get_contents( $this->log_file ) );
		$this->assertFalse( get_option( 'aiw_demo_settings' ) );
	}

	/**
	 * Only the given user's capability counts.
	 */
	public function test_permissions(): void {
		$settings   = $this->settings();
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->admin );

		foreach ( array( 0, $subscriber, 999999 ) as $actor ) {
			try {
				$settings->update( 'demo', array( 'limit' => 2 ), $actor );
				$this->fail( 'Accepted.' );
			} catch ( Forbidden $error ) {
				$this->assertSame( 'Permission denied.', $error->getMessage() );
			}
		}
		$this->assertFalse( get_option( 'aiw_demo_settings' ) );

		// The capability is the schema's: one does not stand in for the other.
		$settings->declare( 'ai', new Schema( array( new SettingField( 'on', SettingType::Boolean, false ) ), 'aiw_manage_ai' ) );
		get_userdata( $subscriber )->add_cap( 'aiw_manage' );
		$this->expectException( Forbidden::class );
		$settings->update( 'ai', array( 'on' => true ), $subscriber );
	}

	/**
	 * What other code put into the option is not served, and nothing of it is logged.
	 */
	public function test_malformed_storage(): void {
		$settings = $this->settings();

		update_option( 'aiw_demo_settings', self::CANARY );
		$this->assertSame( 5, $settings->get( 'demo', 'limit' ) );

		update_option(
			'aiw_demo_settings',
			array(
				'limit'  => self::CANARY,
				'title'  => 'fine',
				'legacy' => 'from an older version',
			)
		);
		$this->assertSame( 5, $settings->get( 'demo', 'limit' ) );
		$this->assertSame( 'fine', $settings->get( 'demo', 'title' ) );

		$settings->update( 'demo', array( 'enabled' => true ), $this->admin );
		$this->assertSame(
			array(
				'title'   => 'fine',
				'legacy'  => 'from an older version',
				'enabled' => true,
			),
			get_option( 'aiw_demo_settings' )
		);

		$log = (string) file_get_contents( $this->log_file );
		$this->assertStringContainsString( 'A stored value is invalid', $log );
		$this->assertStringNotContainsString( 'canary', $log );
	}

	/**
	 * Changes are recorded with safe values, and an unchanged save is not.
	 */
	public function test_audit(): void {
		$audit    = $this->audit();
		$settings = $this->settings( $audit );

		$settings->update( 'demo', array( 'title' => self::CANARY ), $this->admin );
		$settings->update( 'demo', array( 'title' => self::CANARY ), $this->admin );

		$this->assertCount( 1, $audit->records );
		$this->assertSame( array( $this->admin, 'settings.updated', 'settings', 'demo' ), array_slice( $audit->records[0], 0, 4 ) );
		$this->assertStringNotContainsString( 'canary', (string) wp_json_encode( $audit->records ) );
	}

	/**
	 * A change that cannot be recorded does not happen.
	 */
	public function test_failed_audit_stops_the_change(): void {
		$audit        = $this->audit();
		$audit->fails = true;

		try {
			$this->settings( $audit )->update( 'demo', array( 'limit' => 2 ), $this->admin );
			$this->fail( 'Saved.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'audit down', $error->getMessage() );
		}

		$this->assertFalse( get_option( 'aiw_demo_settings' ) );
	}

	/**
	 * The kernel serves one shared instance.
	 */
	public function test_kernel_binding(): void {
		$settings = Kernel::container()->get( Settings::class );

		$this->assertInstanceOf( OptionSettings::class, $settings );
		$this->assertSame( $settings, Kernel::container()->get( Settings::class ) );
	}

	/**
	 * Settings are removed with the plugin only when the owner chose that.
	 */
	public function test_uninstall(): void {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'aiw-platform/aiw-platform.php' );
		$this->settings()->update( 'demo', array( 'limit' => 2 ), $this->admin );
		update_option( 'aiwx_other_settings', 'not ours' );

		include AIW_PLUGIN_DIR . 'uninstall.php';
		$this->assertNotFalse( get_option( 'aiw_demo_settings' ) );

		update_option( 'aiw_remove_data_on_uninstall', 1 );
		include AIW_PLUGIN_DIR . 'uninstall.php';
		$this->assertFalse( get_option( 'aiw_demo_settings' ) );
		$this->assertSame( 'not ours', get_option( 'aiwx_other_settings' ) );
	}
}
