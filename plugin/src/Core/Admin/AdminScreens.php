<?php
/**
 * The admin menu.
 *
 * @package Aiw
 */

namespace Aiw\Core\Admin;

use Aiw\Contracts\Admin\Screen;
use Aiw\Contracts\Permissions\Permissions;
use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * One menu holding the screens the user may see, and each screen's script on that screen only.
 */
final class AdminScreens {

	private const PREFIX = 'aiw-';

	/**
	 * Screens in the menu, by the hook WordPress gave each.
	 *
	 * @var array<string, Screen>
	 */
	private array $hooks = array();

	/**
	 * Creates the menu.
	 *
	 * @param Permissions $permissions Capability checks.
	 * @param Closure     $screens     Returns Screen[]; called when the menu is built.
	 */
	public function __construct( private readonly Permissions $permissions, private readonly Closure $screens ) {
	}

	/**
	 * Adds the menu. Call on admin_menu. A user who may see no screen gets none.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		$parent = null;
		$seen   = array();

		foreach ( ( $this->screens )() as $screen ) {
			if ( isset( $seen[ $screen->slug ] ) || ! $this->permissions->allows( get_current_user_id(), $screen->capability ) ) {
				continue;
			}

			$seen[ $screen->slug ] = true;
			$page                  = self::PREFIX . $screen->slug;
			$render                = static function () use ( $screen ): void {
				printf(
					'<div class="wrap"><h1>%s</h1><div id="aiw-screen-%s"></div></div>',
					esc_html( $screen->title ),
					esc_attr( $screen->slug )
				);
			};

			if ( null === $parent ) {
				$parent = $page;
				add_menu_page( $screen->title, __( 'AI Platform', 'aiw-platform' ), $screen->capability, $page, '', 'dashicons-superhero-alt' );
			}

			$this->hooks[ (string) add_submenu_page( $parent, $screen->title, $screen->title, $screen->capability, $page, $render ) ] = $screen;
		}
	}

	/**
	 * Loads the script of the screen being shown. Call on admin_enqueue_scripts.
	 *
	 * @param string $hook The screen's hook.
	 * @return void
	 */
	public function enqueue( string $hook ): void {
		$screen = $this->hooks[ $hook ] ?? null;

		if ( null === $screen ) {
			return;
		}

		$handle = self::PREFIX . $screen->slug;

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_script( $handle, $screen->script, array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ), AIW_VERSION, true );
		wp_set_script_translations( $handle, 'aiw-platform', AIW_PLUGIN_DIR . 'languages' );
	}
}
