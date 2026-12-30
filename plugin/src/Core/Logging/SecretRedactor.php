<?php
/**
 * The one redactor.
 *
 * @package Aiw
 */

namespace Aiw\Core\Logging;

use Aiw\Contracts\Logging\Redactor;
use Stringable;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Finds secrets by the name they are stored under and by how they look. It errs towards removing too
 * much. It cannot recognise a secret that has no telling name and looks like an ordinary word, so
 * callers still must not pass secrets to logs.
 */
final class SecretRedactor implements Redactor {

	public const MASK = '[redacted]';

	private const MAX_STRING = 2000;
	private const MAX_ITEMS  = 100;
	private const MAX_DEPTH  = 8;

	/**
	 * Names whose value is a secret.
	 */
	private const NAMES = 'pass(?:word|wd|phrase)?|pwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key|[_-]key|authorization|auth(?!or(?!iz))|cookie|credential|signature|session|nonce|salt|bearer';

	/**
	 * Patterns in text, applied in order.
	 *
	 * @var array<string, string>
	 */
	private const PATTERNS = array(
		// Private key blocks, even when the end marker was cut off.
		'/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|\z)/s' => self::MASK,
		// Header lines: everything after the name.
		'/\b((?:proxy-)?authorization|(?:set-)?cookie|x-(?:goog-)?api-key|x-auth-token|x-wp-nonce)(\s*[:=]\s*)[^\r\n]+/i' => '$1$2' . self::MASK,
		'/\b(bearer|basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 ' . self::MASK,
		// URL user names and passwords.
		'~\b([a-z][a-z0-9+.-]*://)[^\s/?#"\'<>]*@~i'    => '$1' . self::MASK . '@',
		// URL query strings and fragments, absolute or relative.
		'~\?[^\s"\'<>=&?#]+=[^\s"\'<>#]*~'              => '?' . self::MASK,
		'~\b([a-z][a-z0-9+.-]*://[^\s"\'<>#]*)#[^\s"\'<>]+~i' => '$1#' . self::MASK,
		// A secret name followed by its value, as in query text, YAML or JSON.
		'/((?:' . self::NAMES . ')[A-Za-z0-9_-]*["\']?\s*(?:=>|[:=])\s*)("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[^\s,;&}\]]+)/i' => '$1' . self::MASK,
		// Well known key formats.
		'/\b(?:sk|pk|rk)[-_][A-Za-z0-9_-]{8,}|\bAIza[0-9A-Za-z_-]{20,}|\bgh[pousr]_[A-Za-z0-9]{16,}|\bgithub_pat_[A-Za-z0-9_]{20,}|\bxox[abprs]-[A-Za-z0-9-]{10,}|\bAKIA[0-9A-Z]{16}/' => self::MASK,
		// Signed tokens (JWT).
		'/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*/' => self::MASK,
		// Any other long run of letters and digits. Identifiers in UUID form are kept.
		'/(?<![A-Za-z0-9_+=-])(?![0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?![A-Za-z0-9_+=-]))(?=[A-Za-z_+=-]*[0-9])(?=[0-9_+=-]*[A-Za-z])[A-Za-z0-9_+=-]{32,}/' => self::MASK,
	);

	/**
	 * A copy that is safe to write down.
	 *
	 * @param mixed $value Any value.
	 * @return mixed Scalars, null and arrays of them.
	 */
	public function redact( mixed $value ): mixed {
		return $this->walk( $value, 0 );
	}

	/**
	 * Redacts one value.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting level.
	 * @return mixed
	 */
	private function walk( mixed $value, int $depth ): mixed {
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			return $this->text( $value );
		}

		if ( $depth >= self::MAX_DEPTH ) {
			return '[too deep]';
		}

		if ( is_array( $value ) ) {
			return $this->items( $value, $depth );
		}

		if ( $value instanceof Throwable ) {
			// No trace: it can hold arguments.
			return array(
				'class'   => get_class( $value ),
				'message' => $this->text( $value->getMessage() ),
				'at'      => basename( $value->getFile() ) . ':' . $value->getLine(),
			);
		}

		if ( $value instanceof Stringable ) {
			try {
				return $this->text( (string) $value );
			} catch ( Throwable $error ) {
				return '[unreadable]';
			}
		}

		// Other objects and resources are named, never opened.
		return '[' . get_debug_type( $value ) . ']';
	}

	/**
	 * Redacts an array, keys included.
	 *
	 * @param array<mixed> $items Items.
	 * @param int          $depth Nesting level.
	 * @return array<mixed>
	 */
	private function items( array $items, int $depth ): array {
		$safe  = array();
		$count = 0;

		foreach ( $items as $key => $item ) {
			if ( ++$count > self::MAX_ITEMS ) {
				$safe['[more]'] = count( $items ) - self::MAX_ITEMS;
				break;
			}

			$secret = is_string( $key ) && $this->is_secret_name( $key, $item );

			if ( is_string( $key ) ) {
				$key = $this->text( $key );

				while ( array_key_exists( $key, $safe ) ) {
					$key .= '*';
				}
			}

			$safe[ $key ] = $secret ? self::MASK : $this->walk( $item, $depth + 1 );
		}

		return $safe;
	}

	/**
	 * Whether the value under this name is to be removed.
	 *
	 * @param string $name  Array key.
	 * @param mixed  $value Its value.
	 * @return bool
	 */
	private function is_secret_name( string $name, mixed $value ): bool {
		if ( null === $value || is_bool( $value ) ) {
			return false;
		}

		// Token counts such as "output_tokens" are not secrets.
		if ( ( is_int( $value ) || is_float( $value ) ) && 1 === preg_match( '/tokens$/i', $name ) ) {
			return false;
		}

		return 'key' === strtolower( $name ) || 1 === preg_match( '/[a-z]Key$/', $name ) || 1 === preg_match( '/' . self::NAMES . '/i', $name );
	}

	/**
	 * Redacts and then shortens a string, in that order so that a cut cannot hide a secret's shape.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function text( string $text ): string {
		foreach ( self::PATTERNS as $pattern => $replacement ) {
			$text = preg_replace( $pattern, $replacement, $text );

			// A pattern that cannot run removes the whole string.
			if ( null === $text ) {
				return self::MASK;
			}
		}

		if ( strlen( $text ) <= self::MAX_STRING ) {
			return $text;
		}

		// Drops the last multi-byte character, so the cut never leaves half of one. Needs no extension.
		return preg_replace( '/[\xC0-\xF7][\x80-\xBF]*\z/', '', substr( $text, 0, self::MAX_STRING ) ) . '[cut]';
	}
}
