<?php
/**
 * Unit tests for the Skill file format parser and validator (AIW2-301).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Modules\Skills\Format\SkillIssueCode;
use Aiw\Modules\Skills\Format\SkillLanguage;
use Aiw\Modules\Skills\Format\SkillParser;
use Aiw\Modules\Skills\Format\SkillType;
use Aiw\Modules\Skills\Format\ValidationContext;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Covers SkillParser, HeaderParser, BodyParser and SecretLikeDetector.
 */
final class SkillFormatTest extends TestCase {

	/**
	 * The specification example parses cleanly with all metadata and sections.
	 */
	public function test_parses_specification_example(): void {
		$source = <<<'MD'
---
skill: 1                      # format version
id: laptop-descriptions
name: Laptop descriptions
type: product_category        # global | content_category | product_type | product_category | brand
targets: [laptops]            # category or brand slugs, or WooCommerce type ids; empty for global
language: fa                  # fa | en | any
tasks: [product.description]  # task ids, or product.* / content.*
priority: 50                  # 0-100, breaks ties at the same level
---
## Tone {#tone}
Plain and factual.

## Claims {#claims locked}
Never state battery life unless the input data gives it.
MD;

		$context = new ValidationContext(
			known_tasks: array( 'product.description', 'content.draft' ),
			known_product_categories: array( 'laptops' )
		);

		$result = ( new SkillParser() )->parse( $source, $context );

		$this->assertTrue( $result->is_valid() );
		$this->assertSame( array(), $result->errors );
		$this->assertSame( array(), $result->warnings );
		$this->assertNotNull( $result->skill );

		$skill = $result->skill;
		$this->assertSame( 1, $skill->format_version );
		$this->assertSame( 'laptop-descriptions', $skill->id );
		$this->assertSame( 'Laptop descriptions', $skill->name );
		$this->assertSame( SkillType::ProductCategory, $skill->type );
		$this->assertSame( array( 'laptops' ), $skill->targets );
		$this->assertSame( SkillLanguage::Fa, $skill->language );
		$this->assertSame( array( 'product.description' ), $skill->tasks );
		$this->assertSame( 50, $skill->priority );
		$this->assertCount( 2, $skill->sections );

		$this->assertSame( 'tone', $skill->sections[0]->key );
		$this->assertFalse( $skill->sections[0]->locked );
		$this->assertSame( 2, $skill->sections[0]->heading_level );
		$this->assertSame( 'Tone', $skill->sections[0]->heading_title );
		$this->assertSame( 'Plain and factual.', $skill->sections[0]->body );
		$this->assertSame( "## Tone\nPlain and factual.", $skill->sections[0]->render() );

		$this->assertSame( 'claims', $skill->sections[1]->key );
		$this->assertTrue( $skill->sections[1]->locked );
		$this->assertSame( 'Claims', $skill->sections[1]->heading_title );
		$this->assertSame( 'Never state battery life unless the input data gives it.', $skill->sections[1]->body );
	}

	/**
	 * Global Skills allow empty or omitted targets, block lists, quoted strings, and default priority.
	 */
	public function test_parses_global_block_lists_quoted_strings_and_defaults(): void {
		$source = <<<'MD'
---
skill: 1
id: global-persian
name: "قواعد کلی: لحن و نگارش # اصلی" # inline comment
type: global
targets: []
language: any
tasks:
  - content.*
  - 'product.description'
---
متن مقدماتی بدون کلید.

## لحن {#tone}
از نیم‌فاصله در «می‌شود» استفاده کن.

### مثال‌ها
- متن ساده و دقیق

---

## نکات عمومی
این بخش کلید ندارد.
MD;

		$context = new ValidationContext(
			known_tasks: array( 'content.draft', 'product.description' )
		);

		$result = ( new SkillParser() )->parse( $source, $context );

		$this->assertTrue( $result->is_valid() );
		$this->assertSame( array(), $result->warnings );
		$this->assertNotNull( $result->skill );

		$skill = $result->skill;
		$this->assertSame( 'قواعد کلی: لحن و نگارش # اصلی', $skill->name );
		$this->assertSame( SkillType::GlobalScope, $skill->type );
		$this->assertSame( array(), $skill->targets );
		$this->assertSame( SkillLanguage::Any, $skill->language );
		$this->assertSame( array( 'content.*', 'product.description' ), $skill->tasks );
		$this->assertSame( 50, $skill->priority );

		// Unkeyed preamble, keyed #tone (including nested ### heading and ---), then unkeyed ## heading.
		$this->assertCount( 3, $skill->sections );
		$this->assertNull( $skill->sections[0]->key );
		$this->assertSame( 'متن مقدماتی بدون کلید.', $skill->sections[0]->body );
		$this->assertSame( 'tone', $skill->sections[1]->key );
		$this->assertStringContainsString( '### مثال‌ها', $skill->sections[1]->body );
		$this->assertStringContainsString( '---', $skill->sections[1]->body );
		$this->assertStringContainsString( 'می‌شود', $skill->sections[1]->body );
		$this->assertNull( $skill->sections[2]->key );
		$this->assertStringContainsString( '## نکات عمومی', $skill->sections[2]->body );
	}

