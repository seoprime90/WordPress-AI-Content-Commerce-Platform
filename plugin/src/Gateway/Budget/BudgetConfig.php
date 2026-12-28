<?php
/**
 * Parsed budget configuration from the aiw_ai_budgets option.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

defined( 'ABSPATH' ) || exit;

/**
 * Holds validated budget and rate limits. All money figures are integer micro-dollars (USD).
 *
 * A null monthly site budget or an invalid configuration always refuses costed requests;
 * missing or invalid values never mean unlimited.
 */
final class BudgetConfig {

	/**
	 * Currency required by V1 (decision D3).
	 */
	public const CURRENCY = 'USD';

	/**
	 * Creates a budget configuration snapshot.
	 *
	 * @param int|null $site_monthly_micros      Saved monthly site limit in micro-dollars, or null if unset/invalid.
	 * @param int|null $user_daily_micros        Optional daily per-user limit in micro-dollars, or null if unset.
	 * @param int|null $user_requests_per_minute Optional per-user per-minute request limit, or null if unset.
	 * @param bool     $allow_unknown_price      Whether an administrator explicitly allowed unknown-price models.
	 * @param string   $currency                 Configured currency (must be USD).
	 * @param bool     $valid                    False when any configured field in storage was corrupt or unsupported.
	 */
	public function __construct(
		public readonly ?int $site_monthly_micros,
		public readonly ?int $user_daily_micros = null,
		public readonly ?int $user_requests_per_minute = null,
		public readonly bool $allow_unknown_price = false,
		public readonly string $currency = self::CURRENCY,
		public readonly bool $valid = true,
	) {
	}

	/**
	 * Whether a valid monthly site budget has been explicitly saved.
	 *
	 * A saved value of zero is a set budget that admits no priced request.
	 *
	 * @return bool
	 */
	public function has_site_budget(): bool {
		return $this->valid
			&& self::CURRENCY === $this->currency
			&& null !== $this->site_monthly_micros
			&& $this->site_monthly_micros >= 0;
	}

	/**
	 * Builds a configuration from a raw stored option value.
	 *
	 * Missing, empty or invalid values are treated as unset/invalid, never unlimited.
	 *
	 * @param mixed $raw Value returned by get_option( 'aiw_ai_budgets' ).
	 * @return self
	 */
	public static function from_raw( mixed $raw ): self {
		if ( ! is_array( $raw ) || array() === $raw ) {
			return new self( null, null, null, false, self::CURRENCY, false );
		}

		$currency = self::CURRENCY;

		if ( array_key_exists( 'currency', $raw ) ) {
			if ( ! is_string( $raw['currency'] ) || self::CURRENCY !== $raw['currency'] ) {
				return new self( null, null, null, false, is_string( $raw['currency'] ) ? $raw['currency'] : '', false );
			}
			$currency = $raw['currency'];
		}

		$site_monthly = self::parse_non_negative_int( $raw['site_monthly_micros'] ?? null );

		if ( null === $site_monthly ) {
			return new self( null, null, null, false, $currency, false );
		}

		$user_daily = null;

		if ( array_key_exists( 'user_daily_micros', $raw ) && null !== $raw['user_daily_micros'] && '' !== $raw['user_daily_micros'] ) {
			$user_daily = self::parse_non_negative_int( $raw['user_daily_micros'] );

			if ( null === $user_daily ) {
				// Fail closed when a configured optional limit is corrupt rather than silently making it unlimited.
				return new self( null, null, null, false, $currency, false );
			}
		}

		$user_rpm = null;

		if ( array_key_exists( 'user_requests_per_minute', $raw ) && null !== $raw['user_requests_per_minute'] && '' !== $raw['user_requests_per_minute'] ) {
			$user_rpm = self::parse_non_negative_int( $raw['user_requests_per_minute'] );

			if ( null === $user_rpm ) {
				return new self( null, null, null, false, $currency, false );
			}
		}

		$allow_unknown_price = false;

		if ( array_key_exists( 'allow_unknown_price', $raw ) ) {
			if ( ! is_bool( $raw['allow_unknown_price'] ) ) {
				return new self( null, null, null, false, $currency, false );
			}
			$allow_unknown_price = $raw['allow_unknown_price'];
		}

		return new self(
			$site_monthly,
			$user_daily,
			$user_rpm,
			$allow_unknown_price,
			$currency,
			true
		);
	}

	/**
	 * Serializes a valid configuration for storage in aiw_ai_budgets.
	 *
	 * @return array<string, mixed>
	 */
	public function to_storage(): array {
		$data = array(
			'currency'            => $this->currency,
			'site_monthly_micros' => $this->site_monthly_micros,
			'allow_unknown_price' => $this->allow_unknown_price,
		);

		if ( null !== $this->user_daily_micros ) {
			$data['user_daily_micros'] = $this->user_daily_micros;
		}

		if ( null !== $this->user_requests_per_minute ) {
			$data['user_requests_per_minute'] = $this->user_requests_per_minute;
		}

		return $data;
	}

	/**
	 * Parses a strict non-negative integer, rejecting floats, booleans, negative numbers and malformed strings.
	 *
	 * @param mixed $value Raw field value.
	 * @return int|null
	 */
	private static function parse_non_negative_int( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}

		if ( is_string( $value ) && 1 === preg_match( '/^(0|[1-9][0-9]*)$/', $value ) ) {
			$max = (string) PHP_INT_MAX;

			if ( strlen( $value ) > strlen( $max ) || ( strlen( $value ) === strlen( $max ) && strcmp( $value, $max ) > 0 ) ) {
				return null;
			}

			return (int) $value;
		}

		return null;
	}
}
