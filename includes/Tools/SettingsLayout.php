<?php
/**
 * One-time rewrite of settings whose meaning changed in 2.1.1.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Tools
 * @author     WPHouse
 */

namespace RevivePress\Tools;

use RevivePress\Helpers\ShareImage;

defined( 'ABSPATH' ) || exit;

/**
 * Two settings changed meaning in 2.1.1; this stores each site's old
 * effective values explicitly, so nothing changes for it:
 *
 * - Role lists of the RevivePress box (`wpar_single_roles`) and the quick
 *   actions (`instant_roles`): an empty list used to mean "administrators
 *   only" and now means "everyone who can edit the post", like the AI box.
 *   An empty or missing list is stored as `['administrator']`.
 * - Each social network's image: the "Share image" choice plus the
 *   network's yes/no image switch become one `{network}_image` value
 *   (Helpers\ShareImage).
 *
 * Runs once on admin_init (any admin request, so it does not wait for an
 * administrator) and records the marker option `rvp_settings_layout`.
 * Readers do not depend on it having run: ShareImage derives the old value
 * itself, and role readers keep "administrators only" for an empty list
 * until the marker is set.
 */
class SettingsLayout {

	/**
	 * Marker option: the layout version this site's settings are stored in.
	 */
	const MARKER = 'rvp_settings_layout';

	/**
	 * Current layout version.
	 */
	const VERSION = 1;

	/**
	 * Role settings whose empty value changed meaning.
	 */
	const ROLE_KEYS = array( 'wpar_single_roles', 'instant_roles' );

	/**
	 * Networks with an Image setting.
	 */
	const NETWORKS = array( 'facebook', 'twitter', 'pinterest', 'tumblr', 'linkedin', 'threads', 'instagram', 'mastodon', 'bluesky', 'telegram', 'discord', 'google_business' );

	/**
	 * Whether this site's settings use the 2.1.1 meanings.
	 *
	 * @return bool
	 */
	public static function migrated() {
		return (int) \get_option( self::MARKER, 0 ) >= self::VERSION;
	}

	/**
	 * Rewrite the settings once. Idempotent: a second run (or a run on a
	 * site that never saved settings) changes nothing.
	 *
	 * @return void
	 */
	public static function maybe_migrate() {
		if ( self::migrated() ) {
			return;
		}

		$settings = \get_option( 'wpar_plugin_settings', false );

		if ( \is_array( $settings ) ) {
			$new = self::migrate( $settings );

			if ( $new !== $settings ) {
				self::write( $new );
			}
		}

		\update_option( self::MARKER, self::VERSION, false );
	}

	/**
	 * The settings array rewritten for 2.1.1 (pure; no I/O).
	 *
	 * @param array $settings Stored settings.
	 *
	 * @return array
	 */
	public static function migrate( array $settings ) {
		foreach ( self::ROLE_KEYS as $key ) {
			$roles = isset( $settings[ $key ] ) ? \array_values( \array_filter( \array_map( 'strval', \array_filter( (array) $settings[ $key ], 'is_scalar' ) ) ) ) : array();

			// 2.1.0: an empty (or missing) list fell back to Administrator.
			$settings[ $key ] = $roles ? $roles : array( 'administrator' );
		}

		foreach ( self::NETWORKS as $network ) {
			$settings[ $network . '_image' ] = ShareImage::mode( $network, $settings );
		}

		return $settings;
	}

	/**
	 * Save the settings option as given, without the Settings screen's
	 * sanitizer: that callback expects a submitted form and would drop keys
	 * the form does not post. For programmatic writes of known values only.
	 *
	 * @param array $settings Complete settings array.
	 *
	 * @return bool
	 */
	public static function write( array $settings ) {
		global $wp_filter;

		$hook  = 'sanitize_option_wpar_plugin_settings';
		$saved = isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ] : null;
		unset( $wp_filter[ $hook ] );

		try {
			$done = \update_option( 'wpar_plugin_settings', $settings );
		} finally {
			if ( null !== $saved ) {
				$wp_filter[ $hook ] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring the hook removed above.
			}
		}

		return $done;
	}
}