	/**
	 * Omitting targets on a global Skill is valid, as is an empty body, CRLF endings, and a UTF-8 BOM.
	 */
	public function test_global_without_targets_empty_body_bom_and_crlf(): void {
		$source = "\xEF\xBB\xBF---\r\nskill: 1\r\nid: minimal-global\r\nname: Minimal\r\ntype: global\r\nlanguage: en\r\ntasks: [content.draft]\r\npriority: 0\r\n---\r\n";

		$result = ( new SkillParser() )->parse( $source );

		$this->assertTrue( $result->is_valid() );
		$this->assertNotNull( $result->skill );
		$this->assertSame( array(), $result->skill->targets );
		$this->assertSame( 0, $result->skill->priority );
		$this->assertSame( array(), $result->skill->sections );
		$this->assertSame( '', $result->skill->raw_body );
	}

	/**
	 * Headings inside fenced code blocks are plain text, never parsed as section headings.
	 */
	public function test_fenced_code_blocks_do_not_create_sections(): void {
		$source = <<<'MD'
---
skill: 1
id: code-example
name: Code Example
type: global
language: en
tasks: [content.draft]
priority: 100
---
## Tone {#tone}
Follow this example:

```markdown
## Tone {#tone}
Inside backtick fence.
```

~~~markdown
## Tone {#tone locked}
Inside tilde fence.
~~~
MD;

		$result = ( new SkillParser() )->parse( $source );

		$this->assertTrue( $result->is_valid() );
		$this->assertNotNull( $result->skill );
		$this->assertCount( 1, $result->skill->sections );
		$this->assertSame( 'tone', $result->skill->sections[0]->key );
		$this->assertStringContainsString( '## Tone {#tone}', $result->skill->sections[0]->body );
		$this->assertStringContainsString( '## Tone {#tone locked}', $result->skill->sections[0]->body );
	}

