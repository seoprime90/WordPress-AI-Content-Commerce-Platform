<?php
/**
 * Time and billing-period calculations for the AI ledger.
 *
 * @package Aiw
 */

namespace Aiw\Gateway\Budget;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Formats UTC timestamps for storage and site-timezone period keys for budget counters.
 */
final class PeriodClock {

	/**
	 * Returns current Unix timestamp (seconds).
	 *
	 * @var Closure(): int
	 */
	private readonly Closure $now;

	/**
	 * Returns the site's DateTimeZone.
	 *
	 * @var Closure(): DateTimeZone
	 */
	private readonly Closure $timezone;

	/**
	 * Creates the clock.
	 *
	 * @param (Closure(): int)|null          $now      Clock callback; defaults to time().
	 * @param (Closure(): DateTimeZone)|null $timezone Site timezone callback; defaults to wp_timezone().
	 */
	public function __construct( ?Closure $now = null, ?Closure $timezone = null ) {
		$this->now      = $now ?? static function (): int {
			return time();
		};
		$this->timezone = $timezone ?? static function (): DateTimeZone {
			if ( function_exists( 'wp_timezone' ) ) {
				return wp_timezone();
			}

			return new DateTimeZone( 'UTC' );
		};
	}

	/**
	 * Current Unix timestamp in seconds.
	 *
	 * @return int
	 */
	public function now(): int {
		return ( $this->now )();
	}

	/**
	 * UTC datetime string (Y-m-d H:i:s) for database storage.
	 *
	 * @param int|null $timestamp Unix timestamp, or null for now.
	 * @return string
	 */
	public function utc_datetime( ?int $timestamp = null ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp ?? $this->now() );
	}

	/**
	 * Parses a stored UTC datetime string into a Unix timestamp.
	 *
	 * @param string $utc_datetime Stored UTC datetime (Y-m-d H:i:s).
	 * @return int|null Unix timestamp, or null when unparseable.
	 */
	public function parse_utc_datetime( string $utc_datetime ): ?int {
		$dt = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc_datetime, new DateTimeZone( 'UTC' ) );

		if ( false === $dt ) {
			return null;
		}

		return $dt->getTimestamp();
	}

	/**
	 * Monthly site budget period key (YYYY-MM) in the site's time zone.
	 *
	 * @param int|null $timestamp Unix timestamp, or null for now.
	 * @return string
	 */
	public function site_period( ?int $timestamp = null ): string {
		return $this->in_site_timezone( $timestamp )->format( 'Y-m' );
	}

	/**
	 * Daily per-user budget period key (YYYY-MM-DD) in the site's time zone.
	 *
	 * @param int|null $timestamp Unix timestamp, or null for now.
	 * @return string
	 */
	public function user_period( ?int $timestamp = null ): string {
		return $this->in_site_timezone( $timestamp )->format( 'Y-m-d' );
	}

	/**
	 * Per-minute rate-limit bucket key (YYYY-MM-DD HH:MM) in UTC so DST fall-back never doubles the window.
	 *
	 * @param int|null $timestamp Unix timestamp, or null for now.
	 * @return string
	 */
	public function rate_period( ?int $timestamp = null ): string {
		return gmdate( 'Y-m-d H:i', $timestamp ?? $this->now() );
	}

	/**
	 * Seconds remaining until the next rate-limit minute begins (at least 1).
	 *
	 * @param int|null $timestamp Unix timestamp, or null for now.
	 * @return int
	 */
	public function seconds_until_next_minute( ?int $timestamp = null ): int {
		$ts = $timestamp ?? $this->now();

		return max( 1, 60 - ( $ts % 60 ) );
	}

	/**
	 * Instant converted to the site's time zone.
	 *
	 * @param int|null $timestamp Unix timestamp, or null for now.
	 * @return DateTimeImmutable
	 */
	private function in_site_timezone( ?int $timestamp ): DateTimeImmutable {
		$ts = $timestamp ?? $this->now();

		return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( ( $this->timezone )() );
	}
}
