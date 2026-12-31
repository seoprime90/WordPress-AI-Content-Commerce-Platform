<?php
/**
 * One category reference with its hierarchy depth for Skill composition.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Composition;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable category slug and depth (0 for top-level, 1 for direct child, and so on).
 */
final class CategoryRef {

	/**
	 * Creates a category reference.
	 *
	 * @param string $slug  Category slug.
	 * @param int    $depth Non-negative depth in the taxonomy tree (0 = root).
	 * @throws InvalidArgumentException When slug is empty or depth is negative.
	 */
	public function __construct(
		public readonly string $slug,
		public readonly int $depth,
	) {
		if ( '' === trim( $slug ) ) {
			throw new InvalidArgumentException( 'Category slug must not be empty.' );
		}

		if ( $depth < 0 ) {
			throw new InvalidArgumentException( 'Category depth must be zero or positive.' );
		}
	}
}
