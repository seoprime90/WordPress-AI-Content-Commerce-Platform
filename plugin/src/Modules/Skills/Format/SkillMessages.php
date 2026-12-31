<?php
/**
 * Translatable messages for Skill validation and composition.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Produces localized messages when WordPress is loaded past init, and English in pure-PHP runs.
 */
final class SkillMessages {

	/**
	 * Whether WordPress translation functions can safely be called.
	 *
	 * @return bool
	 */
	private static function can_translate(): bool {
		return function_exists( '__' ) && function_exists( 'did_action' ) && did_action( 'init' ) > 0;
	}

	/**
	 * File exceeds the maximum allowed byte size.
	 *
	 * @param int $actual_bytes Actual size in bytes.
	 * @param int $max_bytes    Allowed limit in bytes.
	 * @return string
	 */
	public static function file_too_large( int $actual_bytes, int $max_bytes ): string {
		$template = self::can_translate()
			/* translators: 1: actual size in bytes, 2: maximum allowed size in bytes. */
			? __( 'Skill file exceeds the size limit (%1$d of %2$d bytes).', 'aiw-platform' )
			: 'Skill file exceeds the size limit (%1$d of %2$d bytes).';

		return sprintf( $template, $actual_bytes, $max_bytes );
	}

	/**
	 * Composed instructions exceed the maximum allowed byte size.
	 *
	 * @param int $actual_bytes Actual size in bytes.
	 * @param int $max_bytes    Allowed limit in bytes.
	 * @return string
	 */
	public static function composed_too_large( int $actual_bytes, int $max_bytes ): string {
		$template = self::can_translate()
			/* translators: 1: actual size in bytes, 2: maximum allowed size in bytes. */
			? __( 'Composed Skill instructions exceed the size limit (%1$d of %2$d bytes).', 'aiw-platform' )
			: 'Composed Skill instructions exceed the size limit (%1$d of %2$d bytes).';

		return sprintf( $template, $actual_bytes, $max_bytes );
	}

	/**
	 * Input text is not valid UTF-8 or contains NUL bytes.
	 *
	 * @return string
	 */
	public static function invalid_encoding(): string {
		return self::can_translate()
			? __( 'Skill file must be valid UTF-8 text without NUL bytes.', 'aiw-platform' )
			: 'Skill file must be valid UTF-8 text without NUL bytes.';
	}

	/**
	 * Front matter opening or closing delimiter is missing.
	 *
	 * @return string
	 */
	public static function missing_header_delimiters(): string {
		return self::can_translate()
			? __( 'Skill header must start and end with "---" lines.', 'aiw-platform' )
			: 'Skill header must start and end with "---" lines.';
	}

	/**
	 * Header line cannot be parsed as restricted YAML.
	 *
	 * @param int $line 1-based line number.
	 * @return string
	 */
	public static function unreadable_header_line( int $line ): string {
		$template = self::can_translate()
			/* translators: %d: 1-based line number in the Skill file. */
			? __( 'Skill header is unreadable at line %d.', 'aiw-platform' )
			: 'Skill header is unreadable at line %d.';

		return sprintf( $template, $line );
	}

	/**
	 * Header declares the same key more than once.
	 *
	 * @param string $field Header key.
	 * @return string
	 */
	public static function duplicate_header_field( string $field ): string {
		$template = self::can_translate()
			/* translators: %s: duplicate header field name. */
			? __( 'Duplicate Skill header field "%s".', 'aiw-platform' )
			: 'Duplicate Skill header field "%s".';

		return sprintf( $template, $field );
	}

	/**
	 * Format version is missing or not 1.
	 *
	 * @return string
	 */
	public static function invalid_format_version(): string {
		return self::can_translate()
			? __( 'Skill header field "skill" must be the integer 1.', 'aiw-platform' )
			: 'Skill header field "skill" must be the integer 1.';
	}

