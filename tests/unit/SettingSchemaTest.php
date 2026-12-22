<?php
/**
 * Setting declarations and value rules.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Contracts\Settings\Schema;
use Aiw\Contracts\Settings\SettingField;
use Aiw\Contracts\Settings\SettingType;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Covers SettingField and Schema.
 */
final class SettingSchemaTest extends TestCase {

	/**
	 * Values each type takes and refuses.
	 */
	public function test_accepts_only_the_declared_type(): void {
		$text = new SettingField( 'voice', SettingType::Text, '', maxLength: 3 );
		$this->assertTrue( $text->accepts( "a\nb" ) );
		$this->assertTrue( $text->accepts( 'سلا' ) );
		foreach ( array( 'abcd', "a\x00", "\xC3\x28", 5, null, array() ) as $value ) {
			$this->assertFalse( $text->accepts( $value ) );
		}

		$number = new SettingField( 'limit', SettingType::Integer, 5, min: 1, max: 10 );
		$this->assertTrue( $number->accepts( 10 ) );
		foreach ( array( 0, 11, '5', 5.0, true, null ) as $value ) {
			$this->assertFalse( $number->accepts( $value ) );
		}

		$flag = new SettingField( 'on', SettingType::Boolean, false );
		$this->assertTrue( $flag->accepts( true ) );
		foreach ( array( 0, 1, '1', 'false', null ) as $value ) {
			$this->assertFalse( $flag->accepts( $value ) );
		}

		$list = new SettingField( 'langs', SettingType::TextList, array(), array( 'fa', 'en' ) );
		$this->assertTrue( $list->accepts( array( 'fa', 'en' ) ) );
		foreach ( array( 'fa', array( 'de' ), array( 'a' => 'fa' ), array( 1 ), array_fill( 0, 101, 'fa' ) ) as $value ) {
			$this->assertFalse( $list->accepts( $value ) );
		}
	}

	/**
	 * Names that mark a secret cannot be declared.
	 */
	public function test_secret_names_are_impossible(): void {
		foreach ( array( 'password', 'smtp_pwd', 'client_secret', 'access_token', 'api_key', 'apikey', 'openai_api_keys', 'private_key', 'credentials', 'auth_cookie', 'token', 'refresh_tokens' ) as $name ) {
			try {
				new SettingField( $name, SettingType::Text, '' );
				$this->fail( $name );
			} catch ( InvalidArgumentException $error ) {
				$this->assertStringContainsString( 'secrets', $error->getMessage(), $name );
			}
		}

		foreach ( array( 'max_tokens', 'primary_keyword', 'author_name', 'keyword_limit', 'monkey' ) as $name ) {
			$this->assertSame( $name, ( new SettingField( $name, SettingType::Text, '' ) )->name );
		}
	}

	/**
	 * Declarations that must fail.
	 *
	 * @return array<string, array{callable}>
	 */
	public static function impossible(): array {
		return array(
			'upper case name'       => array( static fn() => new SettingField( 'Name', SettingType::Text, '' ) ),
			'default of wrong type' => array( static fn() => new SettingField( 'a', SettingType::Integer, '1' ) ),
			'default out of range'  => array( static fn() => new SettingField( 'a', SettingType::Integer, 0, min: 1 ) ),
			'default not a choice'  => array( static fn() => new SettingField( 'a', SettingType::Text, '', array( 'x' ) ) ),
			'choices on a number'   => array( static fn() => new SettingField( 'a', SettingType::Integer, 1, array( 'x' ) ) ),
			'range on text'         => array( static fn() => new SettingField( 'a', SettingType::Text, '', min: 1 ) ),
			'no length'             => array( static fn() => new SettingField( 'a', SettingType::Text, '', maxLength: 0 ) ),
			'other capability'      => array( static fn() => new Schema( array(), 'manage_options' ) ),
			'not a field'           => array( static fn() => new Schema( array( 'a' ) ) ),
		);
	}

	/**
	 * Each impossible declaration is refused.
	 *
	 * @dataProvider impossible
	 *
	 * @param callable $build Constructs the object.
	 */
	public function test_refuses( callable $build ): void {
		$this->expectException( InvalidArgumentException::class );
		$build();
	}
}
