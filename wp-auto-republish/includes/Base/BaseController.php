<?php
/**
 * Base controller class.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Base
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Base;

/**
 * Base Controller class: exposes the plugin path, URL, basename and version
 * constants as properties to the services that extend it.
 */
class BaseController
{
	/**
	 * Plugin path.
	 *
	 * @var string
	 */
	public $plugin_path;

	/**
	 * Plugin URL.
	 *
	 * @var string
	 */
	public $plugin_url;

	/**
	 * Plugin basename.
	 *
	 * @var string
	 */
	public $plugin;

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	public $version;

	/**
	 * The constructor.
	 */
	public function __construct() {
		$this->plugin_path = REVIVEPRESS_PATH;
		$this->plugin_url  = REVIVEPRESS_URL;
		$this->plugin      = REVIVEPRESS_BASENAME;
		$this->version     = REVIVEPRESS_VERSION;
	}
}