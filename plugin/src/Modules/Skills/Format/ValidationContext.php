<?php
/**
 * Known targets and tasks used for advisory validation warnings.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Optional lists of registered tasks, categories, product types and brands.
 * A null list skips the unknown check for that kind; an empty array flags every value as unknown.
 */
final class ValidationContext {

	/**
	 * Creates a validation context.
	 *
	 * @param ?string[] $known_tasks              Declared task ids.
	 * @param ?string[] $known_content_categories Existing post category slugs.
	 * @param ?string[] $known_product_types      Currently registered WooCommerce product type ids.
	 * @param ?string[] $known_product_categories Existing product category slugs.
	 * @param ?string[] $known_brands             Existing brand slugs.
	 */
	public function __construct(
		public readonly ?array $known_tasks = null,
		public readonly ?array $known_content_categories = null,
		public readonly ?array $known_product_types = null,
		public readonly ?array $known_product_categories = null,
		public readonly ?array $known_brands = null,
	) {
	}

	/**
	 * Returns the known target list for a given Skill scope type, or null if not supplied.
	 *
	 * @param SkillType $type Scope type.
	 * @return ?string[]
	 */
	public function known_targets_for( SkillType $type ): ?array {
		return match ( $type ) {
			SkillType::GlobalScope     => null,
			SkillType::ContentCategory => $this->known_content_categories,
			SkillType::ProductType     => $this->known_product_types,
			SkillType::ProductCategory => $this->known_product_categories,
			SkillType::Brand           => $this->known_brands,
		};
	}
}
