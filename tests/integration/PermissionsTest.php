<?php
/**
 * Grants and checks against real WordPress roles and users.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Exception\Forbidden;
use Aiw\Contracts\Permissions\Permissions;
use Aiw\Core\Container\ServiceContainer;
use Aiw\Core\Modules\ModuleRunner;
use Aiw\Core\Permissions\CapabilityGrants;
use Aiw\Core\Permissions\CapabilityMap;
use Aiw\Core\Permissions\UserPermissions;
use Aiw\Kernel;
use Aiw\Tests\Fixtures\FixtureModule;
use RuntimeException;
use WP_UnitTestCase;

/**
 * Covers the role matrix, removed grants and object checks.
 */
final class PermissionsTest extends WP_UnitTestCase {

	/**
	 * A grant that no real role has, so each test starts it from nothing.
	 */
	private const EXTRA = array( 'aiw_extra' => array( 'aiw_late' ) );

	/**
	 * Whether this test added the role WooCommerce would provide.
	 *
	 * @var bool
	 */
	private $added_shop_manager = false;

	/**
	 * Provides the shop manager role and grants from a clean record.
	 */
	public function set_up(): void {
		parent::set_up();

		if ( null === get_role( 'shop_manager' ) ) {
			add_role( 'shop_manager', 'Shop manager', array( 'read' => true ) );
			$this->added_shop_manager = true;
		}

		( new CapabilityGrants() )->apply( CapabilityMap::CORE );
	}

	/**
	 * The database is rolled back; the roles held in memory are reloaded to match.
	 */
	public function tear_down(): void {
		if ( $this->added_shop_manager ) {
			remove_role( 'shop_manager' );
		}

		parent::tear_down();
		// The options cache still holds what was rolled back.
		wp_cache_flush();
		wp_roles()->for_site();
		wp_set_current_user( 0 );
	}

	/**
	 * The service the kernel binds.
	 */
	private function permissions(): Permissions {
		return Kernel::container()->get( Permissions::class );
	}

	/**
	 * Makes a user with the role.
	 *
	 * @param string $role Role slug.
	 */
	private function user( string $role ): int {
		return self::factory()->user->create( array( 'role' => $role ) );
	}

	/**
	 * Every role and capability pair answers as the matrix says.
	 */
	public function test_role_matrix(): void {
		$this->assertSame( 30, has_action( 'init', array( Kernel::class, 'grant_capabilities' ) ) );

		foreach ( array( 'administrator', 'editor', 'shop_manager', 'author', 'contributor', 'subscriber' ) as $role ) {
			$user = $this->user( $role );

			foreach ( CapabilityMap::CORE as $capability => $roles ) {
				$this->assertSame( in_array( $role, $roles, true ), $this->permissions()->allows( $user, $capability ), "$role $capability" );
			}
		}
	}

	/**
	 * The answer is about the given user, whoever is signed in.
	 */
	public function test_checks_the_given_user_only(): void {
		$admin      = $this->user( 'administrator' );
		$subscriber = $this->user( 'subscriber' );

		wp_set_current_user( $admin );
		$this->assertFalse( $this->permissions()->allows( $subscriber, 'aiw_manage' ) );
		$this->assertFalse( $this->permissions()->allows( 0, 'aiw_manage' ) );

		wp_set_current_user( $subscriber );
		$this->assertTrue( $this->permissions()->allows( $admin, 'aiw_manage' ) );
		$this->assertSame( $subscriber, get_current_user_id() );
	}

	/**
	 * Unknown users, deleted users and unknown capabilities are refused.
	 */
	public function test_unknown_is_refused(): void {
		$admin = $this->user( 'administrator' );
		get_userdata( $admin )->add_cap( 'aiw_made_up' );

		$this->assertFalse( $this->permissions()->allows( $admin, 'aiw_made_up' ) );
		$this->assertFalse( $this->permissions()->allows( $admin, '' ) );
		$this->assertFalse( $this->permissions()->allows( -1, 'aiw_manage' ) );
		$this->assertFalse( $this->permissions()->allows( 999999, 'aiw_manage' ) );

		self::delete_user( $admin );
		$this->assertFalse( $this->permissions()->allows( $admin, 'aiw_manage' ) );
	}

