<?php

/**
 * Enqueue all css & js.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Base
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Base;

use RevivePress\Helpers\Hooker;
use RevivePress\Base\BaseController;
use RevivePress\Pages\Dashboard;
defined( 'ABSPATH' ) || exit;
/**
 * Registers the plugin's admin styles/scripts and enqueues them per screen.
 */
class Enqueue extends BaseController {
    use Hooker;
    /**
     * Register functions.
     *
     * @return void
     */
    public function register() {
        $this->action( 'admin_enqueue_scripts', 'load_assets' );
        // Before print_admin_styles() (priority 20) and the footer's late styles.
        $this->action( 'admin_print_styles', 'trim_style_deps', 1 );
        $this->action( 'admin_print_footer_scripts', 'late_library_styles', 1 );
    }

    /**
     * Library stylesheets each tied to the script that needs it.
     *
     * `revivepress-styles` is registered depending on both so that, where
     * they load, they print before it and its overrides win. Screens that
     * load neither library (Calendar, Results, Search & SEO, …) would still
     * get ~38 KB of unused CSS through that dependency.
     *
     * @var array Style handle => script handle.
     */
    const LIBRARY_STYLES = array(
        'revivepress-select2' => 'revivepress-select2',
        'revivepress-confirm' => 'revivepress-confirm',
    );

    /**
     * Keep only the library stylesheets whose script is enqueued on this
     * screen (directly or as a dependency) as dependencies of
     * `revivepress-styles`.
     *
     * @return void
     */
    public function trim_style_deps() {
        $styles = wp_styles();
        if ( !isset( $styles->registered['revivepress-styles'] ) ) {
            return;
        }
        $deps = array();
        foreach ( self::LIBRARY_STYLES as $style => $script ) {
            if ( wp_script_is( $script, 'enqueued' ) ) {
                $deps[] = $style;
            }
        }
        $styles->registered['revivepress-styles']->deps = $deps;
    }

    /**
     * A library script enqueued after the head was printed (e.g. from a
     * metabox callback) still gets its stylesheet, as a late footer style.
     *
     * @return void
     */
    public function late_library_styles() {
        if ( !wp_style_is( 'revivepress-styles', 'done' ) ) {
            return;
        }
        foreach ( self::LIBRARY_STYLES as $style => $script ) {
            if ( wp_script_is( $script, 'enqueued' ) && !wp_style_is( $style, 'done' ) ) {
                wp_enqueue_style( $style );
            }
        }
    }

