<?php
/**
 * Jalali (Persian solar) calendar arithmetic.
 *
 * @package Aiw
 */

namespace Aiw\Core\I18n;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Conversion without a PHP extension, using the published 2820-year break table (jalaali algorithm).
 */
final class Jalali {

	/**
	 * Jalali years at which the leap cycle changes. Years outside the table are refused.
	 */
	private const BREAKS = array( -61, 9, 38, 199, 426, 686, 756, 818, 1111, 1181, 1210, 1635, 2060, 2097, 2192, 2262, 2324, 2394, 2456, 3178 );

	/**
	 * Last year whose end the table can tell.
	 */
	private const LAST_YEAR = 3176;

	/**
	 * Converts a Gregorian date.
	 *
	 * @param int $year  Year.
	 * @param int $month Month.
	 * @param int $day   Day.
	 * @return array{int, int, int} Jalali year, month, day.
	 * @throws InvalidArgumentException When the date does not exist or is out of range.
	 */
	public static function from_gregorian( int $year, int $month, int $day ): array {
		// Also keeps the year to the four digits the date parser reads.
		if ( ! checkdate( $month, $day, $year ) || $year < 622 || $year > 3798 ) {
			throw new InvalidArgumentException( 'That Gregorian date does not exist.' );
		}

		$date   = self::utc( sprintf( '%04d-%02d-%02d', $year, $month, $day ) );
		$jalali = $year - 621;

		if ( $date < self::first_day( $jalali ) ) {
			--$jalali;
		}

		if ( $jalali < 1 || $jalali > self::LAST_YEAR ) {
			throw new InvalidArgumentException( 'The year is outside the supported range.' );
		}

		$passed = (int) self::first_day( $jalali )->diff( $date )->days;

		return $passed < 186
			? array( $jalali, 1 + intdiv( $passed, 31 ), 1 + $passed % 31 )
			: array( $jalali, 7 + intdiv( $passed - 186, 30 ), 1 + ( $passed - 186 ) % 30 );
	}

	/**
	 * Converts a Jalali date.
	 *
	 * @param int $year  Year.
	 * @param int $month Month.
	 * @param int $day   Day.
	 * @return array{int, int, int} Gregorian year, month, day.
	 * @throws InvalidArgumentException When the date does not exist or is out of range.
	 */
	public static function to_gregorian( int $year, int $month, int $day ): array {
		if ( $year < 1 || $year > self::LAST_YEAR || $month < 1 || $month > 12 || $day < 1 || $day > ( $month <= 6 ? 31 : 30 ) ) {
			throw new InvalidArgumentException( 'That Jalali date does not exist.' );
		}

		$passed = ( $month <= 7 ? ( $month - 1 ) * 31 : 186 + ( $month - 7 ) * 30 ) + $day - 1;
		$date   = self::first_day( $year )->modify( '+' . $passed . ' days' );
		$result = array( (int) $date->format( 'Y' ), (int) $date->format( 'n' ), (int) $date->format( 'j' ) );

		// The 30th of Esfand exists only in leap years: anything that does not come back is not a date.
		if ( self::from_gregorian( ...$result ) !== array( $year, $month, $day ) ) {
			throw new InvalidArgumentException( 'That Jalali date does not exist.' );
		}

		return $result;
	}

	/**
	 * Gregorian date of 1 Farvardin.
	 *
	 * @param int $year Jalali year.
	 * @return DateTimeImmutable
	 * @throws InvalidArgumentException When the year is out of range.
	 */
	private static function first_day( int $year ): DateTimeImmutable {
		$previous = self::BREAKS[0];

		if ( $year < $previous || $year >= self::BREAKS[ count( self::BREAKS ) - 1 ] ) {
			throw new InvalidArgumentException( 'The year is outside the supported range.' );
		}

		$leap_days = -14;
		$jump      = 0;

		foreach ( array_slice( self::BREAKS, 1 ) as $next ) {
			$jump = $next - $previous;

			if ( $year < $next ) {
				break;
			}

			$leap_days += intdiv( $jump, 33 ) * 8 + intdiv( $jump % 33, 4 );
			$previous   = $next;
		}

		$passed     = $year - $previous;
		$leap_days += intdiv( $passed, 33 ) * 8 + intdiv( $passed % 33 + 3, 4 );

		if ( 4 === $jump % 33 && 4 === $jump - $passed ) {
			++$leap_days;
		}

		$gregorian = $year + 621;
		$march     = 20 + $leap_days - ( intdiv( $gregorian, 4 ) - intdiv( ( intdiv( $gregorian, 100 ) + 1 ) * 3, 4 ) - 150 );

		return self::utc( sprintf( '%04d-03-01', $gregorian ) )->modify( '+' . ( $march - 1 ) . ' days' );
	}

	/**
	 * Midnight UTC of a date.
	 *
	 * @param string $date Y-m-d.
	 * @return DateTimeImmutable
	 */
	private static function utc( string $date ): DateTimeImmutable {
		return new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) );
	}
}
