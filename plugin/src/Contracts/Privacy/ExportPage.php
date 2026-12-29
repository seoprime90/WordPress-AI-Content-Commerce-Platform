<?php
/**
 * One page of exported personal data.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Value object returned by a personal data exporter page.
 */
final class ExportPage {

	/**
	 * Creates an export page result.
	 *
	 * @param array<int, array<string, mixed>> $items Export items formatted for WordPress privacy exporters.
	 * @param bool                             $done  Whether no more pages remain.
	 */
	public function __construct(
		public readonly array $items,
		public readonly bool $done,
	) {
	}
}
