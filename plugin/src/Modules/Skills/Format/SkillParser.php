<?php
/**
 * Parses and validates Skill Markdown files (AIW2-301).
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Pure-PHP parser and validator for the Skill file format.
 * Skills are always treated as plain data: PHP tags, shortcodes, HTML and links never execute or fetch.
 */
final class SkillParser {

	/**
	 * Default maximum Skill file size in UTF-8 bytes (32 KiB).
	 */
	public const DEFAULT_MAX_BYTES = 32768;

	private const FORMAT_VERSION   = 1;
	private const DEFAULT_PRIORITY = 50;
	private const MAX_ID_LENGTH    = 64;
	private const MAX_NAME_LENGTH  = 200;
	private const ID_PATTERN       = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/';
	private const TASK_PATTERN     = '/^[a-z][a-z0-9_-]*\.(?:\*|[a-z][a-z0-9_.-]*)$/';
	private const KNOWN_FIELDS     = array( 'skill', 'id', 'name', 'type', 'targets', 'language', 'tasks', 'priority' );

	/**
	 * Creates the parser.
	 *
	 * @param int                $max_bytes       Maximum Skill file size in bytes.
	 * @param HeaderParser       $header_parser   Front-matter parser.
	 * @param BodyParser         $body_parser     Markdown section parser.
	 * @param SecretLikeDetector $secret_detector Advisory secret-like text detector.
	 * @throws InvalidArgumentException When max_bytes is not positive.
	 */
	public function __construct(
		private readonly int $max_bytes = self::DEFAULT_MAX_BYTES,
		private readonly HeaderParser $header_parser = new HeaderParser(),
		private readonly BodyParser $body_parser = new BodyParser(),
		private readonly SecretLikeDetector $secret_detector = new SecretLikeDetector(),
	) {
		if ( $max_bytes < 1 ) {
			throw new InvalidArgumentException( 'Maximum Skill file size must be positive.' );
		}
	}

	/**
	 * Parses and validates one Skill file.
	 *
	 * @param string             $source  Raw Skill Markdown file contents.
	 * @param ?ValidationContext $context Optional known targets and tasks for advisory warnings.
	 * @return SkillValidationResult
	 */
	public function parse( string $source, ?ValidationContext $context = null ): SkillValidationResult {
		$byte_length = strlen( $source );

		if ( $byte_length > $this->max_bytes ) {
			return new SkillValidationResult(
				null,
				array(
					SkillIssue::error(
						SkillIssueCode::FileTooLarge,
						SkillMessages::file_too_large( $byte_length, $this->max_bytes )
					),
				)
			);
		}

		if ( str_contains( $source, "\0" ) || 1 !== preg_match( '//u', $source ) ) {
			return new SkillValidationResult(
				null,
				array(
					SkillIssue::error(
						SkillIssueCode::UnreadableHeader,
						SkillMessages::invalid_encoding(),
						1
					),
				)
			);
		}

		$normalized = self::normalize_source( $source );
		$header     = $this->header_parser->parse( $normalized );
		$errors     = $header['errors'];
		$warnings   = array();

		// Scan the full file for secret-like text regardless of other validation issues.
		foreach ( $this->secret_detector->detect_lines( $normalized ) as $secret_line ) {
			$warnings[] = SkillIssue::warning(
				SkillIssueCode::SecretLikeText,
				SkillMessages::secret_like_text( $secret_line ),
				$secret_line
			);
		}

		// If delimiters were missing, skip field-by-field errors that would only be noise.
		if ( array() === $header['fields'] && array() !== $errors && '' === $header['body'] ) {
			return new SkillValidationResult( null, $errors, $warnings );
		}

		$fields = $header['fields'];
		$lines  = $header['lines'];

		foreach ( $fields as $field_name => $_unused ) {
			if ( ! in_array( $field_name, self::KNOWN_FIELDS, true ) ) {
				$warnings[] = SkillIssue::warning(
					SkillIssueCode::UnknownHeaderField,
					SkillMessages::unknown_header_field( $field_name ),
					$lines[ $field_name ] ?? null,
					$field_name
				);
			}
		}

		$format_version = $this->validate_format_version( $fields, $lines, $errors );
		$id             = $this->validate_id( $fields, $lines, $errors );
		$name           = $this->validate_name( $fields, $lines, $errors );
		$type           = $this->validate_type( $fields, $lines, $errors );
		$targets        = $this->validate_targets( $fields, $lines, $type, $context, $errors, $warnings );
		$language       = $this->validate_language( $fields, $lines, $errors );
		$tasks          = $this->validate_tasks( $fields, $lines, $context, $errors, $warnings );
		$priority       = $this->validate_priority( $fields, $lines, $errors );

		$parsed_body = $this->body_parser->parse( $header['body'], $header['body_start_line'], true );

		foreach ( $parsed_body['errors'] as $body_error ) {
			$errors[] = $body_error;
		}

		if ( array() !== $errors || null === $format_version || null === $id || null === $name || null === $type || null === $targets || null === $language || null === $tasks || null === $priority ) {
			return new SkillValidationResult( null, $errors, $warnings );
		}

		$skill = new ParsedSkill(
			$format_version,
			$id,
			$name,
			$type,
			$targets,
			$language,
			$tasks,
			$priority,
			$parsed_body['sections'],
			$header['body']
		);

		return new SkillValidationResult( $skill, array(), $warnings );
	}

