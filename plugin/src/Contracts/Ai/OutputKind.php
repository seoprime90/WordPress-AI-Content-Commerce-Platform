<?php
/**
 * Output the first milestone supports.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Output the first milestone supports.
 */
enum OutputKind: string {

	/**
	 * Plain text.
	 */
	case Text = 'text';

	/**
	 * JSON that matches a schema.
	 */
	case Json = 'json';
}
