<?php
/**
 * Capability checks through WordPress.
 *
 * @package Aiw
 */

namespace Aiw\Core\Permissions;

use Aiw\Contracts\Exception\Forbidden;
use Aiw\Contracts\Permissions\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Answers for the user id it is given and denies whatever it cannot verify.
 *
 * Plugin capabilities (`aiw_`) say what a user may do in general and take no object. A write to a
 * post or product is checked separately, with the WordPress capability and the object id.
 */
final class UserPermissions implements Permissions {

	/**
	 * Capabilities that are checked against one object, mapped to the post types they accept.
	 * An empty list accepts any registered post type.
	 */
	private const OBJECT_CAPABILITIES = array(
		'edit_post'    => array(),
		'publish_post' => array(),
		'edit_product' => array( 'product', 'product_variation' ),
	);

	/**
	 * Creates the checker.
	 *
	 * @param CapabilityMap $map The plugin capabilities that exist.
	 */
	public function __construct( private readonly CapabilityMap $map ) {
	}

	/**
	 * Whether the user has the capability.
	 *
	 * @param int      $user_id    User id.
	 * @param string   $capability Capability.
	 * @param int|null $object_id  Object the check is about.
	 * @return bool False for unknown users, capabilities and objects.
	 */
	public function allows( int $user_id, string $capability, ?int $object_id = null ): bool {
		if ( $user_id <= 0 || '' === $capability || false === get_userdata( $user_id ) ) {
			return false;
		}

		$is_object_capability = isset( self::OBJECT_CAPABILITIES[ $capability ] );

		if ( null === $object_id ) {
			if ( $is_object_capability || ( str_starts_with( $capability, 'aiw_' ) && ! isset( $this->map->all()[ $capability ] ) ) ) {
				return false;
			}

			return user_can( $user_id, $capability );
		}

		if ( ! $is_object_capability || $object_id <= 0 ) {
			return false;
		}

		$post = get_post( $object_id );

		if ( null === $post || ! post_type_exists( $post->post_type ) ) {
			return false;
		}

		$types = self::OBJECT_CAPABILITIES[ $capability ];

		// Without WooCommerce, roles can keep product capabilities that no longer mean anything.
		if ( array() !== $types && ( ! in_array( $post->post_type, $types, true ) || ! post_type_exists( 'product' ) ) ) {
			return false;
		}

		// WordPress answers publish_post from the post type alone, so also require access to this post.
		if ( 'publish_post' === $capability && ! user_can( $user_id, 'edit_post', $object_id ) ) {
			return false;
		}

		return user_can( $user_id, $capability, $object_id );
	}

	/**
	 * Fails unless the user has the capability.
	 *
	 * @param int      $user_id    User id.
	 * @param string   $capability Capability.
	 * @param int|null $object_id  Object the check is about.
	 * @return void
	 * @throws Forbidden When the user may not.
	 */
	public function require( int $user_id, string $capability, ?int $object_id = null ): void {
		if ( ! $this->allows( $user_id, $capability, $object_id ) ) {
			throw new Forbidden( 'Permission denied.' );
		}
	}
}
