<?php
/**
 * Allowed setting types. There is deliberately no type for secrets.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Allowed setting types. There is deliberately no type for secrets.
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
	 * List or map.
	 */
	case Items = 'items';
}
