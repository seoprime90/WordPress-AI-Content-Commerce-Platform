<?php
/**
 * A warning users accept before content goes to a provider.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * A warning users accept before content goes to a provider.
 */
final class ProviderWarning {

	/**
	 * Creates the warning.
	 *
	 * @param string $text     In the reader's language.
	 * @param string $revision Independent of language; changes when the user must accept again.
	 */
	public function __construct(
		public readonly string $text,
		public readonly string $revision
	) {
	}
}
