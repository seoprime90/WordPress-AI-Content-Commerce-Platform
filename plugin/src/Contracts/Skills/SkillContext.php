<?php
/**
 * What Skill resolution depends on.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Skills;

defined( 'ABSPATH' ) || exit;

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
	 * @param string  $requestInstructions Instructions for this request; the strongest.
	 */
	public function __construct(
		public readonly string $taskId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly string $language,
		public readonly array $contentTermIds = array(), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly ?string $productType = null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly array $productCategoryIds = array(), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly ?int $brandId = null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly string $requestInstructions = '', // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	) {
	}
}
