<?php
/**
 * Settings callbacks.
 *
 * The Settings screen renders its own controls; this class remains the
 * single sanitization path for the `wpar_plugin_settings` option.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Api\Callbacks
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Api\Callbacks;

use RevivePress\Helpers\HelperFunctions;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\Defaults;

defined( 'ABSPATH' ) || exit;

/**
 * Settings sanitizer and the data helpers the Settings template uses.
 */
class ManagerCallbacks
{
	use HelperFunctions;
	use Hooker;

	/**
	 * Sanitize plugin settings.
	 *
	 * Every accepted key is typed by one of the lists below; anything else
	 * is dropped. Keys without a Settings field are carried over from the
	 * stored option, and the premium-only logging keys are gated.
	 *
	 * @param mixed  $input  Settings array being saved.
	 * @param string $option Option name.
	 *
	 * @return array Sanitized settings.
	 */
	public function sanitize_settings( $input, $option = '' ) {
		if ( ! is_array( $input ) ) {
			return array();
		}

		$checkboxes = array(
			'filter_thumbnail', 'ignore_sticky_posts', 'enable_single_metabox',
			'wpar_enable_instant_republishing', 'unique_posting', 'facebook_enable', 'facebook_og_tag',
			'twitter_enable', 'pinterest_enable', 'tumblr_enable', 'linkedin_enable',
			'enable_email_notify', 'enable_post_author_email', 'enable_republish_translated',
			'wpar_enable_silent_republishing', 'disable_guid_reneration', 'wpar_remove_plugin_data',
			'enable_logging',
		);

		$numbers = array(
			'republish_interval_days' => 1,
			'number_of_posts'         => -1,
			// 0 = no daily limit: the legacy field was "leave blank for no
			// limit", and forcing a minimum of 1 turned that into a 1/day cap
			// whenever the option was re-saved programmatically (upgrade seeding).
			'number_of_posts_day'     => 0,
		);

		$selects = array(
			'wpar_random_republish_interval', 'wpar_republish_post_position',
			'wpar_republish_action', 'republish_time_specific', 'wpar_republish_position', 'wpar_republish_post_age',
			'wpar_republish_method', 'wpar_republish_orderby', 'wpar_exclude_by_type', 'authors_filter',
			'facebook_post_as', 'facebook_content_source', 'twitter_thumbnail',
			'twitter_content_source', 'pinterest_content_source',
			'tumblr_posting_type', 'tumblr_content_source', 'log_history_duration',
			'linkedin_post_as', 'linkedin_content_source',
			'post_sorting_order', 'link_shortner',
		);

		$times = array(
			'wpar_start_time' => '05:00:00',
			'wpar_end_time'   => '23:59:59',
		);

		$ages = array( 'republish_post_custom_age' );

		$dates = array( 'republish_post_age_start' );

		$texts = array(
			'wpar_republish_position_text', 'email_subject', 'date_time_format_display',
		);

		$textareas = array(
			'url_patameters', 'facebook_template', 'twitter_template', 'pinterest_template',
			'tumblr_template', 'facebook_url_patameters', 'twitter_url_patameters',
			'pinterest_url_patameters', 'tumblr_url_patameters',
			'linkedin_template', 'linkedin_url_patameters',
		);

		$html = array( 'email_message' );

		$id_lists = array( 'force_include', 'wpar_override_category_tag', 'allowed_authors' );

		$key_lists = array(
			'wpar_days', 'wpar_post_types_display', 'wpar_post_types', 'post_statuses', 'post_types_list_single',
			'wpar_single_roles', 'allowed_actions', 'show_links_in', 'post_types_list_instant', 'instant_roles',
			'facebook_post_types_display', 'twitter_post_types_display',
			'pinterest_post_types_display', 'tumblr_post_types_display', 'linkedin_post_types_display',
			'email_post_types',
		);

		$text_lists = array(
			'wpar_post_taxonomy', 'facebook_social_taxonomy', 'twitter_social_taxonomy',
			'pinterest_social_taxonomy', 'tumblr_social_taxonomy', 'linkedin_social_taxonomy',
		);

		$email_lists = array( 'email_recipients' );

		// Threads and Instagram (Meta) network settings.
		foreach ( array( 'threads', 'instagram' ) as $meta_network ) {
			$checkboxes[] = $meta_network . '_enable';
			$selects[]    = $meta_network . '_content_source';
			$textareas[]  = $meta_network . '_template';
			$textareas[]  = $meta_network . '_url_patameters';
			$key_lists[]  = $meta_network . '_post_types_display';
			$text_lists[] = $meta_network . '_social_taxonomy';
		}
		$selects[] = 'threads_post_as';

		// Token-connected networks (Mastodon, Bluesky, Telegram, Discord).
		foreach ( array( 'mastodon', 'bluesky', 'telegram', 'discord' ) as $token_network ) {
			$checkboxes[] = $token_network . '_enable';
			$selects[]    = $token_network . '_content_source';
			$textareas[]  = $token_network . '_template';
			$textareas[]  = $token_network . '_url_patameters';
			$key_lists[]  = $token_network . '_post_types_display';
			$text_lists[] = $token_network . '_social_taxonomy';
		}
		\array_push( $selects, 'mastodon_visibility', 'mastodon_thumbnail', 'bluesky_thumbnail', 'telegram_thumbnail', 'discord_embed' );

		// Google Business Profile (2.1.1).
		\array_push( $checkboxes, 'google_business_enable' );
		\array_push( $selects, 'google_business_content_source' );
		\array_push( $textareas, 'google_business_template', 'google_business_url_patameters' );
		\array_push( $key_lists, 'google_business_post_types_display' );
		\array_push( $text_lists, 'google_business_social_taxonomy' );

		// Premium social extras (2.2): AI captions, image cards, click
		// tracking and the evergreen re-share queue. Values are checked
		// against their allowed set, not just key-sanitized.
		$networks = array( 'facebook', 'twitter', 'pinterest', 'tumblr', 'linkedin', 'threads', 'instagram', 'mastodon', 'bluesky', 'telegram', 'discord', 'google_business' );
		$choices  = array(
			'social_queue_order' => array( 'oldest_shared', 'random', 'top_views' ),
		);
		$ranges   = array(
			'social_queue_interval'  => array( 1, 720, (int) Defaults::get( 'social_queue_interval' ) ),
			'social_queue_posts'     => array( 1, 20, (int) Defaults::get( 'social_queue_posts' ) ),
			'social_queue_min_age'   => array( 0, 3650, (int) Defaults::get( 'social_queue_min_age' ) ),
			'social_queue_no_repeat' => array( 1, 3650, (int) Defaults::get( 'social_queue_no_repeat' ) ),
		);

		foreach ( $networks as $network ) {
			$choices[ $network . '_caption_mode' ] = array( 'template', 'ai', 'ai_fallback' );
			$choices[ $network . '_caption_tone' ] = array( 'neutral', 'friendly', 'professional', 'witty' );
			$choices[ $network . '_share_image' ]  = array( 'featured', 'card', 'featured_or_card' );
			// The one Image setting (2.1.1). Values a network does not offer
			// are ignored when read (Helpers\ShareImage::mode()).
			$choices[ $network . '_image' ]        = \RevivePress\Helpers\ShareImage::VALUES;
			$ranges[ $network . '_caption_hashtags' ] = array( 0, 10, 2 );
		}

		\array_push( $checkboxes, 'social_card_icon', 'social_queue_enable', 'social_queue_wc_in_stock', 'social_queue_wc_skip_hidden' );
		\array_push( $key_lists, 'social_queue_networks', 'social_queue_post_types' );
		\array_push( $id_lists, 'social_queue_cat_include', 'social_queue_cat_exclude' );

		// Newsletter digest (2.1.1). API keys are not settings: they are
		// saved apart by Core\Premium\Digest\Digest::on_save().
		$choices['digest_provider']  = array( 'email', 'mailchimp', 'kit', 'brevo' );
		$choices['digest_mode']      = array( 'draft', 'send' );
		$choices['digest_frequency'] = array( 'weekly', 'monthly' );
		$ranges['digest_weekday']    = array( 0, 6, 1 );
		$ranges['digest_monthday']   = array( 1, 28, 1 );
		$ranges['digest_count']      = array( 1, 20, 6 );
		$times['digest_time']        = '09:00';
		\array_push( $checkboxes, 'digest_enable' );
		\array_push( $texts, 'digest_subject', 'digest_from_name', 'digest_from_email', 'digest_mailchimp_list', 'digest_brevo_list' );
		\array_push( $textareas, 'digest_intro' );
		\array_push( $key_lists, 'digest_post_types' );
		\array_push( $email_lists, 'digest_recipients' );

		$extras = array(
			'flag'   => array( 'social_track_clicks', 'digest_thumbnails' ),
			'choice' => \array_keys( $choices ),
			'range'  => \array_keys( $ranges ),
			'color'  => array( 'social_card_background', 'social_card_text' ),
			'font'   => array( 'social_card_font' ),
			'hour'   => array( 'social_queue_start_hour', 'social_queue_end_hour' ),
		);

		// Field type per key. Lists are checked in the order above, so a key
		// listed twice keeps its first type.
		$types = array();
		$lists = array(
			'checkbox'   => $checkboxes,
			'number'     => array_keys( $numbers ),
			'select'     => $selects,
			'time'       => array_keys( $times ),
			'age'        => $ages,
			'date'       => $dates,
			'text'       => $texts,
			'textarea'   => $textareas,
			'html'       => $html,
			'id_list'    => $id_lists,
			'key_list'   => $key_lists,
			'text_list'  => $text_lists,
			'email_list' => $email_lists,
		) + $extras;
		foreach ( $lists as $type => $keys ) {
			$types += array_fill_keys( $keys, $type );
		}

		// Per-item sanitizers of the list types.
		$list_callbacks = array(
			'id_list'    => 'absint',
			'key_list'   => 'sanitize_key',
			'text_list'  => 'sanitize_text_field',
			'email_list' => 'sanitize_email',
		);

		$sanitized = array();

		foreach ( $input as $key => $value ) {
			// Unknown settings are not accepted.
			if ( ! isset( $types[ $key ] ) ) {
				continue;
			}

			$type = $types[ $key ];

			// Non-scalar values are only valid for list types; skip them
			// everywhere else to avoid a PHP 8 TypeError on malformed input.
			if ( ! is_scalar( $value ) && ! isset( $list_callbacks[ $type ] ) ) {
				continue;
			}

			switch ( $type ) {
				case 'checkbox':
					if ( ! empty( $value ) ) {
						$sanitized[ $key ] = '1';
					}
					break;

				case 'number':
					$value             = (int) $value;
					$sanitized[ $key ] = ( $value < $numbers[ $key ] ) ? $numbers[ $key ] : $value;
					break;

				case 'select':
					$sanitized[ $key ] = sanitize_key( $value );
					break;

				case 'time':
					$sanitized[ $key ] = preg_match( '/^\d{1,2}:\d{2}(:\d{2})?$/', (string) $value ) ? sanitize_text_field( $value ) : $times[ $key ];
					break;

				case 'age':
					$sanitized[ $key ] = sanitize_text_field( preg_replace( '/[^0-9a-z ]/i', '', (string) $value ) );
					break;

				case 'date':
					$sanitized[ $key ] = $this->validate_date( (string) $value, 'd/m/Y' ) ? sanitize_text_field( $value ) : '';
					break;

				case 'text':
					// sanitize_text_field() deletes every "%XX" hex pair, which
					// turned the digest subject's %date% tag into "te%": shield
					// the percent signs as the textarea case does.
					$shield            = "\u{E000}";
					$sanitized[ $key ] = str_replace( $shield, '%', sanitize_text_field( str_replace( array( $shield, '%' ), array( '', $shield ), (string) $value ) ) );
					// The banner prefix is printed straight before the date
					// (RepublishInfo), so the trailing space of the default
					// "Originally posted on " is part of the value; trimming
					// it glued the two together ("Originally posted onMay 2").
					if ( 'wpar_republish_position_text' === $key && '' !== $sanitized[ $key ] && preg_match( '/\s$/', (string) $value ) ) {
						$sanitized[ $key ] .= ' ';
					}
					break;

				case 'textarea':
					// Share templates and URL parameters. sanitize_textarea_field()
					// deletes every "%XX" hex pair, which destroyed the
					// documented %cf_FIELD% tag ("%cf" is one) and encoded
					// parameter values (summer%20sale → summersale): shield
					// the percent signs from that one step.
					$shield            = "\u{E000}";
					$sanitized[ $key ] = str_replace( $shield, '%', sanitize_textarea_field( str_replace( array( $shield, '%' ), array( '', $shield ), (string) $value ) ) );
					break;

				case 'html':
					$sanitized[ $key ] = wp_kses_post( $value );
					break;

				case 'flag':
					// Default-on switch: a hidden '0' field precedes the
					// checkbox, so an unticked box is stored as off.
					$sanitized[ $key ] = ! empty( $value ) ? '1' : '0';
					break;

				case 'choice':
					$value = sanitize_key( $value );
					if ( in_array( $value, $choices[ $key ], true ) ) {
						$sanitized[ $key ] = $value;
					}
					break;

				case 'range':
					list( $min, $max, $fallback ) = $ranges[ $key ];
					$sanitized[ $key ]          = is_numeric( $value ) ? (string) max( $min, min( $max, (int) $value ) ) : (string) $fallback;
					break;

				case 'color':
					$color = sanitize_hex_color( (string) $value );
					if ( $color ) {
						$sanitized[ $key ] = $color;
					}
					break;

				case 'font':
					// Only a font the card generator found on this server (or
					// the built-in bitmap font): never an arbitrary path.
					$fonts = class_exists( \RevivePress\Core\Premium\Social\Cards::class ) ? \RevivePress\Core\Premium\Social\Cards::fonts() : array();
					if ( 'builtin' === $value || isset( $fonts[ (string) $value ] ) ) {
						$sanitized[ $key ] = (string) $value;
					}
					break;

				case 'hour':
					$sanitized[ $key ] = ( '' !== (string) $value && is_numeric( $value ) ) ? (string) max( 0, min( 23, (int) $value ) ) : '';
					break;

				default:
					// Older versions stored ID lists as a comma string ("12,45");
					// a plain (array) cast kept only the first ID.
					if ( 'id_list' === $type && is_string( $value ) ) {
						$value = wp_parse_id_list( $value );
					}
					$sanitized[ $key ] = array_values( array_unique( array_filter( array_map( $list_callbacks[ $type ], array_filter( (array) $value, 'is_scalar' ) ) ) ) );
			}
		}

		if ( isset( $sanitized['social_queue_networks'] ) ) {
			$sanitized['social_queue_networks'] = array_values( array_intersect( $sanitized['social_queue_networks'], $networks ) );
		}

		// These keys have no form field on the Settings screen but must survive
		// every save. Two reasons, both load-bearing:
		//   1. Migration input — Engine\GlobalToRule::build_config() maps the
		//      legacy Global Republish settings into the seeded rule. Dropping
		//      them before a site unifies would lose the user's configuration.
		//   2. Master switches still read live by the engine, the selector and
		//      the premium strategies; dropping them re-enables defaults.
		$preserved = array(
			'republish_interval_days', 'number_of_posts_day', 'wpar_random_republish_interval',
			'republish_time_specific', 'wpar_start_time', 'wpar_end_time', 'wpar_days',
			'number_of_posts', 'wpar_republish_action', 'wpar_republish_post_age',
			'republish_post_custom_age', 'republish_post_age_start',
			'filter_thumbnail', 'ignore_sticky_posts', 'wpar_republish_method', 'wpar_republish_orderby',
			'wpar_exclude_by_type', 'wpar_post_taxonomy', 'authors_filter', 'allowed_authors',
			'force_include', 'wpar_override_category_tag',
			'post_statuses', 'wpar_post_types',
			'wpar_enable_silent_republishing', 'disable_guid_reneration',
			// Read by Engine\Runner/StrategyUpdate and mapped by GlobalToRule;
			// no Settings field renders them, so they must survive every save.
			'wpar_republish_post_position',
			// Open Graph tags: set on Search & SEO since 2.1.1 (Seo\Page),
			// still stored here and read by the Facebook provider.
			'facebook_og_tag',
		);
		$stored    = \get_option( 'wpar_plugin_settings', array() );
		$stored    = is_array( $stored ) ? $stored : array();
		// The translation sync toggle only renders while WPML/Polylang is
		// active (same test as Pages\Dashboard); a save while it is off must
		// not switch it off. When it renders, an unticked box means "off".
		if ( ! isset( $GLOBALS['sitepress'] ) && ! defined( 'POLYLANG_VERSION' ) ) {
			$preserved[] = 'enable_republish_translated';
		}

		foreach ( $preserved as $key ) {
			if ( isset( $stored[ $key ] ) && ! isset( $sanitized[ $key ] ) ) {
				$sanitized[ $key ] = $stored[ $key ];
			}
		}

		// The newsletter digest card renders its fields only with an active
		// Premium licence (templates/settings-newsletter.php). Without it,
		// none are posted: keep the stored ones, so a lapsed licence and one
		// unrelated save do not reset the digest.
		if ( ! isset( $_POST['rvp_digest_present'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verified the nonce; this only reads a marker.
			foreach ( (array) $stored as $key => $value ) {
				if ( 0 === strpos( (string) $key, 'digest_' ) && ! isset( $sanitized[ $key ] ) ) {
					$sanitized[ $key ] = $value;
				}
			}
		}

		// Event logging is premium-only: the writer (Core\Premium\LogStore),
		// the retention sweep and the Logs screen all ship only in the premium
		// build. Free saves are forced back to "off" so a crafted POST cannot
		// leave misleading state behind; premium keeps whatever it posted.
		//
		// Gated on the class being present rather than on the licence, to match
		// the rest of the logging path — the file's presence is the
		// entitlement, and a free build has no writer to switch on.
		if ( class_exists( \RevivePress\Core\Premium\LogStore::class ) ) {
			// LogStore treats a missing key as "on" (the activation default),
			// so switching logging off has to be stored explicitly.
			$sanitized['enable_logging'] = ! empty( $sanitized['enable_logging'] ) ? '1' : '0';
		} else {
			unset( $sanitized['enable_logging'] );
			$sanitized['log_history_duration'] = 'unlimited';
		}

		return $sanitized;
	}
}