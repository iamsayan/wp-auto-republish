<?php
/**
 * Post meta and plugin option accessors.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrappers around post meta and the `wpar_plugin_settings` option.
 */
trait SettingsData
{
	/**
	 * Read a single post meta value.
	 *
	 * @param int    $post_id           Post ID.
	 * @param string $key               Meta key.
	 * @param mixed  $default           Returned when the stored value is empty.
	 * @param bool   $maybe_unserialize Unserialize a serialized string value.
	 *
	 * @return mixed
	 */
	protected function get_meta( $post_id, $key, $default = false, $maybe_unserialize = false ) {
		$meta = \get_post_meta( $post_id, $key, true );
		if ( $maybe_unserialize ) {
			$meta = maybe_unserialize( $meta );
		}
		return ( ! empty( $meta ) ) ? $meta : $default;
	}

	/**
	 * Add a post meta value.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Meta value.
	 *
	 * @return int|false Meta ID, or false on failure.
	 */
	protected function add_meta( $post_id, $key, $value ) {
		return \add_post_meta( $post_id, $key, $value );
	}

	/**
	 * Update a post meta value.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Meta value.
	 *
	 * @return int|bool Meta ID when added, true on update, false on failure/no change.
	 */
	protected function update_meta( $post_id, $key, $value ) {
		return \update_post_meta( $post_id, $key, $value );
	}

	/**
	 * Delete post meta.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Only delete entries with this value ('' = all).
	 *
	 * @return bool
	 */
	protected function delete_meta( $post_id, $key, $value = '' ) {
		return \delete_post_meta( $post_id, $key, $value );
	}

	/**
	 * Read one plugin setting.
	 *
	 * Empty stored values ('', '0', array()) fall back to $default, so a
	 * stored '0' cannot be told apart from "unset" here. Without a $default
	 * the setting's shared default (`Defaults::settings()`) is used, so a
	 * setting means the same thing before and after Settings is first saved.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Returned when the setting is missing or empty.
	 *
	 * @return mixed
	 */
	public function get_data( $key, $default = false ) {
		$settings = get_option( 'wpar_plugin_settings' );
		if ( func_num_args() < 2 ) {
			$default = Defaults::get( $key, false );
		}

		return ( isset( $settings[ $key ] ) && ! empty( $settings[ $key ] ) ) ? $settings[ $key ] : $default;
	}

	/**
	 * A text setting as saved, where an emptied field stays empty; the
	 * default applies only until the setting is first saved.
	 *
	 * @since 2.1.2
	 *
	 * @param string $key Setting key.
	 *
	 * @return string
	 */
	public function get_text( $key ) {
		$settings = get_option( 'wpar_plugin_settings' );

		if ( is_array( $settings ) && isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ) {
			return (string) $settings[ $key ];
		}

		return (string) Defaults::get( $key, '' );
	}
}
