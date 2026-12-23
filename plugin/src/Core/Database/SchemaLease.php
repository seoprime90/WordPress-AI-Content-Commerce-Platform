<?php
/**
 * Ownership of the state row.
 *
 * @package Aiw
 */

namespace Aiw\Core\Database;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * An advisory lease, not a fencing lock. Expiry lets another worker take over; ownership is lost only
 * when the row is released or another worker replaces it. Every write is a swap from the value this
 * worker last wrote, so a replaced worker can record nothing.
 */
final class SchemaLease {

	public const LIFETIME = 600;

	/**
	 * Creates a lease over a value this worker just wrote.
	 *
	 * @param SchemaStateStore     $store Row access.
	 * @param Closure              $clock Returns the current time.
	 * @param string               $value The row's value.
	 * @param array<string, mixed> $data  The same, decoded.
	 */
	private function __construct(
		private readonly SchemaStateStore $store,
		private readonly Closure $clock,
		private string $value,
		private array $data
	) {
	}

	/**
	 * Takes the row if nobody holds it or the holder's lease expired. Does not wait.
	 *
	 * @param SchemaStateStore $store Row access.
	 * @param Closure          $clock Returns the current time.
	 * @param string           $token This worker's token: lowercase hexadecimal, never reused.
	 * @return self|null Null when another worker holds it, won the race, or the row is unusable.
	 */
	public static function acquire( SchemaStateStore $store, Closure $clock, string $token ): ?self {
		$value = $store->read();

		if ( null === $value ) {
			$store->create( SchemaDocument::encode( SchemaDocument::fresh() ) );
			$value = $store->read();
		}

		$data = null === $value ? null : SchemaDocument::decode( $value );

		if ( null === $data || ( '' !== $data['owner'] && $data['expires'] > (int) $clock() ) ) {
			return null;
		}

		$lease         = new self( $store, $clock, (string) $value, $data );
		$data['owner'] = $token;

		return $lease->write( $lease->extended( $data ) ) ? $lease : null;
	}

	/**
	 * Recorded version of a component.
	 *
	 * @param string $component Component.
	 * @return mixed Zero when absent; anything unexpected is returned as found.
	 */
	public function version( string $component ): mixed {
		return $this->data['versions'][ $component ] ?? 0;
	}

	/**
	 * Recorded failure of a component.
	 *
	 * @param string $component Component.
	 * @return mixed Null when none.
	 */
	public function failure( string $component ): mixed {
		return $this->data['failures'][ $component ] ?? null;
	}

	/**
	 * Extends the lease.
	 *
	 * @return bool False when ownership was lost.
	 */
	public function renew(): bool {
		return $this->write( $this->extended( $this->data ) );
	}

	/**
	 * Records a completed step.
	 *
	 * @param string $component Component.
	 * @param int    $version   Version reached.
	 * @return bool False when ownership was lost; nothing was recorded.
	 */
	public function commit( string $component, int $version ): bool {
		$data                           = $this->data;
		$data['versions'][ $component ] = $version;
		unset( $data['failures'][ $component ] );

		return $this->write( $data );
	}

	/**
	 * Records a failed step.
	 *
	 * @param string               $component Component.
	 * @param array<string, mixed> $failure   Step, plugin version, error class, time and attempts.
	 * @return bool False when ownership was lost; nothing was recorded.
	 */
	public function fail( string $component, array $failure ): bool {
		$data                           = $this->data;
		$data['failures'][ $component ] = $failure;

		return $this->write( $data );
	}

	/**
	 * Gives the row up. Does nothing if another worker has it.
	 *
	 * @return bool False when ownership was already lost.
	 */
	public function release(): bool {
		$data            = $this->data;
		$data['owner']   = '';
		$data['expires'] = 0;

		return $this->write( $data );
	}

	/**
	 * Data with a new expiry.
	 *
	 * @param array<string, mixed> $data Data.
	 * @return array<string, mixed>
	 */
	private function extended( array $data ): array {
		$data['expires'] = (int) ( $this->clock )() + self::LIFETIME;

		return $data;
	}

	/**
	 * Swaps in new data. The revision makes every value differ from the one before.
	 *
	 * @param array<string, mixed> $data New data.
	 * @return bool
	 */
	private function write( array $data ): bool {
		$data['revision'] = (int) $this->data['revision'] + 1;
		$value            = SchemaDocument::encode( $data );

		if ( ! $this->store->swap( $this->value, $value ) ) {
			return false;
		}

		$this->value = $value;
		$this->data  = $data;

		return true;
	}
}
