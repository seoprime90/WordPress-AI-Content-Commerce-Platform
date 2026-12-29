<?php
/**
 * Registers WordPress personal data exporters, erasers and user-deletion clean-up (AIW-505).
 *
 * @package Aiw
 */

namespace Aiw\Core\Privacy;

use Aiw\Contracts\Logging\Logger;
use Aiw\Contracts\Privacy\PersonalDataHandler;
use Throwable;
use WP_User;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Wires personal data handlers into WordPress privacy callbacks and user deletion hooks.
 */
final class PrivacyCoordinator {

	/**
	 * Default items handled per privacy page.
	 */
	public const DEFAULT_PER_PAGE = 100;

	/**
	 * Safety cap on pages processed for one handler during synchronous user deletion.
	 */
	private const MAX_DELETE_PAGES = 1000;

	/**
	 * Users whose clean-up waits for open records to close.
	 */
	public const PENDING_OPTION = 'aiw_pending_erasures';

	/**
	 * Creates the privacy coordinator.
	 *
	 * @param PersonalDataHandler[] $handlers Ordered list of personal data handlers.
	 * @param Logger                $logger   Diagnostic logger.
	 * @param int                   $per_page Page size for exports and erasures.
	 * @param wpdb|null             $wpdb     Database handle; defaults to global $wpdb.
	 */
	public function __construct(
		private readonly array $handlers,
		private readonly Logger $logger,
		private readonly int $per_page = self::DEFAULT_PER_PAGE,
		private readonly ?wpdb $wpdb = null,
	) {
	}

	/**
	 * Registers each handler on wp_privacy_personal_data_exporters.
	 *
	 * @param array<string, array<string, mixed>> $exporters Existing exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporters( array $exporters ): array {
		foreach ( $this->handlers as $handler ) {
			$exporters[ $handler->id() ] = array(
				'exporter_friendly_name' => $handler->label(),
				'callback'               => fn( string $email_address, int $page = 1 ): array => $this->export( $handler, $email_address, $page ),
			);
		}

		return $exporters;
	}

	/**
	 * Registers each handler on wp_privacy_personal_data_erasers.
	 *
	 * @param array<string, array<string, mixed>> $erasers Existing erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_erasers( array $erasers ): array {
		foreach ( $this->handlers as $handler ) {
			$erasers[ $handler->id() ] = array(
				'eraser_friendly_name' => $handler->label(),
				'callback'             => fn( string $email_address, int $page = 1 ): array => $this->erase( $handler, $email_address, $page ),
			);
		}

		return $erasers;
	}

	/**
	 * Runs one exporter page for the user matching $email_address.
	 * A failed page is reported as done => false so WordPress can retry.
	 *
	 * @param PersonalDataHandler $handler       Handler to execute.
	 * @param string              $email_address Requested email address.
	 * @param int                 $page          1-based page number.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export( PersonalDataHandler $handler, string $email_address, int $page = 1 ): array {
		$user = get_user_by( 'email', $email_address );

		if ( ! $user instanceof WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page = max( 1, $page );

		try {
			$result = $handler->export_page( (int) $user->ID, $page, max( 1, $this->per_page ) );

			return array(
				'data' => $result->items,
				'done' => $result->done,
			);
		} catch ( Throwable $error ) {
			$this->logger->log(
				'error',
				'privacy',
				'Personal data export page failed.',
				array(
					'handler' => $handler->id(),
					'page'    => $page,
					'error'   => get_class( $error ),
				)
			);

			return array(
				'data' => array(),
				'done' => false,
			);
		}
	}

	/**
	 * Runs one eraser page for the user matching $email_address.
	 * A failed page is reported as done => false so WordPress can retry.
	 *
	 * @param PersonalDataHandler $handler       Handler to execute.
	 * @param string              $email_address Requested email address.
	 * @param int                 $page          1-based page number.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public function erase( PersonalDataHandler $handler, string $email_address, int $page = 1 ): array {
		$user = get_user_by( 'email', $email_address );

		if ( ! $user instanceof WP_User ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		$page = max( 1, $page );

		try {
			$result = $handler->erase_page( (int) $user->ID, $page, max( 1, $this->per_page ) );

			$done = $result->done;

			// Nothing more can go until open records close. Answering "not done" would make WordPress ask
			// for pages without end, so the daily job finishes it instead.
			if ( ! $done && ! $result->items_removed ) {
				$this->remember( (int) $user->ID, true );
				$done = true;
			}

			return array(
				'items_removed'  => $result->items_removed,
				'items_retained' => $result->items_retained,
				'messages'       => $result->messages,
				'done'           => $done,
			);
		} catch ( Throwable $error ) {
			$this->logger->log(
				'error',
				'privacy',
				'Personal data erasure page failed.',
				array(
					'handler' => $handler->id(),
					'page'    => $page,
					'error'   => get_class( $error ),
				)
			);

			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array( __( 'Personal data erasure for this page could not be completed and should be retried.', 'aiw-platform' ) ),
				'done'           => false,
			);
		}
	}

	/**
	 * Runs all personal data erasers to completion (or until only open retained items remain)
	 * for one user on the current site.
	 *
	 * @param int $user_id WordPress user id.
	 * @return bool True when every handler finished cleanly; false if any retained open items or failed.
	 */
	public function erase_user( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return true;
		}

