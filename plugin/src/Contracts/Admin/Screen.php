<?php
/**
 * One admin screen.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Admin;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * One screen under the platform's admin menu, drawn by its script into an element "aiw-screen-{slug}".
 * The script handle is "aiw-{slug}"; its translations live with the plugin's own.
 */
final class Screen {

	/**
	 * Creates a screen.
	 *
	 * @param string $slug       Lower case letters, digits and hyphens.
	 * @param string $title      Translated title.
	 * @param string $capability Needed to see the screen. The routes it calls check their own.
	 * @param string $script     Script URL.
	 * @throws InvalidArgumentException When the slug or capability is not ours.
	 */
	public function __construct(
		public readonly string $slug,
		public readonly string $title,
		public readonly string $capability,
		public readonly string $script
	) {
		if ( 1 !== preg_match( '/^[a-z0-9-]+$/', $slug ) || 1 !== preg_match( '/^aiw_[a-z0-9_]+$/', $capability ) ) {
			throw new InvalidArgumentException( 'A screen needs a plain slug and a platform capability.' );
		}
	}
}
