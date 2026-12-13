<?php 
/**
 * Settings API Class.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Api
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Api;

use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal wrapper that registers option groups with the Settings API.
 */
class SettingsApi
{
	use Hooker;

	/**
	 * Settings to register: each item has option_group, option_name and an
	 * optional sanitize callback.
	 *
	 * @var array[]
	 */
	public $settings = array();

	/**
	 * Hook registration onto admin_init when there is something to register.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! empty( $this->settings ) ) {
			$this->action( 'admin_init', 'registerCustomFields' );
		}
	}

	/**
	 * Set the settings to register.
	 *
	 * @param array[] $settings Settings definitions.
	 *
	 * @return $this
	 */
	public function setSettings( array $settings ) {
		$this->settings = $settings;

		return $this;
	}

	/**
	 * Register the settings with the WordPress Settings API.
	 *
	 * @return void
	 */
	public function registerCustomFields() {
		foreach ( $this->settings as $setting ) {
			register_setting( $setting['option_group'], $setting['option_name'], ( isset( $setting['callback'] ) ? $setting['callback'] : '' ) );
		}
	}
}