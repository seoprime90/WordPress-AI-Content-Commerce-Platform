<?php
/**
 * Translation loading (AIW-504).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Core\I18n\DateDisplay;
use DateTimeZone;
use WP_UnitTestCase;

/**
 * The bundled Persian catalogue on a real WordPress.
 */
class I18nTest extends WP_UnitTestCase {

	/**
	 * Back to the source language.
	 */
	public function tear_down() {
		remove_all_filters( 'determine_locale' );
		remove_all_filters( 'locale' );
		remove_all_filters( 'load_textdomain_mofile' );
		unload_textdomain( 'aiw-platform', true );

		parent::tear_down();
	}

	/**
	 * A Persian locale loads the shipped strings; other locales stay English.
	 */
	public function test_persian_strings_load() {
		$this->assertNotFalse( has_action( 'init', 'aiw_platform_load_translations' ) );
		$this->assertSame( 'There is no such job.', __( 'There is no such job.', 'aiw-platform' ) );

		// The test site loads the plugin from outside wp-content/plugins, so point the request at it.
		add_filter(
			'load_textdomain_mofile',
			static function ( string $file, string $domain ): string {
				return 'aiw-platform' === $domain && str_ends_with( $file, '/languages/aiw-platform-fa_IR.mo' )
					? AIW_PLUGIN_DIR . 'languages/aiw-platform-fa_IR.mo'
					: $file;
			},
			10,
			2
		);
		add_filter( 'locale', static fn() => 'fa_IR' );
		add_filter( 'determine_locale', static fn() => 'fa_IR' );
		unload_textdomain( 'aiw-platform', true );
		aiw_platform_load_translations();

		$this->assertSame( 'چنین کاری وجود ندارد.', __( 'There is no such job.', 'aiw-platform' ) );
	}

	/**
	 * Other readers get the site's own date and time formats.
	 */
	public function test_non_persian_dates_use_the_site_format() {
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );

		$this->assertSame( '2026-12-30 01:30', ( new DateDisplay( 'en_US', new DateTimeZone( 'Asia/Tehran' ) ) )->format( '2026-12-29 22:00:00' ) );
	}
}