	/**
	 * Skill id is missing or invalid.
	 *
	 * @return string
	 */
	public static function bad_id(): string {
		return self::can_translate()
			? __( 'Skill "id" must be 1 to 64 lowercase ASCII letters, digits, or single hyphens starting with a letter.', 'aiw-platform' )
			: 'Skill "id" must be 1 to 64 lowercase ASCII letters, digits, or single hyphens starting with a letter.';
	}

	/**
	 * Skill name is missing or invalid.
	 *
	 * @return string
	 */
	public static function missing_name(): string {
		return self::can_translate()
			? __( 'Skill header field "name" must be a non-empty single-line string.', 'aiw-platform' )
			: 'Skill header field "name" must be a non-empty single-line string.';
	}

	/**
	 * Skill type is missing.
	 *
	 * @return string
	 */
	public static function missing_type(): string {
		return self::can_translate()
			? __( 'Skill header field "type" is required.', 'aiw-platform' )
			: 'Skill header field "type" is required.';
	}

	/**
	 * Skill type is not one of the five supported scopes.
	 *
	 * @param string $type Provided type value.
	 * @return string
	 */
	public static function unknown_type( string $type ): string {
		$template = self::can_translate()
			/* translators: %s: unrecognized Skill type value. */
			? __( 'Unknown Skill type "%s".', 'aiw-platform' )
			: 'Unknown Skill type "%s".';

		return sprintf( $template, $type );
	}

	/**
	 * Global Skills may not declare targets.
	 *
	 * @return string
	 */
	public static function global_must_not_have_targets(): string {
		return self::can_translate()
			? __( 'Global Skills must have an empty targets list.', 'aiw-platform' )
			: 'Global Skills must have an empty targets list.';
	}

	/**
	 * Non-global Skills require a non-empty list of target strings.
	 *
	 * @return string
	 */
	public static function invalid_targets(): string {
		return self::can_translate()
			? __( 'Skill "targets" must be a non-empty list of target slugs or product type ids.', 'aiw-platform' )
			: 'Skill "targets" must be a non-empty list of target slugs or product type ids.';
	}

	/**
	 * Skill language is missing or unsupported.
	 *
	 * @return string
	 */
	public static function invalid_language(): string {
		return self::can_translate()
			? __( 'Skill "language" must be one of: fa, en, any.', 'aiw-platform' )
			: 'Skill "language" must be one of: fa, en, any.';
	}

	/**
	 * Skill tasks list is missing, empty, or malformed.
	 *
	 * @return string
	 */
	public static function invalid_tasks(): string {
		return self::can_translate()
			? __( 'Skill "tasks" must be a non-empty list of task ids or studio wildcards.', 'aiw-platform' )
			: 'Skill "tasks" must be a non-empty list of task ids or studio wildcards.';
	}

	/**
	 * Skill priority is not an integer between 0 and 100.
	 *
	 * @return string
	 */
	public static function invalid_priority(): string {
		return self::can_translate()
			? __( 'Skill "priority" must be an integer between 0 and 100.', 'aiw-platform' )
			: 'Skill "priority" must be an integer between 0 and 100.';
	}

	/**
	 * Duplicate keyed section within one Skill file.
	 *
	 * @param string $key Section key.
	 * @return string
	 */
	public static function duplicate_section_key( string $key ): string {
		$template = self::can_translate()
			/* translators: %s: duplicate section key. */
			? __( 'Duplicate section key "%s".', 'aiw-platform' )
			: 'Duplicate section key "%s".';

		return sprintf( $template, $key );
	}

	/**
	 * Heading carries malformed {#...} section attributes.
	 *
	 * @param int $line 1-based line number.
	 * @return string
	 */
	public static function invalid_section_attribute( int $line ): string {
		$template = self::can_translate()
			/* translators: %d: 1-based line number of the heading. */
			? __( 'Invalid section key or flag on heading at line %d.', 'aiw-platform' )
			: 'Invalid section key or flag on heading at line %d.';

		return sprintf( $template, $line );
	}