	/**
	 * PHP tags, shortcodes, HTML and links remain verbatim plain text with no errors or warnings.
	 */
	public function test_php_shortcodes_and_links_stay_plain_text(): void {
		$body = <<<'BODY'
## Examples {#examples}
Keep PHP literal: <?php echo "executed"; ?> and <?= 1 + 1 ?>.
Keep shortcodes literal: [gallery id="1"] and [products limit="4" category="laptops"].
Keep HTML literal: <script>window.pwned = true;</script>.
Keep links literal: [Style Guide](https://example.test/style?lang=fa#tone) and https://example.test/plain.
BODY;

		$source = "---\nskill: 1\nid: plain-text-check\nname: Plain Text\ntype: global\nlanguage: en\ntasks: [content.draft]\npriority: 50\n---\n" . $body;

		$result = ( new SkillParser() )->parse( $source );

		$this->assertTrue( $result->is_valid() );
		$this->assertSame( array(), $result->warnings );
		$this->assertNotNull( $result->skill );
		$this->assertSame( $body, $result->skill->raw_body );

		$rendered = $result->skill->sections[0]->render();
		$this->assertStringContainsString( '<?php echo "executed"; ?>', $rendered );
		$this->assertStringContainsString( '<?= 1 + 1 ?>', $rendered );
		$this->assertStringContainsString( '[gallery id="1"]', $rendered );
		$this->assertStringContainsString( '[products limit="4" category="laptops"]', $rendered );
		$this->assertStringContainsString( '<script>window.pwned = true;</script>', $rendered );
		$this->assertStringContainsString( '[Style Guide](https://example.test/style?lang=fa#tone)', $rendered );
		$this->assertStringContainsString( 'https://example.test/plain', $rendered );
	}

	/**
	 * Every listed validation error is produced.
	 *
	 * @dataProvider invalid_skills
	 *
	 * @param string         $source        Raw Skill file.
	 * @param SkillIssueCode $expected_code Expected error code.
	 */
	public function test_produces_each_listed_error( string $source, SkillIssueCode $expected_code ): void {
		$result = ( new SkillParser() )->parse( $source );

		$this->assertFalse( $result->is_valid() );
		$this->assertNull( $result->skill );
		$this->assertContains( $expected_code, $result->error_codes() );
	}

	/**
	 * Invalid Skill inputs covering every listed error.
	 *
	 * @return array<string, array{string, SkillIssueCode}>
	 */
	public static function invalid_skills(): array {
		return array(
			'missing type'              => array(
				"---\nskill: 1\nid: no-type\nname: No Type\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::MissingType,
			),
			'unknown type'              => array(
				"---\nskill: 1\nid: bad-type\nname: Bad Type\ntype: virtual\ntargets: [x]\nlanguage: en\ntasks: [product.description]\n---\nHello.",
				SkillIssueCode::UnknownType,
			),
			'missing id'                => array(
				"---\nskill: 1\nname: No Id\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::BadId,
			),
			'bad id uppercase'          => array(
				"---\nskill: 1\nid: BadId\nname: Bad\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::BadId,
			),
			'bad id spaces'             => array(
				"---\nskill: 1\nid: \"bad id\"\nname: Bad\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::BadId,
			),
			'bad id double hyphen'      => array(
				"---\nskill: 1\nid: bad--id\nname: Bad\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::BadId,
			),
			'bad id path traversal'     => array(
				"---\nskill: 1\nid: ../escape\nname: Bad\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::BadId,
			),
			'bad id too long'           => array(
				"---\nskill: 1\nid: " . str_repeat( 'a', 65 ) . "\nname: Bad\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::BadId,
			),
			'missing opening delimiter' => array(
				"skill: 1\nid: a\nname: A\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::UnreadableHeader,
			),
			'missing closing delimiter' => array(
				"---\nskill: 1\nid: a\nname: A\ntype: global\nlanguage: en\ntasks: [content.draft]\nHello.",
				SkillIssueCode::UnreadableHeader,
			),
			'malformed header line'     => array(
				"---\nskill: 1\nnot a key value line\nid: a\nname: A\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::UnreadableHeader,
			),
			'duplicate header key'      => array(
				"---\nskill: 1\nid: a\nid: b\nname: A\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::UnreadableHeader,
			),
			'unclosed quote in header'  => array(
				"---\nskill: 1\nid: a\nname: \"unterminated\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::UnreadableHeader,
			),
			'unclosed flow list'        => array(
				"---\nskill: 1\nid: a\nname: A\ntype: global\nlanguage: en\ntasks: [content.draft\n---\nHello.",
				SkillIssueCode::UnreadableHeader,
			),
			'nested flow list'          => array(
				"---\nskill: 1\nid: a\nname: A\ntype: global\nlanguage: en\ntasks: [[content.draft]]\n---\nHello.",
				SkillIssueCode::UnreadableHeader,
			),
			'nested yaml map'           => array(
				"---\nskill: 1\nid: a\nname: A\ntype: global\nmeta:\n  nested: value\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::UnreadableHeader,
			),
			'invalid utf8'              => array(
				"---\nskill: 1\nid: a\nname: \xB1\x31\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::UnreadableHeader,
			),
			'nul byte'                  => array(
				"---\nskill: 1\nid: a\nname: A\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello\0world.",
				SkillIssueCode::UnreadableHeader,
			),
			'duplicate section key'     => array(
				"---\nskill: 1\nid: dup\nname: Dup\ntype: global\nlanguage: fa\ntasks: [content.draft]\n---\n## Tone {#tone}\nOne.\n\n## لحن {#tone}\nTwo.",
				SkillIssueCode::DuplicateSectionKey,
			),
			'invalid section attribute' => array(
				"---\nskill: 1\nid: bad-attr\nname: Bad\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\n## Claims {#claims lockd}\nText.",
				SkillIssueCode::InvalidSectionAttribute,
			),
			'unsupported format ver'    => array(
				"---\nskill: 2\nid: v2\nname: V2\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::InvalidFormatVersion,
			),
			'missing name'              => array(
				"---\nskill: 1\nid: no-name\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::MissingName,
			),
			'invalid language'          => array(
				"---\nskill: 1\nid: bad-lang\nname: Bad\ntype: global\nlanguage: de\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::InvalidLanguage,
			),
			'global with targets'       => array(
				"---\nskill: 1\nid: g-target\nname: Bad\ntype: global\ntargets: [laptops]\nlanguage: en\ntasks: [content.draft]\n---\nHello.",
				SkillIssueCode::InvalidTargets,
			),
			'category without targets'  => array(
				"---\nskill: 1\nid: c-empty\nname: Bad\ntype: product_category\ntargets: []\nlanguage: en\ntasks: [product.description]\n---\nHello.",
				SkillIssueCode::InvalidTargets,
			),
			'empty tasks'               => array(
				"---\nskill: 1\nid: no-tasks\nname: Bad\ntype: global\nlanguage: en\ntasks: []\n---\nHello.",
				SkillIssueCode::InvalidTasks,
			),
			'priority out of range'     => array(
				"---\nskill: 1\nid: prio\nname: Bad\ntype: global\nlanguage: en\ntasks: [content.draft]\npriority: 101\n---\nHello.",
				SkillIssueCode::InvalidPriority,
			),
			'priority negative'         => array(
				"---\nskill: 1\nid: prio-neg\nname: Bad\ntype: global\nlanguage: en\ntasks: [content.draft]\npriority: -1\n---\nHello.",
				SkillIssueCode::InvalidPriority,
			),
		);
	}

	/**
	 * Over the file size limit produces an error; exact limit is accepted.
	 */
	public function test_size_limit_error_and_exact_boundary(): void {
		$header = "---\nskill: 1\nid: size-test\nname: Size\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\n";
		$limit  = strlen( $header ) + 10;
		$parser = new SkillParser( $limit );

		$at_limit   = $parser->parse( $header . str_repeat( 'a', 10 ) );
		$over_limit = $parser->parse( $header . str_repeat( 'a', 11 ) );

		$this->assertTrue( $at_limit->is_valid() );
		$this->assertFalse( $over_limit->is_valid() );
		$this->assertNull( $over_limit->skill );
		$this->assertSame( array( SkillIssueCode::FileTooLarge ), $over_limit->error_codes() );

		// Multi-byte Persian characters are measured in bytes.
		$persian_over = $parser->parse( $header . str_repeat( 'آ', 6 ) ); // 12 bytes.
		$this->assertFalse( $persian_over->is_valid() );
		$this->assertSame( array( SkillIssueCode::FileTooLarge ), $persian_over->error_codes() );
	}

	/**
	 * Non-positive max_bytes is refused.
	 */
	public function test_refuses_non_positive_max_bytes(): void {
		$this->expectException( InvalidArgumentException::class );
		new SkillParser( 0 );
	}

	/**
	 * Unknown target (including unregistered product type), unknown task, and unknown header field produce warnings.
	 */
	public function test_produces_unknown_target_task_and_header_field_warnings(): void {
		$source = <<<'MD'
---
skill: 1
version: 9
author: someone
id: booking-skill
name: Booking products
type: product_type
targets: [booking]
language: en
tasks: [product.description, product.nonexistent, analytics.*]
priority: 50
---
## Tone {#tone}
Clear booking instructions.
MD;

		$context = new ValidationContext(
			known_tasks: array( 'product.description', 'content.draft' ),
			known_product_types: array( 'simple', 'grouped', 'external', 'variable' )
		);

		$result = ( new SkillParser() )->parse( $source, $context );

		// Warnings do not prevent parsing or make the Skill invalid.
		$this->assertTrue( $result->is_valid() );
		$this->assertNotNull( $result->skill );
		$this->assertTrue( $result->has_warnings() );

		$codes = $result->warning_codes();
		$this->assertContains( SkillIssueCode::UnknownHeaderField, $codes );
		$this->assertContains( SkillIssueCode::UnknownTarget, $codes );
		$this->assertContains( SkillIssueCode::UnknownTask, $codes );

		// Verify exact warning fields: version, author, booking, product.nonexistent, analytics.*.
		$fields = array_map( static fn( $w ) => $w->field, $result->warnings );
		$this->assertContains( 'version', $fields );
		$this->assertContains( 'author', $fields );
		$this->assertContains( 'booking', $fields );
		$this->assertContains( 'product.nonexistent', $fields );
		$this->assertContains( 'analytics.*', $fields );
		$this->assertNotContains( 'product.description', $fields );
	}

	/**
	 * Unknown target warnings work for content_category, product_category, and brand too.
	 */
	public function test_unknown_target_warnings_for_categories_and_brand(): void {
		$context = new ValidationContext(
			known_content_categories: array( 'news' ),
			known_product_categories: array( 'laptops' ),
			known_brands: array( 'acme' )
		);

		$cases = array(
			array( 'content_category', 'unknown-cat', 'content.draft' ),
			array( 'product_category', 'unknown-prod-cat', 'product.description' ),
			array( 'brand', 'unknown-brand', 'product.description' ),
		);

		$parser = new SkillParser();

		foreach ( $cases as list( $type, $target, $task ) ) {
			$source = "---\nskill: 1\nid: warn-test\nname: Test\ntype: {$type}\ntargets: [{$target}]\nlanguage: en\ntasks: [{$task}]\n---\nBody.";
			$result = $parser->parse( $source, $context );

			$this->assertTrue( $result->is_valid(), $type );
			$this->assertSame( array( SkillIssueCode::UnknownTarget ), $result->warning_codes(), $type );
		}
	}

	/**
	 * Text that looks like a key or password produces a warning and never echoes the secret value.
	 *
	 * @dataProvider secret_like_snippets
	 *
	 * @param string $snippet Body line containing a key-like or password-like token.
	 * @param string $canary  Secret substring that must not appear in the warning message.
	 */
	public function test_warns_on_secret_like_text_without_echoing_it( string $snippet, string $canary ): void {
		$source = "---\nskill: 1\nid: secret-check\nname: Secret Check\ntype: global\nlanguage: en\ntasks: [content.draft]\n---\n## Notes {#notes}\n{$snippet}\n";
		$result = ( new SkillParser() )->parse( $source );

		$this->assertTrue( $result->is_valid() );
		$this->assertContains( SkillIssueCode::SecretLikeText, $result->warning_codes() );

		foreach ( $result->warnings as $warning ) {
			$this->assertStringNotContainsString( $canary, $warning->message );
			$this->assertStringNotContainsString( $canary, (string) $warning->field );
		}
	}

	/**
	 * Secret-like patterns that must trigger a warning.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function secret_like_snippets(): array {
		return array(
			'openai style key'   => array( 'Use sk-proj-CANARY1234567890abcd for calls.', 'CANARY1234567890abcd' ),
			'google api key'     => array( 'Key AIzaSyCANARY1234567890abcdefghi', 'CANARY1234567890' ),
			'github token'       => array( 'Token ghp_CANARY1234567890abcdef', 'CANARY1234567890' ),
			'aws access key'     => array( 'AKIA1234567890ABCDEF', 'AKIA1234567890ABCDEF' ),
			'jwt token'          => array( 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJDQU5BUlkifQ.sig123', 'eyJhbGciOiJIUzI1NiJ9' ),
			'private key header' => array( '-----BEGIN RSA PRIVATE KEY-----', 'PRIVATE KEY' ),
			'bearer auth header' => array( 'Authorization: Bearer CANARYtoken9876543210', 'CANARYtoken9876543210' ),
			'url credentials'    => array( 'https://admin:CANARYpass@shop.example.test/api', 'CANARYpass' ),
			'password line'      => array( 'password: CANARYpassword99', 'CANARYpassword99' ),
			'api_key assignment' => array( 'api_key = "CANARYkeyvalue"', 'CANARYkeyvalue' ),
		);
	}

	/**
	 * Normal prose mentioning password, normal links, and long Persian text do not trigger secret warnings.
	 */
	public function test_ordinary_prose_and_long_text_do_not_trigger_secret_warning(): void {
		$long_persian = str_repeat( "از زبان ساده و دقیق فارسی برای توضیح ویژگی‌های محصول استفاده کن.\n", 40 );
		$source       = "---\nskill: 1\nid: clean-long\nname: Clean Long\ntype: global\nlanguage: fa\ntasks: [product.description]\n---\n## Rules {#rules}\nNever ask customers for their password or account details.\nSee https://example.test/guide?lang=fa#tone for reference.\n\n{$long_persian}";

		$result = ( new SkillParser() )->parse( $source );

		$this->assertTrue( $result->is_valid() );
		$this->assertSame( array(), $result->warnings );
	}
}
