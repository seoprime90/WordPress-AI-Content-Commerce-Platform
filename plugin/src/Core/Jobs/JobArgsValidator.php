<?php
/**
 * Validates job types and id-only job arguments.
 *
 * @package Aiw
 */

namespace Aiw\Core\Jobs;

use Aiw\Contracts\Logging\Redactor;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces the security rule that job arguments carry identifiers only: never secrets, prose or blobs.
 */
final class JobArgsValidator {

	private const TYPE_PATTERN  = '/^[a-z][a-z0-9._:-]{0,63}$/';
	private const KEY_PATTERN   = '/^[a-z][a-z0-9_]{0,63}$/';
	private const ID_PATTERN    = '/^[A-Za-z0-9._:-]{1,64}$/';
	private const MAX_KEYS      = 50;
	private const MAX_LIST_SIZE = 100;
	private const MAX_JSON_SIZE = 4096;

	/**
	 * Key names that indicate sensitive values rather than identifiers.
	 */
	private const SECRET_KEY_PATTERN = '/(?:^key$|[a-z]Key$|pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|[_-]key|authorization|auth(?!or(?!iz))|cookie|credential|signature|session|nonce|salt|bearer)/i';

	/**
	 * Creates the validator.
	 *
	 * @param Redactor $redactor Used to reject values that look like secrets.
	 */
	public function __construct( private readonly Redactor $redactor ) {
	}

	/**
	 * Validates a job type name.
	 *
	 * @param string $type Job type.
	 * @return void
	 * @throws InvalidArgumentException When the type is invalid.
	 */
	public function assert_valid_type( string $type ): void {
		if ( 1 !== preg_match( self::TYPE_PATTERN, $type ) ) {
			throw new InvalidArgumentException( 'Job type must be 1 to 64 lowercase identifier characters.' );
		}
	}

	/**
	 * Derives the module column value from a validated job type.
	 *
	 * @param string $type Validated job type.
	 * @return string Module name, up to 64 characters.
	 */
	public function module_for_type( string $type ): string {
		$dot = strpos( $type, '.' );

		if ( false === $dot || 0 === $dot ) {
			return 'core';
		}

		return substr( $type, 0, min( $dot, 64 ) );
	}

	/**
	 * Validates that job arguments contain identifiers only.
	 *
	 * @param array<mixed> $args Arguments passed to dispatch().
	 * @return array<string, int|string|array<int, int|string>> Validated arguments.
	 * @throws InvalidArgumentException When any key or value is not a safe identifier.
	 */
	public function validate_args( array $args ): array {
		if ( count( $args ) > self::MAX_KEYS ) {
			throw new InvalidArgumentException( 'Job arguments exceed the maximum number of keys.' );
		}

		$validated = array();

		foreach ( $args as $key => $value ) {
			if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
				throw new InvalidArgumentException( 'Job argument keys must be lowercase identifiers.' );
			}

			if ( 1 === preg_match( self::SECRET_KEY_PATTERN, $key ) ) {
				throw new InvalidArgumentException( 'Job arguments may not carry secret-named keys.' );
			}

			if ( is_array( $value ) ) {
				$validated[ $key ] = $this->validate_id_list( $value );
			} else {
				$validated[ $key ] = $this->validate_id_scalar( $value );
			}
		}

		$encoded = json_encode( $validated ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure validation usable outside WordPress.

		if ( false === $encoded || strlen( $encoded ) > self::MAX_JSON_SIZE ) {
			throw new InvalidArgumentException( 'Job arguments exceed the maximum allowed size.' );
		}

		return $validated;
	}

	/**
	 * Validates a flat list of scalar identifiers.
	 *
	 * @param array<mixed> $items Candidate list.
	 * @return array<int, int|string>
	 * @throws InvalidArgumentException When the array is associative, too large, or holds non-ids.
	 */
	private function validate_id_list( array $items ): array {
		if ( ! array_is_list( $items ) ) {
			throw new InvalidArgumentException( 'Nested job argument arrays must be lists of ids.' );
		}

		if ( count( $items ) > self::MAX_LIST_SIZE ) {
			throw new InvalidArgumentException( 'Job argument id list exceeds the maximum length.' );
		}

		$validated = array();

		foreach ( $items as $item ) {
			$validated[] = $this->validate_id_scalar( $item );
		}

		return $validated;
	}

	/**
	 * Validates a single identifier scalar.
	 *
	 * @param mixed $value Candidate id.
	 * @return int|string
	 * @throws InvalidArgumentException When the value is not a non-negative int or short id string.
	 */
	private function validate_id_scalar( mixed $value ): int|string {
		if ( is_int( $value ) ) {
			if ( $value < 0 ) {
				throw new InvalidArgumentException( 'Numeric job ids must be non-negative.' );
			}

			return $value;
		}

		if ( is_string( $value ) ) {
			if ( 1 !== preg_match( self::ID_PATTERN, $value ) ) {
				throw new InvalidArgumentException( 'String job arguments must be short identifiers.' );
			}

			if ( $this->redactor->redact( $value ) !== $value ) {
				throw new InvalidArgumentException( 'Job arguments may not contain secret-like values.' );
			}

			return $value;
		}

		throw new InvalidArgumentException( 'Job arguments must contain ids only.' );
	}
}