	/**
	 * Unknown header field warning.
	 *
	 * @param string $field Field name.
	 * @return string
	 */
	public static function unknown_header_field( string $field ): string {
		$template = self::can_translate()
			/* translators: %s: unrecognized header field name. */
			? __( 'Unknown Skill header field "%s" will be ignored.', 'aiw-platform' )
			: 'Unknown Skill header field "%s" will be ignored.';

		return sprintf( $template, $field );
	}

	/**
	 * Unknown target warning.
	 *
	 * @param string $target Target slug or product type id.
	 * @return string
	 */
	public static function unknown_target( string $target ): string {
		$template = self::can_translate()
			/* translators: %s: target slug or product type id. */
			? __( 'Unknown Skill target "%s".', 'aiw-platform' )
			: 'Unknown Skill target "%s".';

		return sprintf( $template, $target );
	}

	/**
	 * Unknown task warning.
	 *
	 * @param string $task Task id or wildcard pattern.
	 * @return string
	 */
	public static function unknown_task( string $task ): string {
		$template = self::can_translate()
			/* translators: %s: task id or wildcard pattern. */
			? __( 'Unknown Skill task "%s".', 'aiw-platform' )
			: 'Unknown Skill task "%s".';

		return sprintf( $template, $task );
	}

	/**
	 * Secret-like text warning (never echoes matched text).
	 *
	 * @param int $line 1-based line number.
	 * @return string
	 */
	public static function secret_like_text( int $line ): string {
		$template = self::can_translate()
			/* translators: %d: 1-based line number in the Skill file. */
			? __( 'Line %d looks like it contains an API key, token, or password. Remove secrets from Skills.', 'aiw-platform' )
			: 'Line %d looks like it contains an API key, token, or password. Remove secrets from Skills.';

		return sprintf( $template, $line );
	}

	/**
	 * Conflict warning when two Skills compete at the same precedence level and depth.
	 *
	 * @param string $section_key Section key.
	 * @param string $winner_id   Winning Skill id.
	 * @param string $loser_id    Overridden Skill id.
	 * @return string
	 */
	public static function precedence_conflict( string $section_key, string $winner_id, string $loser_id ): string {
		$template = self::can_translate()
			/* translators: 1: section key, 2: winning Skill id, 3: overridden Skill id. */
			? __( 'Precedence conflict on section "%1$s" at the same level: Skill "%2$s" overrides "%3$s".', 'aiw-platform' )
			: 'Precedence conflict on section "%1$s" at the same level: Skill "%2$s" overrides "%3$s".';

		return sprintf( $template, $section_key, $winner_id, $loser_id );
	}

	/**
	 * Warning when a stronger Skill attempts to override a locked section.
	 *
	 * @param string $section_key Section key.
	 * @param string $owner_id    Skill id that locked the section.
	 * @param string $challenger  Stronger Skill id that attempted to override it.
	 * @return string
	 */
	public static function locked_section_preserved( string $section_key, string $owner_id, string $challenger ): string {
		$template = self::can_translate()
			/* translators: 1: section key, 2: locking Skill id, 3: stronger Skill id that was ignored. */
			? __( 'Section "%1$s" is locked by Skill "%2$s" and was not replaced by "%3$s".', 'aiw-platform' )
			: 'Section "%1$s" is locked by Skill "%2$s" and was not replaced by "%3$s".';

		return sprintf( $template, $section_key, $owner_id, $challenger );
	}

	/**
	 * Warning when request instructions attempt to override a locked section.
	 *
	 * @param string $section_key Section key.
	 * @param string $owner_id    Skill id that locked the section.
	 * @return string
	 */
	public static function locked_section_preserved_against_request( string $section_key, string $owner_id ): string {
		$template = self::can_translate()
			/* translators: 1: section key, 2: locking Skill id. */
			? __( 'Section "%1$s" is locked by Skill "%2$s" and was not replaced by request instructions.', 'aiw-platform' )
			: 'Section "%1$s" is locked by Skill "%2$s" and was not replaced by request instructions.';

		return sprintf( $template, $section_key, $owner_id );
	}
}
