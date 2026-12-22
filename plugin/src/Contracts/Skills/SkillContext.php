<?php
/**
 * What Skill resolution depends on.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Skills;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Contract names are camelCase.

/**
 * What Skill resolution depends on.
 */
final class SkillContext {

	/**
	 * Creates a context.
	 *
	 * @param string  $taskId             Task id.
	 * @param string  $language           Language code.
	 * @param int[]   $contentTermIds     Content term ids.
	 * @param ?string $productType        WooCommerce product type.
	 * @param int[]   $productCategoryIds Product category ids.
	 * @param ?int    $brandId            Brand id.
	 */
	public function __construct(
		public readonly string $taskId,
		public readonly string $language,
		public readonly array $contentTermIds = array(),
		public readonly ?string $productType = null,
		public readonly array $productCategoryIds = array(),
		public readonly ?int $brandId = null,
	) {
	}
}
