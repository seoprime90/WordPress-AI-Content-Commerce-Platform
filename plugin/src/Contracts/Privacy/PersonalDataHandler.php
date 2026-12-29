<?php
/**
 * Contract for exporting and erasing one personal data store.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by each data owner that stores user-linked records.
 */
interface PersonalDataHandler {

	/**
	 * Unique exporter/eraser slug.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Human-readable label shown in WordPress privacy tools.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Exports one page of the user's own personal data.
	 *
	 * @param int $user_id  Positive WordPress user id.
	 * @param int $page     1-based page number.
	 * @param int $per_page Maximum items per page.
	 * @return ExportPage
	 */
	public function export_page( int $user_id, int $page, int $per_page ): ExportPage;

	/**
	 * Erases or anonymises one page of the user's personal data.
	 *
	 * @param int $user_id  Positive WordPress user id.
	 * @param int $page     1-based page number.
	 * @param int $per_page Maximum items per page.
	 * @return ErasePage
	 */
	public function erase_page( int $user_id, int $page, int $per_page ): ErasePage;
}