		$all_done = true;
		$per_page = max( 1, $this->per_page );

		foreach ( $this->handlers as $handler ) {
			for ( $page = 1; $page <= self::MAX_DELETE_PAGES; $page++ ) {
				try {
					$result = $handler->erase_page( $user_id, $page, $per_page );
				} catch ( Throwable $error ) {
					$this->logger->log(
						'error',
						'privacy',
						'User deletion clean-up failed for a handler.',
						array(
							'handler' => $handler->id(),
							'page'    => $page,
							'error'   => get_class( $error ),
						)
					);
					$all_done = false;
					break;
				}

				if ( $result->done ) {
					break;
				}

				// Stop if nothing was removed on this page (for example, an open reservation is still active).
				if ( ! $result->items_removed ) {
					$this->logger->log(
						'warning',
						'privacy',
						'User deletion clean-up left open records retained until they settle.',
						array(
							'handler' => $handler->id(),
							'page'    => $page,
						)
					);
					$all_done = false;
					break;
				}

				if ( self::MAX_DELETE_PAGES === $page ) {
					$all_done = false;
				}
			}
		}

		$this->remember( $user_id, ! $all_done );

		return $all_done;
	}

	/**
	 * Finishes the clean-up that open records held back. Safe to repeat.
	 *
	 * @return void
	 */
	public function retry_pending(): void {
		foreach ( (array) get_option( self::PENDING_OPTION, array() ) as $user_id ) {
			$this->erase_user( (int) $user_id );
		}
	}

	/**
	 * Adds or removes a user from the pending list.
	 *
	 * @param int  $user_id User id; the user may no longer exist.
	 * @param bool $pending Whether clean-up is unfinished.
	 * @return void
	 */
	private function remember( int $user_id, bool $pending ): void {
		$ids  = array_map( 'intval', (array) get_option( self::PENDING_OPTION, array() ) );
		$next = array_values( array_diff( $ids, array( $user_id ) ) );

		if ( $pending ) {
			$next[] = $user_id;
		}

		if ( $next !== $ids ) {
			update_option( self::PENDING_OPTION, $next, false );
		}
	}

	/**
	 * Cleans up the current site when a user account is deleted on single site.
	 *
	 * @param int $user_id Deleted user id.
	 * @return void
	 */
	public function on_delete_user( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$this->erase_user_on_current_site( $user_id );
	}

	/**
	 * Cleans up a site when a user is removed from a blog on multisite.
	 *
	 * @param int $user_id User id.
	 * @param int $blog_id Blog id.
	 * @return void
	 */
	public function on_remove_user_from_blog( int $user_id, int $blog_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$switched = is_multisite() && $blog_id > 0 && get_current_blog_id() !== $blog_id;

		if ( $switched ) {
			switch_to_blog( $blog_id );
		}

		try {
			$this->erase_user_on_current_site( $user_id );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Cleans up every site with plugin tables when a user is deleted network-wide on multisite.
	 *
	 * @param int $user_id Deleted user id.
	 * @return void
	 */
	public function on_wpmu_delete_user( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		if ( ! is_multisite() || ! function_exists( 'get_sites' ) ) {
			$this->erase_user_on_current_site( $user_id );
			return;
		}

		$offset     = 0;
		$batch_size = 100;

		while ( true ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => $batch_size,
					'offset' => $offset,
				)
			);

			if ( array() === $site_ids ) {
				break;
			}

			foreach ( $site_ids as $site_id ) {
				$blog_id  = (int) $site_id;
				$switched = $blog_id > 0 && get_current_blog_id() !== $blog_id;

				if ( $switched ) {
					switch_to_blog( $blog_id );
				}

				try {
					$this->erase_user_on_current_site( $user_id );
				} finally {
					if ( $switched ) {
						restore_current_blog();
					}
				}
			}

			if ( count( $site_ids ) < $batch_size ) {
				break;
			}

			$offset += $batch_size;
		}
	}

	/**
	 * Suggests privacy policy text covering stored records, AI provider terms and the AI Client warning.
	 *
	 * @param string $disclosure_text Current AI Client warning text.
	 * @return void
	 */
	public function add_privacy_policy_content( string $disclosure_text ): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = sprintf(
			'<p>%s</p><p>%s</p><p>%s</p>',
			esc_html__( 'This site uses AI Content and Commerce Platform to record background jobs, audited actions, diagnostic logs, AI request usage and cost counters, and user warning acknowledgements. Prompts and AI outputs are not stored in diagnostic logs.', 'aiw-platform' ),
			esc_html( $disclosure_text ),
			esc_html__( 'Data already sent to an external AI provider cannot be erased by this plugin; the provider\'s own privacy terms apply. Personal data erasure removes user identifiers and personal values while retaining anonymised audit actions and cost totals.', 'aiw-platform' )
		);

		wp_add_privacy_policy_content( __( 'AI Content and Commerce Platform', 'aiw-platform' ), $content );
	}

	/**
	 * Runs clean-up for the current site if plugin tables exist on it (or deletes per-site user meta).
	 *
	 * @param int $user_id User id.
	 * @return void
	 */
	private function erase_user_on_current_site( int $user_id ): void {
		if ( $this->has_plugin_tables() ) {
			$this->erase_user( $user_id );
			return;
		}

		// No tables on this site (for example, an inactive blog in multisite); still clear preference meta if any.
		foreach ( $this->handlers as $handler ) {
			if ( 'aiw-preferences' !== $handler->id() ) {
				continue;
			}

			try {
				$handler->erase_page( $user_id, 1, max( 1, $this->per_page ) );
			} catch ( Throwable $error ) {
				$this->logger->log(
					'error',
					'privacy',
					'Could not remove user preferences during user deletion.',
					array( 'error' => get_class( $error ) )
				);
			}
		}
	}

	/**
	 * Whether any plugin table exists for the current site prefix.
	 *
	 * @return bool
	 */
	private function has_plugin_tables(): bool {
		$db    = $this->db();
		$quiet = $db->suppress_errors( true );

		try {
			$pattern = $db->esc_like( $db->prefix . 'aiw_' ) . '%';
			$found   = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $pattern ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Checks whether this site has plugin tables.

			return null !== $found;
		} finally {
			$db->suppress_errors( $quiet );
		}
	}

	/**
	 * Active database handle.
	 *
	 * @return wpdb
	 */
	private function db(): wpdb {
		global $wpdb;

		return $this->wpdb ?? $wpdb;
	}
}