	/**
	 * Strips an optional UTF-8 BOM and normalizes line endings to LF.
	 *
	 * @param string $source Valid UTF-8 text.
	 * @return string
	 */
	private static function normalize_source( string $source ): string {
		if ( str_starts_with( $source, "\xEF\xBB\xBF" ) ) {
			$source = substr( $source, 3 );
		}

		return str_replace( array( "\r\n", "\r" ), "\n", $source );
	}

	/**
	 * Validates the format version field ("skill: 1").
	 *
	 * @param array<string, mixed> $fields Header fields.
	 * @param array<string, int>   $lines  Header field line numbers.
	 * @param SkillIssue[]         $errors Collected errors.
	 * @return ?int
	 */
	private function validate_format_version( array $fields, array $lines, array &$errors ): ?int {
		if ( ! array_key_exists( 'skill', $fields ) || self::FORMAT_VERSION !== $fields['skill'] ) {
			$errors[] = SkillIssue::error(
				SkillIssueCode::InvalidFormatVersion,
				SkillMessages::invalid_format_version(),
				$lines['skill'] ?? 1,
				'skill'
			);

			return null;
		}

		return self::FORMAT_VERSION;
	}

	/**
	 * Validates the Skill id slug.
	 *
	 * @param array<string, mixed> $fields Header fields.
	 * @param array<string, int>   $lines  Header field line numbers.
	 * @param SkillIssue[]         $errors Collected errors.
	 * @return ?string
	 */
	private function validate_id( array $fields, array $lines, array &$errors ): ?string {
		$raw = $fields['id'] ?? null;

		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_ID_LENGTH || 1 !== preg_match( self::ID_PATTERN, $raw ) ) {
			$errors[] = SkillIssue::error(
				SkillIssueCode::BadId,
				SkillMessages::bad_id(),
				$lines['id'] ?? 1,
				'id'
			);

			return null;
		}