    /**
     * Register the shared admin assets and enqueue the ones the current
     * screen needs.
     *
     * @param string $hook Current admin page hook suffix.
     *
     * @return void
     */
    public function load_assets( $hook ) {
        // Don't load assets on the Freemius opt-in/activation screen.
        if ( revivepress_fs()->is_activation_mode() && revivepress_fs()->is_activation_page() ) {
            return;
        }
        $this->load(
            'css',
            'select2',
            'select2.min.css',
            '4.0.13'
        );
        $this->load(
            'css',
            'confirm',
            'jquery-confirm.min.css',
            '3.3.4'
        );
        $this->load(
            'css',
            'styles',
            'revivepress-ui.min.css',
            $this->ver( 'css/revivepress-ui.min.css' ),
            array('revivepress-select2', 'revivepress-confirm')
        );
        $this->load(
            'js',
            'select2',
            'select2.min.js',
            '4.0.13',
            array('jquery')
        );
        $this->load(
            'js',
            'confirm',
            'jquery-confirm.min.js',
            '3.3.4',
            array('jquery')
        );
        // Every screen that can open a modal loads this and nothing else from
        // the admin bundle — it is deliberately separate from admin.min.js so
        // the post list does not have to pull in select2 and jquery-form just
        // to show a share failure.
        // Long setting descriptions: three lines plus "More". A dependency of
        // the dialog and the metabox script, so it reaches every screen that
        // prints settings rows.
        $this->load(
            'js',
            'desc',
            'desc-more.min.js',
            $this->ver( 'js/desc-more.min.js' )
        );
        wp_localize_script( 'revivepress-desc', 'rvpDescL10n', array(
            'more' => __( 'More', 'wp-auto-republish' ),
            'less' => __( 'Less', 'wp-auto-republish' ),
        ) );
        $this->load(
            'js',
            'dialog',
            'dialog.min.js',
            $this->ver( 'js/dialog.min.js' ),
            array('jquery', 'revivepress-confirm', 'revivepress-desc')
        );
        // The dialog's own button/title strings. rvpAdminL10n carries them
        // only on the Settings screen; the Rules screen and the post list
        // open dialogs too and otherwise fell back to untranslated English.
        wp_localize_script( 'revivepress-dialog', 'rvpDialogL10n', array(
            'ok_button'      => __( 'OK', 'wp-auto-republish' ),
            'confirm_button' => __( 'Confirm', 'wp-auto-republish' ),
            'cancel_button'  => __( 'Cancel', 'wp-auto-republish' ),
            'error'          => __( 'Error', 'wp-auto-republish' ),
            'dismiss'        => __( 'Dismiss this notice.', 'wp-auto-republish' ),
        ) );
        // data-rvp-when show/hide and card active state, shared by the
        // Settings screen, the Rules screen and the post metabox.
        $this->load(
            'js',
            'conditions',
            'conditions.min.js',
            $this->ver( 'js/conditions.min.js' ),
            array('jquery')
        );
        // The shared unsaved-changes bar (Helpers\SaveBar) of every settings form.
        $this->load(
            'js',
            'save-bar',
            'save-bar.min.js',
            $this->ver( 'js/save-bar.min.js' ),
            array('jquery')
        );
        $this->load(
            'js',
            'admin',
            'admin.min.js',
            $this->ver( 'js/admin.min.js' ),
            array(
                'jquery',
                'jquery-form',
                'revivepress-select2',
                'revivepress-dialog',
                'wp-api-fetch'
            )
        );
        // Hook suffix returned by add_submenu_page() for the Settings screen.
        if ( '' !== Dashboard::$hook_suffix && Dashboard::$hook_suffix === $hook ) {
            wp_enqueue_style( 'revivepress-select2' );
            wp_enqueue_style( 'revivepress-styles' );
            wp_enqueue_script( 'jquery-form' );
            wp_enqueue_script( 'revivepress-select2' );
            wp_enqueue_script( 'revivepress-dialog' );
            wp_enqueue_script( 'revivepress-admin' );
            wp_enqueue_script( 'revivepress-save-bar' );
            wp_enqueue_script(
                'revivepress-settings-page',
                $this->plugin_url . 'assets/js/settings-page.min.js',
                array('jquery', 'revivepress-admin', 'revivepress-conditions'),
                $this->ver( 'js/settings-page.min.js' ),
                true
            );
            // Outside the array: the free build is reformatted, which drops
            // comments inside arrays, and the translators note must survive.
            /* translators: 1: total connected accounts, 2: number currently active. */
            $accounts_summary = __( '%1$s connected · %2$s active', 'wp-auto-republish' );
            wp_localize_script( 'revivepress-admin', 'rvpAdminL10n', array(
                'saving'                => __( 'Saving...', 'wp-auto-republish' ),
                'saving_text'           => __( 'Please wait while we are saving your settings...', 'wp-auto-republish' ),
                'done'                  => __( 'Done!', 'wp-auto-republish' ),
                'error'                 => __( 'Error', 'wp-auto-republish' ),
                'processing'            => __( 'Processing...', 'wp-auto-republish' ),
                'warning'               => __( 'Warning!', 'wp-auto-republish' ),
                'under_process'         => __( 'Please wait while we are processing your request...', 'wp-auto-republish' ),
                'save_button'           => __( 'Save Changes', 'wp-auto-republish' ),
                'save_success'          => __( 'Settings saved.', 'wp-auto-republish' ),
                'process_failed'        => __( 'Invalid Nonce! We could not process your request.', 'wp-auto-republish' ),
                'ok_button'             => __( 'OK', 'wp-auto-republish' ),
                'confirm_button'        => __( 'Confirm', 'wp-auto-republish' ),
                'premium_features'      => __( 'Unlock RevivePress Premium', 'wp-auto-republish' ),
                'upgrade_now'           => __( 'See plans', 'wp-auto-republish' ),
                'cancel_button'         => __( 'Cancel', 'wp-auto-republish' ),
                'import_btn'            => __( 'Import', 'wp-auto-republish' ),
                'new_account'           => __( 'New Account', 'wp-auto-republish' ),
                'add_social_account'    => __( 'Add Social Account', 'wp-auto-republish' ),
                'connect_failed'        => __( 'Could not connect the account.', 'wp-auto-republish' ),
                'keep_secret'           => __( 'Leave empty to keep the existing secret', 'wp-auto-republish' ),
                'auth_start_failed'     => __( 'Failed to start the authorization flow.', 'wp-auto-republish' ),
                'auth_failed'           => __( 'Authorization failed.', 'wp-auto-republish' ),
                'accounts_load_error'   => __( 'Error loading social accounts.', 'wp-auto-republish' ),
                'accounts_load_failed'  => __( 'Could not load connected accounts.', 'wp-auto-republish' ),
                'account_update_failed' => __( 'Failed to update the account.', 'wp-auto-republish' ),
                'account_remove_failed' => __( 'Failed to remove the account.', 'wp-auto-republish' ),
                'click_to_insert'       => __( 'Click to insert', 'wp-auto-republish' ),
                'template_save_failed'  => __( 'Failed to save the template.', 'wp-auto-republish' ),
                'queue_run_failed'      => __( 'The queue could not be run.', 'wp-auto-republish' ),
                'is_empty'              => __( 'Please enter the required data first!', 'wp-auto-republish' ),
                'edit_template'         => __( 'Edit Template', 'wp-auto-republish' ),
                'save_template'         => __( 'Save Template', 'wp-auto-republish' ),
                'activate'              => __( 'Activate', 'wp-auto-republish' ),
                'deactivate'            => __( 'Deactivate', 'wp-auto-republish' ),
                'active'                => __( 'Active', 'wp-auto-republish' ),
                'inactive'              => __( 'Inactive', 'wp-auto-republish' ),
                'expires_soon'          => __( 'Expires soon', 'wp-auto-republish' ),
                'enabled'               => __( 'Enabled', 'wp-auto-republish' ),
                'accounts_summary'      => $accounts_summary,
                'disabled'              => __( 'Disabled', 'wp-auto-republish' ),
                'remove_account'        => __( 'Remove this connected account? Posts will stop sharing to it.', 'wp-auto-republish' ),
                'connect_intro'         => __( 'Enter your app credentials, then authorize the account in the window that opens.', 'wp-auto-republish' ),
                'copied'                => __( 'Copied!', 'wp-auto-republish' ),
            ) );
        }
    }

