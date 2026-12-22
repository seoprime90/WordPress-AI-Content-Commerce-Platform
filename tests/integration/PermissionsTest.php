<?php
/**
 * Grants and checks against real WordPress roles and users.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Exception\Forbidden;
use Aiw\Contracts\Permissions\Permissions;
use Aiw\Core\Permissions\CapabilityGrants;
use Aiw\Core\Permissions\CapabilityMap;
use Aiw\Kernel;
use WP_UnitTestCase;

/**
 * Covers the role matrix, removed grants and object checks.
 */
final class PermissionsTest extends WP_UnitTestCase {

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
		$this->assertSame( array( 'aiw_late', 'aiw_denied' ), get_option( CapabilityGrants::OPTION )['aiw_extra'] );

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
}
