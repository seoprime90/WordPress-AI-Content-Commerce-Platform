<?php
/**
 * Pure-PHP resolution inputs for Skill composition (AIW2-302).
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Composition;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Carries resolved slugs, depths, registered product types and optional request instructions
 * without touching WordPress or WooCommerce directly.
 */
final class CompositionContext {

	/**
	 * Creates a composition context.
	 *
	 * @param string        $task_id                  Task id, for example "product.description".
	 * @param string        $language                 Language code or locale, for example "fa" or "en".
	 * @param CategoryRef[] $content_categories       Assigned post categories plus all ancestors.
	 * @param ?string       $product_type             Product type id (or "variation").
	 * @param ?string       $parent_product_type      Parent product type id when product_type is "variation".
	 * @param string[]      $registered_product_types Currently registered WooCommerce product type ids.
	 * @param CategoryRef[] $product_categories       Assigned product categories plus all ancestors.
	 * @param ?string       $brand                    Brand slug.
	 * @param string        $request_instructions     Optional instructions for this single request.
	 * @throws InvalidArgumentException When task_id or language is empty, or request_instructions is not valid UTF-8.
	 */
	public function __construct(
		public readonly string $task_id,
		public readonly string $language,
		public readonly array $content_categories = array(),
		public readonly ?string $product_type = null,
		public readonly ?string $parent_product_type = null,
		public readonly array $registered_product_types = array(),
		public readonly array $product_categories = array(),
		public readonly ?string $brand = null,
		public readonly string $request_instructions = '',
	) {
		if ( '' === trim( $task_id ) ) {
			throw new InvalidArgumentException( 'Task id must not be empty.' );
		}

		if ( '' === trim( $language ) ) {
			throw new InvalidArgumentException( 'Language must not be empty.' );
		}

		if ( str_contains( $request_instructions, "\0" ) || 1 !== preg_match( '//u', $request_instructions ) ) {
			throw new InvalidArgumentException( 'Request instructions must be valid UTF-8 without NUL bytes.' );
		}
	}

	/**
	 * Returns the product type used for Skill matching.
	 * A WooCommerce variation inherits its parent's product type (defaulting to "variable").
	 *
	 * @return ?string
	 */
	public function effective_product_type(): ?string {
		if ( null === $this->product_type || '' === $this->product_type ) {
			return null;
		}

		if ( 'variation' === $this->product_type ) {
			return ( null !== $this->parent_product_type && '' !== $this->parent_product_type )
				? $this->parent_product_type
				: 'variable';
		}

		return $this->product_type;
	}

	/**
	 * Returns the studio prefix of the task id (for example "content" or "product"), or null.
	 *
	 * @return ?string
	 */
	public function studio(): ?string {
		$dot = strpos( $this->task_id, '.' );

		if ( false === $dot || 0 === $dot ) {
			return null;
		}

		return substr( $this->task_id, 0, $dot );
	}
}
