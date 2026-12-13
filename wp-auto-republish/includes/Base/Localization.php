<?php
/**
 * Localization loader.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Base
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Base;

use RevivePress\Helpers\Hooker;
use RevivePress\Base\BaseController;

defined( 'ABSPATH' ) || exit;

/**
 * Localization class.
 */
class Localization extends BaseController
{
	use Hooker;

	/**
	 * Register hooks.
	 */
	public function register() {
		$this->action( 'after_setup_theme', 'load_textdomain', 1 );
	}

	/**
	 * Load the plugin translations.
	 *
	 * Lookup order: wp-content/languages/plugins/, then the legacy
	 * wp-content/languages/wp-auto-republish/ folder, then the plugin's own
	 * languages/ folder. The first-loaded file wins for any string present
	 * in more than one.
	 */
	public function load_textdomain() {
		$locale = get_user_locale();
		$locale = apply_filters( 'plugin_locale', $locale, 'wp-auto-republish' ); // phpcs:ignore

		unload_textdomain( 'wp-auto-republish' );
		if ( false === load_textdomain( 'wp-auto-republish', WP_LANG_DIR . '/plugins/wp-auto-republish-' . $locale . '.mo' ) ) {
			load_textdomain( 'wp-auto-republish', WP_LANG_DIR . '/wp-auto-republish/wp-auto-republish-' . $locale . '.mo' );
		}

		load_plugin_textdomain( 'wp-auto-republish', false, dirname( $this->plugin ) . '/languages/' ); 
	}
}