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
 *
 * PROVISIONAL (risk R23): this shape is a proposal, not approved architecture. AIW-302 must
 * confirm or replace it before building on it.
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
