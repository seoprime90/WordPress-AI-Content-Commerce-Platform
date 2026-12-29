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
 * Versioned warning text and each user's acknowledgement of it, per site.
 */
final class Disclosure {

	/**
	 * Raise when the text changes: everyone must then acknowledge again.
	 */
	public const VERSION = 1;

	private const OPTION = 'aiw_ai_disclosure';

	/**
	 * Creates the service.
	 *
	 * @param AuditLog $audit Audit log.
	 */
	public function __construct( private readonly AuditLog $audit ) {
	}

	/**
	 * The warning in the reader's language.
	 *
	 * @return string
	 */
	public function text(): string {
		return __( 'Other active plugins on this site can read what you send through the WordPress AI Client and what the AI returns. This plugin cannot keep that content confidential from plugins that have the same WordPress access. Do not submit anything you would not want them to see.', 'aiw-platform' );
	}

	/**
	 * Whether the user accepted the current version.
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public function acknowledged( int $user_id ): bool {
		return $user_id > 0 && self::VERSION === (int) get_user_option( self::OPTION, $user_id );
	}

	/**
	 * Records the caller's own acknowledgement. Pass only the current user's id.
	 * The audit record is written first, so a failed write leaves nothing acknowledged.
	 *
	 * @param int $user_id The acting user.
	 * @return void
	 */
	public function acknowledge( int $user_id ): void {
		$this->audit->record( $user_id, 'ai_disclosure_acknowledged', new ObjectRef( 'user', (string) $user_id ), array(), array( 'version' => self::VERSION ) );
		update_user_option( $user_id, self::OPTION, self::VERSION );
	}
}
