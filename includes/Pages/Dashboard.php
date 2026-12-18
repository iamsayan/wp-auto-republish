<?php
/**
 * Settings page.
 *
 * Republish Rules is the primary plugin menu; this page is the dedicated
 * Settings screen. Field values post the same `wpar_plugin_settings[key]`
 * names as before, so ManagerCallbacks::sanitize_settings() remains the
 * single validation path.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Pages
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Pages;

use RevivePress\Api\Callbacks\ManagerCallbacks;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Settings screen: option registration, submenu and page render.
 */
class Dashboard
{
	use Hooker;

	/**
	 * Option group used by the settings form (register_setting keeps the
	 * sanitize callback wired for options.php posts).
	 */
	const OPTION_GROUP = 'wpar_plugin_settings_fields';

	/**
	 * Hook suffix of the Settings screen (set on admin_menu), '' before that
	 * or when the user cannot see the screen.
	 *
	 * @since 2.1.1
	 *
	 * @var string
	 */
	public static $hook_suffix = '';

	/**
	 * Register the settings option, menu and body-class hooks.
	 *
	 * @return void
	 */
	public function register() {
		$this->action( 'admin_init', 'register_setting' );

		// options.php only accepts this group from users with manage_options
		// unless told otherwise; follow the plugin's capability filter so a
		// user who can open the Settings screen can also save it.
		$this->filter( 'option_page_capability_' . self::OPTION_GROUP, 'settings_capability' );

		// Priority 20: runs after RulesPage registers the top-level menu.
		$this->action( 'admin_menu', 'add_menus', 20 );
	}

	/**
	 * Register the settings option so options.php accepts the form and runs
	 * ManagerCallbacks::sanitize_settings() on it.
	 *
	 * @since 2.1.1
	 *
	 * @return void
	 */
	public function register_setting() {
		register_setting( self::OPTION_GROUP, 'wpar_plugin_settings', array( new ManagerCallbacks(), 'sanitize_settings' ) );
	}

	/**
	 * Capability required to view the Settings screen and to save its group
	 * through options.php.
	 *
	 * @return string
	 */
	public function settings_capability() {
		return $this->do_filter( 'manage_options_capability', 'manage_options' );
	}

	/**
	 * Scope the settings styles to this screen.
	 *
	 * @param string $classes Body classes.
	 *
	 * @return string
	 */
	public function body_class( $classes ) {
		return $classes . ' rvp-settings-page';
	}

	/**
	 * Add the Settings submenu. Republish Rules is the primary plugin menu
	 * (RulesPage owns the top-level page); Settings hangs off it. The body
	 * class is added on the screen's own `load-{$hook}`.
	 *
	 * @return void
	 */
	public function add_menus() {
		self::$hook_suffix = (string) add_submenu_page(
			'revivepress',
			__( 'RevivePress Settings', 'wp-auto-republish' ),
			__( 'Settings', 'wp-auto-republish' ),
			$this->settings_capability(),
			'revivepress-settings',
			array( $this, 'render_settings_page' )
		);

		if ( '' !== self::$hook_suffix ) {
			$this->action( 'load-' . self::$hook_suffix, 'load_screen' );
		}
	}

	/**
	 * The Settings screen is loading.
	 *
	 * @since 2.1.1
	 *
	 * @return void
	 */
	public function load_screen() {
		$this->filter( 'admin_body_class', 'body_class' );
	}

	/**
	 * Render the Settings page from templates/settings.php.
	 *
	 * @return void
	 */
	public function render_settings_page() {
		if ( ! current_user_can( $this->settings_capability() ) ) {
			return;
		}

		// Variables consumed by the template.
		$premium  = revivepress_fs()->can_use_premium_code__premium_only();
		$mgr      = new ManagerCallbacks();
		$has_i18n = isset( $GLOBALS['sitepress'] ) || defined( 'POLYLANG_VERSION' ); // WPML or Polylang.

		require REVIVEPRESS_PATH . 'templates/settings.php';
	}
}
