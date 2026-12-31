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
	 * Exports the user's warning acknowledgements.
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

		$data = array();

		foreach ( $this->stored( $user_id ) as list( $option, $meta_key ) ) {
			$value = get_user_meta( $user_id, $meta_key, true );

			if ( Disclosure::OPTION === $option ) {
				$data[] = array(
					'name'  => __( 'AI Client Warning Acknowledgement Version', 'aiw-platform' ),
					'value' => is_scalar( $value ) ? (string) $value : '',
				);
				continue;
			}

			foreach ( is_array( $value ) ? $value : array() as $provider => $revision ) {
				$data[] = array(
					'name'  => __( 'Provider Warning Acknowledgement', 'aiw-platform' ),
					'value' => $provider . ' (' . $revision . ')',
				);
			}
		}

		if ( ! $data ) {
			return new ExportPage( array(), true );
		}

		return new ExportPage(
			array(
				array(
					'group_id'          => $this->id(),
					'group_label'       => $this->label(),
					'group_description' => __( 'Plugin preferences and warning acknowledgements saved for this user.', 'aiw-platform' ),
					'item_id'           => 'aiw-disclosure-' . $user_id,
					'data'              => $data,
				),
			),
			true
		);
	}

	/**
	 * Deletes the user's warning acknowledgements for the current site.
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

		$removed = false;

		foreach ( $this->stored( $user_id ) as list( $option, $meta_key ) ) {
			if ( ! delete_user_option( $user_id, $option, $meta_key === $option ) ) {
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
	 * The acknowledgement meta this user has: this site's, and on a single site the global one.
	 *
	 * @param int $user_id User.
	 * @return array<int, array{0: string, 1: string}> Option name and meta key.
	 */
	private function stored( int $user_id ): array {
		$found = array();

		foreach ( array( Disclosure::OPTION, Disclosure::ACCEPTED_OPTION ) as $option ) {
			$keys = array( $this->db()->get_blog_prefix() . $option );

			if ( ! is_multisite() ) {
				$keys[] = $option;
			}

			foreach ( $keys as $meta_key ) {
				if ( metadata_exists( 'user', $user_id, $meta_key ) ) {
					$found[] = array( $option, $meta_key );
				}
			}
		}

		return $found;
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
