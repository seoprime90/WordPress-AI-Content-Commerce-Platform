<?php
/**
 * Unit tests for JobArgsValidator (AIW-502).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Core\Jobs\JobArgsValidator;
use Aiw\Core\Logging\SecretRedactor;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Covers job type validation, module derivation and id-only argument rules.
 */
final class JobArgsValidatorTest extends TestCase {

	/**
	 * Validator under test.
	 *
	 * @var JobArgsValidator
	 */
	private JobArgsValidator $validator;

	/**
	 * Builds the validator.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->validator = new JobArgsValidator( new SecretRedactor() );
	}

	/**
	 * Valid job types pass and derive the expected module name.
	 */
	public function test_accepts_valid_types_and_derives_module(): void {
		$this->validator->assert_valid_type( 'content.draft' );
		$this->validator->assert_valid_type( 'core.retention_purge' );
		$this->validator->assert_valid_type( 'maintenance' );
		$this->validator->assert_valid_type( 'products:sync-1' );

		$this->assertSame( 'content', $this->validator->module_for_type( 'content.draft' ) );
		$this->assertSame( 'core', $this->validator->module_for_type( 'core.retention_purge' ) );
		$this->assertSame( 'core', $this->validator->module_for_type( 'maintenance' ) );
	}

	/**
	 * Invalid job types are rejected.
	 *
	 * @dataProvider invalid_types
	 *
	 * @param string $type Candidate type.
	 */
	public function test_rejects_invalid_types( string $type ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->validator->assert_valid_type( $type );
	}

	/**
	 * Invalid job type cases.
	 *
	 * @return array<string, array{string}>
	 */
	public static function invalid_types(): array {
		return array(
			'empty'             => array( '' ),
			'uppercase'         => array( 'Content.Draft' ),
			'starts with digit' => array( '1job' ),
			'whitespace'        => array( 'content draft' ),
			'too long'          => array( str_repeat( 'a', 65 ) ),
			'slash'             => array( 'content/draft' ),
		);
	}

	/**
	 * Valid id-only arguments pass unchanged.
	 */
	public function test_accepts_id_only_arguments(): void {
		$args = array(
			'post_id'      => 42,
			'site_id'      => 0,
			'author_id'    => 7,
			'request_uuid' => '550e8400-e29b-41d4-a716-446655440000',
			'task'         => 'content.draft',
			'sku'          => 'SKU-123_A',
			'item_ids'     => array( 1, 2, 3, 'abc-4' ),
		);

		$this->assertSame( $args, $this->validator->validate_args( $args ) );
		$this->assertSame( array(), $this->validator->validate_args( array() ) );
	}

	/**
	 * Non-id arguments, secrets and large blobs are refused.
	 *
	 * @dataProvider invalid_args
	 *
	 * @param array<mixed> $args Candidate arguments.
	 */
	public function test_rejects_non_id_arguments( array $args ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->validator->validate_args( $args );
	}

	/**
	 * Invalid job argument cases.
	 *
	 * @return array<string, array{array<mixed>}>
	 */
	public static function invalid_args(): array {
		return array(
			'numeric top-level key'  => array( array( 123 ) ),
			'uppercase key'          => array( array( 'PostId' => 1 ) ),
			'secret key api_key'     => array( array( 'api_key' => 'abc123' ) ),
			'secret key token'       => array( array( 'token' => 'abc123' ) ),
			'secret key password'    => array( array( 'password' => 'abc123' ) ),
			'secret key key'         => array( array( 'key' => 'abc123' ) ),
			'secret key auth'        => array( array( 'auth_header' => 'abc123' ) ),
			'secret-like value sk'   => array( array( 'ref' => 'sk-live1234567890' ) ),
			'secret-like value aiza' => array( array( 'ref' => 'AIzaSyD1234567890123456789012345' ) ),
			'long random token'      => array( array( 'ref' => 'a1b2c3d4e5f6g7h8i9j0k1l2m3n4o5p6' ) ),
			'prose with spaces'      => array( array( 'prompt' => 'Write a product description' ) ),
			'url'                    => array( array( 'url' => 'https://example.test/page?secret=1' ) ),
			'too long string'        => array( array( 'slug' => str_repeat( 'a', 65 ) ) ),
			'empty string'           => array( array( 'slug' => '' ) ),
			'negative int'           => array( array( 'post_id' => -1 ) ),
			'float'                  => array( array( 'post_id' => 1.5 ) ),
			'bool'                   => array( array( 'flag' => true ) ),
			'null value'             => array( array( 'post_id' => null ) ),
			'object'                 => array( array( 'post' => new stdClass() ) ),
			'nested associative'     => array( array( 'post' => array( 'title' => 'Hi' ) ) ),
			'list of arrays'         => array( array( 'items' => array( array( 1 ) ) ) ),
			'list too long'          => array( array( 'ids' => range( 1, 101 ) ) ),
			'too many keys'          => array( array_combine( array_map( static fn ( int $i ): string => 'id_' . $i, range( 1, 51 ) ), range( 1, 51 ) ) ),
		);
	}
}
