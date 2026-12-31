<?php
/**
 * The warning a user accepts before content goes through the AI Client.
 *
 * @package Aiw
 */

namespace Aiw\Gateway;

use Aiw\Contracts\Audit\AuditLog;
use Aiw\Contracts\Audit\ObjectRef;

defined( 'ABSPATH' ) || exit;

/**
 * Warning texts live with the adapters; this keeps each user's acknowledgements, per site and per
 * (adapter, provider).
 */
final class Disclosure {

	/**
	 * The single AI Client acknowledgement stored before they were kept per provider. Still counts.
	 */
	public const OPTION = 'aiw_ai_disclosure';

	/**
	 * Revision accepted, by "adapter:provider".
	 */
	public const ACCEPTED_OPTION = 'aiw_ai_disclosures';

	/**
	 * Creates the service.
	 *
	 * @param AuditLog $audit Audit log.
	 */
	public function __construct( private readonly AuditLog $audit ) {
	}

	/**
	 * Whether the user accepted this revision of a provider's warning.
	 *
	 * @param int    $user_id  User.
	 * @param string $adapter  Adapter id.
	 * @param string $provider Provider id.
	 * @param string $revision Current revision.
	 * @return bool
	 */
	public function acknowledged( int $user_id, string $adapter, string $provider, string $revision ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( 'ai-client' === $adapter && (string) get_user_option( self::OPTION, $user_id ) === $revision ) {
			return true;
		}

		return ( $this->accepted( $user_id )[ "$adapter:$provider" ] ?? null ) === $revision;
	}

	/**
	 * Records the caller's own acknowledgement. Pass only the current user's id.
	 * The audit record is written first, so a failed write leaves nothing acknowledged.
	 *
	 * @param int    $user_id  The acting user.
	 * @param string $adapter  Adapter id.
	 * @param string $provider Provider id.
	 * @param string $revision Revision the user was shown.
	 * @return void
	 */
	public function acknowledge( int $user_id, string $adapter, string $provider, string $revision ): void {
		$this->audit->record(
			$user_id,
			'ai_disclosure_acknowledged',
			new ObjectRef( 'user', (string) $user_id ),
			array(),
			array(
				'adapter'  => $adapter,
				'provider' => $provider,
				'version'  => $revision,
			)
		);
		update_user_option( $user_id, self::ACCEPTED_OPTION, array( "$adapter:$provider" => $revision ) + $this->accepted( $user_id ) );
	}

	/**
	 * Stored acknowledgements.
	 *
	 * @param int $user_id User.
	 * @return array<string, string>
	 */
	private function accepted( int $user_id ): array {
		$stored = get_user_option( self::ACCEPTED_OPTION, $user_id );

		return is_array( $stored ) ? $stored : array();
	}
}
