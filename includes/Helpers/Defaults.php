<?php
/**
 * Default values of settings that the code reads before they are ever saved.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     WPHouse
 */

namespace RevivePress\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * One source for defaults that both the Settings screen shows and the code
 * that uses the setting falls back to.
 *
 * Before this, some defaults lived only in the form: a site that had never
 * saved Settings sent notification e-mails with an empty subject and body
 * (to no one), printed the date banner without its prefix and shared posts
 * with an empty template. `SettingsData::get_data()` now falls back to these
 * values when the caller passes no default of its own.
 */
class Defaults {

	/**
	 * Default share template per network (settings key `{network}_template`).
	 */
	const SHARE_TEMPLATES = array(
		'facebook'  => '%post_title% %post_content% %post_url% %hashtags%',
		'twitter'   => '%post_title% %post_url% %hashtags%',
		'pinterest' => '%post_title% %post_content% %post_url% %hashtags%',
		'tumblr'    => '%post_content%',
		'linkedin'  => '%post_title% %post_url% %hashtags%',
		'threads'   => '%post_title% %post_url% %hashtags%',
		'instagram' => '%post_title% %post_excerpt% Read more: %post_url% %hashtags%',
		'mastodon'  => '%post_title% %post_url% %hashtags%',
		'bluesky'   => '%post_title% %post_url% %hashtags%',
		'telegram'  => "%post_title%\n\n%post_url%\n%hashtags%",
		'discord'   => '%post_title% %post_url%',
	);

	/**
	 * Every setting default, keyed like `wpar_plugin_settings`.
	 *
	 * @return array
	 */
	public static function settings() {
		$defaults = array(
			'wpar_republish_position_text' => 'Originally posted on ',
			'email_recipients'             => array( (string) \get_bloginfo( 'admin_email' ) ),
			'email_subject'                => '[%site_name%] %post_title% was republished.',
			'email_message'                => 'Hello,<br><br>The %post_type% "<strong>%post_title%</strong>" was republished on your site.<br><br><p><strong>View Post:</strong> <a href="%post_link%">%post_link%</a></p><p><strong>Original Publish Date:</strong> %post_time%</p><p><strong>Republished At:</strong> %republish_time%</p>',
		);

		foreach ( self::SHARE_TEMPLATES as $network => $template ) {
			$defaults[ $network . '_template' ] = $template;
		}

		return $defaults;
	}

	/**
	 * Default of one setting.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Returned when the setting has no default here.
	 *
	 * @return mixed
	 */
	public static function get( $key, $fallback = false ) {
		$defaults = self::settings();

		return array_key_exists( $key, $defaults ) ? $defaults[ $key ] : $fallback;
	}

	/**
	 * Default share template of a network.
	 *
	 * @param string $network Network key (facebook, twitter, …).
	 *
	 * @return string
	 */
	public static function share_template( $network ) {
		return isset( self::SHARE_TEMPLATES[ $network ] ) ? self::SHARE_TEMPLATES[ $network ] : '%post_title% %post_url%';
	}
}
