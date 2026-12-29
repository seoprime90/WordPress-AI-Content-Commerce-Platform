<?php
/**
 * Adapters known to the gateway.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Adapters known to the gateway.
 */
interface AdapterRegistry {

	/**
	 * Adds an adapter.
	 *
	 * @param ProviderAdapter $adapter The adapter.
	 * @return void
	 */
	public function add( ProviderAdapter $adapter ): void;

	/**
	 * An adapter by id.
	 *
	 * @param string $id Adapter id.
	 * @return ProviderAdapter|null The adapter, or null.
	 */
	public function get( string $id ): ?ProviderAdapter;

	/**
	 * Every adapter.
	 *
	 * @return ProviderAdapter[]
	 */
	public function all(): array;
}
