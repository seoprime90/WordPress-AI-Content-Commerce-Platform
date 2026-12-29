<?php
/**
 * Dates as the reader sees them.
 *
 * @package Aiw
 */

namespace Aiw\Core\I18n;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Presentation only: storage and APIs stay Gregorian UTC.
 */
final class DateDisplay {

	private const DIGITS = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' );

	/**
	 * Constructor.
	 *
	 * @param string       $locale   Reader's locale.
	 * @param DateTimeZone $timezone Site time zone.
	 */
	public function __construct( private readonly string $locale, private readonly DateTimeZone $timezone ) {
	}

	/**
	 * A stored time, in the site's time zone. Persian readers get the Jalali calendar and Persian digits.
	 *
	 * @param string $utc Stored value, "Y-m-d H:i:s" in UTC.
	 * @return string
	 * @throws InvalidArgumentException When the value is not exactly that.
	 */
	public function format( string $utc ): string {
		$time = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new DateTimeZone( 'UTC' ) );

		// createFromFormat() rolls 2026-02-30 over into March; only an exact round trip is accepted.
		if ( false === $time || $time->format( 'Y-m-d H:i:s' ) !== $utc ) {
			throw new InvalidArgumentException( 'A stored time is "Y-m-d H:i:s".' );
		}

		if ( ! $this->is_persian() ) {
			return (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time->getTimestamp(), $this->timezone );
		}

		$local                      = $time->setTimezone( $this->timezone );
		list( $year, $month, $day ) = Jalali::from_gregorian( (int) $local->format( 'Y' ), (int) $local->format( 'n' ), (int) $local->format( 'j' ) );
		$text                       = sprintf( '%04d/%02d/%02d %s', $year, $month, $day, $local->format( 'H:i' ) );

		return strtr( $text, self::DIGITS );
	}

	/**
	 * Reads a date a person typed: Jalali for Persian readers, "Y-m-d" otherwise. Any digits are accepted.
	 *
	 * @param string $input Year, month and day separated by "-" or "/".
	 * @return string Gregorian "Y-m-d".
	 * @throws InvalidArgumentException When it is not a date that exists.
	 */
	public function parse_date( string $input ): string {
		if ( 1 !== preg_match( '#^(\d{4})([-/])(\d{1,2})\2(\d{1,2})$#D', TextNormalizer::normalize( trim( $input ) ), $parts ) ) {
			throw new InvalidArgumentException( 'A date is a year, month and day.' );
		}

		list( , $year, , $month, $day ) = array_map( 'intval', $parts );

		if ( $this->is_persian() ) {
			list( $year, $month, $day ) = Jalali::to_gregorian( $year, $month, $day );
		} elseif ( ! checkdate( $month, $day, $year ) ) {
			throw new InvalidArgumentException( 'That date does not exist.' );
		}

		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}

	/**
	 * Whether the reader uses the Persian calendar.
	 *
	 * @return bool
	 */
	private function is_persian(): bool {
		return str_starts_with( $this->locale, 'fa' );
	}
}
