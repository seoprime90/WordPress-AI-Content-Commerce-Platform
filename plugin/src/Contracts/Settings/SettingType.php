<?php
/**
 * Allowed setting types. There is deliberately no type for secrets.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Allowed setting types. There is deliberately no type for secrets (ADR-023).
 */
enum SettingType: string {

	/**
	 * Text.
	 */
	case Text = 'text';

	/**
	 * Whole number.
	 */
	case Integer = 'integer';

	/**
	 * Yes or no.
	 */
	case Boolean = 'boolean';

	/**
	 * List of texts.
	 */
	case TextList = 'text_list';
}
