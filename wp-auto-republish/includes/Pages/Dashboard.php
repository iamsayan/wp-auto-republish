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

use RevivePress\Api\SettingsApi;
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
	 * Register the settings option, menu and body-class hooks.
	 *
	 * @return void
	 */
	public function register() {
		$settings = new SettingsApi();
		$settings->setSettings( array(
			array(
				'option_group' => self::OPTION_GROUP,
				'option_name'  => 'wpar_plugin_settings',
				'callback'     => array( new ManagerCallbacks(), 'sanitize_settings' ),
			),
		) );
		$settings->register();

		// options.php only accepts this group from users with manage_options
		// unless told otherwise; follow the plugin's capability filter so a
		// user who can open the Settings screen can also save it.
		$this->filter( 'option_page_capability_' . self::OPTION_GROUP, 'settings_capability' );

		// Priority 20: runs after RulesPage registers the top-level menu.
		$this->action( 'admin_menu', 'add_menus', 20 );
		$this->filter( 'admin_body_class', 'body_class' );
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
		if ( isset( $_GET['page'] ) && 'revivepress-settings' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$classes .= ' rvp-settings-page';
		}

		return $classes;
	}

	/**
	 * Add the Settings submenu. Republish Rules is the primary plugin menu
	 * (RulesPage owns the top-level page); Settings hangs off it.
	 *
	 * @return void
	 */
	public function add_menus() {
		add_submenu_page(
			'revivepress',
			__( 'RevivePress Settings', 'wp-auto-republish' ),
			__( 'Settings', 'wp-auto-republish' ),
			$this->settings_capability(),
			'revivepress-settings',
			array( $this, 'render_settings_page' )
		);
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
