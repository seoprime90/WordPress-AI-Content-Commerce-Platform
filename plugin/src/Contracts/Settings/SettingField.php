<?php
/**
 * One declared setting.
 *
 * @package Aiw
 */

namespace Aiw\Contracts\Settings;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * One declared setting and the rule for its values (ADR-023). Values are never converted or
 * trimmed: they are accepted as they are or refused.
 */
final class SettingField {

	/**
	 * Most items a list may hold.
	 */
	public const MAX_ITEMS = 100;

	/**
	 * Name parts that mark a secret. Secrets belong in WordPress Connectors. "tokens" alone is
	 * allowed, because token limits and budgets are ordinary settings.
	 */
	private const SECRET_NAME = '/(^|_)(password|passwd|pwd|passphrase|secret|credential|authorization|cookie|nonce|salt|apikey)s?(_|$)|(^|_)token(_|$)|(^|_)(api|access|auth|refresh|bearer)_?tokens(_|$)|(^|_)(api|access|private|auth)_?keys?(_|$)/';

	/**
	 * Creates a field.
	 *
	 * @param string      $name         Key: lower case letters, digits and underscores.
	 * @param SettingType $type         Type.
	 * @param mixed       $defaultValue Value used when unset. Must itself be accepted.
	 * @param string[]    $choices      Allowed texts. Empty allows any. Text and lists only.
	 * @param int|null    $min          Smallest number. Integers only.
	 * @param int|null    $max          Largest number. Integers only.
	 * @param int         $maxLength    Most characters in one text.
	 * @throws InvalidArgumentException When the declaration is not allowed.
	 */
	public function __construct(
		public readonly string $name,
		public readonly SettingType $type,
		public readonly mixed $defaultValue, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		public readonly array $choices = array(),
		public readonly ?int $min = null,
		public readonly ?int $max = null,
		public readonly int $maxLength = 2000, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
	) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}\z/', $name ) ) {
			throw new InvalidArgumentException( 'A setting name uses lower case letters, digits and underscores.' );
		}

		if ( 1 === preg_match( self::SECRET_NAME, $name ) ) {
			throw new InvalidArgumentException( 'Settings cannot hold secrets; use WordPress Connectors.' );
		}

		$is_text = SettingType::Text === $type || SettingType::TextList === $type;

		if ( ( array() !== $choices && ! $is_text ) || ( ( null !== $min || null !== $max ) && SettingType::Integer !== $type ) ) {
			throw new InvalidArgumentException( 'This constraint does not apply to the setting type.' );
		}

		if ( $maxLength < 1 || $maxLength > 65535 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'The length limit is out of range.' );
		}

		if ( ! $this->accepts( $defaultValue ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
			throw new InvalidArgumentException( 'The default does not satisfy the setting.' );
		}
	}

	/**
	 * Whether the value may be stored and served.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	public function accepts( mixed $value ): bool {
		switch ( $this->type ) {
			case SettingType::Boolean:
				return is_bool( $value );
			case SettingType::Integer:
				return is_int( $value )
					&& ( null === $this->min || $value >= $this->min )
					&& ( null === $this->max || $value <= $this->max );
			case SettingType::Text:
				return $this->accepts_text( $value );
			case SettingType::TextList:
				if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_ITEMS ) {
					return false;
				}

				foreach ( $value as $item ) {
					if ( ! $this->accepts_text( $item ) ) {
						return false;
					}
				}

				return true;
		}
	}

	/**
	 * Valid UTF-8, within length, no control characters other than tab and line breaks.
	 *
	 * @param mixed $value Candidate.
	 * @return bool
	 */
	private function accepts_text( mixed $value ): bool {
		if ( ! is_string( $value ) || ( array() !== $this->choices && ! in_array( $value, $this->choices, true ) ) ) {
			return false;
		}

		// Invalid UTF-8 makes the match fail. Length is counted in characters.
		return 1 === preg_match( '/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]{0,' . $this->maxLength . '}+\z/u', $value ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}
}