		return $raw;
	}

	/**
	 * Validates the display name.
	 *
	 * @param array<string, mixed> $fields Header fields.
	 * @param array<string, int>   $lines  Header field line numbers.
	 * @param SkillIssue[]         $errors Collected errors.
	 * @return ?string
	 */
	private function validate_name( array $fields, array $lines, array &$errors ): ?string {
		$raw = $fields['name'] ?? null;

		if ( ! is_string( $raw ) ) {
			$errors[] = SkillIssue::error(
				SkillIssueCode::MissingName,
				SkillMessages::missing_name(),
				$lines['name'] ?? 1,
				'name'
			);

			return null;
		}

		$trimmed = trim( $raw );

		if ( '' === $trimmed || strlen( $trimmed ) > self::MAX_NAME_LENGTH || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed ) ) {
			$errors[] = SkillIssue::error(
				SkillIssueCode::MissingName,
				SkillMessages::missing_name(),
				$lines['name'] ?? 1,
				'name'
			);

			return null;
		}

		return $trimmed;
	}

	/**
	 * Validates the scope type.
	 *
	 * @param array<string, mixed> $fields Header fields.
	 * @param array<string, int>   $lines  Header field line numbers.
	 * @param SkillIssue[]         $errors Collected errors.
	 * @return ?SkillType
	 */
	private function validate_type( array $fields, array $lines, array &$errors ): ?SkillType {
		if ( ! array_key_exists( 'type', $fields ) ) {
			$errors[] = SkillIssue::error(
				SkillIssueCode::MissingType,
				SkillMessages::missing_type(),
				1,
				'type'
			);

			return null;
		}

		$raw  = $fields['type'];
		$type = is_string( $raw ) ? SkillType::tryFrom( $raw ) : null;

		if ( null === $type ) {
			$display  = is_scalar( $raw ) ? (string) $raw : get_debug_type( $raw );
			$errors[] = SkillIssue::error(
				SkillIssueCode::UnknownType,
				SkillMessages::unknown_type( $display ),
				$lines['type'] ?? 1,
				'type'
			);

			return null;
		}

		return $type;
	}

	/**
	 * Validates targets and emits unknown_target warnings when a ValidationContext is supplied.
	 *
	 * @param array<string, mixed> $fields   Header fields.
	 * @param array<string, int>   $lines    Header field line numbers.
	 * @param ?SkillType           $type     Validated scope type, if known.
	 * @param ?ValidationContext   $context  Known targets context.
	 * @param SkillIssue[]         $errors   Collected errors.
	 * @param SkillIssue[]         $warnings Collected warnings.
	 * @return ?string[]
	 */
	private function validate_targets(
		array $fields,
		array $lines,
		?SkillType $type,
		?ValidationContext $context,
		array &$errors,
		array &$warnings
	): ?array {
		$line = $lines['targets'] ?? 1;

		if ( SkillType::GlobalScope === $type ) {
			if ( ! array_key_exists( 'targets', $fields ) ) {
				return array();
			}

			if ( array() === $fields['targets'] ) {
				return array();
			}

			$errors[] = SkillIssue::error(
				SkillIssueCode::InvalidTargets,
				SkillMessages::global_must_not_have_targets(),
				$line,
				'targets'
			);

			return null;
		}

		if ( ! array_key_exists( 'targets', $fields ) || ! is_array( $fields['targets'] ) || array() === $fields['targets'] ) {
			if ( null !== $type ) {
				$errors[] = SkillIssue::error(
					SkillIssueCode::InvalidTargets,
					SkillMessages::invalid_targets(),
					$line,
					'targets'
				);
			}

			return null;
		}

		$targets = array();

		foreach ( $fields['targets'] as $item ) {
			if ( ! is_string( $item ) || '' === $item || 1 === preg_match( '/[\s\x00-\x1F\x7F]/', $item ) ) {
				$errors[] = SkillIssue::error(
					SkillIssueCode::InvalidTargets,
					SkillMessages::invalid_targets(),
					$line,
					'targets'
				);

				return null;
			}

			$targets[] = $item;
		}

		$known = ( null !== $context && null !== $type ) ? $context->known_targets_for( $type ) : null;

		if ( null !== $known ) {
			foreach ( $targets as $target ) {
				if ( ! in_array( $target, $known, true ) ) {
					$warnings[] = SkillIssue::warning(
						SkillIssueCode::UnknownTarget,
						SkillMessages::unknown_target( $target ),
						$line,
						$target
					);
				}
			}
		}

		return $targets;
	}

	/**
	 * Validates the language field.
	 *
	 * @param array<string, mixed> $fields Header fields.
	 * @param array<string, int>   $lines  Header field line numbers.
	 * @param SkillIssue[]         $errors Collected errors.
	 * @return ?SkillLanguage
	 */
	private function validate_language( array $fields, array $lines, array &$errors ): ?SkillLanguage {
		$raw      = $fields['language'] ?? null;
		$language = is_string( $raw ) ? SkillLanguage::tryFrom( $raw ) : null;

		if ( null === $language ) {
			$errors[] = SkillIssue::error(
				SkillIssueCode::InvalidLanguage,
				SkillMessages::invalid_language(),
				$lines['language'] ?? 1,
				'language'
			);

			return null;
		}

		return $language;
	}

	/**
	 * Validates tasks and emits unknown_task warnings when known tasks are supplied.
	 *
	 * @param array<string, mixed> $fields   Header fields.
	 * @param array<string, int>   $lines    Header field line numbers.
	 * @param ?ValidationContext   $context  Known tasks context.
	 * @param SkillIssue[]         $errors   Collected errors.
	 * @param SkillIssue[]         $warnings Collected warnings.
	 * @return ?string[]
	 */
	private function validate_tasks(
		array $fields,
		array $lines,
		?ValidationContext $context,
		array &$errors,
		array &$warnings
	): ?array {
		$line = $lines['tasks'] ?? 1;

		if ( ! array_key_exists( 'tasks', $fields ) || ! is_array( $fields['tasks'] ) || array() === $fields['tasks'] ) {
			$errors[] = SkillIssue::error(
				SkillIssueCode::InvalidTasks,
				SkillMessages::invalid_tasks(),
				$line,
				'tasks'
			);

			return null;
		}

		$tasks = array();

		foreach ( $fields['tasks'] as $item ) {
			if ( ! is_string( $item ) || 1 !== preg_match( self::TASK_PATTERN, $item ) ) {
				$errors[] = SkillIssue::error(
					SkillIssueCode::InvalidTasks,
					SkillMessages::invalid_tasks(),
					$line,
					'tasks'
				);

				return null;
			}

			$tasks[] = $item;
		}

		if ( null !== $context && null !== $context->known_tasks ) {
			foreach ( $tasks as $pattern ) {
				if ( ! self::task_pattern_is_known( $pattern, $context->known_tasks ) ) {
					$warnings[] = SkillIssue::warning(
						SkillIssueCode::UnknownTask,
						SkillMessages::unknown_task( $pattern ),
						$line,
						$pattern
					);
				}
			}
		}

		return $tasks;
	}

	/**
	 * Whether a task id or studio wildcard matches at least one known task.
	 *
	 * @param string   $pattern     Task id or wildcard ("studio.*").
	 * @param string[] $known_tasks Declared task ids.
	 * @return bool
	 */
	private static function task_pattern_is_known( string $pattern, array $known_tasks ): bool {
		if ( ! str_ends_with( $pattern, '.*' ) ) {
			return in_array( $pattern, $known_tasks, true );
		}

		$prefix = substr( $pattern, 0, -1 );

		foreach ( $known_tasks as $known ) {
			if ( str_starts_with( $known, $prefix ) && strlen( $known ) > strlen( $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validates optional priority (defaults to 50 when omitted).
	 *
	 * @param array<string, mixed> $fields Header fields.
	 * @param array<string, int>   $lines  Header field line numbers.
	 * @param SkillIssue[]         $errors Collected errors.
	 * @return ?int
	 */
	private function validate_priority( array $fields, array $lines, array &$errors ): ?int {
		if ( ! array_key_exists( 'priority', $fields ) ) {
			return self::DEFAULT_PRIORITY;
		}

		$raw = $fields['priority'];

		if ( ! is_int( $raw ) || $raw < 0 || $raw > 100 ) {
			$errors[] = SkillIssue::error(
				SkillIssueCode::InvalidPriority,
				SkillMessages::invalid_priority(),
				$lines['priority'] ?? 1,
				'priority'
			);

			return null;
		}

		return $raw;
	}
}
