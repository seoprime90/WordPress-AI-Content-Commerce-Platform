<?php
/**
 * The dependency direction rule.
 *
 * @package Aiw
 */

namespace Aiw\Tools;

/**
 * A component may depend on contracts and on itself, never on another component's internals.
 * Only the WordPress AI Client adapter may touch the AI Client. Only adapters may call out over the
 * network. Provider secrets are read by adapters and managed by routes, and nothing reads the
 * WordPress Connectors ones (ADR-009, ADR-016).
 */
final class DependencyRule {

	private const AI_CLIENT_HOME = 'Gateway/Adapters/WpAiClient';

	private const NETWORK = '/^\\\\?(wp_(safe_)?remote_\w+|curl_\w+|p?fsockopen|stream_socket_client|WP_Http(_\w+)?|WpOrg\\\\+Requests(\\\\+\w+)*)$/i';

	/**
	 * Violations in one plugin source file.
	 *
	 * @param string $code File contents.
	 * @param string $path Path relative to plugin/src, with forward slashes.
	 * @return string[] One line per violation.
	 */
	public static function check( string $code, string $path ): array {
		$component  = self::component_of_path( $path );
		$violations = array();
		$in_group   = false;
		$previous   = null;

		foreach ( \PhpToken::tokenize( $code ) as $token ) {
			if ( $token->is( array( T_COMMENT, T_DOC_COMMENT, T_WHITESPACE ) ) ) {
				continue;
			}

			if ( self::AI_CLIENT_HOME !== $component && $token->is( array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_CONSTANT_ENCAPSED_STRING ) ) && preg_match( '/wp_ai_client|WordPress\\\\+AiClient/i', $token->text ) ) {
				$violations[] = sprintf( '%s:%d uses the AI Client outside its adapter: %s', $path, $token->line, $token->text );
			}

			if ( $token->is( array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_CONSTANT_ENCAPSED_STRING ) ) ) {
				$word = trim( $token->text, '\'"' );

				if ( 0 !== strpos( $path, 'Gateway/Adapters/' ) && preg_match( self::NETWORK, $word ) ) {
					$violations[] = sprintf( '%s:%d calls out over the network outside an adapter: %s', $path, $token->line, $word );
				}

				if ( false !== stripos( $word, 'connectors_ai_' ) || self::misuses_secrets( $word, $path ) ) {
					$violations[] = sprintf( '%s:%d may not touch provider secrets: %s', $path, $token->line, $word );
				}
			}

			// "use Aiw\{ ... }" would hide which components are used.
			if ( '{' === $token->text && null !== $previous && $previous->is( T_NS_SEPARATOR ) ) {
				$in_group = true;
			}

			if ( $in_group ) {
				$violations[] = sprintf( '%s:%d uses a grouped import; import each name on its own line', $path, $token->line );
				$in_group     = false;
			}

			if ( $token->is( array( T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ) ) && null !== $component ) {
				$name = ltrim( $token->text, '\\' );

				// A namespace declaration names the file's own component.
				if ( 0 === strpos( $name, 'Aiw\\' ) && ( null === $previous || ! $previous->is( T_NAMESPACE ) ) ) {
					$target = self::component_of_name( $name );

					if ( 'Contracts' !== $target && $target !== $component ) {
						$violations[] = sprintf( '%s:%d depends on %s; only contracts may be used across components', $path, $token->line, $name );
					}
				}
			}

			$previous = $token;
		}

		return $violations;
	}

	/**
	 * Whether a name is a secret contract used outside its places.
	 *
	 * @param string $word A name or string literal.
	 * @param string $path Path relative to plugin/src.
	 * @return bool
	 */
	private static function misuses_secrets( string $word, string $path ): bool {
		$homes = array(
			'CredentialReader' => '#^(Contracts/|Gateway/Adapters/|Kernel\.php$)#',
			'CredentialAdmin'  => '#^(Contracts/|Gateway/Rest/|Kernel\.php$)#',
		);
		$parts = explode( '\\', $word );
		$name  = end( $parts );

		return isset( $homes[ $name ] ) && ! preg_match( $homes[ $name ], $path );
	}

	/**
	 * The component a file belongs to, or null for the composition root.
	 *
	 * @param string $path Path relative to plugin/src.
	 * @return string|null
	 */
	private static function component_of_path( string $path ): ?string {
		$parts = explode( '/', $path );

		// Kernel.php wires implementations together; Autoloader.php sits beside it.
		if ( 1 === count( $parts ) ) {
			return null;
		}

		return self::component( array_slice( $parts, 0, -1 ) );
	}

	/**
	 * The component a class name belongs to.
	 *
	 * @param string $name Fully qualified name starting with "Aiw\".
	 * @return string
	 */
	private static function component_of_name( string $name ): string {
		$parts = array_slice( explode( '\\', $name ), 1 );

		// A module's published contracts count as contracts.
		if ( 'Modules' === $parts[0] && isset( $parts[2] ) && 'Contracts' === $parts[2] ) {
			return 'Contracts';
		}

		return self::component( array_slice( $parts, 0, -1 ) );
	}

	/**
	 * Component for a list of namespace parts.
	 *
	 * @param string[] $parts Directories below plugin/src.
	 * @return string
	 */
	private static function component( array $parts ): string {
		if ( array() === $parts ) {
			return 'Root';
		}

		if ( 'Contracts' === $parts[0] ) {
			return 'Contracts';
		}

		if ( 'Gateway' === $parts[0] ) {
			return isset( $parts[2] ) && 'Adapters' === $parts[1] ? 'Gateway/Adapters/' . $parts[2] : 'Gateway';
		}

		return implode( '/', array_slice( $parts, 0, 2 ) );
	}
}
