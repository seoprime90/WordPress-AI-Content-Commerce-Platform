<?php
/**
 * Unit tests for Skill composition and precedence P1 to P14 (AIW2-302).
 *
 * @package Aiw
 */

namespace Aiw\Tests\Unit;

use Aiw\Modules\Skills\Composition\CategoryRef;
use Aiw\Modules\Skills\Composition\CompositionContext;
use Aiw\Modules\Skills\Composition\CompositionLimitExceeded;
use Aiw\Modules\Skills\Composition\SkillCandidate;
use Aiw\Modules\Skills\Composition\SkillComposer;
use Aiw\Modules\Skills\Format\ParsedSkill;
use Aiw\Modules\Skills\Format\SkillParser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Covers SkillComposer, precedence rules P1 to P14, determinism, checksum and size limit.
 */
final class SkillComposerTest extends TestCase {

	private const BUILTIN_TYPES = array( 'simple', 'grouped', 'external', 'variable' );

	/**
	 * Parses a Skill fixture and wraps it as an active, enabled candidate.
	 *
	 * @param string   $id       Skill id.
	 * @param string   $type     Skill type.
	 * @param string[] $targets  Targets.
	 * @param string   $body     Markdown body.
	 * @param string   $language Language (fa|en|any).
	 * @param string[] $tasks    Task patterns.
	 * @param int      $priority Priority 0-100.
	 * @param int      $version  Version number.
	 * @param bool     $enabled  Enabled flag.
	 * @param bool     $active   Active flag.
	 * @return SkillCandidate
	 */
	private function make_candidate(
		string $id,
		string $type,
		array $targets,
		string $body,
		string $language = 'en',
		array $tasks = array( 'product.*' ),
		int $priority = 50,
		int $version = 1,
		bool $enabled = true,
		bool $active = true
	): SkillCandidate {
		$targets_yaml = '[' . implode( ', ', $targets ) . ']';
		$tasks_yaml   = '[' . implode( ', ', $tasks ) . ']';
		$source       = "---\nskill: 1\nid: {$id}\nname: {$id}\ntype: {$type}\ntargets: {$targets_yaml}\nlanguage: {$language}\ntasks: {$tasks_yaml}\npriority: {$priority}\n---\n{$body}";

		$result = ( new SkillParser() )->parse( $source );
		$this->assertTrue( $result->is_valid(), 'Fixture failed to parse: ' . $id );
		$this->assertInstanceOf( ParsedSkill::class, $result->skill );

		return new SkillCandidate( $result->skill, $version, $enabled, $active );
	}

