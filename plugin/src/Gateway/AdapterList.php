<?php
/**
 * The provider adapters of this request.
 *
 * @package Aiw
 */

namespace Aiw\Gateway;

use Aiw\Contracts\Ai\AdapterRegistry;
use Aiw\Contracts\Ai\ProviderAdapter;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * The provider adapters of this request. An id is taken once, so an adapter cannot be swapped out.
 */
final class AdapterList implements AdapterRegistry {

	/**
	 * Adapters by id.
	 *
	 * @var array<string, ProviderAdapter>
	 */
	private array $adapters = array();

	/**
	 * Adds an adapter.
	 *
	 * @param ProviderAdapter $adapter The adapter.
	 * @return void
	 * @throws InvalidArgumentException When the id is empty or taken.
	 */
	public function add( ProviderAdapter $adapter ): void {
		$id = $adapter->id();

		if ( '' === $id || isset( $this->adapters[ $id ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not output; the id is from code.
			throw new InvalidArgumentException( 'The adapter id is empty or already added: ' . $id );
		}

		$this->adapters[ $id ] = $adapter;
	}

	/**
	 * An adapter by id.
	 *
	 * @param string $id Adapter id.
	 * @return ProviderAdapter|null The adapter, or null.
	 */
	public function get( string $id ): ?ProviderAdapter {
		return $this->adapters[ $id ] ?? null;
	}

	/**
	 * Every adapter.
	 *
	 * @return ProviderAdapter[]
	 */
	public function all(): array {
		return array_values( $this->adapters );
	}
}
