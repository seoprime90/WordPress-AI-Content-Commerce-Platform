<?php
/**
 * Detects text that looks like an API key, token, private key, or password in Skill files.
 *
 * @package Aiw
 */

namespace Aiw\Modules\Skills\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Advisory scanner for secret-like text. Returns only 1-based line numbers, never matched values.
 */
final class SecretLikeDetector {

	/**
	 * Patterns that indicate a pasted credential without flagging normal Markdown links or prose.
	 *
	 * @var string[]
	 */
	private const PATTERNS = array(
		// Private key PEM header.
		'/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
		// Well-known provider and platform API key prefixes.
		'/\b(?:sk|pk|rk)[-_](?:live|test|proj|ant|org)?[-_]?[A-Za-z0-9_-]{12,}\b/',
		'/\bAIza[0-9A-Za-z_-]{20,}\b/',
		'/\bgh[pousr]_[A-Za-z0-9]{16,}\b/',
		'/\bgithub_pat_[A-Za-z0-9_]{20,}\b/',
		'/\bxox[abprs]-[A-Za-z0-9-]{10,}\b/',
		'/\bAKIA[0-9A-Z]{16}\b/',
		// Signed JSON Web Token.
		'/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]*/',
		// Authorization headers and bearer/basic tokens.
		'/\bauthorization\s*[:=]\s*(?:bearer|basic|token)\s+\S+/i',
		'/\b(?:bearer|basic)\s+[A-Za-z0-9._~+\/=-]{16,}/i',
		// Credentials embedded in a URL (scheme://user:pass@host).
		'~\b[a-z][a-z0-9+.-]*://[^\s/@:#"\']+?:[^\s/@#"\']+?@~i',
		// Explicit secret or password key-value assignments.
		'/\b(?:password|passwd|passphrase|pwd|api[_-]?key|apikey|access[_-]?key|private[_-]?key|secret[_-]?key|client[_-]?secret|auth[_-]?token|access[_-]?token|refresh[_-]?token|bearer[_-]?token|secret)\s*(?:=>|[:=])\s*(?:"[^"\r\n]{3,}"|\'[^\'\r\n]{3,}\'|[^\s,;&}\]\r\n]{4,})/i',
	);

	/**
	 * Finds 1-based line numbers containing text that looks like a key or password.
	 *
	 * @param string $normalized_source UTF-8 text with \n line endings.
	 * @return int[] Sorted distinct 1-based line numbers.
	 */
	public function detect_lines( string $normalized_source ): array {
		$matched_lines = array();

		foreach ( explode( "\n", $normalized_source ) as $index => $line ) {
			foreach ( self::PATTERNS as $pattern ) {
				if ( 1 === preg_match( $pattern, $line ) ) {
					$matched_lines[] = $index + 1;
					break;
				}
			}
		}

		return $matched_lines;
	}
}
