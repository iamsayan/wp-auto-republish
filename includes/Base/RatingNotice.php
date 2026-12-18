<?php
/**
 * Rating notice.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Base
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Base;

use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Rating notice class: asks administrators for a review after a week of use.
 */
class RatingNotice
{
	use Hooker;

	/**
	 * Options of the notice before 2.1.1, migrated by show_after().
	 *
	 * @since 2.1.1
	 */
	const LEGACY_OPTIONS = array(
		'wpar_plugin_installed_time',
		'wpar_plugin_dismiss_rating_notice',
		'wpar_plugin_no_thanks_rating_notice',
		'wpar_plugin_dismissed_time',
	);

	/**
	 * Option holding the notice state: 'never', or the Unix time from which
	 * the notice shows.
	 *
	 * @since 2.1.1
	 */
	const OPTION = 'rvp_rating_notice';

	/**
	 * Register hooks.
	 */
	public function register() {
		$this->action( 'admin_notices', 'show_notice' );
		$this->action( 'admin_init', 'dismiss_notice' );
	}

	/**
	 * Show the rating notice.
	 */
	public function show_notice() {
		// Show the notice a week after install (or 10 days after "maybe
		// later"), unless dismissed for good.
		if ( ! current_user_can( 'manage_options' ) || $this->do_filter( 'hide_sticky_rating_notice', false ) ) {
			return;
		}

		$show_after = $this->show_after();
		if ( 'never' === $show_after || (int) $show_after > time() ) {
			return;
		}

        $dismiss = wp_nonce_url( add_query_arg( 'rvp_rating_notice', 'dismiss' ), 'rvp_rating_nonce' );
        $later = wp_nonce_url( add_query_arg( 'rvp_rating_notice', 'later' ), 'rvp_rating_nonce' ); ?>

        <div class="notice notice-success">
            <p>
				<?php echo wp_kses_post( __( 'Hey, I noticed you\'ve been using RevivePress for more than 1 week – that’s awesome! Could you please do me a BIG favor and give it a <strong>5-star</strong> rating on WordPress? Just to help us spread the word and boost my motivation.', 'wp-auto-republish' ) ); ?>
			</p>
            <p>
				<a href="https://wordpress.org/support/plugin/wp-auto-republish/reviews/?filter=5#new-post" target="_blank" class="button button-secondary"><?php esc_html_e( 'Ok, you deserve it', 'wp-auto-republish' ); ?></a>&nbsp;
				<a href="<?php echo esc_url( $dismiss ); ?>"><strong><?php esc_html_e( 'I already did', 'wp-auto-republish' ); ?></strong></a>&nbsp;<strong>|</strong>
				<a href="<?php echo esc_url( $later ); ?>"><strong><?php esc_html_e( 'Nope&#44; maybe later', 'wp-auto-republish' ); ?></strong></a>
			</p>
        </div>
	<?php
	}

	/**
	 * Handle the notice's "already did" / "maybe later" links: "already did"
	 * hides it for good, "maybe later" for 10 days.
	 */
	public function dismiss_notice() {
		if ( ! isset( $_REQUEST['rvp_rating_notice'] ) ) {
			return;
		}

		check_admin_referer( 'rvp_rating_nonce' );

		// The notice is only shown to administrators; the dismissal writes a site option.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$action = \sanitize_key( \wp_unslash( $_REQUEST['rvp_rating_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( 'dismiss' === $action ) {
			update_option( self::OPTION, 'never', false );
		} elseif ( 'later' === $action ) {
			update_option( self::OPTION, time() + 10 * DAY_IN_SECONDS, false );
		}

		wp_safe_redirect( remove_query_arg( array( 'rvp_rating_notice', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * The notice state: 'never' or the time it shows from. Set to a week
	 * from now on first call; sites from before 2.1.1 have their old
	 * options (install time, "maybe later" time, dismissed flag) carried
	 * over once and removed.
	 *
	 * @since 2.1.1
	 *
	 * @return string|int
	 */
	private function show_after() {
		$value = get_option( self::OPTION );

		if ( false !== $value ) {
			return 'never' === $value ? 'never' : (int) $value;
		}

		$installed = (int) get_option( 'wpar_plugin_installed_time' );
		$value     = ( $installed ? $installed : time() ) + 7 * DAY_IN_SECONDS;

		if ( '1' === get_option( 'wpar_plugin_no_thanks_rating_notice' ) ) {
			$value = (int) get_option( 'wpar_plugin_dismissed_time' ) + 10 * DAY_IN_SECONDS;
		} elseif ( '1' === get_option( 'wpar_plugin_dismiss_rating_notice' ) ) {
			$value = 'never';
		}

		update_option( self::OPTION, $value, false );

		foreach ( self::LEGACY_OPTIONS as $option ) {
			delete_option( $option );
		}

		return $value;
	}
}
