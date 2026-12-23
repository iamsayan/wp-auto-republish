<?php
/**
 * Rewrite post permalinks.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Core
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Core;

use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\HelperFunctions;

defined( 'ABSPATH' ) || exit;

/**
 * Permalink Rewrite class.
 *
 * Adds %rvp_year%, %rvp_monthnum%, ... permalink tags. Unlike the core date
 * tags they resolve to the ORIGINAL publish date, so republishing a post
 * does not change its URL.
 */
class RewritePermalinks
{
	use Hooker;
	use HelperFunctions;

	/**
	 * The plugin's date tags, keyed by the core tag name they replace.
	 *
	 * Each entry: rewrite regex, date() format used to build the link, and
	 * date() format (without leading zeros) used to validate the request.
	 */
	const DATE_TAGS = array(
		'year'     => array( '([0-9]{4})', 'Y', 'Y' ),
		'monthnum' => array( '([0-9]{1,2})', 'm', 'n' ),
		'day'      => array( '([0-9]{1,2})', 'd', 'j' ),
		'hour'     => array( '([0-9]{1,2})', 'H', 'G' ),
		'minute'   => array( '([0-9]{1,2})', 'i', 'i' ),
		'second'   => array( '([0-9]{1,2})', 's', 's' ),
	);

	/**
	 * Register hooks.
	 */
	public function register() {
		$this->action( 'init', 'rewrite_tag' );
		$this->filter( 'post_rewrite_rules', 'restore_date_archives' );
		$this->action( 'template_redirect', 'check_rewrite' );
		$this->filter( 'post_link', 'filter_post_link', 10, 2 );
		$this->filter( 'post_type_link', 'filter_post_link', 10, 2 );
		$this->filter( 'available_permalink_structure_tags', 'available_tags' );
		$this->action( 'admin_notices', 'permalink_notice' );
		$this->action( 'admin_init', 'fix_action' );
	}

	/**
	 * Register the %rvp_*% rewrite tags.
	 */
	public function rewrite_tag() {
		foreach ( self::DATE_TAGS as $tag => $spec ) {
			add_rewrite_tag( '%rvp_' . $tag . '%', $spec[0] );
		}
	}

	/**
	 * Keep the year, month and day archives working.
	 *
	 * WordPress also builds archive rules from each folder of the post
	 * structure. They replace its own date rules, but the %rvp_*% tags filter
	 * nothing in a query, so every archive listed all posts.
	 *
	 * @since 2.1.3
	 *
	 * @param string[] $rules Rewrite rules of the post structure (regex => query).
	 *
	 * @return string[]
	 */
	public function restore_date_archives( $rules ) {
		foreach ( $rules as $regex => $query ) {
			// A single post (or its attachment) keeps the plugin's own tags.
			if ( ! preg_match( '/[?&](?:name|p|attachment)=/', $query ) ) {
				$rules[ $regex ] = preg_replace( '/([?&])rvp_(' . implode( '|', array_keys( self::DATE_TAGS ) ) . ')=/', '$1$2=', $query );
			}
		}

		return $rules;
	}

