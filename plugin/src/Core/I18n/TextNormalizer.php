<?php
/**
 * Persian and Arabic text normalization.
 *
 * @package Aiw
 */

namespace Aiw\Core\I18n;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * One form for search and matching. Normalizing twice changes nothing.
 */
final class TextNormalizer {

	/**
	 * Arabic letters typed for Persian ones, Persian and Arabic digits, and stand-ins for the half-space.
	 */
	private const CHARACTERS = array(
		'ي'        => 'ی',
		'ى'        => 'ی',
		'ك'        => 'ک',
		'۰'        => '0',
		'۱'        => '1',
		'۲'        => '2',
		'۳'        => '3',
		'۴'        => '4',
		'۵'        => '5',
		'۶'        => '6',
		'۷'        => '7',
		'۸'        => '8',
		'۹'        => '9',
		'٠'        => '0',
		'١'        => '1',
		'٢'        => '2',
		'٣'        => '3',
		'٤'        => '4',
		'٥'        => '5',
		'٦'        => '6',
		'٧'        => '7',
		'٨'        => '8',
		'٩'        => '9',
		// The not sign and zero-width space are what some keyboards and editors produce instead.
		'¬'        => "\u{200C}",
		"\u{200B}" => "\u{200C}",
	);

	/**
	 * Normalizes text.
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 * @throws InvalidArgumentException When the text is not UTF-8.
	 */
	public static function normalize( string $text ): string {
		if ( 1 !== preg_match( '//u', $text ) ) {
			throw new InvalidArgumentException( 'The text is not valid UTF-8.' );
		}

		$text = strtr( $text, self::CHARACTERS );

		// A half-space joins two parts of a word: none beside a space or at an end, and never two.
		$text = (string) preg_replace( '/(?<=\s|^)\x{200C}+|\x{200C}+(?=\s|$)/u', '', $text );

		return (string) preg_replace( '/\x{200C}{2,}/u', "\u{200C}", $text );
	}
}