	/**
	 * What the owner takes away stays away, and granting again changes nothing.
	 */
	public function test_removed_grants_are_not_added_again(): void {
		$editor = $this->user( 'editor' );
		get_role( 'editor' )->remove_cap( 'aiw_use_ai' );

		( new CapabilityGrants() )->apply( CapabilityMap::CORE );
		Kernel::grant_capabilities();
		Kernel::activate();

		$this->assertFalse( $this->permissions()->allows( $editor, 'aiw_use_ai' ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'aiw_use_ai' ) );
	}

	/**
	 * A role that appears later gets its grants then; an explicit refusal on a role is kept.
	 */
	public function test_later_roles_and_explicit_refusals(): void {
		add_role( 'aiw_late', 'Late', array() );
		add_role( 'aiw_denied', 'Denied', array( 'aiw_extra' => false ) );
		$grants = new CapabilityGrants();

		$grants->apply( array( 'aiw_extra' => array( 'aiw_missing', 'aiw_late', 'aiw_denied' ) ) );
		$this->assertTrue( get_role( 'aiw_late' )->has_cap( 'aiw_extra' ) );
		$this->assertFalse( get_role( 'aiw_denied' )->has_cap( 'aiw_extra' ) );
		$this->assertSame(
			array(
				'aiw_late'   => 'granted',
				'aiw_denied' => 'granted',
			),
			get_option( CapabilityGrants::OPTION )['aiw_extra']
		);

		add_role( 'aiw_missing', 'Missing', array() );
		$grants->apply( array( 'aiw_extra' => array( 'aiw_missing' ) ) );
		$this->assertTrue( get_role( 'aiw_missing' )->has_cap( 'aiw_extra' ) );
	}

	/**
	 * A damaged record grants nothing, because removed grants can no longer be told apart.
	 */
	public function test_damaged_record_grants_nothing(): void {
		get_role( 'editor' )->remove_cap( 'aiw_use_ai' );
		update_option( CapabilityGrants::OPTION, 'damaged' );

		( new CapabilityGrants() )->apply( CapabilityMap::CORE );

		$this->assertFalse( get_role( 'editor' )->has_cap( 'aiw_use_ai' ) );
	}

	/**
	 * A capability that could not be saved on the role stays pending and is finished later.
	 */
	public function test_failed_role_write_is_retried(): void {
		add_role( 'aiw_late', 'Late', array() );
		$refuse = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_' . wp_roles()->role_key, $refuse, 10, 2 );

		( new CapabilityGrants() )->apply( self::EXTRA );
		$this->assertSame( 'pending', $this->state() );

		remove_filter( 'pre_update_option_' . wp_roles()->role_key, $refuse );
		$this->next_request();
		$this->assertFalse( get_role( 'aiw_late' )->has_cap( 'aiw_extra' ) );

		( new CapabilityGrants() )->apply( self::EXTRA );
		$this->assertTrue( get_role( 'aiw_late' )->has_cap( 'aiw_extra' ) );
		$this->assertSame( 'granted', $this->state() );
	}

	/**
	 * A run that dies between recording and saving the role is finished by the next one.
	 */
	public function test_interrupted_before_role_write(): void {
		add_role( 'aiw_late', 'Late', array() );
		$this->interrupt( wp_roles()->role_key, 1 );
		$this->assertSame( 'pending', $this->state() );
		$this->assertFalse( get_role( 'aiw_late' )->has_cap( 'aiw_extra' ) );

		( new CapabilityGrants() )->apply( self::EXTRA );
		$this->assertTrue( get_role( 'aiw_late' )->has_cap( 'aiw_extra' ) );
		$this->assertSame( 'granted', $this->state() );
	}

	/**
	 * A run that dies after saving the role is confirmed by the next one, and a removal then sticks.
	 */
	public function test_interrupted_before_confirmation(): void {
		add_role( 'aiw_late', 'Late', array() );
		$this->interrupt( CapabilityGrants::OPTION, 2 );
		$this->assertSame( 'pending', $this->state() );
		$this->assertTrue( get_role( 'aiw_late' )->has_cap( 'aiw_extra' ) );

		( new CapabilityGrants() )->apply( self::EXTRA );
		$this->assertSame( 'granted', $this->state() );

		get_role( 'aiw_late' )->remove_cap( 'aiw_extra' );
		( new CapabilityGrants() )->apply( self::EXTRA );
		( new CapabilityGrants() )->apply( self::EXTRA );
		$this->assertFalse( get_role( 'aiw_late' )->has_cap( 'aiw_extra' ) );
	}

