<?php
/**
 * No canary survives redaction.
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Core\Logging\SecretRedactor;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * Covers SecretRedactor.
 */
final class SecretRedactorTest extends TestCase {

	private const CANARY = 'CANARY7f3a';

	/**
	 * Text that carries the canary the way a secret would.
	 *
	 * @return array<string, array{string}>
	 */
	public static function carriers(): array {
		$c    = self::CANARY;
		$long = $c . 'x9Qm2Lp8Vb4Nc6Zr1Ty5Ug3Ih7Ok';

		return array(
			'authorization header'  => array( "Authorization: Bearer $c" ),
			'proxy header'          => array( "Proxy-Authorization=Digest user=\"a\", response=\"$c\"" ),
			'cookie header'         => array( "Set-Cookie: wordpress_logged_in=$c; path=/" ),
			'api key header'        => array( "x-api-key: $c" ),
			'bearer in prose'       => array( "sent Bearer {$c}abcdef to the server" ),
			'url password'          => array( "https://admin:$c@example.test/path" ),
			'url password with at'  => array( "mysql://root:pa@$c@db.example.test/x" ),
			'url query'             => array( "GET https://api.example.test/v1?code=$c&x=1" ),
			'url later parameter'   => array( "https://example.test/?a=1&b=$c" ),
			'relative query'        => array( "/wp-json/aiw/v1/x?anything=$c" ),
			'url fragment'          => array( "https://example.test/cb#state=$c" ),
			'name equals value'     => array( "password=$c" ),
			'name colon value'      => array( "client_secret: $c" ),
			'json string'           => array( '{"api_key":"' . $c . '","ok":true}' ),
			'quoted with spaces'    => array( "password = \"two words $c\"" ),
			'oauth value'           => array( "oauth_code=$c" ),
			'php array dump'        => array( "'access_token' => '$c'" ),
			'sk key'                => array( "Incorrect API key provided: sk-proj-$c" ),
			'google key'            => array( "key AIzaSy{$c}abcdefghij0123456789 rejected" ),
			'github token'          => array( "ghp_{$c}abcdefghij0123456789" ),
			'jwt'                   => array( "eyJhbGciOiJIUzI1NiJ9.$c.sig" ),
			'private key'           => array( "-----BEGIN RSA PRIVATE KEY-----\n$c\n-----END RSA PRIVATE KEY-----" ),
			'cut private key'       => array( "-----BEGIN PRIVATE KEY-----\n$c" ),
			'long unlabelled token' => array( "provider said $long is invalid" ),
			'secret past the cut'   => array( str_repeat( 'a ', 995 ) . "password=$c" ),
		);
	}

	/**
	 * Each carrier loses the canary, in text, nested in arrays and in exceptions.
	 *
	 * @dataProvider carriers
	 *
	 * @param string $text Text with the canary.
	 */
	public function test_canary_does_not_survive( string $text ): void {
		$redactor = new SecretRedactor();
		$value    = array(
			'plain'  => $text,
			'nested' => array( 'deeper' => array( $text ) ),
			'error'  => new RuntimeException( $text ),
			$text    => 'as a key',
		);

		$this->assertStringNotContainsString( self::CANARY, (string) json_encode( $redactor->redact( $value ) ) );
	}

	/**
	 * A value under a secret-sounding name is removed whatever it looks like.
	 */
	public function test_secret_names_remove_any_value(): void {
		$safe = ( new SecretRedactor() )->redact(
			array(
				'password'      => 'a b',
				'API_KEY'       => array( 'x' ),
				'Authorization' => 'x',
				'refreshToken'  => 12345,
				'key'           => 'x',
				'licenseKey'    => 'x',
				'outer'         => array( 'db_pwd' => 'x' ),
			)
		);

		$this->assertSame( array_fill( 0, 6, SecretRedactor::MASK ), array_values( array_slice( $safe, 0, 6 ) ) );
		$this->assertSame( SecretRedactor::MASK, $safe['outer']['db_pwd'] );
	}

	/**
	 * Ordinary diagnostic data stays readable.
	 */
	public function test_ordinary_values_are_kept(): void {
		$value = array(
			'job'           => '3f2b8c1e-9d4a-4b7f-8e21-5a6c7d8e9f00',
			'output_tokens' => 512,
			'attempt'       => 2,
			'post_author'   => 'editor',
			'cached'        => false,
			'model'         => 'example-model-1',
			'url'           => 'https://example.test/wp-admin/admin.php',
			'note'          => 'Was the request sent? Yes.',
			'file'          => '/var/www/html/wp-content/plugins/aiw-platform/src/Kernel.php',
		);

		$this->assertSame( $value, ( new SecretRedactor() )->redact( $value ) );
	}

	/**
	 * Objects are not opened, and size and depth are bounded.
	 */
	public function test_objects_depth_and_size(): void {
		$redactor       = new SecretRedactor();
		$object         = new stdClass();
		$object->secret = self::CANARY;
		$loop           = array();
		$loop['self']   = &$loop;

		$this->assertSame( '[stdClass]', $redactor->redact( $object ) );
		$this->assertStringContainsString( '[too deep]', (string) json_encode( $redactor->redact( $loop ) ) );
		$this->assertSame( 2005, strlen( $redactor->redact( str_repeat( 'a ', 3000 ) ) ) );
		$this->assertSame( 50, $redactor->redact( range( 1, 150 ) )['[more]'] );
	}

	/**
	 * The byte limit never splits a character, wherever it falls.
	 */
	public function test_cut_keeps_utf8_whole(): void {
		foreach ( array( '', 'a', 'aa', 'aaa' ) as $shift ) {
			$text = ( new SecretRedactor() )->redact( $shift . str_repeat( 'خطا‌ ', 500 ) );

			$this->assertSame( 1, preg_match( '//u', (string) $text ), "shift $shift" );
			$this->assertStringEndsWith( '[cut]', (string) $text );
		}
	}
}
