<?php

/**
 * Functions and actions related to updates.
 *
 * @since      1.3.0
 * @package    RevivePress
 * @subpackage RevivePress\Tools
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Tools;

use RevivePress\Helpers\Hooker;
use RevivePress\Base\Activate;
use RevivePress\Base\BaseController;
defined( 'ABSPATH' ) || exit;
/**
 * Version upgrades and the one-time "configure the plugin" admin pointer.
 */
class Updates extends BaseController {
    use Hooker;
    /**
     * Sites upgrading from a version older than this see the admin pointer.
     *
     * @since 2.1.1
     */
    const POINTER_VERSION = '1.3.2';

    /**
     * Admin pointer id (core's dismissed_wp_pointers user meta).
     *
     * @since 2.1.1
     */
    const POINTER_ID = 'rvp_132';

    /**
     * Upgrade routines, keyed by the version that introduced them. Each file
     * runs once, on the first admin load after upgrading past that version.
     *
     * @var array
     */
    private static $updates = array(
        '1.3.2' => 'updates/update-1.3.2.php',
        '1.3.5' => 'updates/update-1.3.5.php',
        '1.3.7' => 'updates/update-1.3.7.php',
        '2.0.0' => 'updates/update-2.0.0.php',
        '2.1.3' => 'updates/update-2.1.3.php',
    );

    /**
     * Register hooks.
     */
    public function register() {
        $this->action( 'admin_init', 'do_updates' );
        // Settings whose meaning changed in 2.1.1; independent of the
        // version check so sites already on 2.1.1 builds get it too.
        \add_action( 'admin_init', array(SettingsLayout::class, 'maybe_migrate'), 1 );
        $this->action( 'admin_enqueue_scripts', 'admin_pointer' );
    }

    /**
     * Run the pending upgrade routines when the stored version is older
     * than the running one.
     */
    public function do_updates() {
        if ( !current_user_can( 'manage_options' ) ) {
            return;
        }
        $installed_version = get_option( 'revivepress_version' );
        // First install: the version is stored on activation, nothing to migrate.
        if ( !$installed_version ) {
            update_option( 'revivepress_version', $this->version, false );
            return;
        }
        if ( version_compare( $installed_version, $this->version, '<' ) ) {
            $this->perform_updates();
        }
    }

    /**
     * Run every upgrade routine newer than the stored version, in version
     * order, then store the running version.
     *
     * A short-lived transient lock keeps concurrent admin requests from
     * running the same routines twice.
     */
    public function perform_updates() {
        if ( get_transient( 'rvp_performing_updates' ) ) {
            return;
        }
        set_transient( 'rvp_performing_updates', true, MINUTE_IN_SECONDS );
        $installed_version = get_option( 'revivepress_version', '1.0.0' );
        // Remember an upgrade from before the admin pointer, so it is shown.
        if ( version_compare( $installed_version, self::POINTER_VERSION, '<' ) ) {
            update_option( 'revivepress_db_version', $installed_version, false );
        }
        $updates = self::$updates;
        // Run in ascending version order no matter how entries were added
        // (the premium 1.4.4 entry used to be appended after 1.6.0).
        \uksort( $updates, 'version_compare' );
        foreach ( $updates as $version => $path ) {
            if ( version_compare( $installed_version, $version, '<' ) ) {
                include_once __DIR__ . '/' . $path;
                update_option( 'revivepress_version', $version, false );
            }
        }
        update_option( 'revivepress_version', $this->version, false );
        // Upgrades never fire the activation hook, so seed logging here too.
        Activate::seed_logging_setting();
        delete_transient( 'rvp_performing_updates' );
    }

    /**
     * Initialise Admin Pointer
     *
     * Sites upgrading from a version older than POINTER_VERSION get a
     * one-time pointer at the menu. Dismissal is core's own: wp-pointer's
     * `dismiss-wp-pointer` action stores the id in the user's
     * `dismissed_wp_pointers` meta.
     *
     * @param string $hook_suffix The current admin page.
     * @since 1.3.2
     */
    public function admin_pointer( $hook_suffix ) {
        if ( !current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( !in_array( $hook_suffix, array('index.php', 'plugins.php'), true ) ) {
            return;
        }
        // Set by perform_updates() only when upgrading from an older version,
        // so fresh installs (no option) never see it.
        if ( !version_compare( (string) get_option( 'revivepress_db_version', self::POINTER_VERSION ), self::POINTER_VERSION, '<' ) ) {
            return;
        }
        $dismissed = explode( ',', (string) get_user_meta( get_current_user_id(), 'dismissed_wp_pointers', true ) );
        if ( in_array( self::POINTER_ID, $dismissed, true ) ) {
            return;
        }
        // Core only enqueues the pointer stylesheet when it shows its own pointers.
        wp_enqueue_style( 'wp-pointer' );
        wp_enqueue_script(
            'rvp-update-notice',
            $this->plugin_url . 'assets/js/update-notice.min.js',
            array('jquery', 'wp-pointer'),
            $this->version,
            true
        );
        wp_localize_script( 'rvp-update-notice', 'rvpNoticeL10n', array(
            'id'      => self::POINTER_ID,
            'heading' => __( 'RevivePress', 'wp-auto-republish' ),
            'message' => sprintf( 
                /* translators: %s: settings page link */
                __( 'Go to %s to review & configure the plugin settings.', 'wp-auto-republish' ),
                '<a href="' . esc_url( add_query_arg( 'page', 'revivepress', admin_url( 'admin.php' ) ) ) . '">' . __( 'RevivePress > Dashboard', 'wp-auto-republish' ) . '</a>'
             ),
        ) );
    }

}
