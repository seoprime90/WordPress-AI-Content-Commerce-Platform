<?php
/**
 * Resolves the Skills that apply to a request.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills;

use Aiw\Contracts\Skills\ResolvedSkills;
use Aiw\Contracts\Skills\SkillContext;
use Aiw\Contracts\Skills\SkillResolver;
use Aiw\Modules\Skills\Composition\CategoryRef;
use Aiw\Modules\Skills\Composition\CompositionContext;
use Aiw\Modules\Skills\Composition\SkillCandidate;
use Aiw\Modules\Skills\Composition\SkillComposer;
use Aiw\Modules\Skills\Format\SkillParser;

defined( 'ABSPATH' ) || exit;

/**
 * Composes the active versions of the enabled Skills for one request.
 */
final class StoredSkillResolver implements SkillResolver {

	/**
	 * The active version of every Skill that has one, in one query.
	 *
	 * @param bool $enabled_only Leave out Skills that are switched off.
	 * @return array<int, array{post_id: string, version: string, body: string}> Oldest Skill first.
	 */
	public static function active_versions( bool $enabled_only ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own table, read live.
			$wpdb->prepare(
				"SELECT v.post_id, v.version, v.body FROM %i v
				INNER JOIN %i p ON p.ID = v.post_id AND p.post_type = %s AND p.post_status = 'private'
				INNER JOIN %i a ON a.post_id = v.post_id AND a.meta_key = %s AND a.meta_value = v.version
				INNER JOIN %i e ON e.post_id = v.post_id AND e.meta_key = %s
				WHERE e.meta_value = '1' OR %d = 0
				ORDER BY v.post_id",
				$wpdb->prefix . 'aiw_' . SkillVersionsTable::TABLE,
				$wpdb->posts,
				SkillStore::POST_TYPE,
				$wpdb->postmeta,
				SkillStore::ACTIVE,
				$wpdb->postmeta,
				SkillStore::ENABLED,
				$enabled_only ? 1 : 0
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Composes the Skills that match.
	 *
	 * @param SkillContext $context Context.
	 * @return ResolvedSkills
	 */
	public function resolve( SkillContext $context ): ResolvedSkills {
		return $this->compose( $context );
	}

	/**
	 * As resolve(), optionally with one version standing in for its Skill, switched off or not.
	 *
	 * Shortcut: parses every enabled Skill on each request; cache the parsed set when a site has
	 * hundreds of them.
	 *
	 * @param SkillContext                                               $context Context.
	 * @param array{post_id: string, version: string, body: string}|null $instead Version to preview.
	 * @return ResolvedSkills
	 */
	public function compose( SkillContext $context, ?array $instead = null ): ResolvedSkills {
		$rows = self::active_versions( true );

		if ( null !== $instead ) {
			$rows = array_merge( array( $instead ), array_filter( $rows, static fn( array $row ): bool => $row['post_id'] !== $instead['post_id'] ) );
		}

		$parser     = new SkillParser();
		$candidates = array();

		foreach ( $rows as $row ) {
			$skill = $parser->parse( $row['body'] )->skill;

			// A version that no longer passes is left out. Two Skills cannot share an id: the older stays.
			if ( null !== $skill && ! isset( $candidates[ $skill->id ] ) ) {
				$candidates[ $skill->id ] = new SkillCandidate( $skill, (int) $row['version'] );
			}
		}

		$brand = null === $context->brandId ? null : get_term( $context->brandId, 'product_brand' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return ( new SkillComposer() )->compose(
			new CompositionContext(
				task_id: $context->taskId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				language: $context->language,
				content_categories: $this->categories( $context->contentTermIds, 'category' ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				product_type: $context->productType, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				registered_product_types: function_exists( 'wc_get_product_types' ) ? array_map( 'strval', array_keys( wc_get_product_types() ) ) : array(),
				product_categories: $this->categories( $context->productCategoryIds, 'product_cat' ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				brand: $brand instanceof \WP_Term ? urldecode( $brand->slug ) : null,
				request_instructions: $context->requestInstructions // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			),
			array_values( $candidates )
		);
	}

	/**
	 * The assigned categories and all their parents, each with its depth. Slugs are decoded, so a
	 * Skill can name a Persian category as it reads.
	 *
	 * @param int[]  $ids      Assigned terms.
	 * @param string $taxonomy Taxonomy.
	 * @return CategoryRef[]
	 */
	private function categories( array $ids, string $taxonomy ): array {
		$found = array();

		foreach ( $ids as $id ) {
			foreach ( array_merge( array( $id ), get_ancestors( $id, $taxonomy, 'taxonomy' ) ) as $term_id ) {
				$term = get_term( $term_id, $taxonomy );

				if ( $term instanceof \WP_Term ) {
					$found[ $term_id ] = new CategoryRef( urldecode( $term->slug ), count( get_ancestors( $term_id, $taxonomy, 'taxonomy' ) ) );
				}
			}
		}

		return array_values( $found );
	}
}
