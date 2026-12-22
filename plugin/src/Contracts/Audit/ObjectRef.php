<?php
/**
 * Points at the object an audit record is about.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Audit;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * Points at the object an audit record is about.
 */
final class ObjectRef {

	/**
	 * Creates a reference.
	 *
	 * @param string $type Object type.
	 * @param string $id   Object id.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $id,
	) {
		if ( '' === $type || '' === $id ) {
			throw new InvalidArgumentException( 'A reference needs a type and an id.' );
		}
	}
}
