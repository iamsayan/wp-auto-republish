<?php
/**
 * The one "Image" setting of each social network.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     WPHouse
 */

namespace RevivePress\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Up to 2.1.0 a network had two image settings: "Share image" (featured
 * image, generated card, or featured image with a card when missing) and,
 * on X, Mastodon, Bluesky and Telegram, a yes/no switch that decided whether
 * an image was sent at all. Both had to allow an image.
 *
 * Since 2.1.1 one setting, `{network}_image`, holds the whole choice:
 * `none`, `featured`, `featured_or_card` or `card`. Until it is saved, the
 * value is derived from the two old settings, so a site shares exactly what
 * it shared before (Tools\SettingsLayout stores the derived value once).
 *
 * Free code: the Settings template, the sanitizer and the migration use it
 * on both builds; only the premium share code acts on it.
 */
class ShareImage {

	/**
	 * Every value the setting can hold.
	 */
	const VALUES = array( 'none', 'featured', 'featured_or_card', 'card' );

	/**
	 * Networks whose old yes/no image switch turned the image off: setting
	 * key, its default, and the test the provider used ('is' = on when the
	 * value equals 'yes', 'not' = on unless the value is 'no').
	 */
	const SWITCHES = array(
		'twitter'  => array( 'twitter_thumbnail', 'yes', 'is' ),
		'mastodon' => array( 'mastodon_thumbnail', 'no', 'is' ),
		'bluesky'  => array( 'bluesky_thumbnail', 'yes', 'not' ),
		'telegram' => array( 'telegram_thumbnail', 'yes', 'not' ),
	);

	/**
	 * Choices of a network's Image setting (value => label). "No image" is
	 * offered where sharing without one is a real format (the networks that
	 * had a yes/no switch); Pinterest and Instagram always need an image, and
	 * on Facebook, LinkedIn, Threads, Tumblr and Discord the post format
	 * already decides whether an image is used.
	 *
	 * @param string $network Network key.
	 *
	 * @return array
	 */
	public static function options( $network ) {
		$none = array(
			'twitter'  => __( 'No image: text and link only', 'wp-auto-republish' ),
			'mastodon' => __( 'No image: your instance shows its link preview card', 'wp-auto-republish' ),
			'bluesky'  => __( 'No image: link card without a picture', 'wp-auto-republish' ),
			'telegram' => __( 'No image: text message with a link preview', 'wp-auto-republish' ),
		);

		$options = array();

		if ( isset( $none[ $network ] ) ) {
			$options['none'] = $none[ $network ];
		}

		return $options + array(
			'featured'         => __( 'Featured image', 'wp-auto-republish' ),
			'featured_or_card' => __( 'Featured image, or a generated card if there is none', 'wp-auto-republish' ),
			'card'             => __( 'Always a generated card', 'wp-auto-republish' ),
		);
	}

	/**
	 * The network's Image setting in effect: the saved value, or the value
	 * derived from the 2.1.0 settings while it has not been saved.
	 *
	 * @param string     $network  Network key.
	 * @param array|null $settings Settings array (null reads the option).
	 *
	 * @return string none|featured|featured_or_card|card
	 */
	public static function mode( $network, $settings = null ) {
		$settings = self::settings( $settings );
		$value    = isset( $settings[ $network . '_image' ] ) && \is_scalar( $settings[ $network . '_image' ] ) ? (string) $settings[ $network . '_image' ] : '';

		if ( '' !== $value && isset( self::options( $network )[ $value ] ) ) {
			return $value;
		}

		return self::legacy_mode( $network, $settings );
	}

	/**
	 * What the 2.1.0 settings shared: "none" when the network's yes/no switch
	 * was off, else the "Share image" choice (featured by default).
	 *
	 * Reads values the way the 2.1.0 code did: an empty or missing value
	 * means the default.
	 *
	 * @param string     $network  Network key.
	 * @param array|null $settings Settings array (null reads the option).
	 *
	 * @return string
	 */
	public static function legacy_mode( $network, $settings = null ) {
		$settings = self::settings( $settings );

		if ( isset( self::SWITCHES[ $network ] ) ) {
			list( $key, $default, $test ) = self::SWITCHES[ $network ];

			$value = ! empty( $settings[ $key ] ) && \is_scalar( $settings[ $key ] ) ? (string) $settings[ $key ] : $default;
			$on    = 'is' === $test ? 'yes' === $value : 'no' !== $value;

			if ( ! $on ) {
				return 'none';
			}
		}

		$share = isset( $settings[ $network . '_share_image' ] ) && \is_scalar( $settings[ $network . '_share_image' ] ) ? (string) $settings[ $network . '_share_image' ] : '';

		return \in_array( $share, array( 'featured', 'card', 'featured_or_card' ), true ) ? $share : 'featured';
	}

	/**
	 * The settings array.
	 *
	 * @param array|null $settings Given settings, or null for the option.
	 *
	 * @return array
	 */
	private static function settings( $settings ) {
		if ( null === $settings ) {
			$settings = \get_option( 'wpar_plugin_settings', array() );
		}

		return \is_array( $settings ) ? $settings : array();
	}
}
