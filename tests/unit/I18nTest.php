<?php
/**
 * Normalizer, Jalali calendar and catalogue (AIW-504).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Core\I18n\DateDisplay;
use Aiw\Core\I18n\Jalali;
use Aiw\Core\I18n\TextNormalizer;
use Aiw\Tools\Translations;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/tools/Translations.php';

/**
 * Pure PHP behaviour.
 */
class I18nTest extends TestCase {

	/**
	 * Table of inputs and their one form.
	 */
	public function test_normalization_table_and_repeatability() {
		$z     = "\u{200C}";
		$cases = array(
			'علي كريمى'           => 'علی کریمی',
			'۱۲۳۴۵۶۷۸۹۰'          => '1234567890',
			'١٢٣'                 => '123',
			'می¬شود'              => "می{$z}شود",
			"می\u{200B}شود"       => "می{$z}شود",
			"می{$z}{$z}شود"       => "می{$z}شود",
			"{$z}کتاب{$z} ها{$z}" => 'کتاب ها',
			"a{$z} {$z}b"         => 'a b',
			'plain text 42'       => 'plain text 42',
			''                    => '',
		);

		foreach ( $cases as $input => $expected ) {
			$once = TextNormalizer::normalize( (string) $input );
			$this->assertSame( $expected, $once, (string) $input );
			$this->assertSame( $once, TextNormalizer::normalize( $once ) );
		}

		$this->expectException( InvalidArgumentException::class );
		TextNormalizer::normalize( "\xB1\x31" );
	}

	/**
	 * Known dates, including both sides of leap years.
	 */
	public function test_jalali_known_dates() {
		$known = array(
			'2024-03-20' => array( 1403, 1, 1 ),
			'2025-03-20' => array( 1403, 12, 30 ),
			'2025-03-21' => array( 1404, 1, 1 ),
			'2021-03-20' => array( 1399, 12, 30 ),
			'2026-03-20' => array( 1404, 12, 29 ),
			'2026-12-29' => array( 1405, 10, 8 ),
			'1979-02-11' => array( 1357, 11, 22 ),
		);

		foreach ( $known as $gregorian => $jalali ) {
			$parts = array_map( 'intval', explode( '-', $gregorian ) );
			$this->assertSame( $jalali, Jalali::from_gregorian( ...$parts ), $gregorian );
			$this->assertSame( $parts, Jalali::to_gregorian( ...$jalali ), $gregorian );
		}
	}

	/**
	 * Every day of sixty years comes back unchanged.
	 */
	public function test_jalali_round_trips() {
		$day    = new DateTimeImmutable( '1990-01-01', new DateTimeZone( 'UTC' ) );
		$failed = array();

		for ( $i = 0; $i < 22000; $i++, $day = $day->modify( '+1 day' ) ) {
			$parts = array( (int) $day->format( 'Y' ), (int) $day->format( 'n' ), (int) $day->format( 'j' ) );

			if ( Jalali::to_gregorian( ...Jalali::from_gregorian( ...$parts ) ) !== $parts ) {
				$failed[] = $day->format( 'Y-m-d' );
			}
		}

		$this->assertSame( array(), $failed );
	}

	/**
	 * The first and last supported years come back unchanged.
	 */
	public function test_jalali_range_boundaries_round_trip() {
		foreach ( array( array( 1, 1, 1 ), array( 3176, 12, 29 ) ) as $date ) {
			$this->assertSame( $date, Jalali::from_gregorian( ...Jalali::to_gregorian( ...$date ) ) );
		}
	}