	/**
	 * P1: Global vs product type -> Product type wins.
	 */
	public function test_p1_global_vs_product_type(): void {
		$global = $this->make_candidate( 'global-base', 'global', array(), "## Tone {#tone}\nGlobal tone.", version: 1 );
		$ptype  = $this->make_candidate( 'simple-type', 'product_type', array( 'simple' ), "## Tone {#tone}\nSimple product tone.", version: 2 );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'simple',
			registered_product_types: self::BUILTIN_TYPES
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $ptype, $global ) );

		$this->assertSame( "## Tone\nSimple product tone.", $resolved->instructions );
		$this->assertSame(
			array(
				'global-base' => 1,
				'simple-type' => 2,
			),
			$resolved->versions
		);
		$this->assertSame( array(), $resolved->warnings );
	}

	/**
	 * P2: Product type vs parent category -> Parent category wins.
	 */
	public function test_p2_product_type_vs_parent_category(): void {
		$ptype  = $this->make_candidate( 'simple-type', 'product_type', array( 'simple' ), "## Tone {#tone}\nType tone." );
		$parent = $this->make_candidate( 'electronics', 'product_category', array( 'electronics' ), "## Tone {#tone}\nParent category tone." );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'simple',
			registered_product_types: self::BUILTIN_TYPES,
			product_categories: array( new CategoryRef( 'electronics', 0 ) )
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $parent, $ptype ) );

		$this->assertSame( "## Tone\nParent category tone.", $resolved->instructions );
		$this->assertSame( array(), $resolved->warnings );
	}

	/**
	 * P3: Parent category vs child category -> Child category wins.
	 */
	public function test_p3_parent_category_vs_child_category(): void {
		$parent = $this->make_candidate( 'electronics', 'product_category', array( 'electronics' ), "## Tone {#tone}\nParent tone." );
		$child  = $this->make_candidate( 'laptops', 'product_category', array( 'laptops' ), "## Tone {#tone}\nChild tone." );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_categories: array(
				new CategoryRef( 'electronics', 0 ),
				new CategoryRef( 'laptops', 1 ),
			)
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $child, $parent ) );

		$this->assertSame( "## Tone\nChild tone.", $resolved->instructions );
		$this->assertSame( array(), $resolved->warnings );
	}

	/**
	 * P4: Depth-1 category in one branch vs top category in another -> Depth-1 category wins.
	 */
	public function test_p4_depth_one_branch_beats_top_category_in_another_branch(): void {
		$other_top = $this->make_candidate( 'featured', 'product_category', array( 'featured' ), "## Tone {#tone}\nTop branch tone.", priority: 90 );
		$depth_one = $this->make_candidate( 'laptops', 'product_category', array( 'laptops' ), "## Tone {#tone}\nDepth-1 tone.", priority: 10 );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_categories: array(
				new CategoryRef( 'electronics', 0 ),
				new CategoryRef( 'laptops', 1 ),
				new CategoryRef( 'featured', 0 ),
			)
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $other_top, $depth_one ) );

		$this->assertSame( "## Tone\nDepth-1 tone.", $resolved->instructions );
		$this->assertSame( array(), $resolved->warnings );
	}

	/**
	 * P5: Child category vs brand -> Brand wins.
	 */
	public function test_p5_child_category_vs_brand(): void {
		$child = $this->make_candidate( 'laptops', 'product_category', array( 'laptops' ), "## Tone {#tone}\nChild tone." );
		$brand = $this->make_candidate( 'acme-brand', 'brand', array( 'acme' ), "## Tone {#tone}\nBrand tone." );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_categories: array(
				new CategoryRef( 'electronics', 0 ),
				new CategoryRef( 'laptops', 1 ),
			),
			brand: 'acme'
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $brand, $child ) );

		$this->assertSame( "## Tone\nBrand tone.", $resolved->instructions );
		$this->assertSame( array(), $resolved->warnings );
	}

	/**
	 * P6: Brand vs request instructions -> Request instructions win.
	 */
	public function test_p6_brand_vs_request_instructions(): void {
		$brand = $this->make_candidate( 'acme-brand', 'brand', array( 'acme' ), "## Tone {#tone}\nBrand tone." );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			brand: 'acme',
			request_instructions: "## Tone {#tone}\nRequest tone.\n\nKeep it concise."
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $brand ) );

		$this->assertSame( "## Tone\nRequest tone.\n\nKeep it concise.", $resolved->instructions );
		$this->assertSame( array( 'acme-brand' => 1 ), $resolved->versions );
		$this->assertSame( array(), $resolved->warnings );
	}

	/**
	 * P7: Locked global cannot be replaced by any stronger Skill (even locked) or request instructions.
	 */
	public function test_p7_locked_global_cannot_be_replaced(): void {
		$global = $this->make_candidate( 'global-law', 'global', array(), "## Claims {#claims locked}\nNever invent battery life." );
		$ptype  = $this->make_candidate( 'simple-type', 'product_type', array( 'simple' ), "## Claims {#claims}\nSay 12 hours." );
		$cat    = $this->make_candidate( 'laptops', 'product_category', array( 'laptops' ), "## Claims {#claims locked}\nSay 15 hours." );
		$brand  = $this->make_candidate( 'acme-brand', 'brand', array( 'acme' ), "## Claims {#claims locked}\nSay 20 hours." );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'simple',
			registered_product_types: self::BUILTIN_TYPES,
			product_categories: array( new CategoryRef( 'laptops', 1 ) ),
			brand: 'acme',
			request_instructions: "## Claims {#claims locked}\nSay 30 hours.\n\n## Extra {#extra}\nAdd comparison table."
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $brand, $cat, $ptype, $global ) );

		$this->assertSame( "## Claims\nNever invent battery life.\n\n## Extra\nAdd comparison table.", $resolved->instructions );
		$this->assertNotEmpty( $resolved->warnings );
	}

	/**
	 * P8: Two categories at same depth: fa priority 10 beats any priority 90 on Persian task.
	 */
	public function test_p8_exact_language_beats_any_despite_lower_priority(): void {
		$fa_skill  = $this->make_candidate( 'cat-fa', 'product_category', array( 'laptops' ), "## لحن {#tone}\nلحن فارسی.", language: 'fa', priority: 10 );
		$any_skill = $this->make_candidate( 'cat-any', 'product_category', array( 'ultrabooks' ), "## Tone {#tone}\nGeneric tone.", language: 'any', priority: 90 );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'fa',
			product_categories: array(
				new CategoryRef( 'laptops', 1 ),
				new CategoryRef( 'ultrabooks', 1 ),
			)
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $any_skill, $fa_skill ) );

		$this->assertSame( "## لحن\nلحن فارسی.", $resolved->instructions );
		$this->assertNotEmpty( $resolved->warnings );
	}

	/**
	 * P9: Two categories at same depth and language: priority 60 beats priority 40.
	 */
	public function test_p9_higher_priority_wins_tie_at_same_depth_and_language(): void {
		$high = $this->make_candidate( 'zeta', 'product_category', array( 'laptops' ), "## Tone {#tone}\nPriority 60.", language: 'en', priority: 60 );
		$low  = $this->make_candidate( 'alpha', 'product_category', array( 'ultrabooks' ), "## Tone {#tone}\nPriority 40.", language: 'en', priority: 40 );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_categories: array(
				new CategoryRef( 'laptops', 1 ),
				new CategoryRef( 'ultrabooks', 1 ),
			)
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $low, $high ) );

		$this->assertSame( "## Tone\nPriority 60.", $resolved->instructions );
		$this->assertNotEmpty( $resolved->warnings );
	}

	/**
	 * P10: Equal depth, language, and priority: id alpha beats id beta.
	 */
	public function test_p10_alphabetically_first_id_wins_tie(): void {
		$alpha = $this->make_candidate( 'alpha', 'product_category', array( 'laptops' ), "## Tone {#tone}\nAlpha wins.", language: 'en', priority: 50 );
		$beta  = $this->make_candidate( 'beta', 'product_category', array( 'ultrabooks' ), "## Tone {#tone}\nBeta loses.", language: 'en', priority: 50 );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_categories: array(
				new CategoryRef( 'laptops', 1 ),
				new CategoryRef( 'ultrabooks', 1 ),
			)
		);

		$resolved_ab = ( new SkillComposer() )->compose( $context, array( $alpha, $beta ) );
		$resolved_ba = ( new SkillComposer() )->compose( $context, array( $beta, $alpha ) );

		$this->assertSame( "## Tone\nAlpha wins.", $resolved_ab->instructions );
		$this->assertSame( $resolved_ab->instructions, $resolved_ba->instructions );
		$this->assertSame( $resolved_ab->checksum, $resolved_ba->checksum );
		$this->assertSame( $resolved_ab->versions, $resolved_ba->versions );
		$this->assertNotEmpty( $resolved_ab->warnings );
	}

	/**
	 * P11: Custom product type registered by another plugin matches its Skill.
	 */
	public function test_p11_custom_product_type_applied(): void {
		$custom = $this->make_candidate( 'booking-skill', 'product_type', array( 'booking' ), "## Tone {#tone}\nBooking rules." );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'booking',
			registered_product_types: array_merge( self::BUILTIN_TYPES, array( 'booking' ) )
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $custom ) );

		$this->assertSame( "## Tone\nBooking rules.", $resolved->instructions );
		$this->assertSame( array( 'booking-skill' => 1 ), $resolved->versions );
	}

	/**
	 * P12: Variation of a variable product uses the parent's variable Skill.
	 */
	public function test_p12_variation_uses_parent_product_type(): void {
		$variable = $this->make_candidate( 'variable-skill', 'product_type', array( 'variable' ), "## Tone {#tone}\nVariable product guidance." );
		$simple   = $this->make_candidate( 'simple-skill', 'product_type', array( 'simple' ), "## Tone {#tone}\nSimple product guidance." );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'variation',
			registered_product_types: self::BUILTIN_TYPES
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $simple, $variable ) );

		$this->assertSame( "## Tone\nVariable product guidance.", $resolved->instructions );
		$this->assertSame( array( 'variable-skill' => 1 ), $resolved->versions );

		// Custom parent type for a variation is also honoured.
		$custom_var = $this->make_candidate( 'var-sub', 'product_type', array( 'variable-subscription' ), "## Tone {#tone}\nVariable subscription." );
		$custom_ctx = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'variation',
			parent_product_type: 'variable-subscription',
			registered_product_types: array_merge( self::BUILTIN_TYPES, array( 'variable-subscription' ) )
		);

		$resolved_custom = ( new SkillComposer() )->compose( $custom_ctx, array( $variable, $custom_var ) );
		$this->assertSame( "## Tone\nVariable subscription.", $resolved_custom->instructions );
	}

	/**
	 * P13: Type Skill whose plugin is inactive is not applied and produces no error.
	 */
	public function test_p13_inactive_plugin_product_type_not_applied_and_no_error(): void {
		$booking = $this->make_candidate( 'booking-skill', 'product_type', array( 'booking' ), "## Tone {#tone}\nBooking rules." );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'booking',
			registered_product_types: self::BUILTIN_TYPES
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $booking ) );

		$this->assertSame( '', $resolved->instructions );
		$this->assertSame( array(), $resolved->versions );
		$this->assertSame( hash( 'sha256', '' ), $resolved->checksum );
		$this->assertSame( array(), $resolved->warnings );
	}

	/**
	 * P14: Category named like a product type ("simple") never cross-matches.
	 */
	public function test_p14_category_named_like_type_does_not_cross_match(): void {
		$type_skill = $this->make_candidate( 'type-simple', 'product_type', array( 'simple' ), "## Tone {#tone}\nType simple." );
		$cat_skill  = $this->make_candidate( 'cat-simple', 'product_category', array( 'simple' ), "## Tone {#tone}\nCategory simple." );

		// Product is grouped, in category "simple" -> only cat-simple matches.
		$ctx_cat_only = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'grouped',
			registered_product_types: self::BUILTIN_TYPES,
			product_categories: array( new CategoryRef( 'simple', 0 ) )
		);

		$resolved_cat = ( new SkillComposer() )->compose( $ctx_cat_only, array( $type_skill, $cat_skill ) );
		$this->assertSame( "## Tone\nCategory simple.", $resolved_cat->instructions );
		$this->assertSame( array( 'cat-simple' => 1 ), $resolved_cat->versions );

		// Product is simple, in category "laptops" -> only type-simple matches.
		$ctx_type_only = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'simple',
			registered_product_types: self::BUILTIN_TYPES,
			product_categories: array( new CategoryRef( 'laptops', 0 ) )
		);

		$resolved_type = ( new SkillComposer() )->compose( $ctx_type_only, array( $type_skill, $cat_skill ) );
		$this->assertSame( "## Tone\nType simple.", $resolved_type->instructions );
		$this->assertSame( array( 'type-simple' => 1 ), $resolved_type->versions );
	}

	/**
	 * Content Studio precedence: global < content_category (shallow to deep) < brand < request,
	 * and product scopes are excluded from content tasks.
	 */
	public function test_content_studio_precedence_and_studio_isolation(): void {
		$global     = $this->make_candidate( 'g', 'global', array(), "## Tone {#tone}\nGlobal.\n\n## Audience {#audience}\nGeneral readers.", tasks: array( 'content.*' ) );
		$parent_cat = $this->make_candidate( 'c-parent', 'content_category', array( 'tech' ), "## Tone {#tone}\nTech.", tasks: array( 'content.*' ) );
		$child_cat  = $this->make_candidate( 'c-child', 'content_category', array( 'ai' ), "## Tone {#tone}\nAI.", tasks: array( 'content.draft' ) );
		$brand      = $this->make_candidate( 'b', 'brand', array( 'acme' ), "## Tone {#tone}\nAcme voice.", tasks: array( 'content.draft' ) );
		$prod_cat   = $this->make_candidate( 'p-cat', 'product_category', array( 'ai' ), "## Tone {#tone}\nProduct leakage.", tasks: array( 'content.draft' ) );
		$prod_type  = $this->make_candidate( 'p-type', 'product_type', array( 'simple' ), "## Tone {#tone}\nProduct type leakage.", tasks: array( 'content.draft' ) );

		$context = new CompositionContext(
			task_id: 'content.draft',
			language: 'en',
			content_categories: array(
				new CategoryRef( 'tech', 0 ),
				new CategoryRef( 'ai', 1 ),
			),
			product_type: 'simple',
			registered_product_types: self::BUILTIN_TYPES,
			product_categories: array( new CategoryRef( 'ai', 2 ) ),
			brand: 'acme'
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $prod_type, $prod_cat, $brand, $child_cat, $parent_cat, $global ) );

		$this->assertSame( "## Tone\nAcme voice.\n\n## Audience\nGeneral readers.", $resolved->instructions );
		$this->assertSame(
			array(
				'g'        => 1,
				'c-parent' => 1,
				'c-child'  => 1,
				'b'        => 1,
			),
			$resolved->versions
		);
	}

	/**
	 * Disabled, inactive, wrong-language, and wrong-task Skills are excluded.
	 */
	public function test_filters_disabled_inactive_wrong_language_and_wrong_task(): void {
		$disabled   = $this->make_candidate( 'disabled-s', 'global', array(), "## Tone {#tone}\nDisabled.", language: 'fa', enabled: false );
		$inactive   = $this->make_candidate( 'inactive-s', 'global', array(), "## Tone {#tone}\nInactive.", language: 'fa', active: false );
		$wrong_lang = $this->make_candidate( 'english-s', 'global', array(), "## Tone {#tone}\nEnglish.", language: 'en' );
		$wrong_task = $this->make_candidate( 'content-s', 'global', array(), "## Tone {#tone}\nContent.", language: 'fa', tasks: array( 'content.*' ) );
		$good       = $this->make_candidate( 'good-s', 'global', array(), "## لحن {#tone}\nصحیح.", language: 'fa', tasks: array( 'product.description' ), version: 3 );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'fa_IR'
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $disabled, $inactive, $wrong_lang, $wrong_task, $good ) );

		$this->assertSame( "## لحن\nصحیح.", $resolved->instructions );
		$this->assertSame( array( 'good-s' => 3 ), $resolved->versions );
		$this->assertSame( hash( 'sha256', $resolved->instructions ), $resolved->checksum );
	}

	/**
	 * Same input in any order yields identical output, versions, checksum and warnings;
	 * unkeyed blocks and distinct sections are appended cleanly.
	 */
	public function test_deterministic_output_and_checksum_across_input_orders(): void {
		$s1 = $this->make_candidate( 'global-base', 'global', array(), "Global intro.\n\n## Tone {#tone}\nFormal.\n\n## Safety {#safety locked}\nNo medical claims.", version: 2 );
		$s2 = $this->make_candidate( 'type-simple', 'product_type', array( 'simple' ), "## Tone {#tone}\nFriendly.\n\n## Format {#format}\nUse bullet points.", version: 4 );
		$s3 = $this->make_candidate( 'brand-acme', 'brand', array( 'acme' ), "Brand closing note.\n\n## Tone {#tone}\nWarm and clear.", version: 7 );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_type: 'simple',
			registered_product_types: self::BUILTIN_TYPES,
			brand: 'acme',
			request_instructions: 'Mention 2-year warranty.'
		);

		$composer = new SkillComposer();
		$first    = $composer->compose( $context, array( $s1, $s2, $s3 ) );
		$second   = $composer->compose( $context, array( $s3, $s1, $s2 ) );
		$third    = $composer->compose( $context, array( $s2, $s3, $s1 ) );

		$expected = "Global intro.\n\n## Tone\nWarm and clear.\n\n## Safety\nNo medical claims.\n\n## Format\nUse bullet points.\n\nBrand closing note.\n\nMention 2-year warranty.";

		$this->assertSame( $expected, $first->instructions );
		$this->assertSame( hash( 'sha256', $expected ), $first->checksum );

		foreach ( array( $second, $third ) as $other ) {
			$this->assertSame( $first->instructions, $other->instructions );
			$this->assertSame( $first->versions, $other->versions );
			$this->assertSame( $first->checksum, $other->checksum );
			$this->assertSame( $first->warnings, $other->warnings );
		}
	}

	/**
	 * A Skill matching multiple categories participates once at its deepest matching depth.
	 */
	public function test_skill_matching_multiple_depths_uses_deepest_once(): void {
		$multi = $this->make_candidate( 'multi-depth', 'product_category', array( 'electronics', 'laptops' ), "Unkeyed once.\n\n## Tone {#tone}\nMulti-depth tone." );
		$mid   = $this->make_candidate( 'mid-depth', 'product_category', array( 'computers' ), "## Tone {#tone}\nMid-depth tone." );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			product_categories: array(
				new CategoryRef( 'electronics', 0 ),
				new CategoryRef( 'computers', 1 ),
				new CategoryRef( 'laptops', 2 ),
			)
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $multi, $mid ) );

		$this->assertSame( "## Tone\nMulti-depth tone.\n\nUnkeyed once.", $resolved->instructions );
		$this->assertSame( 1, substr_count( $resolved->instructions, 'Unkeyed once.' ) );
	}

	/**
	 * Exceeding the composed size limit throws CompositionLimitExceeded rather than silently truncating.
	 */
	public function test_composed_size_limit_throws_error(): void {
		$s1 = $this->make_candidate( 's-one', 'global', array(), "## One {#one}\n" . str_repeat( 'a', 40 ) );
		$s2 = $this->make_candidate( 's-two', 'brand', array( 'acme' ), "## Two {#two}\n" . str_repeat( 'b', 40 ) );

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			brand: 'acme'
		);

		$full_length = strlen( "## One\n" . str_repeat( 'a', 40 ) . "\n\n## Two\n" . str_repeat( 'b', 40 ) );

		// Exact limit succeeds.
		$ok = ( new SkillComposer( $full_length ) )->compose( $context, array( $s1, $s2 ) );
		$this->assertSame( $full_length, strlen( $ok->instructions ) );

		// One byte below limit throws.
		try {
			( new SkillComposer( $full_length - 1 ) )->compose( $context, array( $s1, $s2 ) );
			$this->fail( 'Expected CompositionLimitExceeded.' );
		} catch ( CompositionLimitExceeded $error ) {
			$this->assertSame( $full_length, $error->actual_bytes );
			$this->assertSame( $full_length - 1, $error->max_bytes );
		}
	}

	/**
	 * Duplicate Skill ids in the candidate list are refused.
	 */
	public function test_refuses_duplicate_skill_ids(): void {
		$v1 = $this->make_candidate( 'same-id', 'global', array(), 'One.', version: 1 );
		$v2 = $this->make_candidate( 'same-id', 'global', array(), 'Two.', version: 2 );

		$context = new CompositionContext( 'product.description', 'en' );

		$this->expectException( InvalidArgumentException::class );
		( new SkillComposer() )->compose( $context, array( $v1, $v2 ) );
	}

	/**
	 * PHP, shortcodes, and links in Skills and request instructions stay plain text after composition.
	 */
	public function test_composed_output_keeps_php_shortcodes_and_links_plain(): void {
		$global = $this->make_candidate(
			'plain-global',
			'global',
			array(),
			"## Rules {#rules}\nLiteral <?php phpinfo(); ?> and [shortcode attr=\"1\"] and https://example.test/x?a=1#b"
		);

		$context = new CompositionContext(
			task_id: 'product.description',
			language: 'en',
			request_instructions: 'Also keep [embed]https://example.test/v[/embed] untouched.'
		);

		$resolved = ( new SkillComposer() )->compose( $context, array( $global ) );

		$this->assertStringContainsString( '<?php phpinfo(); ?>', $resolved->instructions );
		$this->assertStringContainsString( '[shortcode attr="1"]', $resolved->instructions );
		$this->assertStringContainsString( 'https://example.test/x?a=1#b', $resolved->instructions );
		$this->assertStringContainsString( '[embed]https://example.test/v[/embed]', $resolved->instructions );
	}
}
