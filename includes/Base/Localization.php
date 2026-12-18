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
	 * The legacy wp-content/languages/wp-auto-republish/ folder is loaded
	 * first, so its strings win; load_plugin_textdomain() then covers
	 * wp-content/languages/plugins/ and the plugin's own languages/ folder.
	 */
	public function load_textdomain() {
		$locale = apply_filters( 'plugin_locale', determine_locale(), 'wp-auto-republish' ); // phpcs:ignore

		load_textdomain( 'wp-auto-republish', WP_LANG_DIR . '/wp-auto-republish/wp-auto-republish-' . $locale . '.mo' );
		load_plugin_textdomain( 'wp-auto-republish', false, dirname( $this->plugin ) . '/languages/' );
	}
}