	/**
	 * Impossible dates are refused, never rolled over.
	 */
	public function test_invalid_dates_are_rejected() {
		$display = new DateDisplay( 'fa_IR', new DateTimeZone( 'Asia/Tehran' ) );
		$bad     = array(
			static fn() => Jalali::to_gregorian( 1404, 12, 30 ),
			static fn() => Jalali::to_gregorian( 1404, 7, 31 ),
			static fn() => Jalali::to_gregorian( 1404, 13, 1 ),
			static fn() => Jalali::to_gregorian( 4000, 1, 1 ),
			static fn() => Jalali::from_gregorian( 2026, 2, 30 ),
			static fn() => Jalali::to_gregorian( 3177, 10, 12 ),
			static fn() => Jalali::to_gregorian( 0, 1, 1 ),
			static fn() => Jalali::from_gregorian( 10000, 1, 1 ),
			static fn() => Jalali::from_gregorian( 560, 4, 1 ),
			static fn() => Jalali::from_gregorian( 3799, 1, 1 ),
			static fn() => $display->parse_date( '۰۰۰۰/۰۱/۰۱' ),
			static fn() => $display->parse_date( '1405/10-08' ),
			static fn() => $display->parse_date( 'yesterday' ),
			static fn() => $display->parse_date( "1405/10/08\nx" ),
			static fn() => ( new DateDisplay( 'en_US', new DateTimeZone( 'UTC' ) ) )->parse_date( '2026-02-30' ),
			static fn() => $display->format( '2026-02-30 10:00:00' ),
			static fn() => $display->format( '2026-12-29' ),
		);

		foreach ( $bad as $index => $call ) {
			try {
				$call();
				$this->fail( "Case {$index} was accepted." );
			} catch ( InvalidArgumentException $error ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	/**
	 * Persian readers see Jalali in the site's time zone; input goes back to Gregorian.
	 */
	public function test_persian_display_and_input() {
		$display = new DateDisplay( 'fa_IR', new DateTimeZone( 'Asia/Tehran' ) );

		$this->assertSame( '۱۴۰۵/۱۰/۰۹ ۰۱:۳۰', $display->format( '2026-12-29 22:00:00' ) );
		$this->assertSame( '2026-12-29', $display->parse_date( ' ۱۴۰۵/۱۰/۰۸ ' ) );
		$this->assertSame( '2026-12-29', ( new DateDisplay( 'en_US', new DateTimeZone( 'UTC' ) ) )->parse_date( '2026-12-29' ) );
	}

	/**
	 * Every string is translated, placeholders match, and the generated files are current.
	 */
	public function test_persian_catalogue_is_complete_and_current() {
		$plugin  = dirname( __DIR__, 2 ) . '/plugin';
		$source  = Translations::source_strings( $plugin );
		$persian = Translations::catalogue( $plugin . '/languages/aiw-platform-fa_IR.po' );
		$loaded  = require $plugin . '/languages/aiw-platform-fa_IR.l10n.php';

		$this->assertNotEmpty( $source );
		$this->assertEqualsCanonicalizing( array_keys( $source ), array_keys( $persian ), 'fa_IR.po is out of date.' );
		$this->assertEqualsCanonicalizing( array_keys( $source ), array_keys( $loaded['messages'] ), 'Run tools/make-translations.php.' );

		foreach ( $persian as $message => $translation ) {
			$this->assertNotSame( '', $translation, $message );
			$this->assertSame( $translation, $loaded['messages'][ $message ] ?? null, $message );

			preg_match_all( '/%(\d+\$)?[sd]/', $message, $expected );
			preg_match_all( '/%(\d+\$)?[sd]/', $translation, $actual );
			$this->assertEqualsCanonicalizing( $expected[0], $actual[0], $message );
		}

		foreach ( Translations::script_strings( $plugin ) as $script => $messages ) {
			$this->assertNotEmpty( $messages, $script );
			$this->assertStringEqualsFile( "$plugin/languages/aiw-platform-fa_IR-aiw-$script.json", Translations::script_catalogue( $messages, $persian ), 'Run tools/make-translations.php.' );
		}

		$template = (string) file_get_contents( $plugin . '/languages/aiw-platform.pot' );

		foreach ( array_keys( $source ) as $message ) {
			$this->assertStringContainsString( 'msgid "' . addcslashes( (string) $message, "\"\\\n" ) . '"', $template );
		}
	}
}
