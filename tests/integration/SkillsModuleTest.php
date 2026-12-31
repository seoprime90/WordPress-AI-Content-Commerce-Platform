<?php
/**
 * The Skills module: versions, activation, the resolver and authors' data (AIW2-303).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Integration;

use Aiw\Contracts\Ai\TaskRegistry;
use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Skills\SkillContext;
use Aiw\Contracts\Skills\SkillResolver;
use Aiw\Core\Database\WpSchemaBuilder;
use Aiw\Kernel;
use Aiw\Modules\Skills\SkillRejected;
use Aiw\Modules\Skills\SkillStore;
use Aiw\Modules\Skills\SkillsPrivacy;
use Aiw\Modules\Skills\SkillVersionsTable;
use WP_UnitTestCase;

/**
 * Covers SkillStore, the resolver through the container, and SkillsPrivacy.
 */
final class SkillsModuleTest extends WP_UnitTestCase {

	/**
	 * Store under test.
	 *
	 * @var SkillStore
	 */
	private SkillStore $store;

	/**
	 * Builds the store on the real services.
	 */
	public function set_up() {
		parent::set_up();

		// Other tests drop every table of ours. This is real DDL, so it comes before any data.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		( new SkillVersionsTable() )->up( new WpSchemaBuilder() );
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );

		$audit = Kernel::container()->get( AuditLog::class );
		$tasks = Kernel::container()->get( TaskRegistry::class );
		assert( $audit instanceof AuditLog && $tasks instanceof TaskRegistry );
		$this->store = new SkillStore( $audit, $tasks );
	}

	/**
	 * A Skill file.
	 *
	 * @param string $id      Header id.
	 * @param string $body    Body.
	 * @param string $type    Scope.
	 * @param string $targets Targets line, or empty.
	 * @return string
	 */
	private function file( string $id, string $body, string $type = 'global', string $targets = '' ): string {
		$targets = '' === $targets ? '' : "targets: [$targets]\n";

		return "---\nskill: 1\nid: $id\nname: $id\ntype: $type\n{$targets}language: any\ntasks: [content.*]\n---\n$body\n";
	}

	/**
	 * What the container's resolver gives.
	 *
	 * @param SkillContext|null $context Context.
	 * @return string
	 */
	private function resolved( ?SkillContext $context = null ): string {
		$resolver = Kernel::container()->get( SkillResolver::class );
		assert( $resolver instanceof SkillResolver );

		return $resolver->resolve( $context ?? new SkillContext( 'content.draft', 'fa' ) )->instructions;
	}

	/**
	 * Only an activated version is used; rolling back and switching off count at once.
	 */
	public function test_versions_activation_and_switching() {
		$text  = "## Tone {#tone}\nساده و دقیق \\ <b>\"نقل\"</b>";
		$saved = $this->store->save( null, $this->file( 'tone', $text ), 1 );
		$skill = $saved['skill'];

		$this->assertSame( '', $this->resolved() );
		$this->assertSame( $this->file( 'tone', $text ), $this->store->body( $skill, 1 ) );

		$this->store->activate( $skill, 1, 1 );
		$this->assertStringContainsString( 'ساده و دقیق \\ <b>"نقل"</b>', $this->resolved() );

		$this->assertSame( 2, $this->store->save( $skill, $this->file( 'tone', 'Second.' ), 1 )['version'] );
		$this->assertStringContainsString( 'ساده', $this->resolved() );
		$this->store->activate( $skill, 2, 1 );
		$this->assertSame( 'Second.', trim( $this->resolved() ) );
		$this->store->activate( $skill, 1, 1 );
		$this->assertStringContainsString( 'ساده', $this->resolved() );

		$this->store->set_enabled( $skill, false, 1 );
		$this->assertSame( '', $this->resolved() );

		$this->store->delete( $skill, 1 );
		$this->assertNull( get_post( $skill ) );
		$this->expectException( SkillRejected::class );
		$this->store->body( $skill, 1 );
	}

	/**
	 * A file with errors is kept as a draft and cannot go live; two Skills cannot share an id.
	 */
	public function test_refusals() {
		$broken = $this->store->save( null, 'no header', 1 );
		$this->assertFalse( $broken['result']->is_valid() );
		$this->assertSame( 'no header', $this->store->body( $broken['skill'], 1 ) );

		$first = $this->store->save( null, $this->file( 'same', 'One.' ), 1 )['skill'];
		$other = $this->store->save( null, $this->file( 'same', 'Two.' ), 1 )['skill'];
		$this->store->activate( $first, 1, 1 );
		$this->store->set_enabled( $first, false, 1 );

		foreach ( array(
			array( $broken['skill'], 1, SkillRejected::INVALID ),
			array( $other, 1, SkillRejected::ID_TAKEN ),
			array( $first, 9, SkillRejected::NOT_FOUND ),
			array( self::factory()->post->create(), 1, SkillRejected::NOT_FOUND ),
		) as list( $skill, $version, $reason ) ) {
			try {
				$this->store->activate( $skill, $version, 1 );
				$this->fail( $reason );
			} catch ( SkillRejected $rejected ) {
				$this->assertSame( $reason, $rejected->reason );
			}
		}
	}

	/**
	 * A child category beats its parent, parents are included, and request text is strongest.
	 */
	public function test_categories_and_request_instructions() {
		$parent = self::factory()->category->create( array( 'slug' => 'tech' ) );
		$child  = self::factory()->category->create(
			array(
				'slug'   => 'لپ-تاپ',
				'parent' => $parent,
			)
		);

		foreach ( array( array( 'tech', 'Parent.' ), array( 'لپ-تاپ', 'Child.' ) ) as $index => list( $target, $body ) ) {
			$skill = $this->store->save( null, $this->file( "cat-$index", "## A {#a}\n$body\n## B$index {#b$index}\n$body", 'content_category', $target ), 1 )['skill'];
			$this->store->activate( $skill, 1, 1 );
		}

		$text = $this->resolved( new SkillContext( 'content.draft', 'fa', array( $child ) ) );
		$this->assertStringContainsString( 'Child.', $text );
		$this->assertStringContainsString( 'B0', $text );
		$this->assertStringContainsString( 'B1', $text );
		$this->assertSame( 1, substr_count( $text, '## A' ) );

		$asked = $this->resolved( new SkillContext( 'content.draft', 'fa', array( $parent ), requestInstructions: "## A {#a}\nAsked." ) );
		$this->assertStringContainsString( 'Asked.', $asked );
		$this->assertStringNotContainsString( "A {#a}\nParent.", $asked );
	}

	/**
	 * Authors are exported and then forgotten; the versions stay.
	 */
	public function test_authors_data() {
		$user  = self::factory()->user->create();
		$skill = $this->store->save( null, $this->file( 'mine', 'Text.' ), $user )['skill'];
		$data  = new SkillsPrivacy();

		$this->assertCount( 1, $data->export_page( $user, 1, 10 )->items );
		$this->assertTrue( $data->erase_page( $user, 1, 10 )->items_removed );
		$this->assertSame( array(), $data->export_page( $user, 1, 10 )->items );
		$this->assertStringContainsString( 'Text.', $this->store->body( $skill, 1 ) );
	}
}
