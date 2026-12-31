<?php
/**
 * Personal data of Skill authors.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills;

use Aiw\Contracts\Privacy\ErasePage;
use Aiw\Contracts\Privacy\ExportPage;
use Aiw\Contracts\Privacy\PersonalDataHandler;

defined( 'ABSPATH' ) || exit;

/**
 * A version records who saved it. Erasing keeps the version and forgets the person, the one change
 * ever made to a stored version.
 */
final class SkillsPrivacy implements PersonalDataHandler {

	/**
	 * Exporter and eraser slug.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'aiw-skills';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'AI Platform Skills', 'aiw-platform' );
	}

	/**
	 * Which versions the user saved. The text is the site's, not exported here.
	 *
	 * @param int $user_id  User.
	 * @param int $page     Page, from 1.
	 * @param int $per_page Items per page.
	 * @return ExportPage
	 */
	public function export_page( int $user_id, int $page, int $per_page ): ExportPage {
		global $wpdb;

		if ( $user_id <= 0 || ! $this->has_table() ) {
			return new ExportPage( array(), true );
		}

		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
			$wpdb->prepare( 'SELECT id, post_id, version, created_at FROM %i WHERE created_by = %d ORDER BY id LIMIT %d OFFSET %d', $this->table(), $user_id, $per_page, ( max( 1, $page ) - 1 ) * $per_page )
		);
		$items = array();

		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => $this->id(),
				'group_label' => $this->label(),
				'item_id'     => 'aiw-skill-version-' . $row->id,
				'data'        => array(
					array(
						'name'  => __( 'Skill', 'aiw-platform' ),
						'value' => get_the_title( (int) $row->post_id ),
					),
					array(
						'name'  => __( 'Version', 'aiw-platform' ),
						'value' => (string) $row->version,
					),
					array(
						'name'  => __( 'Saved at (UTC)', 'aiw-platform' ),
						'value' => (string) $row->created_at,
					),
				),
			);
		}

		return new ExportPage( $items, count( $rows ) < $per_page );
	}

	/**
	 * Removes the user from the versions they saved.
	 *
	 * @param int $user_id  User.
	 * @param int $page     Page, from 1. Unused: what is done no longer matches.
	 * @param int $per_page Items per page.
	 * @return ErasePage
	 */
	public function erase_page( int $user_id, int $page, int $per_page ): ErasePage {
		global $wpdb;

		if ( $user_id <= 0 || ! $this->has_table() ) {
			return new ErasePage( false, false, array(), true );
		}

		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_by = 0 WHERE created_by = %d LIMIT %d', $this->table(), $user_id, $per_page ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.

		if ( false === $changed ) {
			return new ErasePage( false, true, array( __( 'Could not remove you from Skill versions; re-run erasure to retry.', 'aiw-platform' ) ), false );
		}

		return new ErasePage( $changed > 0, false, array(), $changed < $per_page );
	}

	/**
	 * The table.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'aiw_' . SkillVersionsTable::TABLE;
	}

	/**
	 * Whether the module ever created its table.
	 *
	 * @return bool
	 */
	private function has_table(): bool {
		global $wpdb;

		return $this->table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
	}
}
