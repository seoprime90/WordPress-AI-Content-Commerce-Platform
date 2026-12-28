<?php
/**
 * Unit tests for PeriodClock timezone period boundaries and UTC timestamps.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Gateway\Budget\PeriodClock;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * PeriodClock unit tests.
 */
final class BudgetPeriodClockTest extends TestCase {

	/**
	 * Site and user period keys follow the site's timezone while storage timestamps stay UTC.
	 */
	public function test_site_and_user_periods_follow_site_timezone(): void {
		// 2026-12-31 21:00:00 UTC is already 2027-01-01 00:30:00 in Asia/Tehran (+03:30).
		$utc_ts = gmmktime( 21, 0, 0, 12, 31, 2026 );
		$clock  = new PeriodClock(
			static fn(): int => $utc_ts,
			static fn(): DateTimeZone => new DateTimeZone( 'Asia/Tehran' )
		);

		$this->assertSame( '2026-12-31 21:00:00', $clock->utc_datetime() );
		$this->assertSame( '2027-01', $clock->site_period() );
		$this->assertSame( '2027-01-01', $clock->user_period() );
		$this->assertSame( '2026-12-31 21:00', $clock->rate_period() );
	}

	/**
	 * Negative UTC offsets keep the prior month/day until local midnight.
	 */
	public function test_negative_offset_stays_in_local_day_and_month(): void {
		// 2027-01-01 02:30:00 UTC is still 2026-12-31 21:30:00 in America/New_York (-05:00).
		$utc_ts = gmmktime( 2, 30, 0, 1, 1, 2027 );
		$clock  = new PeriodClock(
			static fn(): int => $utc_ts,
			static fn(): DateTimeZone => new DateTimeZone( 'America/New_York' )
		);

		$this->assertSame( '2026-12', $clock->site_period() );
		$this->assertSame( '2026-12-31', $clock->user_period() );
		$this->assertSame( '2027-01-01 02:30:00', $clock->utc_datetime() );
	}

	/**
	 * UTC datetime parsing and seconds-until-next-minute calculation work accurately.
	 */
	public function test_parse_utc_and_retry_after_minute(): void {
		$at_25 = gmmktime( 12, 0, 25, 12, 28, 2026 );
		$at_00 = gmmktime( 12, 0, 0, 12, 28, 2026 );
		$clock = new PeriodClock( static fn(): int => $at_25 );

		$this->assertSame( $at_25, $clock->parse_utc_datetime( $clock->utc_datetime( $at_25 ) ) );
		$this->assertNull( $clock->parse_utc_datetime( 'not-a-date' ) );
		$this->assertSame( 35, $clock->seconds_until_next_minute( $at_25 ) );
		$this->assertSame( 60, $clock->seconds_until_next_minute( $at_00 ) );
	}
}