	/**
	 * When the date parts in the requested URL do not match the post's
	 * original publish date, redirect a public post to its permalink and
	 * send a 404 otherwise (so any date would not resolve).
	 *
	 * @since 1.4.5
	 */
	public function check_rewrite() {
		// Attachment pages under a post URL carry the parent's date vars but
		// their own (upload) date, so they must not be compared.
		if ( ! is_single() || is_attachment() ) {
			return;
		}

		if ( false === strpos( get_option( 'permalink_structure' ), '%rvp_' ) ) {
			return;
		}

		$post_id = get_the_ID();

		// A malformed meta value would make parse_datetime() throw and 500 the page.
		$original_date = $this->get_valid_original_pub_date( $post_id );
		if ( '' === $original_date ) {
			// The stored date, as in filter_post_link(): get_the_date() can be
			// filtered, and two different dates would redirect forever.
			$original_date = get_post_field( 'post_date', $post_id );
		}

		$datetime = $this->parse_datetime( $original_date, 'Y-m-d H:i:s' );

		foreach ( self::DATE_TAGS as $tag => $spec ) {
			$query_val = get_query_var( 'rvp_' . $tag );
			if ( $query_val !== '' && intval( $query_val ) !== intval( $datetime->format( $spec[2] ) ) ) {
				// The post resolved by its slug but under other date parts:
				// an old URL (e.g. from before a republish or a permalink
				// fix). Core's canonical/old-slug redirects ignore rvp_* vars,
				// so send visitors to the current URL instead of a 404.
				if ( $this->is_viewable( $post_id ) && ! is_preview() ) {
					$permalink = get_permalink( $post_id );
					$page      = (int) get_query_var( 'page' );
					if ( is_feed() ) {
						$permalink = get_post_comments_feed_link( $post_id, get_query_var( 'feed' ) );
					} elseif ( is_embed() ) {
						$permalink = get_post_embed_url( $post_id );
					} elseif ( $permalink && $page > 1 ) {
						$permalink = trailingslashit( $permalink ) . user_trailingslashit( (string) $page, 'single_paged' );
					}
					// Keep the query string (campaign tags, replytocom).
					if ( $permalink && ! empty( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
						$permalink = add_query_arg( urlencode_deep( wp_unslash( $_GET ) ), $permalink ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					}
					if ( $permalink && wp_safe_redirect( $permalink, 301, 'RevivePress' ) ) {
						exit;
					}
				}

				global $wp_query;
				$wp_query->set_404();
				status_header( 404 );
				return; // Let WP load the 404 template.
			}
		}
	}

	/**
	 * Whether a post may be redirected to publicly.
	 *
	 * @since 2.1.2
	 * @param int $post_id Post ID.
	 *
	 * @return bool
	 */
	private function is_viewable( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}

		// WordPress 5.7+.
		if ( function_exists( 'is_post_publicly_viewable' ) ) {
			return is_post_publicly_viewable( $post );
		}

		return 'publish' === $post->post_status && is_post_type_viewable( $post->post_type );
	}

	/**
	 * Replace the %rvp_*% tags in a post permalink with the original publish date.
	 *
	 * @param string   $permalink Original post permalink.
	 * @param \WP_Post $post      Post object.
	 *
	 * @return string Filtered permalink.
	 */
	public function filter_post_link( $permalink, $post ) {
		// Cheap bail-out: runs for every link printed on every page.
		if ( false === strpos( $permalink, '%rvp_' ) ) {
			return $permalink;
		}

		// A malformed meta value would make parse_datetime() throw and break every link to the post.
		$original_date = $this->get_valid_original_pub_date( $post->ID );
		if ( '' === $original_date ) {
			$original_date = $post->post_date;
		}

		$datetime = $this->parse_datetime( $original_date, 'Y-m-d H:i:s' );

		$replace = array();
		foreach ( self::DATE_TAGS as $tag => $spec ) {
			$replace[ '%rvp_' . $tag . '%' ] = $datetime->format( $spec[1] );
		}

		return str_replace( array_keys( $replace ), array_values( $replace ), $permalink );
	}

	/**
	 * Describe the %rvp_*% tags on Settings > Permalinks.
	 *
	 * @since 1.3.3
	 * @param array $tags   Existing tags.
	 *
	 * @return array        Filtered tags array
	 */
	public function available_tags( $tags ) {
		// phpcs:disable WordPress.WP.I18n.MissingArgDomain
		$available_tags = array(
			/* translators: %s: Permalink structure tag. */
			'rvp_year'     => __( '%s (The year of the post, four digits, for example 2004.)' ),
			/* translators: %s: Permalink structure tag. */
			'rvp_monthnum' => __( '%s (Month of the year, for example 05.)' ),
			/* translators: %s: Permalink structure tag. */
			'rvp_day'      => __( '%s (Day of the month, for example 28.)' ),
			/* translators: %s: Permalink structure tag. */
			'rvp_hour'     => __( '%s (Hour of the day, for example 15.)' ),
			/* translators: %s: Permalink structure tag. */
			'rvp_minute'   => __( '%s (Minute of the hour, for example 43.)' ),
			/* translators: %s: Permalink structure tag. */
			'rvp_second'   => __( '%s (Second of the minute, for example 33.)' ),
		);
		// phpcs:enable

		return array_merge( $tags, $available_tags );
	}

	/**
	 * Suggest the %rvp_*% tags to administrators whose permalink structure
	 * uses the core date tags (which change on every republish).
	 */
	public function permalink_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( get_option( 'revivepress_hide_permalink_notice' ) ) {
			return;
		}

		$permalink_structure = get_option( 'permalink_structure' );
		$fix_url = wp_nonce_url( add_query_arg( 'rvp_sync_permalink', 'yes' ), 'rvp_sync_permalink' );
		$hide = wp_nonce_url( add_query_arg( 'rvp_sync_permalink', 'hide' ), 'rvp_sync_permalink' );
		
		if ( preg_match( '(%year%|%monthnum%|%day%|%hour%|%minute%|%second%)', $permalink_structure ) === 1 ) { ?>
			<div class="notice notice-warning">
				<p style="line-height: 1.8;">
					<strong>RevivePress</strong>: 
					<em><?php printf( 
							/* translators: 1: WordPress permalink tags, 2: RevivePress permalink tags. */
							esc_html__( 'As it seems that your permalinks structure contains date, please use %1$s instead of %2$s respectively. Otherwise, it may create SEO issues. But, if you want to use different permalink structure everytime after republish, you can safely dismiss this warning.', 'wp-auto-republish' ), '<code>%rvp_year%</code>, <code>%rvp_monthnum%</code>, <code>%rvp_day%</code>, <code>%rvp_hour%</code>, <code>%rvp_minute%</code>, <code>%rvp_second%</code>', '<code>%year%</code>, <code>%monthnum%</code>, <code>%day%</code>, <code>%hour%</code>, <code>%minute%</code>, <code>%second%</code>' 
						); ?>
					</em>
				</p>
				<p style="margin-bottom: 10px;">
					<a href="<?php echo esc_url( $fix_url ); ?>" class="button button-secondary"><strong><?php esc_html_e( 'Fix Permalink Structure', 'wp-auto-republish' ); ?></strong></a>&nbsp;&nbsp;
					<a href="<?php echo esc_url( $hide ); ?>"><strong><?php esc_html_e( 'Dismiss Notice', 'wp-auto-republish' ); ?></strong></a>
				</p>
			</div> <?php
		}
	}

	/**
	 * Handle the notice's "Fix" and "Dismiss" links.
	 */
	public function fix_action() {
		if ( ! isset( $_REQUEST['rvp_sync_permalink'] ) ) {
			return;
		}

		check_admin_referer( 'rvp_sync_permalink' );

		if ( ! current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html__( 'You are not allowed to perform this action.', 'wp-auto-republish' ) );
		}

		$action = \sanitize_key( \wp_unslash( $_REQUEST['rvp_sync_permalink'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'hide' === $action ) {
			update_option( 'revivepress_hide_permalink_notice', true, false );
		}

		if ( 'yes' === $action ) {
			$this->fix_permalink();
		}
	
		wp_safe_redirect( admin_url( 'options-permalink.php' ) );
		exit;
	}

	/**
	 * Swap the core date tags in the permalink structure for the %rvp_*% ones.
	 */
	private function fix_permalink() {
		$replace = array();
		foreach ( array_keys( self::DATE_TAGS ) as $tag ) {
			$replace[ '%' . $tag . '%' ] = '%rvp_' . $tag . '%';
		}

		update_option( 'permalink_structure', str_replace( array_keys( $replace ), array_values( $replace ), get_option( 'permalink_structure' ) ) );
		flush_rewrite_rules();
	}
}