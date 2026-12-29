<?php
/**
 * Personal data export and erasure for the AI Client warning acknowledgement user meta (AIW-505).
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Privacy;

use Aiw\Contracts\Privacy\ErasePage;
use Aiw\Contracts\Privacy\ExportPage;
use Aiw\Contracts\Privacy\PersonalDataHandler;
use Aiw\Gateway\Disclosure;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Exports and deletes the user's stored AI Client warning acknowledgement for the current site.
 */
final class DisclosurePrivacy implements PersonalDataHandler {

	/**
	 * Creates the disclosure privacy handler.
	 *
	 * @param wpdb|null $wpdb Database handle; defaults to global $wpdb.
	 */
	public function __construct( private readonly ?wpdb $wpdb = null ) {
	}

	/**
	 * Exporter and eraser slug.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'aiw-preferences';
	}

	/**
	 * Human-readable label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'AI Platform User Preferences', 'aiw-platform' );
	}

	/**
	 * Exports the user's AI Client warning acknowledgement if present.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number.
	 * @param int $per_page Maximum items per page.
	 * @return ExportPage
	 */
	public function export_page( int $user_id, int $page, int $per_page ): ExportPage {
		if ( $user_id <= 0 || $page > 1 ) {
			return new ExportPage( array(), true );
		}

		$blog_key = $this->db()->get_blog_prefix() . Disclosure::OPTION;
		$meta_key = null;

		if ( metadata_exists( 'user', $user_id, $blog_key ) ) {
			$meta_key = $blog_key;
		} elseif ( ! is_multisite() && metadata_exists( 'user', $user_id, Disclosure::OPTION ) ) {
			$meta_key = Disclosure::OPTION;
		}

		if ( null === $meta_key ) {
			return new ExportPage( array(), true );
		}

		$value = get_user_meta( $user_id, $meta_key, true );

		$items = array(
			array(
				'group_id'          => $this->id(),
				'group_label'       => $this->label(),
				'group_description' => __( 'Plugin preferences and warning acknowledgements saved for this user.', 'aiw-platform' ),
				'item_id'           => 'aiw-disclosure-' . $user_id,
				'data'              => array(
					array(
						'name'  => __( 'AI Client Warning Acknowledgement Version', 'aiw-platform' ),
						'value' => is_scalar( $value ) ? (string) $value : '',
					),
				),
			),
		);

		return new ExportPage( $items, true );
	}

	/**
	 * Deletes the user's AI Client warning acknowledgement meta for the current site.
	 *
	 * @param int $user_id  WordPress user id.
	 * @param int $page     1-based page number.
	 * @param int $per_page Maximum items per page.
	 * @return ErasePage
	 */
	public function erase_page( int $user_id, int $page, int $per_page ): ErasePage {
		if ( $user_id <= 0 ) {
			return new ErasePage( false, false, array(), true );
		}

		$blog_key = $this->db()->get_blog_prefix() . Disclosure::OPTION;
		$removed  = false;

		if ( metadata_exists( 'user', $user_id, $blog_key ) ) {
			if ( ! delete_user_option( $user_id, Disclosure::OPTION, false ) ) {
				return new ErasePage(
					false,
					true,
					array( __( 'Could not remove the AI Client warning acknowledgement; re-run erasure to retry.', 'aiw-platform' ) ),
					false
				);
			}

			$removed = true;
		}

		if ( ! is_multisite() && metadata_exists( 'user', $user_id, Disclosure::OPTION ) ) {
			if ( ! delete_user_option( $user_id, Disclosure::OPTION, true ) ) {
				return new ErasePage(
					$removed,
					true,
					array( __( 'Could not remove the AI Client warning acknowledgement; re-run erasure to retry.', 'aiw-platform' ) ),
					false
				);
			}

			$removed = true;
		}

		return new ErasePage( $removed, false, array(), true );
	}

	/**
	 * Active database handle.
	 *
	 * @return wpdb
	 */
	private function db(): wpdb {
		global $wpdb;

		return $this->wpdb ?? $wpdb;
	}
}
