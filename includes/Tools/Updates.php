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

use RevivePress\Helpers\Ajax;
use RevivePress\Helpers\Hooker;
use RevivePress\Base\Activate;
use RevivePress\Base\BaseController;
defined( 'ABSPATH' ) || exit;
/**
 * Version upgrades and the one-time "configure the plugin" admin pointer.
 */
class Updates extends BaseController {
    use Ajax;
    use Hooker;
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
    );

    /**
     * Register hooks.
     */
    public function register() {
        $this->action( 'admin_init', 'do_updates' );
        $this->action( 'admin_enqueue_scripts', 'admin_pointer' );
        $this->ajax( 'process_hide_pointer', 'hide_pointer' );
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
        // Save install date.
        if ( false === boolval( get_option( 'revivepress_install_date' ) ) ) {
            update_option( 'revivepress_install_date', current_time( 'timestamp' ) );
            // phpcs:ignore
        }
        update_option( 'revivepress_version', $this->version, false );
        // Upgrades never fire the activation hook, so seed logging here too.
        Activate::seed_logging_setting();
        delete_transient( 'rvp_performing_updates' );
    }

    /**
     * Initialise Admin Pointer
     *
     * Handles the bootstrapping of the admin pointer.
     * Mainly jQuery code that is self-initialising.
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
        $db_version = get_option( 'revivepress_db_version', '1.0.0' );
        $options = array(
            'heading'  => __( 'RevivePress', 'wp-auto-republish' ),
            'message'  => sprintf( 
                /* translators: %s: settings page link */
                __( 'Go to %s to review & configure the plugin settings.', 'wp-auto-republish' ),
                '<a href="' . esc_url( add_query_arg( 'page', 'revivepress', admin_url( 'admin.php' ) ) ) . '">' . __( 'RevivePress > Republish Rules', 'wp-auto-republish' ) . '</a>'
             ),
            'version'  => '1.3.2',
            'security' => wp_create_nonce( 'rvp_admin_nonce' ),
        );
        // Already shown (or a fresh install that never needed it): just
        // bring the stored marker up to date.
        if ( !version_compare( $db_version, $options['version'], '<' ) ) {
            update_option( 'revivepress_db_version', $this->version, false );
            return;
        }
        if ( !empty( $options['message'] ) ) {
            // Core only enqueues the pointer stylesheet when it shows its own pointers.
            wp_enqueue_style( 'wp-pointer' );
            wp_enqueue_script(
                'rvp-update-notice',
                $this->plugin_url . 'assets/js/update-notice.min.js',
                array('jquery', 'wp-pointer'),
                $this->version,
                true
            );
            wp_localize_script( 'rvp-update-notice', 'rvpNoticeL10n', $options );
        }
    }

    /**
     * AJAX: the pointer was closed, so never show it again.
     */
    public function hide_pointer() {
        $this->verify_request();
        update_option( 'revivepress_db_version', $this->version, false );
        $this->success();
    }

}
