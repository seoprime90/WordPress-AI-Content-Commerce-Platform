<?php
/**
 * One model an adapter offers.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * One model an adapter offers.
 */
final class ModelInfo {

	/**
	 * Creates a model description.
	 *
	 * @param string   $adapter      Adapter id.
	 * @param string   $provider     Provider id.
	 * @param string   $model        Model id.
	 * @param string[] $capabilities What it can do.
	 * @param ?Price   $price        Price, or null when unknown.
	 * @throws InvalidArgumentException When a value is out of range.
	 */
	public function __construct(
		public readonly string $adapter,
		public readonly string $provider,
		public readonly string $model,
		public readonly array $capabilities,
		public readonly ?Price $price = null,
	) {
		if ( '' === $adapter || '' === $provider || '' === $model ) {
			throw new InvalidArgumentException( 'A model needs adapter, provider and model ids.' );
		}
	}
}