    /**
     * Register a `revivepress-{$handle}` style or script from assets/{css|js}/.
     *
     * @param string $type    'css' or 'js'.
     * @param string $handle  Handle suffix.
     * @param string $name    File name relative to the type directory.
     * @param string $version Version / cache buster.
     * @param array  $dep     Dependencies.
     * @param bool   $end     Scripts only: load in the footer.
     *
     * @return void
     */
    private function load(
        $type,
        $handle,
        $name,
        $version,
        $dep = array(),
        $end = true
    ) {
        if ( 'css' === $type ) {
            wp_register_style(
                'revivepress-' . $handle,
                $this->plugin_url . 'assets/css/' . $name,
                $dep,
                $version
            );
        } elseif ( 'js' === $type ) {
            wp_register_script(
                'revivepress-' . $handle,
                $this->plugin_url . 'assets/js/' . $name,
                $dep,
                $version,
                $end
            );
        }
    }

    /**
     * Cache-buster based on the asset's modification time, falling back to
     * the plugin version when the file cannot be stat'ed.
     *
     * @param string $relative Path relative to the assets directory.
     *
     * @return string
     */
    private function ver( $relative ) {
        $mtime = @filemtime( REVIVEPRESS_PATH . 'assets/' . $relative );
        // phpcs:ignore WordPress.PHP.NoSilencedErrors
        return ( $mtime ? (string) $mtime : $this->version );
    }

}
