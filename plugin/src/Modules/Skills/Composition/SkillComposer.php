<?php
/**
 * Composes matching Skills according to scope, depth, language, priority and id precedence (AIW2-302).
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Composition;

use Aiw\Contracts\Skills\ResolvedSkills;
use Aiw\Modules\Skills\Format\BodyParser;
use Aiw\Modules\Skills\Format\SkillMessages;
use Aiw\Modules\Skills\Format\SkillType;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Pure-PHP Skill composer implementing precedence cases P1 to P14, locked sections,
 * deterministic output and SHA-256 checksums, and a strict composed size limit.
 */
final class SkillComposer {

	/**
	 * Default maximum composed instruction size in UTF-8 bytes (64 KiB).
	 */
	public const DEFAULT_MAX_BYTES = 65536;

	private const SCOPE_RANK_GLOBAL   = 1;
	private const SCOPE_RANK_TYPE     = 2;
	private const SCOPE_RANK_CATEGORY = 3;
	private const SCOPE_RANK_BRAND    = 4;
	private const SCOPE_RANK_REQUEST  = 5;

	/**
	 * Creates the composer.
	 *
	 * @param int        $max_bytes   Maximum composed instructions size in bytes.
	 * @param BodyParser $body_parser Body parser used for request instructions.
	 * @throws InvalidArgumentException When max_bytes is not positive.
	 */
	public function __construct(
		private readonly int $max_bytes = self::DEFAULT_MAX_BYTES,
		private readonly BodyParser $body_parser = new BodyParser(),
	) {
		if ( $max_bytes < 1 ) {
			throw new InvalidArgumentException( 'Maximum composed size must be positive.' );
		}
	}

