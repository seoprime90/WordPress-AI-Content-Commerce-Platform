<?php
/**
 * One page of personal data erasure.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Value object returned by a personal data eraser page.
 */
final class ErasePage {

	/**
	 * Creates an erase page result.
	 *
	 * @param bool     $items_removed  Whether personal data was removed on this page.
	 * @param bool     $items_retained Whether any records or anonymised rows were retained.
	 * @param string[] $messages       Translated messages explaining what was kept and why.
	 * @param bool     $done           Whether erasure is complete for this handler.
	 */
	public function __construct(
		public readonly bool $items_removed,
		public readonly bool $items_retained,
		public readonly array $messages,
		public readonly bool $done,
	) {
	}
}