	/**
	 * If the intention cannot be recorded, the role is left alone until it can.
	 */
	public function test_failed_record_write_grants_nothing(): void {
		add_role( 'aiw_late', 'Late', array() );
		$refuse = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_' . CapabilityGrants::OPTION, $refuse, 10, 2 );

		( new CapabilityGrants() )->apply( self::EXTRA );
		$this->assertFalse( get_role( 'aiw_late' )->has_cap( 'aiw_extra' ) );

		remove_filter( 'pre_update_option_' . CapabilityGrants::OPTION, $refuse );
		( new CapabilityGrants() )->apply( self::EXTRA );
		$this->assertTrue( get_role( 'aiw_late' )->has_cap( 'aiw_extra' ) );
	}

	/**
	 * With nothing outstanding a normal request runs no query and writes nothing.
	 */
	public function test_settled_grants_cost_nothing(): void {
		global $wpdb;

		Kernel::grant_capabilities();
		$queries = $wpdb->num_queries;

		Kernel::grant_capabilities();

		$this->assertSame( $queries, $wpdb->num_queries );
	}

	/**
	 * The kernel's request hook grants a role that appears after activation, such as WooCommerce's.
	 */
	public function test_role_available_later(): void {
		delete_option( CapabilityGrants::OPTION );
		remove_role( 'shop_manager' );
		Kernel::grant_capabilities();
		$this->assertArrayNotHasKey( 'shop_manager', get_option( CapabilityGrants::OPTION )['aiw_use_ai'] );

		add_role( 'shop_manager', 'Shop manager', array() );
		Kernel::grant_capabilities();

		foreach ( array( 'aiw_use_ai', 'aiw_import_products', 'aiw_approve_product_changes' ) as $capability ) {
			$this->assertTrue( get_role( 'shop_manager' )->has_cap( $capability ), $capability );
		}
		$this->assertFalse( get_role( 'shop_manager' )->has_cap( 'aiw_manage' ) );
	}

	/**
	 * A module's capability is granted when the module first runs, and a removal survives
	 * disabling and enabling it.
	 */
	public function test_module_grants(): void {
		$disabled = array( 'extra' );
		$start    = static function () use ( &$disabled ): CapabilityMap {
			$runner = new ModuleRunner( new ServiceContainer(), static fn() => $disabled, static fn() => true, '7.0' );
			$runner->add( new FixtureModule( 'extra', null, '', 1, array( 'aiw_extra' => array( 'editor' ) ) ) );
			$runner->register_all();
			$runner->boot_all();

			$map = new CapabilityMap( $runner->declared_capabilities( ... ) );
			( new CapabilityGrants() )->apply( $map->all() );
			return $map;
		};
		$editor   = $this->user( 'editor' );

		$start();
		$this->assertFalse( get_role( 'editor' )->has_cap( 'aiw_extra' ) );

		$disabled = array();
		$this->assertTrue( ( new UserPermissions( $start() ) )->allows( $editor, 'aiw_extra' ) );

		get_role( 'editor' )->remove_cap( 'aiw_extra' );
		$disabled = array( 'extra' );
		$start();
		$disabled = array();
		$start();
		$this->assertFalse( get_role( 'editor' )->has_cap( 'aiw_extra' ) );
	}