	/**
	 * Filters, orders and merges matching Skills and optional request instructions.
	 *
	 * @param CompositionContext $context    Resolution context.
	 * @param SkillCandidate[]   $candidates Available Skill candidates.
	 * @return ResolvedSkills
	 * @throws InvalidArgumentException When duplicate Skill ids are supplied.
	 * @throws CompositionLimitExceeded When composed instructions exceed the size limit.
	 */
	public function compose( CompositionContext $context, array $candidates ): ResolvedSkills {
		$seen_ids = array();
		$matched  = array();

		foreach ( $candidates as $candidate ) {
			$skill_id = $candidate->skill->id;

			if ( isset( $seen_ids[ $skill_id ] ) ) {
				throw new InvalidArgumentException( 'Duplicate Skill id in composition candidates.' );
			}

			$seen_ids[ $skill_id ] = true;

			if ( ! $candidate->enabled || ! $candidate->active ) {
				continue;
			}

			$placement = $this->match_candidate( $context, $candidate );

			if ( null === $placement ) {
				continue;
			}

			$matched[] = array(
				'candidate'      => $candidate,
				'scope_rank'     => $placement['scope_rank'],
				'depth'          => $placement['depth'],
				'exact_language' => $candidate->skill->is_exact_language( $context->language ) ? 1 : 0,
			);
		}

		// Apply from weakest to strongest so stronger Skills replace weaker keyed sections.
		usort(
			$matched,
			static function ( array $a, array $b ): int {
				$cmp = $a['scope_rank'] <=> $b['scope_rank'];
				if ( 0 !== $cmp ) {
					return $cmp;
				}

				$cmp = $a['depth'] <=> $b['depth'];
				if ( 0 !== $cmp ) {
					return $cmp;
				}

				$cmp = $a['exact_language'] <=> $b['exact_language'];
				if ( 0 !== $cmp ) {
					return $cmp;
				}

				$cmp = $a['candidate']->skill->priority <=> $b['candidate']->skill->priority;
				if ( 0 !== $cmp ) {
					return $cmp;
				}

				// Alphabetically earlier id wins, so it runs later (stronger).
				return strcmp( $b['candidate']->skill->id, $a['candidate']->skill->id );
			}
		);

		$blocks    = array();
		$key_slots = array();
		$key_meta  = array();
		$versions  = array();
		$warnings  = array();

		foreach ( $matched as $entry ) {
			$candidate = $entry['candidate'];
			$skill     = $candidate->skill;

			$versions[ $skill->id ] = $candidate->version;

			foreach ( $skill->sections as $section ) {
				$rendered = $section->render();

				if ( null === $section->key ) {
					if ( '' !== $rendered ) {
						$blocks[] = $rendered;
					}

					continue;
				}

				$key = $section->key;

				if ( ! isset( $key_slots[ $key ] ) ) {
					$key_slots[ $key ] = count( $blocks );
					$blocks[]          = $rendered;
					$key_meta[ $key ]  = array(
						'skill_id'   => $skill->id,
						'locked'     => $section->locked,
						'scope_rank' => $entry['scope_rank'],
						'depth'      => $entry['depth'],
					);
					continue;
				}

				$previous = $key_meta[ $key ];

				if ( $previous['locked'] ) {
					$warnings[] = SkillMessages::locked_section_preserved( $key, $previous['skill_id'], $skill->id );
					continue;
				}

				if ( $previous['scope_rank'] === $entry['scope_rank'] && $previous['depth'] === $entry['depth'] ) {
					$warnings[] = SkillMessages::precedence_conflict( $key, $skill->id, $previous['skill_id'] );
				}

				$blocks[ $key_slots[ $key ] ] = $rendered;
				$key_meta[ $key ]             = array(
					'skill_id'   => $skill->id,
					'locked'     => $section->locked,
					'scope_rank' => $entry['scope_rank'],
					'depth'      => $entry['depth'],
				);
			}
		}

		$this->apply_request_instructions( $context->request_instructions, $blocks, $key_slots, $key_meta, $warnings );

		$instructions = implode( "\n\n", $blocks );
		$byte_length  = strlen( $instructions );

		if ( $byte_length > $this->max_bytes ) {
			throw new CompositionLimitExceeded( $byte_length, $this->max_bytes ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Byte counts, not HTML output.
		}

		return new ResolvedSkills(
			$instructions,
			$versions,
			hash( 'sha256', $instructions ),
			$warnings
		);
	}

	/**
	 * Determines whether a candidate matches the context and returns its precedence rank and depth.
	 *
	 * @param CompositionContext $context   Resolution context.
	 * @param SkillCandidate     $candidate Candidate Skill.
	 * @return array{scope_rank: int, depth: int}|null Null when the Skill does not apply.
	 */
	private function match_candidate( CompositionContext $context, SkillCandidate $candidate ): ?array {
		$skill = $candidate->skill;

		if ( ! $skill->matches_task( $context->task_id ) || ! $skill->matches_language( $context->language ) ) {
			return null;
		}

		$studio = $context->studio();

		return match ( $skill->type ) {
			SkillType::GlobalScope     => array(
				'scope_rank' => self::SCOPE_RANK_GLOBAL,
				'depth'      => 0,
			),
			SkillType::ProductType     => $this->match_product_type( $context, $skill->targets, $studio ),
			SkillType::ContentCategory => $this->match_content_category( $context, $skill->targets, $studio ),
			SkillType::ProductCategory => $this->match_product_category( $context, $skill->targets, $studio ),
			SkillType::Brand           => $this->match_brand( $context, $skill->targets ),
		};
	}

	/**
	 * Matches a product_type Skill against registered WooCommerce types.
	 *
	 * @param CompositionContext $context Resolution context.
	 * @param string[]           $targets Skill targets.
	 * @param ?string            $studio  Task studio prefix.
	 * @return array{scope_rank: int, depth: int}|null
	 */
	private function match_product_type( CompositionContext $context, array $targets, ?string $studio ): ?array {
		if ( 'content' === $studio ) {
			return null;
		}

		$effective_type = $context->effective_product_type();

		if ( null === $effective_type
			|| ! in_array( $effective_type, $context->registered_product_types, true )
			|| ! in_array( $effective_type, $targets, true ) ) {
			return null;
		}

		return array(
			'scope_rank' => self::SCOPE_RANK_TYPE,
			'depth'      => 0,
		);
	}

	/**
	 * Matches a content_category Skill.
	 *
	 * @param CompositionContext $context Resolution context.
	 * @param string[]           $targets Skill targets.
	 * @param ?string            $studio  Task studio prefix.
	 * @return array{scope_rank: int, depth: int}|null
	 */
	private function match_content_category( CompositionContext $context, array $targets, ?string $studio ): ?array {
		if ( 'product' === $studio ) {
			return null;
		}

		$depth = self::deepest_matching_category( $context->content_categories, $targets );

		return null === $depth ? null : array(
			'scope_rank' => self::SCOPE_RANK_CATEGORY,
			'depth'      => $depth,
		);
	}

	/**
	 * Matches a product_category Skill.
	 *
	 * @param CompositionContext $context Resolution context.
	 * @param string[]           $targets Skill targets.
	 * @param ?string            $studio  Task studio prefix.
	 * @return array{scope_rank: int, depth: int}|null
	 */
	private function match_product_category( CompositionContext $context, array $targets, ?string $studio ): ?array {
		if ( 'content' === $studio ) {
			return null;
		}

		$depth = self::deepest_matching_category( $context->product_categories, $targets );

		return null === $depth ? null : array(
			'scope_rank' => self::SCOPE_RANK_CATEGORY,
			'depth'      => $depth,
		);
	}

	/**
	 * Matches a brand Skill.
	 *
	 * @param CompositionContext $context Resolution context.
	 * @param string[]           $targets Skill targets.
	 * @return array{scope_rank: int, depth: int}|null
	 */
	private function match_brand( CompositionContext $context, array $targets ): ?array {
		if ( null === $context->brand || '' === $context->brand || ! in_array( $context->brand, $targets, true ) ) {
			return null;
		}

		return array(
			'scope_rank' => self::SCOPE_RANK_BRAND,
			'depth'      => 0,
		);
	}

	/**
	 * Finds the greatest depth among context categories matching any target slug.
	 *
	 * @param CategoryRef[] $categories Assigned categories and ancestors.
	 * @param string[]      $targets    Skill target slugs.
	 * @return ?int Deepest matching depth, or null if none match.
	 */
	private static function deepest_matching_category( array $categories, array $targets ): ?int {
		$deepest = null;

		foreach ( $categories as $category ) {
			if ( in_array( $category->slug, $targets, true ) ) {
				if ( null === $deepest || $category->depth > $deepest ) {
					$deepest = $category->depth;
				}
			}
		}

		return $deepest;
	}

	/**
	 * Merges per-request instructions at the strongest level while respecting locked sections.
	 *
	 * @param string                                                                            $raw_instructions Raw request instructions.
	 * @param string[]                                                                          $blocks           Rendered output blocks.
	 * @param array<string, int>                                                                $key_slots        Section key to block index.
	 * @param array<string, array{skill_id: string, locked: bool, scope_rank: int, depth: int}> $key_meta         Section metadata.
	 * @param string[]                                                                          $warnings         Collected warnings.
	 * @return void
	 */
	private function apply_request_instructions(
		string $raw_instructions,
		array &$blocks,
		array &$key_slots,
		array &$key_meta,
		array &$warnings
	): void {
		$normalized = str_replace( array( "\r\n", "\r" ), "\n", $raw_instructions );

		if ( '' === trim( $normalized ) ) {
			return;
		}

		$parsed = $this->body_parser->parse( $normalized, 1, false );

		foreach ( $parsed['sections'] as $section ) {
			$rendered = $section->render();

			if ( null === $section->key ) {
				if ( '' !== $rendered ) {
					$blocks[] = $rendered;
				}

				continue;
			}

			$key = $section->key;

			if ( ! isset( $key_slots[ $key ] ) ) {
				$key_slots[ $key ] = count( $blocks );
				$blocks[]          = $rendered;
				$key_meta[ $key ]  = array(
					'skill_id'   => 'request',
					'locked'     => $section->locked,
					'scope_rank' => self::SCOPE_RANK_REQUEST,
					'depth'      => 0,
				);
				continue;
			}

			$previous = $key_meta[ $key ];

			if ( $previous['locked'] ) {
				$warnings[] = SkillMessages::locked_section_preserved_against_request( $key, $previous['skill_id'] );
				continue;
			}

			$blocks[ $key_slots[ $key ] ] = $rendered;
			$key_meta[ $key ]             = array(
				'skill_id'   => 'request',
				'locked'     => $section->locked,
				'scope_rank' => self::SCOPE_RANK_REQUEST,
				'depth'      => 0,
			);
		}
	}
}