	/**
	 * Publishing needs both access to the post and the right to publish, as WordPress maps them.
	 */
	public function test_publishing(): void {
		$author      = $this->user( 'author' );
		$other       = $this->user( 'author' );
		$contributor = $this->user( 'contributor' );
		$own         = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
			)
		);
		$contributed = self::factory()->post->create(
			array(
				'post_author' => $contributor,
				'post_status' => 'draft',
			)
		);

		$this->assertTrue( $this->permissions()->allows( $author, 'publish_post', $own ) );
		// WordPress alone would allow this one.
		$this->assertTrue( user_can( $other, 'publish_post', $own ) );
		$this->assertFalse( $this->permissions()->allows( $other, 'publish_post', $own ) );
		$this->assertTrue( $this->permissions()->allows( $contributor, 'edit_post', $contributed ) );
		$this->assertFalse( $this->permissions()->allows( $contributor, 'publish_post', $contributed ) );
	}

	/**
	 * A post type with its own capabilities is judged by those, for editors and administrators too.
	 */
	public function test_publishing_follows_the_post_type(): void {
		register_post_type(
			'aiw_book',
			array(
				'capability_type' => 'aiw_book',
				'map_meta_cap'    => true,
			)
		);
		$editor = $this->user( 'editor' );
		$admin  = $this->user( 'administrator' );
		$book   = self::factory()->post->create(
			array(
				'post_type'   => 'aiw_book',
				'post_status' => 'draft',
			)
		);

		$this->assertFalse( $this->permissions()->allows( $editor, 'publish_post', $book ) );
		$this->assertFalse( $this->permissions()->allows( $admin, 'publish_post', $book ) );

		get_role( 'editor' )->add_cap( 'edit_others_aiw_books' );
		$editor = $this->user( 'editor' );
		$this->assertFalse( $this->permissions()->allows( $editor, 'publish_post', $book ) );

		get_role( 'editor' )->add_cap( 'publish_aiw_books' );
		$editor = $this->user( 'editor' );
		$this->assertTrue( $this->permissions()->allows( $editor, 'publish_post', $book ) );

		unregister_post_type( 'aiw_book' );
	}

	/**
	 * Recorded state of the extra grant.
	 */
	private function state(): ?string {
		return get_option( CapabilityGrants::OPTION )['aiw_extra']['aiw_late'] ?? null;
	}

	/**
	 * Reloads roles from what was saved, as a new request does.
	 */
	private function next_request(): void {
		wp_roles()->for_site();
	}

	/**
	 * Runs a grant that dies just before the given write of an option.
	 *
	 * @param string $option Option name.
	 * @param int    $write  Which write of it fails, counting from one.
	 */
	private function interrupt( string $option, int $write ): void {
		$count = 0;
		$die   = static function ( $value ) use ( &$count, $write ) {
			if ( ++$count === $write ) {
				throw new RuntimeException( 'interrupted' );
			}
			return $value;
		};
		add_filter( 'pre_update_option_' . $option, $die );

		try {
			( new CapabilityGrants() )->apply( self::EXTRA );
			$this->fail( 'The run was not interrupted.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'interrupted', $error->getMessage() );
		}

		remove_filter( 'pre_update_option_' . $option, $die );
		$this->next_request();
	}

	/**
	 * Posts are checked one by one: authors reach their own, editors reach all.
	 */
	public function test_post_ownership(): void {
		$owner  = $this->user( 'author' );
		$other  = $this->user( 'author' );
		$editor = $this->user( 'editor' );
		$post   = self::factory()->post->create(
			array(
				'post_author' => $owner,
				'post_status' => 'draft',
			)
		);

		foreach ( array( 'edit_post', 'publish_post' ) as $capability ) {
			$this->assertTrue( $this->permissions()->allows( $owner, $capability, $post ), $capability );
			$this->assertFalse( $this->permissions()->allows( $other, $capability, $post ), $capability );
			$this->assertTrue( $this->permissions()->allows( $editor, $capability, $post ), $capability );
		}
	}

	/**
	 * Checks that cannot be verified are refused, even for an administrator.
	 */
	public function test_invalid_object_checks_are_refused(): void {
		$admin = $this->user( 'administrator' );
		$post  = self::factory()->post->create();
		$lost  = self::factory()->post->create( array( 'post_type' => 'aiw_gone' ) );

		$this->assertFalse( $this->permissions()->allows( $admin, 'edit_post' ) );
		$this->assertFalse( $this->permissions()->allows( $admin, 'edit_post', 0 ) );
		$this->assertFalse( $this->permissions()->allows( $admin, 'edit_post', 999999 ) );
		$this->assertFalse( $this->permissions()->allows( $admin, 'edit_post', $lost ) );
		$this->assertFalse( $this->permissions()->allows( $admin, 'edit_product', $post ) );
		$this->assertFalse( $this->permissions()->allows( $admin, 'manage_options', $post ) );
		$this->assertFalse( $this->permissions()->allows( $admin, 'aiw_manage', $post ) );
		$this->assertTrue( $this->permissions()->allows( $admin, 'edit_posts' ) );
	}

	/**
	 * Product checks need the product type, and follow its capabilities.
	 */
	public function test_product_objects(): void {
		$registered = false;

		if ( ! post_type_exists( 'product' ) ) {
			register_post_type(
				'product',
				array(
					'capability_type' => 'product',
					'map_meta_cap'    => true,
				)
			);
			$registered = true;

			foreach ( array( 'edit_products', 'edit_others_products', 'edit_published_products' ) as $capability ) {
				get_role( 'shop_manager' )->add_cap( $capability );
			}
		}

		$manager = $this->user( 'shop_manager' );
		$editor  = $this->user( 'editor' );
		$product = self::factory()->post->create( array( 'post_type' => 'product' ) );

		$this->assertTrue( $this->permissions()->allows( $manager, 'edit_product', $product ) );
		$this->assertFalse( $this->permissions()->allows( $editor, 'edit_product', $product ) );

		if ( $registered ) {
			unregister_post_type( 'product' );
			// The role still holds the product capabilities, but nothing can be verified now.
			$this->assertFalse( $this->permissions()->allows( $manager, 'edit_product', $product ) );
		}
	}

	/**
	 * The refusing form throws and the allowing form does not.
	 */
	public function test_require(): void {
		$this->permissions()->require( $this->user( 'administrator' ), 'aiw_manage' );

		$this->expectException( Forbidden::class );
		$this->permissions()->require( $this->user( 'editor' ), 'aiw_manage' );
	}

	/**
	 * Deleting the plugin keeps grants unless the owner chose to remove data.
	 */
	public function test_uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'aiw-platform/aiw-platform.php' );
		}

		require dirname( __DIR__, 2 ) . '/plugin/uninstall.php';
		$this->assertTrue( get_role( 'editor' )->has_cap( 'aiw_use_ai' ) );

		update_option( 'aiw_remove_data_on_uninstall', 1 );
		require dirname( __DIR__, 2 ) . '/plugin/uninstall.php';

		$this->assertFalse( get_role( 'editor' )->has_cap( 'aiw_use_ai' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'aiw_manage' ) );
		$this->assertFalse( get_option( CapabilityGrants::OPTION ) );
	}

	/**
	 * Stored values that are not a clear yes.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function unclear_consent(): array {
		return array(
			'the word false' => array( 'false' ),
			'the word no'    => array( 'no' ),
			'the word off'   => array( 'off' ),
			'the word yes'   => array( 'yes' ),
			'another number' => array( 2 ),
			'an array'       => array( array( 0 ) ),
		);
	}

	/**
	 * Data is removed only on an exact yes.
	 *
	 * @dataProvider unclear_consent
	 *
	 * @param mixed $value Stored value.
	 */
	public function test_uninstall_ignores_unclear_consent( mixed $value ): void {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'aiw-platform/aiw-platform.php' );
		( new CapabilityGrants() )->apply( CapabilityMap::CORE );
		update_option( 'aiw_remove_data_on_uninstall', $value );

		require dirname( __DIR__, 2 ) . '/plugin/uninstall.php';

		$this->assertTrue( get_role( 'administrator' )->has_cap( 'aiw_manage' ) );
		$this->assertNotFalse( get_option( CapabilityGrants::OPTION ) );
	}

	/**
	 * A damaged grant record cannot take away capabilities that are not the plugin's.
	 */
	public function test_uninstall_removes_only_plugin_capabilities(): void {
		defined( 'WP_UNINSTALL_PLUGIN' ) || define( 'WP_UNINSTALL_PLUGIN', 'aiw-platform/aiw-platform.php' );
		( new CapabilityGrants() )->apply( CapabilityMap::CORE );
		update_option(
			CapabilityGrants::OPTION,
			get_option( CapabilityGrants::OPTION ) + array(
				'edit_posts'     => array(),
				'manage_options' => array(),
				'aiw_Bad Name'   => array(),
				"aiw_manage\n"   => array(),
				0                => array(),
			)
		);
		get_role( 'administrator' )->add_cap( 'aiw_Bad Name' );
		update_option( 'aiw_remove_data_on_uninstall', '1' );

		require dirname( __DIR__, 2 ) . '/plugin/uninstall.php';

		$this->assertTrue( get_role( 'administrator' )->has_cap( 'manage_options' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'edit_posts' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'aiw_Bad Name' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'aiw_manage' ) );
		get_role( 'administrator' )->remove_cap( 'aiw_Bad Name' );
	}
}
