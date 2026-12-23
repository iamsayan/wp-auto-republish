<?php

/**
 * Republish rules admin screen.
 *
 * Modern rule builder backed by the rvp_rules table: a card-based list with
 * inline enable/disable, search and duplication, and a two-pane editor that
 * progressively discloses schedule fields per mode and previews the upcoming
 * runs live through the schedule REST endpoint.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Core\Rules
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Core\Rules;

use RevivePress\AI\Generation\RuleDrafter;
use RevivePress\AI\Support as AiSupport;
use RevivePress\Engine\Clock;
use RevivePress\Engine\Recurrence;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Engine\ScheduleStore;
use RevivePress\Helpers\Ajax;
use RevivePress\Helpers\HelperFunctions;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\SocialIcons;
use RevivePress\Core\Premium\Social\Accounts;
use RevivePress\Core\Rules\RuleTransfer;
use RevivePress\Core\Rules\RuleTemplates;
defined( 'ABSPATH' ) || exit;
/**
 * Rules page class.
 */
class RulesPage {
    use Hooker;
    use Ajax;
    use HelperFunctions;
    /**
     * The RevivePress brand mark.
     *
     * Registered as the top-level menu icon and reused by every screen's
     * page head, so the menu and the page identity never drift apart. The
     * paths are white-filled, which is what the page head's brand gradient
     * expects.
     */
    const MENU_ICON = 'data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiIHN0YW5kYWxvbmU9Im5vIj8+CjwhRE9DVFlQRSBzdmcgUFVCTElDICItLy9XM0MvL0RURCBTVkcgMS4xLy9FTiIgImh0dHA6Ly93d3cudzMub3JnL0dyYXBoaWNzL1NWRy8xLjEvRFREL3N2ZzExLmR0ZCI+Cjxzdmcgd2lkdGg9IjEwMCUiIGhlaWdodD0iMTAwJSIgdmlld0JveD0iMCAwIDIwIDIwIiB2ZXJzaW9uPSIxLjEiIHhtbG5zPSJodHRwOi8vd3d3LnczLm9yZy8yMDAwL3N2ZyIgeG1sbnM6eGxpbms9Imh0dHA6Ly93d3cudzMub3JnLzE5OTkveGxpbmsiIHhtbDpzcGFjZT0icHJlc2VydmUiIHhtbG5zOnNlcmlmPSJodHRwOi8vd3d3LnNlcmlmLmNvbS8iIHN0eWxlPSJmaWxsLXJ1bGU6ZXZlbm9kZDtjbGlwLXJ1bGU6ZXZlbm9kZDtzdHJva2UtbGluZWpvaW46cm91bmQ7c3Ryb2tlLW1pdGVybGltaXQ6MjsiPgogICAgPHBhdGggZD0iTTYuMDg1LDQuMjQ4TDkuMjU2LDcuNDExTDE1LjYzOCw3LjQ1OUMxNS44NDcsNy40ODkgMTYuMDY4LDcuNTM0IDE2LjMwNyw3LjYwMkMxNi41MjMsNy42NzMgMTYuNzA4LDcuNzQ3IDE2Ljg3MSw3LjgyNUMxNi45MDYsOC4xNzMgMTYuOTE3LDguNTI1IDE2LjkwMSw4Ljg4QzE2Ljg4Nyw5LjIwOCAxNi44NDgsOS41NDYgMTYuNzgxLDkuODk3QzE2LjY3NCwxMC40NSAxNi41MTMsMTAuOTggMTYuMzE2LDExLjQ5NUMxNi43NzgsMTEuMzU3IDE3LjE3LDExLjEzNiAxNy41MTEsMTAuODU0QzE4LjE2NSwxMC4zMTIgMTguNjY2LDkuNjY4IDE4Ljg2Nyw4LjgyNEMxOC45MjEsOC41NzQgMTguOTUzLDguMzMzIDE4Ljk3LDguMDk5TDE4Ljk3LDQuNTc3QzE4LjkyMiwzLjk5NyAxOC43NjMsMy40NTMgMTguNDk2LDIuOTQyQzE4LjI4NCwyLjU4NiAxOC4wMDMsMi4yNCAxNy42NTUsMS45MDdDMTYuOTQzLDEuMjk3IDE2LjA0NSwxLjAzMiAxNS4zNDksMC45ODlMOS4yMzcsMC45ODlMNi4wODUsNC4yNDhaIiBzdHlsZT0iZmlsbDp3aGl0ZTsiLz4KICAgIDxnIHRyYW5zZm9ybT0ibWF0cml4KC0xLDAsMCwtMSwxOS45NTc4LDIwLjAwMDcpIj4KICAgICAgICA8cGF0aCBkPSJNNi4wODUsNC4yNDhMOS4yNTYsNy40MTFMMTUuNjM4LDcuNDU5QzE1Ljg0Nyw3LjQ4OSAxNi4wNjgsNy41MzQgMTYuMzA3LDcuNjAyQzE2LjUyMyw3LjY3MyAxNi43MDgsNy43NDcgMTYuODcxLDcuODI1QzE2LjkwNiw4LjE3MyAxNi45MTcsOC41MjUgMTYuOTAxLDguODhDMTYuODg3LDkuMjA4IDE2Ljg0OCw5LjU0NiAxNi43ODEsOS44OTdDMTYuNjc0LDEwLjQ1IDE2LjUxMywxMC45OCAxNi4zMTYsMTEuNDk1QzE2Ljc3OCwxMS4zNTcgMTcuMTcsMTEuMTM2IDE3LjUxMSwxMC44NTRDMTguMTY1LDEwLjMxMiAxOC42NjYsOS42NjggMTguODY3LDguODI0QzE4LjkyMSw4LjU3NCAxOC45NTMsOC4zMzMgMTguOTcsOC4wOTlMMTguOTcsNC41NzdDMTguOTIyLDMuOTk3IDE4Ljc2MywzLjQ1MyAxOC40OTYsMi45NDJDMTguMjg0LDIuNTg2IDE4LjAwMywyLjI0IDE3LjY1NSwxLjkwN0MxNi45NDMsMS4yOTcgMTYuMDQ1LDEuMDMyIDE1LjM0OSwwLjk4OUw5LjIzNywwLjk4OUw2LjA4NSw0LjI0OFoiIHN0eWxlPSJmaWxsOndoaXRlOyIvPgogICAgPC9nPgo8L3N2Zz4K';

    /**
     * Required capability.
     *
     * @var string
     */
    private $capability = 'manage_options';

    /**
     * Title ids of the field rows currently open (see field_open()).
     *
     * @var string[]
     */
    private static $open_fields = array();

    /**
     * Running number for field title ids.
     *
     * @var int
     */
    private static $field_seq = 0;

    /**
     * Register functions.
     *
     * @return void
     */
    public function register() {
        // On init, not now: the theme, which may filter it, loads later.
        $this->action( 'init', 'set_capability', 1 );
        // Priority 9: the top-level menu must exist before any submenu
        // (Settings, Scheduled Tasks, Tags, Logs) attaches to it.
        $this->action( 'admin_menu', 'add_page', 9 );
        $this->action( 'admin_enqueue_scripts', 'assets' );
        $this->action( 'admin_body_class', 'body_class' );
        $this->ajax( 'rule_toggle', 'ajax_toggle' );
        $this->ajax( 'rule_save', 'ajax_save' );
    }

    /**
     * Read the filterable capability of this screen.
     *
     * @since 2.1.3
     *
     * @return void
     */
    public function set_capability() {
        $this->capability = $this->do_filter( 'manage_options_capability', 'manage_options' );
    }

    /**
     * Add the rules submenu page.
     *
     * @return void
     */
    public function add_page() {
        // Primary plugin menu: the Republish Rules screen.
        $hook = add_menu_page(
            \__( 'Republish Rules', 'wp-auto-republish' ),
            \__( 'RevivePress', 'wp-auto-republish' ),
            $this->capability,
            'revivepress',
            array($this, 'render'),
            self::MENU_ICON,
            100
        );
        // Save/import and one-shot actions run while this screen loads,
        // before any output (they redirect).
        if ( $hook ) {
            $this->action( 'load-' . $hook, 'handle_actions' );
        }
        // add_menu_page() auto-creates a first submenu whose label repeats the
        // top-level title ("RevivePress > RevivePress"). Re-registering the
        // same slug as a submenu replaces that duplicate label with "Dashboard"
        // while the top-level item keeps the brand name.
        add_submenu_page(
            'revivepress',
            \__( 'Republish Rules', 'wp-auto-republish' ),
            \__( 'Dashboard', 'wp-auto-republish' ),
            $this->capability,
            'revivepress',
            array($this, 'render')
        );
    }

    /**
     * Scope the UI styles to this screen.
     *
     * @param string $classes Body classes.
     *
     * @return string
     */
    public function body_class( $classes ) {
        if ( $this->is_screen() ) {
            $classes .= ' rvp-rules-page';
        }
        return $classes;
    }

    /**
     * Whether the current request is this screen.
     *
     * @return bool
     */
    private function is_screen() {
        return \is_admin() && isset( $_GET['page'] ) && 'revivepress' === $_GET['page'];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    }

    /**
     * Redirect back to the Rules screen with extra query args, then stop.
     *
     * @param array $args Query args appended after `page=revivepress`.
     *
     * @return void
     */
    private function redirect( array $args = array() ) {
        wp_safe_redirect( \add_query_arg( array(
            'page' => 'revivepress',
        ) + $args, \admin_url( 'admin.php' ) ) );
        exit;
    }

    /**
     * Nonced URL for a one-shot rule action (toggle, delete, duplicate, export).
     *
     * The nonce action is `rvp_rule_{$action}_{$rule_id}`, which is what
     * handle_actions() verifies.
     *
     * @param string $action  Action slug.
     * @param int    $rule_id Rule ID.
     *
     * @return string Unescaped URL.
     */
    private static function action_url( $action, $rule_id ) {
        $rule_id = (int) $rule_id;
        return \wp_nonce_url( \admin_url( 'admin.php?page=revivepress&rvp_action=' . $action . '&rule=' . $rule_id ), 'rvp_rule_' . $action . '_' . $rule_id );
    }

    /**
     * Formatted next run of a rule, or '' when nothing is scheduled.
     *
     * @param int $rule_id Rule ID.
     *
     * @return string
     */
    private static function next_run_label( $rule_id ) {
        $row = ScheduleStore::row( 'rule', (int) $rule_id );
        return ( $row && (int) $row['run_at_gmt'] > 0 ? \wp_date( Clock::display_format(), (int) $row['run_at_gmt'] ) : '' );
    }

    /**
     * Read the posted builder form (shared by the AJAX and non-JS save paths).
     *
     * @return array array( unslashed rvp_rule array, rule ID ).
     */
    private function posted_rule() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- callers verify the nonce; persist() sanitizes per field.
        $raw = ( isset( $_POST['rvp_rule'] ) && is_array( $_POST['rvp_rule'] ) ? \wp_unslash( $_POST['rvp_rule'] ) : array() );
        $rule_id = ( isset( $_POST['rule_id'] ) ? (int) $_POST['rule_id'] : 0 );
        // phpcs:enable
        return array($raw, $rule_id);
    }

    /**
     * Enqueue the rule builder assets.
     *
     * @param string $hook_suffix Current admin page.
     *
     * @return void
     */
    public function assets( $hook_suffix ) {
        // Exact match: every sibling screen's hook suffix also contains
        // "page_revivepress" (revivepress_page_revivepress-settings, ...), so a
        // substring test would load the rule builder on all of them.
        if ( 'toplevel_page_revivepress' !== (string) $hook_suffix ) {
            return;
        }
        // The Freemius activation screen has the same hook suffix, and none of
        // the shared assets (Base\Enqueue skips it too).
        if ( revivepress_fs()->is_activation_mode() && revivepress_fs()->is_activation_page() ) {
            return;
        }
        // File-mtime cache buster so JS fixes reach browsers immediately.
        $js_ver = (string) @filemtime( REVIVEPRESS_PATH . 'assets/js/rules-page.min.js' );
        // phpcs:ignore WordPress.PHP.NoSilencedErrors
        \wp_enqueue_style( 'revivepress-select2' );
        \wp_enqueue_style( 'revivepress-styles' );
        \wp_enqueue_script( 'revivepress-select2' );
        \wp_enqueue_script( 'revivepress-admin' );
        \wp_enqueue_script(
            'revivepress',
            REVIVEPRESS_URL . 'assets/js/rules-page.min.js',
            // revivepress-dialog is declared, not merely enqueued above: the
            // delete and import confirmations call window.rvpDialog, so it has
            // to be printed before this file rather than in whatever order.
            array(
                'jquery',
                'revivepress-select2',
                'revivepress-dialog',
                'wp-api-fetch',
                'revivepress-conditions'
            ),
            ( $js_ver ? $js_ver : REVIVEPRESS_VERSION ),
            true
        );
        // Strings with a translators comment are set here, not inside the array:
        // the free build's code printer drops comments on array items.
        /* translators: %s: number of enabled (live) rules. */
        $live_format = \__( '%s live', 'wp-auto-republish' );
        /* translators: %s: rule name from the file being imported. */
        $import_confirm = \__( 'Import “%s” as a new rule? It is created disabled so you can review it first.', 'wp-auto-republish' );
        /* translators: %s: number of posts picked on each run. */
        $nav_per_run = \__( '%s per run', 'wp-auto-republish' );
        /* translators: %s: number of social accounts selected for the rule (2 or more). */
        $nav_accounts = \__( '%s accounts', 'wp-auto-republish' );
        \wp_localize_script( 'revivepress', 'rvpRulesL10n', array(
            'ajaxurl'  => \admin_url( 'admin-ajax.php' ),
            'security' => \wp_create_nonce( 'rvp_admin_nonce' ),
            'api'      => array(
                'root'  => \esc_url_raw( \get_rest_url() ),
                'nonce' => \wp_create_nonce( 'wp_rest' ),
            ),
            'i18n'     => array(
                'no_runs'             => \__( 'No upcoming runs', 'wp-auto-republish' ),
                'not_scheduled'       => \__( 'Not scheduled', 'wp-auto-republish' ),
                'next_label'          => \__( 'Next:', 'wp-auto-republish' ),
                'enabled'             => \__( 'Enabled', 'wp-auto-republish' ),
                'disabled'            => \__( 'Disabled', 'wp-auto-republish' ),
                'error'               => \__( 'Something went wrong. Please try again.', 'wp-auto-republish' ),
                'dismiss'             => \__( 'Dismiss this notice.', 'wp-auto-republish' ),
                'confirm'             => \__( 'Delete this rule? Its schedule is removed with it.', 'wp-auto-republish' ),
                'confirm_title'       => \__( 'Delete rule?', 'wp-auto-republish' ),
                'import_title'        => \__( 'Import rule?', 'wp-auto-republish' ),
                'import_btn'          => \__( 'Import', 'wp-auto-republish' ),
                'name_required'       => \__( 'Give this rule a name before saving.', 'wp-auto-republish' ),
                'ai_drafting'         => \__( 'Building your rule…', 'wp-auto-republish' ),
                'ai_refining'         => \__( 'Updating your rule…', 'wp-auto-republish' ),
                'ai_saving'           => \__( 'Creating your rule…', 'wp-auto-republish' ),
                'ai_describe'         => \__( 'Describe what the rule should do first.', 'wp-auto-republish' ),
                'ai_change'           => \__( 'Type the change you want first.', 'wp-auto-republish' ),
                'ai_you_asked'        => \__( 'You asked:', 'wp-auto-republish' ),
                'types_required'      => \__( 'Select at least one post type — otherwise no posts can be picked.', 'wp-auto-republish' ),
                'live_format'         => $live_format,
                'saving'              => \__( 'Saving…', 'wp-auto-republish' ),
                'save_rule'           => \__( 'Save Rule', 'wp-auto-republish' ),
                'duplicate_rule'      => \__( 'Duplicate', 'wp-auto-republish' ),
                'delete_rule'         => \__( 'Delete', 'wp-auto-republish' ),
                'run_now_title'       => \__( 'Republish now?', 'wp-auto-republish' ),
                'run_now'             => \__( 'Republish now', 'wp-auto-republish' ),
                'start_date_required' => \__( 'Pick a start date for this schedule.', 'wp-auto-republish' ),
                'past_start_date'     => \__( 'Start date and time cannot be in the past.', 'wp-auto-republish' ),
                'on_date_required'    => \__( 'Pick a date for this schedule.', 'wp-auto-republish' ),
                'past_on_date'        => \__( 'Selected date and time cannot be in the past.', 'wp-auto-republish' ),
                'end_on_required'     => \__( 'Select an end date.', 'wp-auto-republish' ),
                'import_confirm'      => $import_confirm,
                'import_invalid'      => \__( 'That file is not valid JSON.', 'wp-auto-republish' ),
                'import_wrong_format' => \__( 'That file is not a RevivePress rule export.', 'wp-auto-republish' ),
                'import_unreadable'   => \__( 'That file could not be read.', 'wp-auto-republish' ),
                'import_untitled'     => \__( 'Imported rule', 'wp-auto-republish' ),
                'age_range'           => \__( 'The maximum post age must be more than the minimum age, or no post can match.', 'wp-auto-republish' ),
                'age_before'          => \__( 'The “Exclude published before” date is too recent for the minimum post age, so no post can match.', 'wp-auto-republish' ),
                'past_end_date'       => \__( 'End date cannot be in the past.', 'wp-auto-republish' ),
                'nav_off'             => \__( 'Off', 'wp-auto-republish' ),
                'nav_no_types'        => \__( 'No post types', 'wp-auto-republish' ),
                'nav_per_run'         => $nav_per_run,
                'nav_all_per_run'     => \__( 'all eligible per run', 'wp-auto-republish' ),
                'nav_evergreen'       => \__( 'Evergreen picks', 'wp-auto-republish' ),
                'nav_no_accounts'     => \__( 'No accounts', 'wp-auto-republish' ),
                'nav_account'         => \__( '1 account', 'wp-auto-republish' ),
                'nav_accounts'        => $nav_accounts,
            ),
        ) );
    }

    /**
     * Handle the non-AJAX save/import and one-shot rule actions.
     *
     * Runs on `load-{$hook_suffix}` of this screen. Every action carries its
     * own nonce; one-shot actions are nonced per rule (see action_url()).
     *
     * @return void
     */
    public function handle_actions() {
        if ( !\current_user_can( $this->capability ) ) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified per-action below.
        $nonce = ( isset( $_REQUEST['_wpnonce'] ) ? \sanitize_text_field( \wp_unslash( $_REQUEST['_wpnonce'] ) ) : '' );
        $action = ( isset( $_REQUEST['rvp_action'] ) ? \sanitize_key( \wp_unslash( $_REQUEST['rvp_action'] ) ) : '' );
        $rule_id = ( isset( $_GET['rule'] ) ? (int) $_GET['rule'] : 0 );
        // phpcs:enable
        if ( 'save' === $action ) {
            if ( \wp_verify_nonce( $nonce, 'rvp_rule_save' ) ) {
                $this->save();
            }
            $this->redirect( array(
                'error' => 'expired',
            ) );
        }
        if ( 'import' === $action ) {
            if ( \wp_verify_nonce( $nonce, 'rvp_rule_import' ) ) {
                $this->import();
            }
            $this->redirect( array(
                'error' => 'expired',
            ) );
        }
        if ( 'use_template' === $action ) {
            if ( \wp_verify_nonce( $nonce, 'rvp_rule_use_template' ) ) {
                $this->use_template();
            }
            $this->redirect( array(
                'error' => 'expired',
            ) );
        }
        if ( 'run_now' === $action ) {
            if ( \wp_verify_nonce( $nonce, 'rvp_rule_run_now' ) ) {
                $this->run_now();
            }
            $this->redirect( array(
                'error' => 'expired',
            ) );
        }
        $one_shot = in_array( $action, array(
            'toggle',
            'delete',
            'duplicate',
            'export'
        ), true );
        // A link to a rule deleted since the page was rendered (another tab
        // or admin): say so on the list. Edit links otherwise opened a blank
        // builder that created a NEW rule on save, and one-shot actions did
        // nothing or reported a success ("Rule updated.").
        if ( $rule_id && ($one_shot || '' === $action) && !RuleStore::get( $rule_id ) ) {
            $this->redirect( array(
                'error' => 'missing',
            ) );
        }
        // One-shot actions; the method name matches the action slug.
        if ( !$one_shot ) {
            return;
        }
        if ( !$rule_id ) {
            return;
        }
        if ( !\wp_verify_nonce( $nonce, 'rvp_rule_' . $action . '_' . $rule_id ) ) {
            $this->redirect( array(
                'error' => 'expired',
            ) );
        }
        $this->{$action}( $rule_id );
        if ( 'toggle' === $action ) {
            // Drop the one-shot action URL so a reload cannot toggle again.
            $this->redirect( array(
                'toggled' => 1,
            ) );
        }
    }

    /**
     * The message after "Republish now": which post goes out, and when.
     *
     * @since 2.1.3
     *
     * @param int $count Posts the run queued.
     * @param int $first First queued post ID.
     * @param int $until Latest queued run time (UTC timestamp).
     * @param int $rule_id Rule that ran, for the reason it picked no post.
     *
     * @return string
     */
    private static function ran_message(
        $count,
        $first,
        $until,
        $rule_id = 0
    ) {
        if ( $count < 1 ) {
            $rule = ( $rule_id ? RuleStore::get( $rule_id ) : null );
            $reason = ( $rule ? RuleEngine::empty_reason( $rule ) : '' );
            if ( '' !== $reason ) {
                /* translators: %s: why no post was picked, e.g. "No post is older than 6 months yet." */
                return \sprintf( \__( 'The rule ran, but nothing was republished. %s', 'wp-auto-republish' ), self::empty_reason_text( $reason, RuleStore::decode_config( $rule ) ) );
            }
            return \__( 'The rule ran, but no post matches it yet, so nothing was republished.', 'wp-auto-republish' );
        }
        $what = self::quoted_posts( $first, $count );
        // The rule's random delay can spread the posts over the next hours.
        if ( $until > Clock::now() + 2 * MINUTE_IN_SECONDS ) {
            /* translators: 1: quoted post title, e.g. “Old post” or “Old post” and 2 more posts; 2: date and time. */
            return \sprintf( \__( 'Republishing %1$s. With this rule\'s random delay, it can take until %2$s.', 'wp-auto-republish' ), $what, Clock::utc_to_local( $until, \get_option( 'date_format' ) . ' @ ' . \get_option( 'time_format' ) ) );
        }
        /* translators: %s: quoted post title, e.g. “Old post” or “Old post” and 2 more posts. */
        return \sprintf( \__( 'Republishing %s now. The new date shows within a minute or two.', 'wp-auto-republish' ), $what );
    }

    /**
     * “Title”, or “Title” and N more posts.
     *
     * @since 2.1.3
     *
     * @param int $post_id First post ID.
     * @param int $count   Number of posts.
     *
     * @return string Plain text.
     */
    private static function quoted_posts( $post_id, $count ) {
        $title = ( $post_id ? \wp_strip_all_tags( \get_the_title( $post_id ) ) : '' );
        $title = ( '' === $title ? \__( '(no title)', 'wp-auto-republish' ) : $title );
        if ( $count > 1 ) {
            /* translators: 1: post title, 2: number of other posts. */
            return \sprintf( \_n(
                '“%1$s” and %2$d more post',
                '“%1$s” and %2$d more posts',
                $count - 1,
                'wp-auto-republish'
            ), $title, $count - 1 );
        }
        /* translators: %s: post title. */
        return \sprintf( \__( '“%s”', 'wp-auto-republish' ), $title );
    }

    /**
     * After a rule is turned on from a ready-made template: a panel (not a
     * toast, which closes by itself) with its first run, the post it picks
     * next and a button to republish that post right away.
     *
     * @since 2.1.3
     *
     * @return void
     */
    private static function render_started_panel() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
        $rule = ( isset( $_GET['started'] ) ? RuleStore::get( (int) $_GET['started'] ) : null );
        if ( !$rule ) {
            return;
        }
        $rule_id = (int) $rule['rule_id'];
        $config = RuleStore::sanitize_config( RuleStore::decode_config( $rule ) );
        $count = ( isset( $config['number_posts'] ) ? (int) $config['number_posts'] : 1 );
        $next = self::next_run_label( $rule_id );
        try {
            $picks = \RevivePress\AI\Abilities\Helpers::select_posts( $config, \max( 1, \min( 3, $count ) ), $rule_id );
        } catch ( \Throwable $e ) {
            $picks = array();
        }
        $lines = array();
        if ( '' !== $next ) {
            /* translators: %s: date and time. */
            $lines[] = \sprintf( \__( 'First republish: %s.', 'wp-auto-republish' ), $next );
        }
        if ( $picks ) {
            $what = self::quoted_posts( $picks[0], \count( $picks ) );
            if ( 'rand' === $config['orderby'] ) {
                /* translators: %s: quoted post title, e.g. “Old post” or “Old post” and 2 more posts. */
                $lines[] = \sprintf( \__( 'It picks at random, for example %s.', 'wp-auto-republish' ), $what );
            } else {
                /* translators: %s: quoted post title, e.g. “Old post” or “Old post” and 2 more posts. */
                $lines[] = \sprintf( \__( 'Next up: %s.', 'wp-auto-republish' ), $what );
            }
        } else {
            $lines[] = \__( 'No post matches it yet, so it waits until one does.', 'wp-auto-republish' );
        }
        ?>
		<div class="rvp-notice rvp-notice--success rvp-started" role="status">
			<strong>
				<?php 
        /* translators: %s: rule name. */
        echo \esc_html( \sprintf( \__( '“%s” is on', 'wp-auto-republish' ), $rule['name'] ) );
        ?>
			</strong>
			<p><?php 
        echo \esc_html( \implode( ' ', $lines ) );
        ?></p>
			<div class="rvp-started__actions">
				<?php 
        if ( $picks ) {
            ?>
					<form method="post" action="<?php 
            echo \esc_url( \admin_url( 'admin.php?page=revivepress' ) );
            ?>">
						<?php 
            \wp_nonce_field( 'rvp_rule_run_now' );
            ?>
						<input type="hidden" name="rvp_action" value="run_now" />
						<input type="hidden" name="rule_id" value="<?php 
            echo \esc_attr( (string) $rule_id );
            ?>" />
						<button type="submit" class="button button-primary rvp-btn rvp-btn--primary"><span class="dashicons dashicons-update"></span><?php 
            \esc_html_e( 'Republish now', 'wp-auto-republish' );
            ?></button>
					</form>
				<?php 
        }
        ?>
				<a class="button rvp-btn" href="<?php 
        echo \esc_url( \admin_url( 'admin.php?page=revivepress&rule=' . $rule_id ) );
        ?>"><?php 
        \esc_html_e( 'Review or change it', 'wp-auto-republish' );
        ?></a>
			</div>
		</div>
		<?php 
    }

    /**
     * Warn when RevivePress background tasks are still waiting well after
     * their due time: WP-Cron is not running them, so republishing is late
     * (a quiet site) or never happens (WP-Cron off with no server cron).
     *
     * @since 2.1.3
     *
     * @return void
     */
    private static function render_queue_warning() {
        $late = \RevivePress\Engine\Scheduler::late_tasks( HOUR_IN_SECONDS, 20 );
        if ( $late < 1 ) {
            return;
        }
        $count = ( $late >= 20 ? \__( '20 or more', 'wp-auto-republish' ) : \number_format_i18n( $late ) );
        $text = \sprintf( 
            /* translators: %s: number of tasks, e.g. "3" or "20 or more". */
            \_n(
                '%s background task is more than an hour overdue.',
                '%s background tasks are more than an hour overdue.',
                \min( $late, 20 ),
                'wp-auto-republish'
            ),
            $count
         ) . ' ';
        if ( \defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
            $text .= \__( 'WP-Cron is turned off on this site (DISABLE_WP_CRON), and nothing else is running it. Ask your host to set up a server cron job that requests wp-cron.php every 5 minutes.', 'wp-auto-republish' );
        } else {
            $text .= \__( 'WordPress runs them only when someone visits your site, so on a quiet site republishing waits for the next visit. A server cron job that requests wp-cron.php every 5 minutes keeps it on time.', 'wp-auto-republish' );
        }
        ?>
		<div class="rvp-notice rvp-notice--warning" role="alert">
			<strong><?php 
        \esc_html_e( 'Scheduled republishing is running late', 'wp-auto-republish' );
        ?></strong>
			<p>
				<?php 
        echo \esc_html( $text );
        ?>
				<a href="<?php 
        echo \esc_url( \RevivePress\Helpers\Docs::url( 'help/troubleshooting/#4-is-the-background-queue-running' ) );
        ?>" target="_blank" rel="noopener noreferrer"><?php 
        \esc_html_e( 'How to fix it', 'wp-auto-republish' );
        ?></a>
			</p>
		</div>
		<?php 
    }

    /**
     * The "which post would it pick" line of a ready-made rule card, run
     * through the engine's own Selector, so it matches a real run. Random
     * rules show an example; a template that matches nothing says so.
     *
     * @since 2.1.3
     *
     * @param string $key Template key.
     *
     * @return string Escaped HTML, empty when the template is unknown.
     */
    private static function template_pick_line( $key ) {
        $template = RuleTemplates::get( $key );
        if ( !$template ) {
            return '';
        }
        $config = $template['config'];
        $count = ( isset( $config['number_posts'] ) ? (int) $config['number_posts'] : 1 );
        // Kept for a few minutes: on a site with many thousands of posts each
        // of these queries can take a second, and there is one per card.
        $cache = \get_transient( 'rvp_template_picks' );
        $cache = ( \is_array( $cache ) ? $cache : array() );
        if ( isset( $cache[$key] ) ) {
            $picks = (array) $cache[$key];
        } else {
            try {
                $picks = \RevivePress\AI\Abilities\Helpers::select_posts( $config, \max( 1, \min( 3, $count ) ) );
            } catch ( \Throwable $e ) {
                return '';
            }
            // "Nothing yet" is quick to find and must not outlast a new post.
            if ( !empty( $picks ) ) {
                $cache[$key] = \array_map( 'intval', $picks );
                \set_transient( 'rvp_template_picks', $cache, 5 * MINUTE_IN_SECONDS );
            }
        }
        if ( empty( $picks ) ) {
            return '<span class="rvp-quickstart__pick rvp-quickstart__pick--none"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span>' . \esc_html__( 'No matching posts yet', 'wp-auto-republish' ) . '</span></span>';
        }
        $title = \wp_strip_all_tags( \get_the_title( $picks[0] ) );
        if ( '' === $title ) {
            $title = \__( '(no title)', 'wp-auto-republish' );
        }
        $more = \count( $picks ) - 1;
        if ( $more > 0 ) {
            /* translators: 1: post title, 2: number of other posts. */
            $title = \sprintf( \_n(
                '%1$s and %2$d more',
                '%1$s and %2$d more',
                $more,
                'wp-auto-republish'
            ), $title, $more );
        }
        if ( 'rand' === $config['orderby'] ) {
            /* translators: %s: post title, e.g. "How to grow tomatoes". */
            $label = \__( 'For example: %s', 'wp-auto-republish' );
        } else {
            /* translators: %s: next post title, or next republish date and time. */
            $label = \__( 'Next: %s', 'wp-auto-republish' );
        }
        return '<span class="rvp-quickstart__pick"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span class="truncate">' . \esc_html( \sprintf( $label, $title ) ) . '</span></span>';
    }

    /**
     * Create an enabled rule from a template in one click (the empty
     * Rules screen), then return to the list, which names its first run.
     *
     * The template goes through the same sanitizer and rule limit as a rule
     * saved in the builder.
     *
     * @since 2.1.3
     *
     * @return void
     */
    private function use_template() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_actions().
        $key = ( isset( $_POST['template'] ) ? \sanitize_key( \wp_unslash( $_POST['template'] ) ) : '' );
        $template = RuleTemplates::get( $key );
        if ( !$template ) {
            $this->redirect( array(
                'error' => 'template',
            ) );
        }
        if ( !RuleStore::can_create_rules() ) {
            $this->redirect( array(
                'error' => 'limit',
            ) );
        }
        $rule_id = RuleStore::create( $template['name'], $template['config'], true );
        if ( !$rule_id ) {
            $this->redirect( array(
                'error' => 'template',
            ) );
        }
        if ( Config::is_enabled( $template['config']['schedule'] ) ) {
            ( new Manager() )->enable(
                'rule',
                $rule_id,
                $template['config']['schedule'],
                'rule'
            );
        }
        $this->redirect( array(
            'started' => $rule_id,
        ) );
    }

    /**
     * Run an enabled rule once, right now ("Republish now" after a rule is
     * turned on), through the same engine path as a scheduled run: the
     * daily limit, the run count and the next scheduled run all apply.
     *
     * @since 2.1.3
     *
     * @return void
     */
    private function run_now() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_actions().
        $rule_id = ( isset( $_POST['rule_id'] ) ? \absint( \wp_unslash( $_POST['rule_id'] ) ) : 0 );
        $rule = ( $rule_id ? RuleStore::get( $rule_id ) : null );
        if ( !$rule ) {
            $this->redirect( array(
                'error' => 'missing',
            ) );
        }
        if ( 1 !== (int) $rule['enabled'] ) {
            $this->redirect( array(
                'error' => 'run_off',
            ) );
        }
        $result = RuleEngine::run_now( $rule_id );
        if ( !$result['ran'] ) {
            $this->redirect( array(
                'error' => ( 'running' === $result['reason'] ? 'run_busy' : 'run_skipped' ),
            ) );
        }
        $first = ( $result['queued'] ? $result['queued'][0] : null );
        $last = 0;
        foreach ( $result['queued'] as $row ) {
            $last = \max( $last, (int) $row['run_at_gmt'] );
        }
        $this->redirect( array(
            'ran'   => $rule_id,
            'posts' => \count( $result['queued'] ),
            'first' => ( $first ? (int) $first['object_id'] : 0 ),
            'until' => $last,
        ) );
    }

    /**
     * Create or update a rule from the builder form (non-JS path).
     *
     * @return void
     */
    private function save() {
        list( $raw, $rule_id ) = $this->posted_rule();
        $result = $this->persist( $raw, $rule_id );
        if ( $result['ok'] ) {
            $this->redirect( ( $result['enabled'] && !$result['scheduled'] ? array(
                'error' => 'no_run',
            ) : array(
                'saved' => 1,
            ) ) );
        }
        // Send the user back to the editor they came from: the existing rule,
        // or a blank builder when a new rule was rejected for its name.
        $code = ( isset( $result['error_code'] ) ? $result['error_code'] : 'name' );
        $back = array(
            'error' => $code,
        );
        if ( $result['rule_id'] ) {
            $back['rule'] = $result['rule_id'];
        } elseif ( 'name' === $code ) {
            $back['add'] = 1;
        }
        $this->redirect( $back );
    }

    /**
     * AJAX: save the builder form without leaving the editor.
     *
     * @return void
     */
    public function ajax_save() {
        $this->verify_nonce();
        if ( !\current_user_can( $this->capability ) ) {
            $this->error();
        }
        list( $raw, $rule_id ) = $this->posted_rule();
        $result = $this->persist( $raw, $rule_id );
        if ( !$result['ok'] ) {
            $this->error( $result['error'] );
        }
        $rule_id = (int) $result['rule_id'];
        $rule = RuleStore::get( $rule_id );
        $this->success( array(
            'rule_id'       => $rule_id,
            'created'       => (bool) $result['created'],
            'name'          => ( $rule ? (string) $rule['name'] : '' ),
            'enabled'       => ( $rule ? (bool) $rule['enabled'] : false ),
            'next_run'      => self::next_run_label( $rule_id ),
            'message'       => self::saved_message( $result ),
            'planned'       => !$result['enabled'] || $result['scheduled'],
            'duplicate_url' => ( RuleStore::can_create_rules() ? self::action_url( 'duplicate', $rule_id ) : \admin_url( 'admin.php?page=revivepress&add=1' ) ),
            'delete_url'    => self::action_url( 'delete', $rule_id ),
            'edit_url'      => \admin_url( 'admin.php?page=revivepress&rule=' . $rule_id ),
        ) );
    }

    /**
     * The message after saving a rule. Says so when no run is planned, so a
     * rule that does nothing is never reported as scheduled.
     *
     * @since 2.1.3
     *
     * @param array $result Result of persist().
     *
     * @return string
     */
    private static function saved_message( array $result ) {
        if ( !$result['enabled'] ) {
            return ( $result['created'] ? \__( 'Rule created, but it is turned off. Turn it on to start republishing.', 'wp-auto-republish' ) : \__( 'Rule saved. It is turned off, so it does not run.', 'wp-auto-republish' ) );
        }
        if ( !$result['scheduled'] ) {
            return \__( 'Rule saved, but no run is planned: its schedule has no date left. Pick a later date.', 'wp-auto-republish' );
        }
        return ( $result['created'] ? \__( 'Rule created and scheduled.', 'wp-auto-republish' ) : \__( 'Rule saved and scheduled.', 'wp-auto-republish' ) );
    }

    /**
     * Shared persistence for the AJAX and non-JS save paths.
     *
     * Validates the name, enforces the free-tier rule limit on creation,
     * stores the sanitized config and re-arms the rule's schedule.
     *
     * @param array $raw     Unslashed rvp_rule array.
     * @param int   $rule_id Existing rule ID (0 = create).
     *
     * @return array {
     *     @type bool   $ok         Whether the rule was stored.
     *     @type int    $rule_id    Stored (or attempted) rule ID.
     *     @type bool   $created    Whether a new rule was created.
     *     @type bool   $enabled    Requested enabled state.
     *     @type bool   $scheduled  Whether a run is planned (success only).
     *     @type string $error      Message on failure.
     *     @type string $error_code name|limit|store on failure.
     * }
     */
    private function persist( array $raw, $rule_id ) {
        $name = ( isset( $raw['name'] ) ? sanitize_text_field( $raw['name'] ) : '' );
        $enabled = !empty( $raw['enabled'] );
        $rule_id = (int) $rule_id;
        $fail = function ( $code, $message, $id ) use($enabled) {
            return array(
                'ok'         => false,
                'error'      => $message,
                'error_code' => $code,
                'rule_id'    => $id,
                'created'    => false,
                'enabled'    => $enabled,
            );
        };
        if ( '' === $name ) {
            return $fail( 'name', \__( 'Please give this rule a name before saving.', 'wp-auto-republish' ), $rule_id );
        }
        $config = RuleStore::sanitize_config( ( isset( $raw['config'] ) && is_array( $raw['config'] ) ? $raw['config'] : array() ) );
        $config['schedule'] = Config::from_request( ( isset( $raw['schedule'] ) && is_array( $raw['schedule'] ) ? $raw['schedule'] : array() ) );
        $created = false;
        $stored = ( $rule_id ? RuleStore::get( $rule_id ) : null );
        if ( $stored ) {
            $fields = array(
                'name'    => RuleStore::sanitize_name( $name ),
                'enabled' => ( $enabled ? 1 : 0 ),
            );
            // A changed schedule is a new series: "End after N runs" counts
            // from zero again, as it does for a post's own schedule.
            if ( Config::starts_new_series( RuleStore::schedule_from_config( RuleStore::decode_config( $stored ) ), $config['schedule'] ) ) {
                $fields['occurrences'] = 0;
            }
            RuleStore::update( $rule_id, $fields );
            RuleStore::save_config( $rule_id, $config );
        } else {
            // License limit (Free = 1 rule, Premium = unlimited). Creating
            // is blocked server-side; editing an existing rule is not.
            if ( !RuleStore::can_create_rules() ) {
                return $fail( 'limit', \__( 'The free version allows exactly one Republish Rule. Upgrade to Premium to create unlimited rules.', 'wp-auto-republish' ), 0 );
            }
            $rule_id = RuleStore::create( $name, $config, $enabled );
            $created = true;
            if ( !$rule_id ) {
                return $fail( 'store', \__( 'The rule could not be saved to the database. Please try again.', 'wp-auto-republish' ), 0 );
            }
        }
        // Re-arm the rule's durable schedule.
        $manager = new Manager();
        $scheduled = false;
        if ( $enabled && Config::is_enabled( $config['schedule'] ) ) {
            // Null when the schedule has no run left, such as only past dates.
            $scheduled = (bool) $manager->enable(
                'rule',
                $rule_id,
                $config['schedule'],
                'rule'
            );
        } else {
            $manager->disable( 'rule', $rule_id );
        }
        return array(
            'ok'        => true,
            'rule_id'   => (int) $rule_id,
            'created'   => $created,
            'enabled'   => $enabled,
            'scheduled' => $scheduled,
        );
    }

    /**
     * Flip a rule's enabled state and arm/disarm its schedule (also the
     * AJAX handler's core).
     *
     * @param int $rule_id Rule ID.
     *
     * @return void
     */
    private function toggle( $rule_id ) {
        $rule = RuleStore::get( $rule_id );
        if ( !$rule ) {
            return;
        }
        $enabled = !(int) $rule['enabled'];
        RuleStore::update( $rule_id, array(
            'enabled' => ( $enabled ? 1 : 0 ),
        ) );
        $manager = new Manager();
        if ( $enabled ) {
            $manager->enable(
                'rule',
                $rule_id,
                null,
                'rule'
            );
        } else {
            $manager->disable( 'rule', $rule_id );
        }
    }

    /**
     * Delete a rule and return to the list.
     *
     * @param int $rule_id Rule ID.
     *
     * @return void
     */
    private function delete( $rule_id ) {
        if ( !RuleStore::get( $rule_id ) ) {
            return;
        }
        $this->do_action( 'rule_deleted', (int) $rule_id );
        RuleStore::delete( $rule_id );
        $this->redirect( array(
            'deleted' => 1,
        ) );
    }

    /**
     * Duplicate a rule (copies config, starts paused) and open the copy.
     *
     * @param int $rule_id Rule ID.
     *
     * @return void
     */
    private function duplicate( $rule_id ) {
        $rule = RuleStore::get( $rule_id );
        if ( !$rule ) {
            return;
        }
        // License limit (Free = 1 rule, Premium = unlimited).
        if ( !RuleStore::can_create_rules() ) {
            $this->redirect( array(
                'error' => 'limit',
            ) );
        }
        $new_id = RuleStore::create( 
            /* translators: %s: name of the rule being duplicated. */
            sprintf( \__( '%s (copy)', 'wp-auto-republish' ), $rule['name'] ),
            RuleStore::config( $rule_id ),
            false
         );
        $this->redirect( array(
            'rule'       => $new_id,
            'duplicated' => 1,
        ) );
    }

    /**
     * Stream one rule as a portable JSON download.
     *
     * @param int $rule_id Rule ID.
     *
     * @return void
     */
    private function export( $rule_id ) {
        $payload = RuleTransfer::export( $rule_id );
        $json = ( \is_wp_error( $payload ) ? false : \wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
        if ( false === $json ) {
            $this->redirect( array(
                'error' => 'export',
            ) );
        }
        $rule = RuleStore::get( (int) $rule_id );
        \nocache_headers();
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=' . RuleTransfer::filename( ( $rule ? $rule['name'] : '' ) ) );
        header( 'Content-Length: ' . strlen( $json ) );
        echo $json;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download, not markup.
        exit;
    }

    /**
     * Create a new rule from an uploaded export file.
     *
     * @return void
     */
    private function import() {
        // phpcs:disable WordPress.Security.ValidatedSanitizedInput -- tmp_name is checked with is_uploaded_file().
        $tmp = ( empty( $_FILES['rvp_rule_file']['tmp_name'] ) || !empty( $_FILES['rvp_rule_file']['error'] ) ? '' : \sanitize_text_field( \wp_unslash( $_FILES['rvp_rule_file']['tmp_name'] ) ) );
        // phpcs:enable
        if ( '' === $tmp || !\is_uploaded_file( $tmp ) ) {
            $this->redirect( array(
                'error' => 'import_file',
            ) );
        }
        $payload = RuleTransfer::parse( (string) \file_get_contents( $tmp ) );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $rule_id = ( \is_wp_error( $payload ) ? $payload : RuleTransfer::import( $payload ) );
        if ( \is_wp_error( $rule_id ) ) {
            // Importing creates a rule, so a free install at its limit lands on
            // the same upsell notice as the other creation paths.
            if ( 'revivepress_import_limit' === $rule_id->get_error_code() ) {
                $this->redirect( array(
                    'error' => 'limit',
                ) );
            }
            $this->redirect( array(
                'error'  => 'import',
                'reason' => \rawurlencode( $rule_id->get_error_message() ),
            ) );
        }
        // Land in the editor so the imported rule is reviewed before enabling.
        $this->redirect( array(
            'rule'     => (int) $rule_id,
            'imported' => 1,
        ) );
    }

    /**
     * AJAX: toggle a rule without a page reload.
     *
     * @return void
     */
    public function ajax_toggle() {
        $this->verify_nonce();
        if ( !\current_user_can( $this->capability ) ) {
            $this->error();
        }
        $rule_id = ( isset( $_REQUEST['rule_id'] ) ? (int) $_REQUEST['rule_id'] : 0 );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verify_nonce() above.
        if ( !RuleStore::get( $rule_id ) ) {
            $this->error( \__( 'Rule not found.', 'wp-auto-republish' ) );
        }
        $this->toggle( $rule_id );
        $rule = RuleStore::get( $rule_id );
        $row = ScheduleStore::row( 'rule', $rule_id );
        $planned = $row && \in_array( $row['state'], array(ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING), true );
        $message = \__( 'Rule disabled.', 'wp-auto-republish' );
        if ( $rule['enabled'] ) {
            $message = ( $planned ? \__( 'Rule enabled.', 'wp-auto-republish' ) : \__( 'Rule enabled, but no run is planned: its schedule has no date left. Pick a later date.', 'wp-auto-republish' ) );
        }
        $this->success( array(
            'enabled'  => (bool) $rule['enabled'],
            'next_run' => self::next_run_label( $rule_id ),
            'message'  => $message,
            'planned'  => !$rule['enabled'] || $planned,
        ) );
    }

    /**
     * Render the screen: rule list, builder (add/edit) or the free-tier upsell.
     *
     * @return void
     */
    public function render() {
        if ( !\current_user_can( $this->capability ) ) {
            return;
        }
        $editing = ( isset( $_GET['rule'] ) ? (int) $_GET['rule'] : 0 );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $adding = isset( $_GET['add'] );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        // Editing an existing rule is never restricted. Creating one is: show
        // the upsell up front rather than letting the builder be filled in and
        // only rejecting it on submit (persist() blocks it there regardless).
        if ( $adding && !$editing && !RuleStore::can_create_rules() ) {
            $this->render_upsell();
            return;
        }
        if ( $editing ) {
            $this->render_form( $editing );
            return;
        }
        if ( $adding ) {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended
            $mode = ( isset( $_GET['mode'] ) ? \sanitize_key( \wp_unslash( $_GET['mode'] ) ) : '' );
            $direct = isset( $_GET['ai_draft'] ) || isset( $_GET['template'] ) || isset( $_GET['error'] );
            // phpcs:enable
            if ( 'ai' === $mode ) {
                $this->render_ai_builder();
            } elseif ( 'scratch' === $mode || $direct ) {
                $this->render_form( 0 );
            } else {
                $this->render_start();
            }
            return;
        }
        $this->render_list();
    }

    /* ------------------------------------------------------------------ *
     * Shared markup helpers
     * ------------------------------------------------------------------ */
    /**
     * Open the screen wrapper (premium builds get a styling hook class).
     *
     * @return void
     */
    private static function wrap_open() {
        ?>
		<div class="wrap rvp-rules<?php 
        echo ( \revivepress_fs()->can_use_premium_code__premium_only() ? ' rvp-is-premium' : '' );
        ?>">
		<?php 
    }

    /**
     * Print the admin-notice anchor followed by this screen's own toasts.
     *
     * WordPress relocates every admin notice to just after the first .wrap
     * h1/h2 unless the `.wp-header-end` marker exists — without it Freemius'
     * notices are injected inside the page-head title row.
     *
     * @return void
     */
    private function header_end() {
        ?>
		<hr class="wp-header-end" />

		<?php 
        $this->notices();
    }

    /**
     * Back arrow to the rules list (builder and upsell page heads).
     *
     * @return void
     */
    private static function back_link() {
        ?>
		<a class="rvp-page-head__back" href="<?php 
        echo \esc_url( \admin_url( 'admin.php?page=revivepress' ) );
        ?>" aria-label="<?php 
        \esc_attr_e( 'Back to Republish Rules', 'wp-auto-republish' );
        ?>" title="<?php 
        \esc_attr_e( 'Back to Republish Rules', 'wp-auto-republish' );
        ?>"><span class="dashicons dashicons-arrow-left-alt2"></span></a>
		<?php 
    }

    /**
     * "All Rules" page-head button (builder and upsell page heads).
     *
     * @return void
     */
    private static function all_rules_button() {
        ?>
		<a href="<?php 
        echo \esc_url( \admin_url( 'admin.php?page=revivepress' ) );
        ?>" class="button rvp-btn">
			<span class="dashicons dashicons-list-view"></span><?php 
        \esc_html_e( 'All Rules', 'wp-auto-republish' );
        ?>
		</a>
		<?php 
    }

    /**
     * "Add Rule" page-head button. At the free-tier limit it shows a lock and
     * still links to the add screen, which renders the upsell.
     *
     * @param bool $can_create Whether another rule may be created.
     *
     * @return void
     */
    private static function add_rule_button( $can_create ) {
        ?>
		<a href="<?php 
        echo \esc_url( \admin_url( 'admin.php?page=revivepress&add=1' ) );
        ?>" class="button button-primary rvp-btn rvp-btn--primary">
			<span class="dashicons dashicons-<?php 
        echo ( $can_create ? 'plus-alt2' : 'lock' );
        ?>"></span><?php 
        \esc_html_e( 'Add Rule', 'wp-auto-republish' );
        ?>
		</a>
		<?php 
    }

    /**
     * Card header with a dashicon badge.
     *
     * @param string $tone     Icon colour modifier ('' for the default tone).
     * @param string $icon     Dashicon name without the `dashicons-` prefix.
     * @param string $title    Card title.
     * @param string $desc     Card description.
     * @param bool   $lockable Show the "Premium Feature" pill on free builds.
     *
     * @return void
     */
    private static function card_head(
        $tone,
        $icon,
        $title,
        $desc,
        $lockable = false
    ) {
        ?>
		<header class="rvp-card__head">
			<div class="rvp-card__titles">
				<span class="rvp-card__icon<?php 
        echo ( $tone ? ' rvp-card__icon--' . \esc_attr( $tone ) : '' );
        ?>" aria-hidden="true"><span class="dashicons dashicons-<?php 
        echo \esc_attr( $icon );
        ?>"></span></span>
				<div>
					<h2><?php 
        echo \esc_html( $title );
        ?></h2>
					<p><?php 
        echo \esc_html( $desc );
        ?></p>
				</div>
			</div>
			<?php 
        if ( $lockable && !\RevivePress\AI\Support::is_premium() ) {
            ?>
				<span class="rvp-pill rvp-pill--premium"><span class="dashicons dashicons-lock"></span><?php 
            \esc_html_e( 'Premium feature', 'wp-auto-republish' );
            ?></span>
			<?php 
        }
        ?>
		</header>
		<?php 
    }

    /**
     * The "Rule summary" rows: one line per builder card, each a link that
     * jumps to its card. rules-page.js keeps the values current
     * (data-rvp-nav-summary) and marks the row of the card in view. The
     * schedule value is the live preview summary.
     *
     * @since 2.1.0
     *
     * @param array $sched Normalized schedule config.
     *
     * @return void
     */
    private static function render_section_nav( array $sched ) {
        $sections = array(
            'schedule'  => \__( 'Schedule', 'wp-auto-republish' ),
            'selection' => \__( 'Posts', 'wp-auto-republish' ),
            'action'    => \__( 'Action', 'wp-auto-republish' ),
            'ai'        => \__( 'AI', 'wp-auto-republish' ),
            'social'    => \__( 'Social', 'wp-auto-republish' ),
        );
        ?>
		<nav class="rvp-summary" aria-label="<?php 
        \esc_attr_e( 'Rule sections', 'wp-auto-republish' );
        ?>" data-rvp-nav>
			<?php 
        foreach ( $sections as $key => $label ) {
            ?>
				<a class="rvp-summary__row" href="#rvp-rule-sec-<?php 
            echo \esc_attr( $key );
            ?>" data-rvp-nav-item="<?php 
            echo \esc_attr( $key );
            ?>">
					<span class="rvp-summary__label"><?php 
            echo \esc_html( $label );
            ?></span>
					<?php 
            if ( 'schedule' === $key ) {
                ?>
						<span class="rvp-summary__value" data-rvp-preview-summary><?php 
                echo \esc_html( self::schedule_summary( $sched ) );
                ?></span>
					<?php 
            } else {
                ?>
						<span class="rvp-summary__value" data-rvp-nav-summary="<?php 
                echo \esc_attr( $key );
                ?>"></span>
					<?php 
            }
            ?>
				</a>
			<?php 
        }
        ?>
		</nav>
		<?php 
    }

    /**
     * Heading of a group inside a card (WooCommerce, Search Console), with
     * the premium lock link on free builds.
     *
     * @since 2.1.0
     *
     * @param string $title Group title.
     * @param string $desc  One-line description.
     *
     * @return void
     */
    private static function group_head( $title, $desc ) {
        $locked = !\revivepress_fs()->can_use_premium_code__premium_only();
        ?>
		<div class="rvp-rule-group__head">
			<h3><?php 
        echo \esc_html( $title );
        echo ( $locked ? self::lock_link() : '' );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in lock_link().
        ?></h3>
			<p><?php 
        echo \esc_html( $desc );
        ?></p>
		</div>
		<?php 
    }

    /**
     * "Available in Premium" lock link appended to locked titles.
     *
     * @return string HTML (escaped).
     */
    private static function lock_link() {
        return '<a class="rvp-lock" href="' . \esc_url( \revivepress_fs()->get_upgrade_url() ) . '" target="_blank" rel="noopener" title="' . \esc_attr__( 'Available in Premium', 'wp-auto-republish' ) . '"><span class="dashicons dashicons-lock"></span><span class="screen-reader-text">' . \esc_html__( 'Premium', 'wp-auto-republish' ) . '</span></a>';
    }

    /**
     * Build a `data-rvp-when` value: the field shows only while every named
     * control has one of the `|`-separated values (read by rules-page.js).
     *
     * @param array $conditions Field name => accepted value(s).
     *
     * @return string Attribute value (escaped).
     */
    private static function when_attr( array $conditions ) {
        $parts = array();
        foreach ( $conditions as $name => $is ) {
            $parts[] = '{"n":"' . \esc_attr( $name ) . '","is":"' . \esc_attr( $is ) . '"}';
        }
        return '[' . implode( ',', $parts ) . ']';
    }

    /**
     * Open a builder field row (label column + control column). Pair with
     * field_close() once the control has been printed.
     *
     * @param string $title Field title.
     * @param string $desc  Field description.
     * @param array  $args {
     *     Optional.
     *
     *     @type string $class       Extra wrapper classes (after `rvp-field`).
     *     @type array  $when        Disclosure conditions, see when_attr(). Adds `rvp-cond`.
     *     @type bool   $locked      Append the premium lock link to the title.
     *     @type bool   $premium_row Add `rvp-premium-row` (defaults to $locked).
     *     @type string $ctrl        Extra classes on the control column.
     * }
     *
     * @return void
     */
    private static function field_open( $title, $desc, array $args = array() ) {
        $args = \wp_parse_args( $args, array(
            'class'       => '',
            'when'        => array(),
            'locked'      => false,
            'premium_row' => null,
            'ctrl'        => '',
        ) );
        $premium_row = ( null === $args['premium_row'] ? $args['locked'] : $args['premium_row'] );
        $classes = (( $args['when'] ? 'rvp-cond ' : '' )) . 'rvp-field' . (( $args['class'] ? ' ' . $args['class'] : '' )) . (( $premium_row ? ' rvp-premium-row' : '' ));
        $title_id = 'rvp-field-title-' . ++self::$field_seq;
        ?>
		<div class="<?php 
        echo \esc_attr( $classes );
        ?>"<?php 
        echo ( $args['when'] ? " data-rvp-when='" . self::when_attr( $args['when'] ) . "'" : '' );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in when_attr().
        ?>>
			<div class="rvp-field__label">
				<strong id="<?php 
        echo \esc_attr( $title_id );
        ?>"><?php 
        echo \esc_html( $title );
        echo ( $args['locked'] ? self::lock_link() : '' );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in lock_link().
        ?></strong>
				<p><?php 
        echo \esc_html( $desc );
        ?></p>
			</div>
			<div class="rvp-field__ctrl<?php 
        echo ( $args['ctrl'] ? ' ' . \esc_attr( $args['ctrl'] ) : '' );
        ?>">
		<?php 
        // The row title is a <strong>, not a <label>: buffer the control
        // column so field_close() can point its controls at the title.
        self::$open_fields[] = $title_id;
        ob_start();
    }

    /**
     * Close a row opened by field_open().
     *
     * @return void
     */
    private static function field_close() {
        $html = ob_get_clean();
        echo self::label_controls( (string) $html, (string) array_pop( self::$open_fields ) );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup printed by this class; only an escaped attribute is added.
        ?>
			</div>
		</div>
		<?php 
    }

    /**
     * Name the unlabelled controls of a field row after its title.
     *
     * Text inputs, selects and textareas without an aria label get
     * aria-labelledby; a checkbox or radio only when it carries an id that no
     * <label for> in the row references (switches). Chips and segments wrap
     * their input in a <label>, have no id, and keep their own name.
     *
     * @param string $html     Control column markup.
     * @param string $title_id Id of the row title.
     *
     * @return string
     */
    private static function label_controls( $html, $title_id ) {
        return (string) preg_replace_callback( '/<(input|select|textarea)\\b[^>]*>/i', function ( $m ) use($html, $title_id) {
            $tag = $m[0];
            if ( preg_match( '/\\saria-label(ledby)?=|\\stype=["\']?(hidden|submit|button|reset|file)\\b/i', $tag ) ) {
                return $tag;
            }
            if ( preg_match( '/\\stype=["\']?(checkbox|radio)\\b/i', $tag ) ) {
                if ( !preg_match( '/\\sid=["\']([^"\']+)/', $tag, $id ) || false !== strpos( $html, 'for="' . $id[1] . '"' ) ) {
                    return $tag;
                }
            }
            return preg_replace( '/^<\\w+/', '$0 aria-labelledby="' . \esc_attr( $title_id ) . '"', $tag );
        }, $html );
    }

    /**
     * Segmented radio control.
     *
     * @param string $name  Input name.
     * @param array  $items Value => array( label, is-selected ).
     *
     * @return void
     */
    private static function segment( $name, array $items ) {
        ?>
		<div class="rvp-segment" role="radiogroup">
			<?php 
        foreach ( $items as $value => $item ) {
            ?>
				<label class="rvp-segment__item<?php 
            echo ( $item[1] ? ' is-active' : '' );
            ?>">
					<input type="radio" name="<?php 
            echo \esc_attr( $name );
            ?>" value="<?php 
            echo \esc_attr( (string) $value );
            ?>" <?php 
            \checked( $item[1] );
            ?> /><?php 
            echo \esc_html( $item[0] );
            ?>
				</label>
			<?php 
        }
        ?>
		</div>
		<?php 
    }

    /**
     * On/off switch for a boolean key that posts '1' or '0'.
     *
     * The hidden '0' comes first so an unticked switch still saves "off"
     * (the sanitizers treat a missing key as the default, not as off).
     * rules-page.js reads the checkbox, not the hidden input, for
     * data-rvp-when conditions.
     *
     * @since 2.1.0
     *
     * @param string $name Input name.
     * @param bool   $on   Whether the switch is on.
     *
     * @return void
     */
    private static function bool_switch( $name, $on ) {
        $id = 'rvp-switch-' . ++self::$field_seq;
        ?>
		<input type="hidden" name="<?php 
        echo \esc_attr( $name );
        ?>" value="0" />
		<span class="rvp-switch rvp-switch--sm">
			<input type="checkbox" id="<?php 
        echo \esc_attr( $id );
        ?>" name="<?php 
        echo \esc_attr( $name );
        ?>" value="1" <?php 
        \checked( $on );
        ?> />
			<span class="rvp-switch__ui" aria-hidden="true"></span>
		</span>
		<?php 
    }

    /**
     * Large radio card (schedule kind, republish action).
     *
     * @param string $name   Input name.
     * @param string $value  Input value.
     * @param bool   $active Whether this card is selected.
     * @param string $icon   Dashicon name without the prefix.
     * @param string $title  Card title.
     * @param string $desc   Card description.
     * @param bool   $locked Premium-locked: disabled, dimmed, with a lock link.
     *
     * @return void
     */
    private static function mode_card(
        $name,
        $value,
        $active,
        $icon,
        $title,
        $desc,
        $locked = false
    ) {
        ?>
		<label class="rvp-mode-card<?php 
        echo ( $active ? ' is-active' : '' );
        echo ( $locked ? ' rvp-mode-card--locked' : '' );
        ?>">
			<input type="radio" name="<?php 
        echo \esc_attr( $name );
        ?>" value="<?php 
        echo \esc_attr( $value );
        ?>" <?php 
        \checked( $active );
        ?> <?php 
        \disabled( $locked );
        ?> />
			<span class="dashicons dashicons-<?php 
        echo \esc_attr( $icon );
        ?>"></span>
			<strong><?php 
        echo \esc_html( $title );
        echo ( $locked ? self::lock_link() : '' );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in lock_link().
        ?></strong>
			<small><?php 
        echo \esc_html( $desc );
        ?></small>
		</label>
		<?php 
    }

    /**
     * Print `<option>` tags, marking $current as selected.
     *
     * @param array  $options Value => label.
     * @param string $current Selected value (compared as strings).
     *
     * @return void
     */
    private static function print_options( array $options, $current ) {
        foreach ( $options as $value => $label ) {
            printf(
                '<option value="%1$s" %2$s>%3$s</option>',
                \esc_attr( (string) $value ),
                \selected( $value, $current, false ),
                \esc_html( $label )
            );
        }
    }

    /**
     * Value and minimum for a datetime-local input.
     *
     * The minimum is "now", except that an already-saved past value lowers it
     * so the browser does not flag the stored value as invalid.
     *
     * @param string $date Stored Y-m-d date ('' = unset).
     * @param string $time Stored H:i[:s] time ('' = midnight).
     *
     * @return array array( value, min ).
     */
    private static function datetime_local( $date, $time ) {
        $value = '';
        if ( '' !== $date ) {
            $value = $date . (( '' !== $time ? 'T' . substr( $time, 0, 5 ) : 'T00:00' ));
        }
        $now = Clock::utc_to_local( Clock::now(), 'Y-m-d\\TH:i' );
        return array($value, ( '' !== $value && $value < $now ? $value : $now ));
    }

    /* ------------------------------------------------------------------ *
     * Screens
     * ------------------------------------------------------------------ */
    /**
     * Render the rules list (card layout).
     *
     * @return void
     */
    private function render_list() {
        $rules = RuleStore::all( false, 200 );
        $total = \count( $rules );
        $live = \count( array_filter( $rules, function ( $rule ) {
            return 1 === (int) $rule['enabled'];
        } ) );
        // At the free-tier limit every creation affordance points at the upsell
        // screen instead of a form the server would reject on submit.
        $can_create = RuleStore::can_create_rules();
        $limit = RuleStore::rule_limit();
        $add_url = \admin_url( 'admin.php?page=revivepress&add=1' );
        $format = Clock::display_format();
        self::wrap_open();
        ?>
			<header class="rvp-page-head">
				<div class="rvp-page-head__id">
					<span class="rvp-page-head__icon" aria-hidden="true">
						<img src="<?php 
        echo \esc_attr( self::MENU_ICON );
        ?>" alt="" />
					</span>
					<div class="rvp-page-head__titles">
						<div class="rvp-page-head__row">
							<h1 class="rvp-page-head__title"><?php 
        \esc_html_e( 'Republish Rules', 'wp-auto-republish' );
        ?></h1>
							<span class="rvp-pill rvp-pill--count"><?php 
        echo \esc_html( ( $limit > 0 ? sprintf( 
            /* translators: 1: rules in use, 2: rules allowed by the licence. */
            \__( '%1$s of %2$s', 'wp-auto-republish' ),
            \number_format_i18n( $total ),
            \number_format_i18n( $limit )
         ) : \number_format_i18n( $total ) ) );
        ?></span>
							<span class="rvp-pill rvp-pill--live"><?php 
        echo \esc_html( sprintf( 
            /* translators: %s: number of enabled (live) rules. */
            \__( '%s live', 'wp-auto-republish' ),
            \number_format_i18n( $live )
         ) );
        ?></span>
						</div>
						<p class="rvp-page-head__sub"><?php 
        \esc_html_e( 'Each rule republishes a rolling set of posts on its own schedule. Times use the site timezone.', 'wp-auto-republish' );
        ?></p>
					</div>
				</div>

				<div class="rvp-page-head__actions">
					<label class="screen-reader-text" for="rvp-rule-search"><?php 
        \esc_html_e( 'Search rules', 'wp-auto-republish' );
        ?></label>
					<div class="rvp-search min-w-[220px]">
						<span class="dashicons dashicons-search" aria-hidden="true"></span>
						<input type="search" id="rvp-rule-search" class="rvp-search__input" placeholder="<?php 
        \esc_attr_e( 'Search rules…', 'wp-auto-republish' );
        ?>" autocomplete="off" />
					</div>
					<?php 
        if ( $can_create ) {
            ?>
						<?php 
            $this->import_form();
            ?>
					<?php 
        } else {
            ?>
						<a href="<?php 
            echo \esc_url( $add_url );
            ?>" class="button rvp-btn">
							<span class="dashicons dashicons-upload"></span><?php 
            \esc_html_e( 'Import', 'wp-auto-republish' );
            ?>
						</a>
					<?php 
        }
        ?>
					<?php 
        self::add_rule_button( $can_create );
        ?>
					<?php 
        \RevivePress\Helpers\Docs::button( 'rules/overview/', 'rules', true );
        ?>
				</div>
			</header>

			<?php 
        $this->header_end();
        ?>

			<div class="flex flex-col gap-3">
				<?php 
        self::render_queue_warning();
        ?>
				<?php 
        self::render_started_panel();
        ?>
				<?php 
        if ( empty( $rules ) ) {
            ?>
					<?php 
            // First run: one click turns on a ready-made rule.
            ?>
					<div class="rvp-empty rvp-quickstart">
						<span class="rvp-empty__icon" aria-hidden="true"><span class="dashicons dashicons-backup"></span></span>
						<h2><?php 
            \esc_html_e( 'Start republishing in one click', 'wp-auto-republish' );
            ?></h2>
						<p><?php 
            \esc_html_e( 'Pick a schedule below and it starts right away. You can change everything later.', 'wp-auto-republish' );
            ?></p>
						<div class="rvp-quickstart__list">
							<?php 
            foreach ( RuleTemplates::all() as $key => $tpl ) {
                ?>
								<form method="post" action="<?php 
                echo \esc_url( \admin_url( 'admin.php?page=revivepress' ) );
                ?>">
									<?php 
                \wp_nonce_field( 'rvp_rule_use_template' );
                ?>
									<input type="hidden" name="rvp_action" value="use_template" />
									<input type="hidden" name="template" value="<?php 
                echo \esc_attr( (string) $key );
                ?>" />
									<button type="submit" class="rvp-start__template rvp-quickstart__item">
										<span class="rvp-start__template-icon" aria-hidden="true"><span class="dashicons dashicons-<?php 
                echo \esc_attr( ( isset( $tpl['icon'] ) ? $tpl['icon'] : 'backup' ) );
                ?>"></span></span>
										<span class="flex min-w-0 flex-1 flex-col gap-0.5 text-left">
											<strong><?php 
                echo \esc_html( ( isset( $tpl['title'] ) ? $tpl['title'] : $key ) );
                ?></strong>
											<span><?php 
                echo \esc_html( ( isset( $tpl['desc'] ) ? $tpl['desc'] : '' ) );
                ?></span>
											<?php 
                echo self::template_pick_line( (string) $key );
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in template_pick_line().
                ?>
										</span>
										<span class="rvp-quickstart__cta"><?php 
                \esc_html_e( 'Turn on', 'wp-auto-republish' );
                ?></span>
									</button>
								</form>
							<?php 
            }
            ?>
						</div>
						<div class="rvp-empty__actions">
							<a href="<?php 
            echo \esc_url( $add_url );
            ?>" class="button rvp-btn">
								<span class="dashicons dashicons-admin-generic"></span><?php 
            \esc_html_e( 'Build your own rule', 'wp-auto-republish' );
            ?>
							</a>
							<button type="button" class="button rvp-btn rvp-rule-import-trigger">
								<span class="dashicons dashicons-upload"></span><?php 
            \esc_html_e( 'Import a rule', 'wp-auto-republish' );
            ?>
							</button>
						</div>
					</div>
				<?php 
        } else {
            ?>
					<?php 
            ScheduleStore::prime( 'rule', \wp_list_pluck( $rules, 'rule_id' ) );
            // One query for every card's next run.
            ?>
					<?php 
            foreach ( $rules as $rule ) {
                ?>
						<?php 
                $rule_id = (int) $rule['rule_id'];
                // Decode the row already loaded by all() instead of a query per rule.
                $config = RuleStore::decode_config( $rule );
                $types = (array) (( isset( $config['post_types'] ) ? $config['post_types'] : array() ));
                $row = ScheduleStore::row( 'rule', $rule_id );
                $next_gmt = ( $row && (int) $row['run_at_gmt'] > 0 ? (int) $row['run_at_gmt'] : 0 );
                $next = ( $next_gmt ? \wp_date( $format, $next_gmt ) : '' );
                $last = ( (int) $rule['last_run_gmt'] > 0 ? \wp_date( $format, (int) $rule['last_run_gmt'] ) : '' );
                $edit_url = \admin_url( 'admin.php?page=revivepress&rule=' . $rule_id );
                $is_active = 1 === (int) $rule['enabled'];
                ?>
						<div class="rvp-rule-card<?php 
                echo ( $is_active ? ' is-live' : ' is-paused' );
                ?>" data-name="<?php 
                echo \esc_attr( \mb_strtolower( $rule['name'] ) );
                ?>">
							<div class="flex-none">
								<span class="rvp-switch" data-rule="<?php 
                echo \esc_attr( (string) $rule_id );
                ?>">
									<input type="checkbox" id="rvp-rule-toggle-<?php 
                echo \esc_attr( (string) $rule_id );
                ?>" <?php 
                \checked( $is_active );
                ?> aria-label="<?php 
                echo \esc_attr( sprintf( 
                    /* translators: %s: rule name. */
                    \__( 'Enable “%s”', 'wp-auto-republish' ),
                    $rule['name']
                 ) );
                ?>" />
									<span class="rvp-switch__ui" aria-hidden="true"></span>
								</span>
								<noscript>
									<a href="<?php 
                echo \esc_url( self::action_url( 'toggle', $rule_id ) );
                ?>" class="text-[11px]"><?php 
                echo \esc_html( ( $is_active ? \__( 'Enabled', 'wp-auto-republish' ) : \__( 'Disabled', 'wp-auto-republish' ) ) );
                ?></a>
								</noscript>
							</div>

							<div class="rvp-rule-card__main">
								<a class="rvp-rule-card__name" href="<?php 
                echo \esc_url( $edit_url );
                ?>"><?php 
                echo \esc_html( $rule['name'] );
                ?></a>
								<div class="rvp-rule-card__tags">
									<span class="rvp-rule-card__tag">
										<span class="dashicons dashicons-clock"></span>
										<?php 
                echo \esc_html( self::card_schedule_label( RuleStore::schedule_from_config( $config ) ) );
                ?>
									</span>
									<?php 
                foreach ( \array_slice( $types, 0, 3 ) as $post_type ) {
                    ?>
										<span class="rvp-rule-card__tag"><?php 
                    echo \esc_html( $post_type );
                    ?></span>
									<?php 
                }
                ?>
									<?php 
                if ( \count( $types ) > 3 ) {
                    ?>
										<span class="rvp-rule-card__tag">+<?php 
                    echo \esc_html( (string) (\count( $types ) - 3) );
                    ?></span>
									<?php 
                }
                ?>
								</div>
								<p class="rvp-rule-card__summary"><?php 
                echo \esc_html( self::card_summary( $config ) );
                ?></p>
								<?php 
                $empty_reason = RuleEngine::empty_reason( $rule );
                ?>
								<?php 
                if ( '' !== $empty_reason ) {
                    ?>
									<p class="rvp-rule-card__empty">
										<span class="dashicons dashicons-warning" aria-hidden="true"></span>
										<span><?php 
                    echo \esc_html( \__( 'Last run republished nothing.', 'wp-auto-republish' ) . ' ' . self::empty_reason_text( $empty_reason, $config ) );
                    ?></span>
									</p>
								<?php 
                }
                ?>
							</div>

							<div class="rvp-rule-card__meta">
								<?php 
                if ( $next && $is_active ) {
                    ?>
									<span class="rvp-when--next">
										<strong><?php 
                    \esc_html_e( 'Next:', 'wp-auto-republish' );
                    ?></strong>
										<?php 
                    echo \esc_html( $next );
                    ?>
										<em>(<?php 
                    echo \esc_html( \human_time_diff( Clock::now(), $next_gmt ) );
                    ?>)</em>
									</span>
								<?php 
                } else {
                    ?>
									<span class="rvp-when--idle"><?php 
                    \esc_html_e( 'Not scheduled', 'wp-auto-republish' );
                    ?></span>
								<?php 
                }
                ?>
								<span>
									<?php 
                echo ( $last ? \esc_html( sprintf( 
                    /* translators: %s: datetime */
                    \__( 'Last run: %s', 'wp-auto-republish' ),
                    $last
                 ) ) : \esc_html__( 'Never ran', 'wp-auto-republish' ) );
                ?>
									<?php 
                if ( (int) $rule['occurrences'] > 0 ) {
                    ?>
										· <?php 
                    echo \esc_html( sprintf( 
                        /* translators: %s: number of republish runs. */
                        \_n(
                            '%s run',
                            '%s runs',
                            (int) $rule['occurrences'],
                            'wp-auto-republish'
                        ),
                        \number_format_i18n( (int) $rule['occurrences'] )
                     ) );
                    ?>
									<?php 
                }
                ?>
								</span>
							</div>

							<div class="rvp-rule-card__actions">
								<?php 
                if ( 1 === (int) $rule['enabled'] ) {
                    ?>
									<form method="post" action="<?php 
                    echo \esc_url( \admin_url( 'admin.php?page=revivepress' ) );
                    ?>" data-rvp-run-confirm="<?php 
                    echo \esc_attr( sprintf( 
                        /* translators: %s: rule name. */
                        \__( '“%s” runs once right now and republishes the posts it picks, as a scheduled run would. Its scheduled runs carry on as planned.', 'wp-auto-republish' ),
                        $rule['name']
                     ) );
                    ?>">
										<?php 
                    \wp_nonce_field( 'rvp_rule_run_now', '_wpnonce', false );
                    ?>
										<input type="hidden" name="rvp_action" value="run_now" />
										<input type="hidden" name="rule_id" value="<?php 
                    echo \esc_attr( (string) $rule_id );
                    ?>" />
										<button type="submit" class="button rvp-btn rvp-btn--icon" title="<?php 
                    \esc_attr_e( 'Republish now', 'wp-auto-republish' );
                    ?>" aria-label="<?php 
                    echo \esc_attr( sprintf( 
                        /* translators: %s: rule name. */
                        \__( 'Republish now with “%s”', 'wp-auto-republish' ),
                        $rule['name']
                     ) );
                    ?>"><span class="dashicons dashicons-controls-play"></span></button>
									</form>
								<?php 
                }
                ?>
								<a class="button rvp-btn" href="<?php 
                echo \esc_url( $edit_url );
                ?>"><?php 
                \esc_html_e( 'Edit', 'wp-auto-republish' );
                ?></a>
								<?php 
                // Duplicating creates a rule, so at the free limit this points at the upsell (persist/duplicate block it server-side either way).
                ?>
								<a class="button rvp-btn rvp-btn--icon" href="<?php 
                echo \esc_url( ( $can_create ? self::action_url( 'duplicate', $rule_id ) : $add_url ) );
                ?>" title="<?php 
                \esc_attr_e( 'Duplicate', 'wp-auto-republish' );
                ?>" aria-label="<?php 
                echo \esc_attr( sprintf( 
                    /* translators: %s: rule name. */
                    \__( 'Duplicate “%s”', 'wp-auto-republish' ),
                    $rule['name']
                 ) );
                ?>"><span class="dashicons dashicons-admin-page"></span></a>
								<a class="button rvp-btn rvp-btn--icon" href="<?php 
                echo \esc_url( self::action_url( 'export', $rule_id ) );
                ?>" title="<?php 
                \esc_attr_e( 'Export', 'wp-auto-republish' );
                ?>" aria-label="<?php 
                echo \esc_attr( sprintf( 
                    /* translators: %s: rule name. */
                    \__( 'Export “%s”', 'wp-auto-republish' ),
                    $rule['name']
                 ) );
                ?>"><span class="dashicons dashicons-download"></span></a>
								<a class="button rvp-btn rvp-btn--danger rvp-btn--icon" href="<?php 
                echo \esc_url( self::action_url( 'delete', $rule_id ) );
                ?>" data-rvp-confirm="<?php 
                \esc_attr_e( 'Delete this rule? Its schedule is removed with it.', 'wp-auto-republish' );
                ?>" title="<?php 
                \esc_attr_e( 'Delete', 'wp-auto-republish' );
                ?>" aria-label="<?php 
                echo \esc_attr( sprintf( 
                    /* translators: %s: rule name. */
                    \__( 'Delete “%s”', 'wp-auto-republish' ),
                    $rule['name']
                 ) );
                ?>"><span class="dashicons dashicons-trash"></span></a>
							</div>
						</div>
					<?php 
            }
            ?>
				<?php 
        }
        ?>
			</div>

			<p class="py-6 text-center italic text-ink-500" id="rvp-cards-empty" hidden><?php 
        \esc_html_e( 'No rules match your search.', 'wp-auto-republish' );
        ?></p>
		</div>
		<?php 
    }

    /**
     * A rule card's schedule tag: the schedule summary plus the time of day
     * for daily and longer repeats, e.g. "Every Mon at 10:00 am". Hourly
     * and minute repeats, and schedules with no time set, keep the summary.
     *
     * @since 2.1.3
     *
     * @param array $sched Normalized schedule config.
     *
     * @return string Plain text.
     */
    private static function card_schedule_label( array $sched ) {
        $summary = self::schedule_summary( $sched );
        $time = Config::to_hhmm( ( isset( $sched['at_time'] ) ? $sched['at_time'] : '' ) );
        $repeats = ( isset( $sched['repeats'] ) ? $sched['repeats'] : 'daily' );
        if ( '' === $time || 'recurring' !== (( isset( $sched['mode'] ) ? $sched['mode'] : '' )) || !\in_array( $repeats, array(
            'daily',
            'weekly',
            'monthly',
            'yearly'
        ), true ) ) {
            return $summary;
        }
        // A wall-clock time: format it without any time zone shift.
        $label = \wp_date( (string) \get_option( 'time_format' ), (int) \strtotime( '2000-01-01 ' . $time . ':00 UTC' ), new \DateTimeZone('UTC') );
        /* translators: 1: schedule summary, e.g. "Every Mon"; 2: time of day, e.g. "10:00 am". */
        return \sprintf( \__( '%1$s at %2$s', 'wp-auto-republish' ), $summary, $label );
    }

    /**
     * Plain-English reason a rule's run picked no post.
     *
     * @since 2.1.3
     *
     * @param string $reason Reason key of Selector::explain_empty().
     * @param array  $config Rule config.
     *
     * @return string
     */
    private static function empty_reason_text( $reason, array $config ) {
        switch ( $reason ) {
            case 'no_posts':
                return \__( 'Its post types have no posts to pick from.', 'wp-auto-republish' );
            case 'age':
                $config = RuleStore::sanitize_config( $config );
                $min = self::age_label( $config['age_min'] );
                if ( '' !== $min && '' === (string) $config['age_max'] && '' === (string) $config['exclude_before'] ) {
                    /* translators: %s: post age, e.g. "6 months". */
                    return \sprintf( \__( 'No post is older than %s yet.', 'wp-auto-republish' ), $min );
                }
                return \__( 'No post is in its age range.', 'wp-auto-republish' );
            case 'filters':
                return \__( 'No post matches its category, tag, author or featured image filters.', 'wp-auto-republish' );
            case 'queued':
                return \__( 'Every matching post is already waiting to be republished.', 'wp-auto-republish' );
            case 'excluded':
                return \__( 'Every matching post is excluded from republishing or skipped by its settings.', 'wp-auto-republish' );
            case 'selection':
                return \__( 'Search Console targeting or the AI evergreen check skipped every matching post.', 'wp-auto-republish' );
        }
        return \__( 'No post matches it yet.', 'wp-auto-republish' );
    }

    /**
     * One plain line under a rule card's tags: which posts the rule picks
     * and how many, e.g. "1 post per run · Oldest first · Older than
     * 6 months · In News". The schedule and post types are tags already.
     *
     * @since 2.1.3
     *
     * @param array $config Rule config.
     *
     * @return string Plain text.
     */
    private static function card_summary( array $config ) {
        $config = RuleStore::sanitize_config( $config );
        $parts = array();
        $number = (int) $config['number_posts'];
        if ( 0 === $number ) {
            $parts[] = \__( 'Every matching post per run', 'wp-auto-republish' );
        } else {
            /* translators: %s: number of posts. */
            $parts[] = \sprintf( \_n(
                '%s post per run',
                '%s posts per run',
                $number,
                'wp-auto-republish'
            ), \number_format_i18n( $number ) );
        }
        $combos = self::order_combo_labels();
        $combo = self::order_combo_key( $config['orderby'], $config['order'] );
        if ( isset( $combos[$combo] ) ) {
            $parts[] = $combos[$combo];
        }
        $min = self::age_label( $config['age_min'] );
        $max = self::age_label( $config['age_max'] );
        if ( '' !== $min ) {
            /* translators: %s: age, e.g. "6 months". */
            $parts[] = \sprintf( \__( 'Older than %s', 'wp-auto-republish' ), $min );
        }
        if ( '' !== $max ) {
            /* translators: %s: age, e.g. "2 years". */
            $parts[] = \sprintf( \__( 'Newer than %s', 'wp-auto-republish' ), $max );
        }
        if ( !empty( $config['taxonomies'] ) ) {
            $names = array();
            foreach ( $config['taxonomies'] as $item ) {
                $label = \RevivePress\AI\Abilities\Helpers::term_label( $item );
                if ( '' === $label ) {
                    continue;
                }
                // "Category: News" → "News".
                $pos = \strrpos( $label, ': ' );
                $names[] = ( false === $pos ? $label : \substr( $label, $pos + 2 ) );
            }
            if ( $names ) {
                $list = \implode( ', ', \array_slice( $names, 0, 2 ) ) . (( \count( $names ) > 2 ? ' +' . (\count( $names ) - 2) : '' ));
                if ( 'exclude' === $config['taxonomies_filter'] ) {
                    /* translators: %s: term names, e.g. "News, Tips". */
                    $parts[] = \sprintf( \__( 'Not in %s', 'wp-auto-republish' ), $list );
                } else {
                    /* translators: %s: term names, e.g. "News, Tips". */
                    $parts[] = \sprintf( \__( 'In %s', 'wp-auto-republish' ), $list );
                }
            }
        }
        if ( !empty( $config['authors'] ) ) {
            $count = \count( $config['authors'] );
            if ( 'exclude' === $config['authors_filter'] ) {
                /* translators: %s: number of authors. */
                $parts[] = \sprintf( \_n(
                    'Not by %s author',
                    'Not by %s authors',
                    $count,
                    'wp-auto-republish'
                ), \number_format_i18n( $count ) );
            } else {
                /* translators: %s: number of authors. */
                $parts[] = \sprintf( \_n(
                    'By %s author',
                    'By %s authors',
                    $count,
                    'wp-auto-republish'
                ), \number_format_i18n( $count ) );
            }
        }
        if ( (int) $config['daily_cap'] > 0 ) {
            /* translators: %s: number of posts. */
            $parts[] = \sprintf( \__( 'Max %s a day', 'wp-auto-republish' ), \number_format_i18n( (int) $config['daily_cap'] ) );
        }
        $search = ( isset( $config['search']['mode'] ) ? (string) $config['search']['mode'] : 'off' );
        $modes = array(
            'declining' => \__( 'Posts losing traffic', 'wp-auto-republish' ),
            'striking'  => \__( 'Posts close to page one', 'wp-auto-republish' ),
            'seasonal'  => \__( 'Seasonal posts', 'wp-auto-republish' ),
        );
        if ( isset( $modes[$search] ) ) {
            $parts[] = $modes[$search];
        }
        if ( 'clone' === $config['republish_action'] ) {
            $parts[] = \__( 'As a new copy', 'wp-auto-republish' );
        }
        return \implode( ' · ', $parts );
    }

    /**
     * "6 months" from a stored age shorthand ("6m"); empty when unset.
     *
     * @since 2.1.3
     *
     * @param string $value Age shorthand.
     *
     * @return string
     */
    private static function age_label( $value ) {
        list( $number, $unit ) = self::parse_age( $value );
        if ( '' === $number ) {
            return '';
        }
        $number = (int) $number;
        $units = array();
        /* translators: %s: number of minutes. */
        $units['i'] = \_n_noop( '%s minute', '%s minutes', 'wp-auto-republish' );
        /* translators: %s: number of hours. */
        $units['h'] = \_n_noop( '%s hour', '%s hours', 'wp-auto-republish' );
        /* translators: %s: number of days. */
        $units['d'] = \_n_noop( '%s day', '%s days', 'wp-auto-republish' );
        /* translators: %s: number of weeks. */
        $units['w'] = \_n_noop( '%s week', '%s weeks', 'wp-auto-republish' );
        /* translators: %s: number of months. */
        $units['m'] = \_n_noop( '%s month', '%s months', 'wp-auto-republish' );
        /* translators: %s: number of years. */
        $units['y'] = \_n_noop( '%s year', '%s years', 'wp-auto-republish' );
        $noop = ( isset( $units[$unit] ) ? $units[$unit] : $units['d'] );
        return \sprintf( \translate_nooped_plural( $noop, $number, 'wp-auto-republish' ), \number_format_i18n( $number ) );
    }

    /**
     * Render the "rule limit reached" upsell screen.
     *
     * Reached when a free installation that already owns its one rule tries to
     * open the builder. Purely presentational — the limit itself is enforced in
     * RuleStore::can_create_rules(), which every creation path consults.
     *
     * @return void
     */
    private function render_upsell() {
        // Six items fill the two-column grid's three rows exactly, with no orphan.
        $benefits = array(
            \__( 'Unlimited Republish Rules, each independently scheduled', 'wp-auto-republish' ),
            \__( 'Import rules from other sites without replacing your existing one', 'wp-auto-republish' ),
            \__( 'Per-post republish scheduling from the post editor', 'wp-auto-republish' ),
            \__( 'Automatic social sharing to Facebook, X, Pinterest, Tumblr, LinkedIn, Threads, Instagram, Mastodon, Bluesky, Telegram, Discord & Google Business Profile', 'wp-auto-republish' ),
            \__( 'Email notifications and one-click instant republish actions', 'wp-auto-republish' ),
            \__( 'Per-language AI refresh for WPML & Polylang, per-post cache purging and priority support', 'wp-auto-republish' )
        );
        self::wrap_open();
        ?>
			<header class="rvp-page-head">
				<div class="rvp-page-head__id">
					<?php 
        self::back_link();
        ?>
					<div class="rvp-page-head__titles">
						<div class="rvp-page-head__row">
							<h1 class="rvp-page-head__title"><?php 
        \esc_html_e( 'Add Rule', 'wp-auto-republish' );
        ?></h1>
							<span class="rvp-pill rvp-pill--premium"><span class="dashicons dashicons-lock"></span><?php 
        \esc_html_e( 'Premium feature', 'wp-auto-republish' );
        ?></span>
						</div>
						<p class="rvp-page-head__sub"><?php 
        \esc_html_e( 'The free edition includes one Republish Rule, and yours is already set up.', 'wp-auto-republish' );
        ?></p>
					</div>
				</div>
				<div class="rvp-page-head__actions">
					<?php 
        self::all_rules_button();
        \RevivePress\Helpers\Docs::button( 'rules/create-a-rule/', 'rules', true );
        ?>
				</div>
			</header>

			<?php 
        $this->header_end();
        ?>

			<?php 
        // Marketing panel: capped at a readable measure instead of running the full screen width.
        ?>
			<section class="rvp-card mx-auto w-full max-w-[760px]">
				<?php 
        self::card_head(
            'amber',
            'star-filled',
            \__( 'Unlimited Republish Rules with Premium', 'wp-auto-republish' ),
            \__( 'Run as many rules as you need, each with its own schedule, filters and social accounts.', 'wp-auto-republish' )
        );
        ?>
				<div class="rvp-card__body">
					<ul class="m-0 grid list-none grid-cols-1 gap-x-5 gap-y-2.5 p-0 min-[640px]:grid-cols-2">
						<?php 
        foreach ( $benefits as $benefit ) {
            ?>
							<li class="m-0 flex items-start gap-2 text-[13px] leading-[1.45] text-ink-700">
								<span class="dashicons dashicons-yes-alt mt-px h-4 w-4 flex-none text-base leading-4 text-success"></span>
								<?php 
            echo \esc_html( $benefit );
            ?>
							</li>
						<?php 
        }
        ?>
					</ul>

					<div class="rvp-actions border-t border-t-line pt-4">
						<a href="<?php 
        echo \esc_url( \revivepress_fs()->get_upgrade_url() );
        ?>" target="_blank" rel="noopener" class="button button-primary rvp-btn rvp-btn--primary rvp-btn--upgrade">
							<span class="dashicons dashicons-star-filled"></span><?php 
        \esc_html_e( 'Upgrade to Premium', 'wp-auto-republish' );
        ?>
						</a>
					</div>
				</div>
			</section>
		</div>
		<?php 
    }

    /**
     * Render the rule import control.
     *
     * The file input lives here once; every "Import" affordance on the screen
     * (toolbar, empty state) is a `.rvp-rule-import-trigger` button that opens
     * it, so the picker and its nonce are never duplicated.
     *
     * @return void
     */
    private function import_form() {
        ?>
		<form method="post" enctype="multipart/form-data" action="<?php 
        echo \esc_url( \admin_url( 'admin.php?page=revivepress' ) );
        ?>" id="rvp-rule-import-form" class="m-0">
			<?php 
        \wp_nonce_field( 'rvp_rule_import' );
        ?>
			<input type="hidden" name="rvp_action" value="import" />
			<input type="file" name="rvp_rule_file" id="rvp-rule-import-file" accept="application/json,.json" class="sr-only" />
			<button type="button" class="button rvp-btn rvp-rule-import-trigger" id="rvp-rule-import-trigger">
				<span class="dashicons dashicons-upload"></span><?php 
        \esc_html_e( 'Import', 'wp-auto-republish' );
        ?>
			</button>
		</form>
		<?php 
    }

    /**
     * Whether "Build with AI" can run here.
     *
     * @return string ready | no_provider | unsupported
     */
    private static function ai_build_state() {
        if ( !\class_exists( RuleDrafter::class ) || !\function_exists( 'wp_get_ability' ) || !AiSupport::has_ai_client() ) {
            return 'unsupported';
        }
        return ( AiSupport::can_generate_text() ? 'ready' : 'no_provider' );
    }

    /**
     * Page head shared by the start and AI screens.
     *
     * @param string $title Title.
     * @param string $sub   Sub line.
     * @param string $back  Back link URL ('' = the rules list).
     *
     * @return void
     */
    private function start_head( $title, $sub, $back = '' ) {
        self::wrap_open();
        ?>
			<header class="rvp-page-head">
				<div class="rvp-page-head__id">
					<?php 
        if ( '' === $back ) {
            ?>
						<?php 
            self::back_link();
            ?>
					<?php 
        } else {
            ?>
						<a class="rvp-page-head__back" href="<?php 
            echo \esc_url( $back );
            ?>" aria-label="<?php 
            \esc_attr_e( 'Back', 'wp-auto-republish' );
            ?>" title="<?php 
            \esc_attr_e( 'Back', 'wp-auto-republish' );
            ?>"><span class="dashicons dashicons-arrow-left-alt2"></span></a>
					<?php 
        }
        ?>
					<div class="rvp-page-head__titles">
						<div class="rvp-page-head__row">
							<h1 class="rvp-page-head__title"><?php 
        echo \esc_html( $title );
        ?></h1>
						</div>
						<p class="rvp-page-head__sub"><?php 
        echo \esc_html( $sub );
        ?></p>
					</div>
				</div>
				<div class="rvp-page-head__actions">
					<?php 
        self::all_rules_button();
        \RevivePress\Helpers\Docs::button( 'rules/create-a-rule/', 'rules', true );
        ?>
				</div>
			</header>

			<?php 
        $this->header_end();
        ?>
		<?php 
    }

    /**
     * "How do you want to start?" screen: Build with AI, from scratch, or
     * from a template.
     *
     * @return void
     */
    private function render_start() {
        $base = \admin_url( 'admin.php?page=revivepress&add=1' );
        $ai_state = self::ai_build_state();
        $this->start_head( \__( 'New Rule', 'wp-auto-republish' ), \__( 'How would you like to start? You can review and change everything before it is saved.', 'wp-auto-republish' ) );
        ?>
			<div class="rvp-start">
				<div class="rvp-start__paths">
					<?php 
        if ( 'ready' === $ai_state ) {
            ?>
						<a class="rvp-start__path rvp-start__path--ai" href="<?php 
            echo \esc_url( $base . '&mode=ai' );
            ?>">
					<?php 
        } else {
            ?>
						<div class="rvp-start__path rvp-start__path--ai is-unavailable">
					<?php 
        }
        ?>
						<span class="rvp-start__icon" aria-hidden="true"><span class="dashicons dashicons-superhero-alt"></span></span>
						<span class="rvp-start__badge"><?php 
        \esc_html_e( 'Fastest', 'wp-auto-republish' );
        ?></span>
						<strong class="rvp-start__title"><?php 
        \esc_html_e( 'Build with AI', 'wp-auto-republish' );
        ?></strong>
						<span class="rvp-start__desc"><?php 
        \esc_html_e( 'Describe it in your own words and get a ready rule in seconds.', 'wp-auto-republish' );
        ?></span>
						<span class="rvp-start__quote"><?php 
        \esc_html_e( '“Every Monday at 9am, republish 3 posts older than 6 months”', 'wp-auto-republish' );
        ?></span>
						<?php 
        if ( 'ready' === $ai_state ) {
            ?>
							<span class="rvp-start__cta"><?php 
            \esc_html_e( 'Describe your rule', 'wp-auto-republish' );
            ?><span class="dashicons dashicons-arrow-right-alt"></span></span>
						<?php 
        } elseif ( 'no_provider' === $ai_state ) {
            ?>
							<span class="rvp-start__note">
								<?php 
            \esc_html_e( 'Connect an AI provider (Anthropic, Google, OpenAI…) to use this.', 'wp-auto-republish' );
            ?>
								<?php 
            if ( AiSupport::connectors_url() ) {
                ?>
									<a href="<?php 
                echo \esc_url( AiSupport::connectors_url() );
                ?>"><?php 
                \esc_html_e( 'Connect a provider', 'wp-auto-republish' );
                ?></a>
								<?php 
            }
            ?>
							</span>
						<?php 
        } else {
            ?>
							<span class="rvp-start__note"><?php 
            \esc_html_e( 'Needs WordPress 7.0 or later, which adds the built-in AI client.', 'wp-auto-republish' );
            ?></span>
						<?php 
        }
        ?>
					<?php 
        if ( 'ready' === $ai_state ) {
            ?>
						</a>
					<?php 
        } else {
            ?>
						</div>
					<?php 
        }
        ?>

					<a class="rvp-start__path" href="<?php 
        echo \esc_url( $base . '&mode=scratch' );
        ?>">
						<span class="rvp-start__icon rvp-start__icon--plain" aria-hidden="true"><span class="dashicons dashicons-admin-generic"></span></span>
						<strong class="rvp-start__title"><?php 
        \esc_html_e( 'Start from scratch', 'wp-auto-republish' );
        ?></strong>
						<span class="rvp-start__desc"><?php 
        \esc_html_e( 'Open the full builder and set the schedule, post selection and behaviour yourself.', 'wp-auto-republish' );
        ?></span>
						<span class="rvp-start__cta"><?php 
        \esc_html_e( 'Open the builder', 'wp-auto-republish' );
        ?><span class="dashicons dashicons-arrow-right-alt"></span></span>
					</a>
				</div>

				<h2 class="rvp-start__heading"><?php 
        \esc_html_e( 'Or start from a template', 'wp-auto-republish' );
        ?></h2>
				<div class="rvp-start__templates">
					<?php 
        foreach ( RuleTemplates::all() as $key => $tpl ) {
            ?>
						<a class="rvp-start__template" href="<?php 
            echo \esc_url( $base . '&template=' . \rawurlencode( (string) $key ) );
            ?>">
							<span class="rvp-start__template-icon" aria-hidden="true"><span class="dashicons dashicons-<?php 
            echo \esc_attr( ( isset( $tpl['icon'] ) ? $tpl['icon'] : 'backup' ) );
            ?>"></span></span>
							<span class="flex min-w-0 flex-col gap-0.5">
								<strong><?php 
            echo \esc_html( ( isset( $tpl['title'] ) ? $tpl['title'] : $key ) );
            ?></strong>
								<span><?php 
            echo \esc_html( ( isset( $tpl['desc'] ) ? $tpl['desc'] : '' ) );
            ?></span>
							</span>
						</a>
					<?php 
        }
        ?>
				</div>
			</div>
		</div>
		<?php 
    }

    /**
     * "Build with AI" screen: describe → summary card → refine / create /
     * edit in the builder. The JS drives it through the REST routes.
     *
     * @return void
     */
    private function render_ai_builder() {
        $start = \admin_url( 'admin.php?page=revivepress&add=1' );
        $state = self::ai_build_state();
        $this->start_head( \__( 'Build with AI', 'wp-auto-republish' ), \__( 'Describe the rule in your own words. You will see exactly what it does before anything is saved.', 'wp-auto-republish' ), $start );
        if ( 'ready' !== $state ) {
            ?>
			<div class="rvp-empty">
				<span class="rvp-empty__icon" aria-hidden="true"><span class="dashicons dashicons-admin-plugins"></span></span>
				<h2><?php 
            echo \esc_html( ( 'no_provider' === $state ? \__( 'Connect an AI provider first', 'wp-auto-republish' ) : \__( 'Build with AI needs WordPress 7.0', 'wp-auto-republish' ) ) );
            ?></h2>
				<p><?php 
            \esc_html_e( 'It uses the AI provider connected under Settings → Connectors. RevivePress never sees your key.', 'wp-auto-republish' );
            ?></p>
				<div class="rvp-empty__actions">
					<?php 
            if ( 'no_provider' === $state && AiSupport::connectors_url() ) {
                ?>
						<a class="button button-primary rvp-btn rvp-btn--primary" href="<?php 
                echo \esc_url( AiSupport::connectors_url() );
                ?>"><?php 
                \esc_html_e( 'Connect a provider', 'wp-auto-republish' );
                ?></a>
					<?php 
            }
            ?>
					<a class="button rvp-btn" href="<?php 
            echo \esc_url( $start . '&mode=scratch' );
            ?>"><?php 
            \esc_html_e( 'Start from scratch', 'wp-auto-republish' );
            ?></a>
				</div>
			</div>
			</div>
			<?php 
            return;
        }
        $examples = array(
            \__( 'Every Monday at 9am, republish 3 posts older than 6 months', 'wp-auto-republish' ),
            \__( 'One random post older than a year, every day at 8:30', 'wp-auto-republish' ),
            \__( 'Weekends only: bring back my most commented posts', 'wp-auto-republish' ),
            \__( 'Twice a week, republish old posts but skip anything from the News category', 'wp-auto-republish' )
        );
        ?>
			<div class="rvp-aib" data-rvp-aib>
				<section class="rvp-card rvp-aib__compose" data-aib-compose>
					<div class="rvp-card__body">
						<label class="rvp-aib__label" for="rvp-aib-input"><?php 
        \esc_html_e( 'What should this rule do?', 'wp-auto-republish' );
        ?></label>
						<textarea id="rvp-aib-input" class="rvp-aib__input" rows="3" maxlength="<?php 
        echo (int) RuleDrafter::INPUT_MAX;
        ?>" placeholder="<?php 
        \esc_attr_e( 'e.g. Every Monday at 9am, republish 3 posts older than 6 months from the News category', 'wp-auto-republish' );
        ?>" data-aib-input></textarea>
						<div class="rvp-aib__examples">
							<span class="rvp-aib__examples-label"><?php 
        \esc_html_e( 'Try:', 'wp-auto-republish' );
        ?></span>
							<?php 
        foreach ( $examples as $example ) {
            ?>
								<button type="button" class="rvp-aib__example" data-aib-example><?php 
            echo \esc_html( $example );
            ?></button>
							<?php 
        }
        ?>
						</div>
						<div class="rvp-aib__bar">
							<span class="rvp-aib__hint"><span class="dashicons dashicons-lock"></span><?php 
        \esc_html_e( 'Nothing is saved until you confirm.', 'wp-auto-republish' );
        ?></span>
							<button type="button" class="button button-primary rvp-btn rvp-btn--primary" data-aib-generate><span class="dashicons dashicons-superhero-alt"></span><?php 
        \esc_html_e( 'Generate rule', 'wp-auto-republish' );
        ?></button>
						</div>
					</div>
				</section>

				<div class="rvp-aib__loading" data-aib-loading hidden>
					<span class="spinner is-active"></span>
					<span data-aib-loading-text><?php 
        \esc_html_e( 'Building your rule…', 'wp-auto-republish' );
        ?></span>
				</div>

				<section class="rvp-card rvp-aib__result" data-aib-result hidden aria-live="polite">
					<div class="rvp-aib__result-head">
						<span class="rvp-start__icon" aria-hidden="true"><span class="dashicons dashicons-superhero-alt"></span></span>
						<div class="flex min-w-0 flex-1 flex-col gap-1">
							<label class="screen-reader-text" for="rvp-aib-name"><?php 
        \esc_html_e( 'Rule name', 'wp-auto-republish' );
        ?></label>
							<input type="text" id="rvp-aib-name" class="rvp-aib__name" maxlength="190" data-aib-name />
							<span class="rvp-aib__request" data-aib-history></span>
						</div>
						<span class="rvp-pill rvp-pill--status"><?php 
        \esc_html_e( 'Draft · not saved', 'wp-auto-republish' );
        ?></span>
					</div>

					<div class="rvp-aib__grid">
						<div>
							<h3 class="rvp-aib__h"><?php 
        \esc_html_e( 'What it will do', 'wp-auto-republish' );
        ?></h3>
							<ul class="rvp-aib__items" data-aib-items></ul>
						</div>
						<div>
							<h3 class="rvp-aib__h"><?php 
        \esc_html_e( 'Next runs', 'wp-auto-republish' );
        ?></h3>
							<ul class="rvp-aib__runs" data-aib-runs></ul>
						</div>
					</div>

					<div class="rvp-aib__warnings" data-aib-warnings hidden></div>

					<div class="rvp-aib__refine">
						<label class="screen-reader-text" for="rvp-aib-refine"><?php 
        \esc_html_e( 'Ask for a change', 'wp-auto-republish' );
        ?></label>
						<input type="text" id="rvp-aib-refine" class="rvp-aib__refine-input" maxlength="<?php 
        echo (int) RuleDrafter::INPUT_MAX;
        ?>" placeholder="<?php 
        \esc_attr_e( 'Not quite right? Ask for a change, e.g. “make it 5 posts, on Fridays”', 'wp-auto-republish' );
        ?>" data-aib-refine />
						<button type="button" class="button rvp-btn" data-aib-refine-go><span class="dashicons dashicons-update"></span><?php 
        \esc_html_e( 'Update', 'wp-auto-republish' );
        ?></button>
					</div>

					<div class="rvp-aib__actions">
						<button type="button" class="rvp-aib__link" data-aib-reset><?php 
        \esc_html_e( 'Start over', 'wp-auto-republish' );
        ?></button>
						<div class="flex flex-wrap items-center gap-2">
							<a class="button rvp-btn" href="#" data-aib-edit><span class="dashicons dashicons-edit"></span><?php 
        \esc_html_e( 'Edit details', 'wp-auto-republish' );
        ?></a>
							<button type="button" class="button button-primary rvp-btn rvp-btn--primary" data-aib-save><span class="dashicons dashicons-yes"></span><?php 
        \esc_html_e( 'Create rule', 'wp-auto-republish' );
        ?></button>
						</div>
					</div>
				</section>
			</div>
		</div>
		<?php 
    }

    /**
     * Notice above a builder that opened pre-filled.
     *
     * @param array|null $draft    AI draft.
     * @param array|null $template Template.
     *
     * @return void
     */
    private static function render_prefill_notice( $draft, $template ) {
        ?>
		<div class="rvp-prefill<?php 
        echo ( $draft ? ' rvp-prefill--ai' : '' );
        ?>">
			<span class="dashicons dashicons-<?php 
        echo ( $draft ? 'superhero-alt' : 'layout' );
        ?>" aria-hidden="true"></span>
			<div class="flex min-w-0 flex-col gap-0.5">
				<?php 
        if ( $draft ) {
            ?>
					<strong><?php 
            \esc_html_e( 'Drafted with AI. The highlighted settings came from your description; review them, then save.', 'wp-auto-republish' );
            ?></strong>
					<span>
						<?php 
            /* translators: %s: the description the user typed. */
            echo \esc_html( \sprintf( \__( 'You asked: “%s”', 'wp-auto-republish' ), \implode( ' → ', (array) $draft['history'] ) ) );
            ?>
					</span>
					<?php 
            foreach ( (array) $draft['warnings'] as $warning ) {
                ?>
						<span class="rvp-prefill__warn"><?php 
                echo \esc_html( ( \is_scalar( $warning ) ? (string) $warning : '' ) );
                ?></span>
					<?php 
            }
            ?>
				<?php 
        } else {
            ?>
					<strong>
						<?php 
            /* translators: %s: template name. */
            echo \esc_html( \sprintf( \__( 'Started from the “%s” template.', 'wp-auto-republish' ), $template['name'] ) );
            ?>
					</strong>
					<span><?php 
            \esc_html_e( 'Adjust anything you like, then click Create Rule. Nothing runs before that, and a rule created with the switch at the top turned off stays paused.', 'wp-auto-republish' );
            ?></span>
				<?php 
        }
        ?>
			</div>
		</div>
		<?php 
    }

    /**
     * Render the rule builder.
     *
     * @param int $rule_id Rule ID (0 = new).
     *
     * @return void
     */
    private function render_form( $rule_id ) {
        $rule = ( $rule_id ? RuleStore::get( $rule_id ) : null );
        $config = ( $rule ? RuleStore::decode_config( $rule ) : array() );
        if ( isset( $config['schedule'] ) && is_array( $config['schedule'] ) ) {
            $sched = Config::sanitize( $config['schedule'] );
        } else {
            // New rules open on the one-time card.
            $sched = Config::defaults();
            $sched['mode'] = 'after';
        }
        $name = ( $rule ? (string) $rule['name'] : '' );
        $enabled = ( $rule ? (bool) $rule['enabled'] : true );
        $format = Clock::display_format();
        // A new rule can open pre-filled: from "Build with AI" (a sanitized,
        // unsaved draft) or from a template.
        $draft = null;
        $template = null;
        if ( !$rule ) {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended
            if ( isset( $_GET['ai_draft'] ) && \class_exists( RuleDrafter::class ) ) {
                $draft = RuleDrafter::take_draft();
                if ( $draft && isset( $_GET['name'] ) ) {
                    $renamed = RuleStore::sanitize_name( \sanitize_text_field( \wp_unslash( $_GET['name'] ) ) );
                    if ( '' !== $renamed ) {
                        $draft['name'] = $renamed;
                    }
                }
            } elseif ( isset( $_GET['template'] ) ) {
                $template = RuleTemplates::get( \sanitize_key( \wp_unslash( $_GET['template'] ) ) );
            }
            // phpcs:enable
            $prefill = ( $draft ? $draft : $template );
            if ( $prefill ) {
                $config = $prefill['config'];
                $sched = Config::sanitize( $config['schedule'] );
                $name = (string) $prefill['name'];
            }
        }
        // At the free-tier limit every creation affordance points at the upsell
        // screen instead of an action the server would reject.
        $can_create = RuleStore::can_create_rules();
        self::wrap_open();
        ?>
			<header class="rvp-page-head">
				<div class="rvp-page-head__id">
					<?php 
        self::back_link();
        ?>
					<div class="rvp-page-head__titles">
						<div class="rvp-page-head__row">
							<h1 class="rvp-page-head__title"><?php 
        echo \esc_html( ( $rule ? $rule['name'] : \__( 'New Rule', 'wp-auto-republish' ) ) );
        ?></h1>
							<span class="rvp-switch rvp-switch--lg">
								<input type="checkbox" id="rvp-rule-enabled" name="rvp_rule[enabled]" value="1" form="rvp-rule-form" <?php 
        \checked( $enabled );
        ?> />
								<span class="rvp-switch__ui" aria-hidden="true"></span>
								<label class="rvp-switch__label" for="rvp-rule-enabled"><?php 
        echo \esc_html( ( $enabled ? \__( 'Enabled', 'wp-auto-republish' ) : \__( 'Disabled', 'wp-auto-republish' ) ) );
        ?></label>
							</span>
						</div>
						<p class="rvp-page-head__sub"><?php 
        echo \esc_html( ( $rule ? \__( 'Adjust the schedule, the posts it picks and how they are republished. The Rule summary on the right lists the upcoming runs.', 'wp-auto-republish' ) : \__( 'Name the rule, choose a schedule and decide which posts it picks. Nothing runs until you click Create Rule; turn the switch off first to create it paused.', 'wp-auto-republish' ) ) );
        ?></p>
					</div>
				</div>
				<div class="rvp-page-head__actions">
					<?php 
        self::all_rules_button();
        self::add_rule_button( $can_create );
        \RevivePress\Helpers\Docs::button( 'rules/create-a-rule/', 'rule-builder', true );
        ?>
				</div>
			</header>

			<?php 
        $this->header_end();
        ?>

			<form method="post" action="<?php 
        echo \esc_url( \admin_url( 'admin.php?page=revivepress' ) );
        ?>" id="rvp-rule-form"<?php 
        echo ( $draft && !empty( $draft['fields'] ) ? " data-rvp-ai-fields='" . \esc_attr( (string) \wp_json_encode( \array_values( (array) $draft['fields'] ) ) ) . "'" : '' );
        ?> data-rvp-now="<?php 
        echo \esc_attr( Clock::utc_to_local( Clock::now(), 'Y-m-d\\TH:i' ) );
        ?>">
				<?php 
        \wp_nonce_field( 'rvp_rule_save' );
        ?>
				<input type="hidden" name="rvp_action" value="save" />
				<input type="hidden" name="rule_id" value="<?php 
        echo \esc_attr( ( $rule ? (int) $rule['rule_id'] : 0 ) );
        ?>" />

				<div class="grid grid-cols-[minmax(0,1fr)_320px] max-[1100px]:grid-cols-[minmax(0,1fr)] items-start gap-4">
					<div class="flex min-w-0 flex-col gap-4">

						<?php 
        if ( $draft || $template ) {
            self::render_prefill_notice( $draft, $template );
        }
        ?>

						<section class="rvp-card" id="rvp-rule-sec-schedule" data-rvp-section="schedule">
							<?php 
        self::card_head(
            '',
            'clock',
            \__( 'Schedule', 'wp-auto-republish' ),
            \__( 'Name the rule and choose when it fires. Times use the site timezone.', 'wp-auto-republish' )
        );
        ?>
							<div class="rvp-card__body">
								<div class="rvp-fields">
									<?php 
        self::field_open( \__( 'Rule name', 'wp-auto-republish' ), \__( 'Shown in the rules list, the calendar and Event Logs.', 'wp-auto-republish' ) );
        ?>
										<input type="text" id="rvp_rule_name" name="rvp_rule[name]" class="rvp-input w-full text-sm!" value="<?php 
        echo \esc_attr( $name );
        ?>" placeholder="<?php 
        \esc_attr_e( 'e.g. Revive evergreen posts weekly', 'wp-auto-republish' );
        ?>" required />
									<?php 
        self::field_close();
        ?>
								</div>
								<?php 
        self::render_schedule_fields( $sched, 'rvp_rule[schedule]', $config );
        ?>
							</div>
						</section>

						<section class="rvp-card" id="rvp-rule-sec-selection" data-rvp-section="selection">
							<?php 
        self::card_head(
            'green',
            'filter',
            \__( 'Post selection', 'wp-auto-republish' ),
            \__( 'Which posts are eligible each time the rule fires, and how many it picks.', 'wp-auto-republish' )
        );
        ?>
							<div class="rvp-card__body">
								<?php 
        $this->render_selection_fields( $config );
        ?>

								<?php 
        if ( RuleStore::woo_available() ) {
            ?>
									<?php 
            $rvp_woo_on = \in_array( 'product', (array) (( isset( $config['post_types'] ) ? $config['post_types'] : array() )), true );
            ?>
									<div class="rvp-rule-group" data-rvp-woo-card<?php 
            echo ( $rvp_woo_on ? '' : ' hidden' );
            ?>>
										<?php 
            self::group_head( \__( 'WooCommerce', 'wp-auto-republish' ), \__( 'Which products this rule may pick. Other post types are not affected.', 'wp-auto-republish' ) );
            ?>
										<?php 
            $this->render_woo_fields( $config );
            ?>
									</div>
								<?php 
        }
        ?>

								<div class="rvp-rule-group">
									<?php 
        self::group_head( \__( 'Search Console targeting', 'wp-auto-republish' ), \__( 'Pick posts by their Google Search performance: losing traffic, ranking just off page one, or about to enter their busy season.', 'wp-auto-republish' ) );
        ?>
									<?php 
        $this->render_search_fields( $config );
        ?>
								</div>
							</div>
						</section>

						<section class="rvp-card" id="rvp-rule-sec-action" data-rvp-section="action">
							<?php 
        self::card_head(
            'amber',
            'update',
            \__( 'Republish action', 'wp-auto-republish' ),
            \__( 'What happens to each post this rule picks.', 'wp-auto-republish' )
        );
        ?>
							<div class="rvp-card__body">
								<?php 
        $this->render_behaviour_fields( $config );
        ?>
							</div>
						</section>

						<section class="rvp-card" id="rvp-rule-sec-ai" data-rvp-section="ai">
							<?php 
        self::card_head(
            'indigo',
            'superhero-alt',
            \__( 'AI refresh & selection', 'wp-auto-republish' ),
            \__( 'Freshen each post this rule republishes, and pick only posts that are still evergreen, with your connected AI provider.', 'wp-auto-republish' ),
            true
        );
        ?>
							<div class="rvp-card__body">
								<?php 
        $this->render_ai_refresh_fields( $config );
        ?>
							</div>
						</section>

						<section class="rvp-card" id="rvp-rule-sec-social" data-rvp-section="social">
							<?php 
        self::card_head(
            'teal',
            'share',
            \__( 'Social sharing', 'wp-auto-republish' ),
            \__( 'Which connected accounts share the posts this rule republishes.', 'wp-auto-republish' ),
            true
        );
        ?>
							<div class="rvp-card__body">
								<?php 
        $this->render_social_fields( $config );
        ?>
							</div>
						</section>

					</div>

					<aside class="rvp-rule-aside sticky top-[46px] flex flex-col gap-4 max-[1100px]:static">
						<div class="rvp-card rvp-rule-summary" data-rvp-preview>
							<?php 
        self::card_head(
            '',
            'list-view',
            \__( 'Rule summary', 'wp-auto-republish' ),
            \__( 'Updated as you edit. Click a line to go to it.', 'wp-auto-republish' )
        );
        ?>
							<div class="rvp-card__body">
								<?php 
        self::render_section_nav( $sched );
        ?>
								<?php 
        $rvp_runs = Recurrence::preview( $sched, Clock::now(), (int) $this->do_filter( 'preview/runs', 5 ) );
        ?>
								<div class="rvp-preview__runs" data-rvp-preview-runs>
									<h4><?php 
        \esc_html_e( 'Upcoming runs', 'wp-auto-republish' );
        ?></h4>
									<ol>
										<?php 
        if ( empty( $rvp_runs ) ) {
            ?>
											<li class="rvp-preview__idle"><?php 
            \esc_html_e( 'No upcoming runs', 'wp-auto-republish' );
            ?></li>
										<?php 
        } else {
            ?>
											<?php 
            foreach ( $rvp_runs as $epoch ) {
                ?>
												<li><?php 
                echo \esc_html( \wp_date( $format, $epoch ) );
                ?></li>
											<?php 
            }
            ?>
										<?php 
        }
        ?>
									</ol>
								</div>
								<ul class="rvp-preview__warnings" data-rvp-preview-warnings hidden></ul>
							</div>
						</div>

						<div class="rvp-preview-actions">
							<?php 
        // Existing rules start blocked: rules-page.js unblocks saving once the form differs from what is stored.
        ?>
							<button type="submit" class="button button-primary rvp-btn rvp-btn--primary<?php 
        echo ( $rule ? ' is-blocked' : '' );
        ?>"<?php 
        echo ( $rule ? ' disabled="disabled" title="' . \esc_attr__( 'Change a setting to enable saving.', 'wp-auto-republish' ) . '"' : '' );
        ?>>
								<svg class="inline-block! align-middle! w-4! h-4! flex-none! mr-[2px]!" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
								<?php 
        echo \esc_html( ( $rule ? \__( 'Save Rule', 'wp-auto-republish' ) : \__( 'Create Rule', 'wp-auto-republish' ) ) );
        ?>
							</button>
							<?php 
        if ( $rule ) {
            ?>
								<?php 
            $rule_id = (int) $rule['rule_id'];
            ?>
								<div class="rvp-preview-actions__row">
									<a class="button rvp-btn rvp-duplicate-link" href="<?php 
            echo \esc_url( ( $can_create ? self::action_url( 'duplicate', $rule_id ) : \admin_url( 'admin.php?page=revivepress&add=1' ) ) );
            ?>" title="<?php 
            \esc_attr_e( 'Duplicate', 'wp-auto-republish' );
            ?>">
										<span class="dashicons dashicons-admin-page"></span>
										<?php 
            \esc_html_e( 'Duplicate', 'wp-auto-republish' );
            ?>
									</a>
									<a class="button rvp-btn" href="<?php 
            echo \esc_url( self::action_url( 'export', $rule_id ) );
            ?>" title="<?php 
            \esc_attr_e( 'Export', 'wp-auto-republish' );
            ?>">
										<span class="dashicons dashicons-download"></span>
										<?php 
            \esc_html_e( 'Export', 'wp-auto-republish' );
            ?>
									</a>
									<a class="button rvp-btn rvp-btn--danger rvp-delete-link" href="<?php 
            echo \esc_url( self::action_url( 'delete', $rule_id ) );
            ?>" data-rvp-confirm="<?php 
            \esc_attr_e( 'Delete this rule? Its schedule is removed with it.', 'wp-auto-republish' );
            ?>" title="<?php 
            \esc_attr_e( 'Delete', 'wp-auto-republish' );
            ?>" aria-label="<?php 
            \esc_attr_e( 'Delete', 'wp-auto-republish' );
            ?>">
										<span class="dashicons dashicons-trash"></span>
									</a>
								</div>
							<?php 
        }
        ?>
						</div>
					</aside>
				</div>
			</form>
		</div>
		<?php 
    }

    /**
     * Render the schedule editor (mode cards + progressive disclosure).
     *
     * Public: the field names are parameterised by $base so the same editor
     * can be embedded under another form key.
     *
     * @param array  $sched Normalized schedule config.
     * @param string $base  Form field name base.
     * @param array|null $config Rule config. When given, the Daily window,
     *                           Ends and Random delay rows go in a collapsed
     *                           "More schedule options" section. Since 2.1.3.
     *
     * @return void
     */
    public static function render_schedule_fields( array $sched, $base = 'schedule', $config = null ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        $mode = ( isset( $sched['mode'] ) && 'disable' !== $sched['mode'] ? $sched['mode'] : 'after' );
        $kind = ( in_array( $mode, array('after', 'date'), true ) ? 'once' : $mode );
        // One-time and Custom dates are Premium. Free installs default to the
        // recurring card, but the locked cards stay selectable so their fields
        // can still be explored — Config::sanitize() pins what is stored.
        $premium_kinds = array('once', 'custom');
        if ( !$premium && in_array( $kind, $premium_kinds, true ) ) {
            $kind = 'recurring';
        }
        $modes = array(
            'once'      => array(\__( 'One-time', 'wp-auto-republish' ), \__( 'After an interval or on a date', 'wp-auto-republish' ), 'clock'),
            'recurring' => array(\__( 'Recurring', 'wp-auto-republish' ), \__( 'Repeats until it ends', 'wp-auto-republish' ), 'update-alt'),
            'custom'    => array(\__( 'Custom dates', 'wp-auto-republish' ), \__( 'Your own ordered list', 'wp-auto-republish' ), 'editor-ol'),
        );
        // Field names and the disclosure conditions built from them.
        $name = function ( $key ) use($base) {
            return $base . '[' . $key . ']';
        };
        $recurring = array(
            $name( 'kind' ) => 'recurring',
        );
        $by = ( isset( $sched['by'] ) ? $sched['by'] : 'month' );
        ?>
		<div class="grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-2.5" role="radiogroup" aria-label="<?php 
        \esc_attr_e( 'Schedule mode', 'wp-auto-republish' );
        ?>">
			<?php 
        foreach ( $modes as $value => $data ) {
            self::mode_card(
                $name( 'kind' ),
                $value,
                $kind === $value,
                $data[2],
                $data[0],
                $data[1],
                !$premium && in_array( $value, $premium_kinds, true )
            );
        }
        ?>
		</div>

		<?php 
        ?>

		<div class="rvp-fields">
			<?php 
        // One-time and Custom dates are Premium and cannot be selected, so
        // their dependent fields are not rendered at all rather than left in
        // the DOM behind a disclosure that can never open.
        if ( $premium ) {
            $once = array(
                $name( 'kind' ) => 'once',
            );
            self::field_open( \__( 'Run trigger', 'wp-auto-republish' ), \__( 'Choose whether to republish relative to save time or on a specific date.', 'wp-auto-republish' ), array(
                'when' => $once,
            ) );
            self::segment( $name( 'mode' ), array(
                'after' => array(\__( 'After interval', 'wp-auto-republish' ), 'date' !== $mode),
                'date'  => array(\__( 'On date', 'wp-auto-republish' ), 'date' === $mode),
            ) );
            self::field_close();
            self::field_open( \__( 'Republish after', 'wp-auto-republish' ), \__( 'Runs once, this long after saving the rule. Saving the rule again starts the countdown again.', 'wp-auto-republish' ), array(
                'when' => $once + array(
                    $name( 'mode' ) => 'after',
                ),
            ) );
            ?>
					<input type="number" name="<?php 
            echo \esc_attr( $name( 'after_number' ) );
            ?>" min="1" max="365" class="rvp-input w-20 flex-none" value="<?php 
            echo \esc_attr( (string) (( isset( $sched['after']['number'] ) ? $sched['after']['number'] : 1 )) );
            ?>" />
					<select name="<?php 
            echo \esc_attr( $name( 'after_unit' ) );
            ?>" class="rvp-input flex-1">
						<?php 
            $units = array();
            foreach ( array(
                'minutes',
                'hours',
                'days',
                'weeks',
                'months',
                'years'
            ) as $unit ) {
                $units[$unit] = self::unit_label( $unit );
            }
            self::print_options( $units, ( isset( $sched['after']['unit'] ) ? $sched['after']['unit'] : 'days' ) );
            ?>
					</select>
				<?php 
            self::field_close();
            list( $on_value, $on_min ) = self::datetime_local( ( isset( $sched['on_date'] ) ? (string) $sched['on_date'] : '' ), ( isset( $sched['at_time'] ) ? (string) $sched['at_time'] : '' ) );
            self::field_open( \__( 'Publish on', 'wp-auto-republish' ), \__( 'Exact date and time when the post will republish.', 'wp-auto-republish' ), array(
                'when' => $once + array(
                    $name( 'mode' ) => 'date',
                ),
            ) );
            ?>
					<input type="datetime-local" name="<?php 
            echo \esc_attr( $name( 'on_date' ) );
            ?>" value="<?php 
            echo \esc_attr( $on_value );
            ?>" min="<?php 
            echo \esc_attr( $on_min );
            ?>" class="rvp-input flex-1" />
				<?php 
            self::field_close();
        }
        // Recurring fields.
        self::field_open( \__( 'Repeats every', 'wp-auto-republish' ), \__( 'How often the republish recurrence should trigger.', 'wp-auto-republish' ), array(
            'when' => $recurring,
        ) );
        ?>
				<input type="number" name="<?php 
        echo \esc_attr( $name( 'every' ) );
        ?>" min="1" max="365" class="rvp-input w-[70px]! flex-[0_0_70px]!" value="<?php 
        echo \esc_attr( (string) (( isset( $sched['every'] ) ? $sched['every'] : 1 )) );
        ?>" />
				<select name="<?php 
        echo \esc_attr( $name( 'repeats' ) );
        ?>" class="rvp-input flex-1">
					<?php 
        $repeats = array();
        foreach ( array(
            'minutes',
            'hourly',
            'daily',
            'weekly',
            'monthly',
            'yearly'
        ) as $repeat ) {
            $repeats[$repeat] = self::repeat_label( $repeat );
        }
        self::print_options( $repeats, ( isset( $sched['repeats'] ) ? $sched['repeats'] : 'daily' ) );
        ?>
				</select>
			<?php 
        self::field_close();
        // Weekday filter (daily/hourly/minute recurrences).
        $day_keys = array(
            'sun',
            'mon',
            'tue',
            'wed',
            'thu',
            'fri',
            'sat'
        );
        $weekdays = (array) (( isset( $sched['weekdays'] ) ? $sched['weekdays'] : array() ));
        // WP_Locale::$weekday_abbrev is keyed by the translated day name,
        // not by index: resolve each index through get_weekday().
        $day_labels = array(
            'Sun',
            'Mon',
            'Tue',
            'Wed',
            'Thu',
            'Fri',
            'Sat'
        );
        if ( isset( $GLOBALS['wp_locale'] ) && $GLOBALS['wp_locale'] instanceof \WP_Locale ) {
            foreach ( $day_keys as $index => $day ) {
                $day_labels[$index] = $GLOBALS['wp_locale']->get_weekday_abbrev( $GLOBALS['wp_locale']->get_weekday( $index ) );
            }
        }
        self::field_open( \__( 'Run on weekdays', 'wp-auto-republish' ), \__( 'Runs only on the selected days. Leave all unchecked for every day.', 'wp-auto-republish' ), array(
            'when' => $recurring + array(
                $name( 'repeats' ) => 'daily|hourly|minutes',
            ),
            'ctrl' => 'rvp-field__ctrl--full',
        ) );
        ?>
				<div class="flex w-full max-w-full flex-wrap justify-start gap-2">
					<?php 
        foreach ( $day_keys as $index => $day ) {
            ?>
						<label class="rvp-chip<?php 
            echo ( \in_array( $day, $weekdays, true ) ? ' is-active' : '' );
            ?>">
							<input type="checkbox" name="<?php 
            echo \esc_attr( $base );
            ?>[weekdays][]" value="<?php 
            echo \esc_attr( $day );
            ?>" <?php 
            \checked( \in_array( $day, $weekdays, true ) );
            ?> />
							<span><?php 
            echo \esc_html( ( isset( $day_labels[$index] ) ? $day_labels[$index] : ucfirst( $day ) ) );
            ?></span>
						</label>
					<?php 
        }
        ?>
				</div>
			<?php 
        self::field_close();
        self::field_open( \__( 'Monthly pattern', 'wp-auto-republish' ), \__( 'Repeat on the same day of month or same day of week.', 'wp-auto-republish' ), array(
            'when' => $recurring + array(
                $name( 'repeats' ) => 'monthly',
            ),
        ) );
        self::segment( $name( 'by' ), array(
            'month' => array(\__( 'Same day', 'wp-auto-republish' ), 'month' === $by),
            'week'  => array(\__( 'Same weekday', 'wp-auto-republish' ), 'week' === $by),
        ) );
        self::field_close();
        list( $start_value, $start_min ) = self::datetime_local( ( isset( $sched['start_date'] ) ? (string) $sched['start_date'] : '' ), ( isset( $sched['at_time'] ) ? (string) $sched['at_time'] : '' ) );
        self::field_open( \__( 'Starts on', 'wp-auto-republish' ), \__( 'Date and time when the recurring schedule begins.', 'wp-auto-republish' ), array(
            'when' => $recurring,
        ) );
        ?>
				<input type="datetime-local" name="<?php 
        echo \esc_attr( $name( 'start_date' ) );
        ?>" value="<?php 
        echo \esc_attr( $start_value );
        ?>" min="<?php 
        echo \esc_attr( $start_min );
        ?>" class="rvp-input w-full" />
			<?php 
        self::field_close();
        if ( $premium ) {
            self::field_open( \__( 'Dates & times', 'wp-auto-republish' ), \__( 'One date per line, format YYYY-MM-DD HH:MM:SS. They run in order, once each.', 'wp-auto-republish' ), array(
                'class' => 'rvp-field--stacked',
                'when'  => array(
                    $name( 'kind' ) => 'custom',
                ),
            ) );
            ?>
					<textarea name="<?php 
            echo \esc_attr( $name( 'dates' ) );
            ?>" rows="5" class="rvp-input min-h-[110px] w-full max-w-full resize-y rounded-lg px-3 py-2.5 text-xs leading-[1.6] [font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace]" placeholder="2026-05-15 09:30:00"><?php 
            echo \esc_textarea( implode( "\n", (array) (( isset( $sched['dates'] ) ? $sched['dates'] : array() )) ) );
            ?></textarea>
				<?php 
            self::field_close();
        }
        // Daily window and Ends, collapsed with the Random delay when a
        // rule config is given: the last row of the box, like "More
        // filters", open when one of them is in use.
        if ( \is_array( $config ) ) {
            ?>
				<details class="rvp-setting-details"<?php 
            echo ( self::schedule_more_is_default( $sched, $config ) ? '' : ' open' );
            ?>>
					<summary><span class="dashicons dashicons-admin-generic"></span> <?php 
            \esc_html_e( 'More schedule options', 'wp-auto-republish' );
            ?></summary>
					<?php 
            self::render_schedule_more_fields( $sched, $base, false );
            self::render_jitter_field( $config, false );
            ?>
				</details>
				<?php 
        } else {
            self::render_schedule_more_fields( $sched, $base );
        }
        // No "When finished" here: a rule has no single post whose status
        // could change when its schedule ends (the post metabox has it).
        ?>
		</div>
		<?php 
    }

    /**
     * The less used schedule rows: Daily window and Ends.
     *
     * @since 2.1.3
     *
     * @param array  $sched Normalized schedule config.
     * @param string $base  Form field name base.
     * @param bool   $wrap  Print the rows' own field box.
     *
     * @return void
     */
    public static function render_schedule_more_fields( array $sched, $base = 'schedule', $wrap = true ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        $name = function ( $key ) use($base) {
            return $base . '[' . $key . ']';
        };
        $recurring = array(
            $name( 'kind' ) => 'recurring',
        );
        echo ( $wrap ? '<div class="rvp-fields">' : '' );
        ?>
			<?php 
        // Daily window: applies to every recurring kind since the
        // Global → Rule unification (the engine clamps runs into it).
        self::field_open( \__( 'Daily window', 'wp-auto-republish' ), \__( 'Runs are placed inside this window; leave empty for no restriction.', 'wp-auto-republish' ), array(
            'when' => $recurring,
        ) );
        ?>
				<input type="time" step="60" name="<?php 
        echo \esc_attr( $name( 'window_start' ) );
        ?>" value="<?php 
        echo \esc_attr( Config::to_hhmm( ( isset( $sched['window_start'] ) ? $sched['window_start'] : '' ) ) );
        ?>" class="rvp-input flex-1" />
				<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'to', 'wp-auto-republish' );
        ?></span>
				<input type="time" step="60" name="<?php 
        echo \esc_attr( $name( 'window_end' ) );
        ?>" value="<?php 
        echo \esc_attr( Config::to_hhmm( ( isset( $sched['window_end'] ) ? $sched['window_end'] : '' ) ) );
        ?>" class="rvp-input flex-1" />
			<?php 
        self::field_close();
        // Shared "Ends" field.
        self::field_open( \__( 'Ends', 'wp-auto-republish' ), \__( 'Stop condition for this schedule.', 'wp-auto-republish' ), array(
            'when'   => array(
                $name( 'kind' ) => 'recurring|custom',
            ),
            'locked' => !$premium,
        ) );
        ?>
				<select name="<?php 
        echo \esc_attr( $name( 'end' ) );
        ?>" class="rvp-input flex-1" data-rvp-end>
					<?php 
        self::print_options( array(
            'never' => \__( 'Never', 'wp-auto-republish' ),
            'after' => \__( 'After N runs', 'wp-auto-republish' ),
            'on'    => \__( 'On a date', 'wp-auto-republish' ),
        ), ( isset( $sched['end'] ) ? $sched['end'] : 'never' ) );
        ?>
				</select>
				<span class="rvp-cond inline-flex" data-rvp-when='<?php 
        echo self::when_attr( array(
            $name( 'end' ) => 'after',
        ) );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in when_attr().
        ?>'>
					<input type="number" name="<?php 
        echo \esc_attr( $name( 'end_after' ) );
        ?>" min="1" class="rvp-input w-[75px] flex-none" value="<?php 
        echo \esc_attr( (string) (( isset( $sched['end_after'] ) ? $sched['end_after'] : 1 )) );
        ?>" placeholder="<?php 
        \esc_attr_e( 'Runs', 'wp-auto-republish' );
        ?>" />
				</span>
				<span class="rvp-cond inline-flex" data-rvp-when='<?php 
        echo self::when_attr( array(
            $name( 'end' ) => 'on',
        ) );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in when_attr().
        ?>'>
					<input type="date" name="<?php 
        echo \esc_attr( $name( 'end_on' ) );
        ?>" value="<?php 
        echo \esc_attr( ( isset( $sched['end_on'] ) ? $sched['end_on'] : '' ) );
        ?>" min="<?php 
        echo \esc_attr( Clock::utc_to_local( Clock::now(), 'Y-m-d' ) );
        ?>" class="rvp-input w-[150px] flex-none" />
				</span>
			<?php 
        self::field_close();
        echo ( $wrap ? '</div>' : '' );
    }

    /**
     * Whether a rule's less used schedule settings are all at their
     * defaults, so "More schedule options" can start closed.
     *
     * @since 2.1.3
     *
     * @param array $sched  Normalized schedule config.
     * @param array $config Rule config (for the random delay).
     *
     * @return bool
     */
    private static function schedule_more_is_default( array $sched, array $config ) {
        return empty( $sched['window_start'] ) && empty( $sched['window_end'] ) && 'never' === (( isset( $sched['end'] ) ? $sched['end'] : 'never' )) && empty( $config['randomness'] );
    }

    /**
     * Render the post-selection editor.
     *
     * @param array $config Rule config.
     *
     * @return void
     */
    private function render_selection_fields( array $config ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        // Free: built-in types only; custom post types are listed below as a
        // locked premium row (RuleStore::sanitize_config() drops them too).
        $post_types = $this->get_post_types();
        $locked_types = array();
        if ( !$premium ) {
            foreach ( \get_post_types( array(
                'public'   => true,
                '_builtin' => false,
            ), 'objects' ) as $post_type ) {
                $label = $this->get_listable_post_type_label( $post_type );
                if ( null !== $label ) {
                    $locked_types[$post_type->name] = $label;
                }
            }
        }
        $statuses = \array_merge( \get_post_statuses(), array(
            'future'  => \__( 'Scheduled', 'wp-auto-republish' ),
            'private' => \__( 'Private', 'wp-auto-republish' ),
        ) );
        $selected_types = (array) (( isset( $config['post_types'] ) ? $config['post_types'] : array('post') ));
        $selected_statuses = (array) (( isset( $config['post_statuses'] ) ? $config['post_statuses'] : array('publish') ));
        $taxonomies = (array) (( isset( $config['taxonomies'] ) ? $config['taxonomies'] : array() ));
        $authors = array_map( 'intval', (array) (( isset( $config['authors'] ) ? $config['authors'] : array() )) );
        $orderby = ( isset( $config['orderby'] ) ? (string) $config['orderby'] : 'date' );
        $order = ( isset( $config['order'] ) ? (string) $config['order'] : 'old_first' );
        $combo = self::order_combo_key( $orderby, $order );
        $include_mode = function ( $key ) use($config) {
            $mode = ( isset( $config[$key] ) ? $config[$key] : 'include' );
            return array(
                'include' => array(\__( 'Include', 'wp-auto-republish' ), 'include' === $mode),
                'exclude' => array(\__( 'Exclude', 'wp-auto-republish' ), 'exclude' === $mode),
            );
        };
        ?>
		<div class="rvp-fields">
			<?php 
        self::field_open( \__( 'Post types', 'wp-auto-republish' ), \__( 'Choose which content types this rule applies to.', 'wp-auto-republish' ), array(
            'ctrl' => 'rvp-field__ctrl--full',
        ) );
        ?>
				<div class="flex w-full max-w-full flex-wrap justify-start gap-2" data-rvp-post-types>
					<?php 
        foreach ( $post_types as $post_type => $label ) {
            ?>
						<?php 
            self::chip(
                'rvp_rule[config][post_types][]',
                $post_type,
                $label,
                \in_array( $post_type, $selected_types, true )
            );
            ?>
					<?php 
        }
        ?>
				</div>
				<p class="mt-1.5 mb-0 text-xs text-danger not-italic" data-rvp-types-warning hidden><?php 
        \esc_html_e( 'Select at least one post type.', 'wp-auto-republish' );
        ?></p>
			<?php 
        self::field_close();
        ?>

			<?php 
        if ( !empty( $locked_types ) ) {
            ?>
				<?php 
            self::field_open( \__( 'Custom post types', 'wp-auto-republish' ), \__( 'Republish products, portfolios and other custom content types.', 'wp-auto-republish' ), array(
                'locked' => true,
                'ctrl'   => 'rvp-field__ctrl--full',
            ) );
            ?>
					<div class="flex w-full max-w-full flex-wrap justify-start gap-2">
						<?php 
            foreach ( $locked_types as $post_type => $label ) {
                ?>
							<?php 
                self::chip(
                    '',
                    $post_type,
                    $label,
                    false,
                    true
                );
                ?>
						<?php 
            }
            ?>
					</div>
				<?php 
            self::field_close();
            ?>
			<?php 
        }
        ?>

			<?php 
        self::field_open( \__( 'Pick order', 'wp-auto-republish' ), \__( 'Which eligible posts are picked first on every run. While Search Console targeting below has a target, that target\'s order is used instead.', 'wp-auto-republish' ) );
        ?>
				<?php 
        // The real orderby/order pair lives in hidden inputs; rules-page.js maps the picked combo onto them.
        ?>
				<input type="hidden" name="rvp_rule[config][orderby]" data-rvp-orderby value="<?php 
        echo \esc_attr( $orderby );
        ?>" />
				<input type="hidden" name="rvp_rule[config][order]" data-rvp-order value="<?php 
        echo \esc_attr( $order );
        ?>" />
				<select data-rvp-order-pick data-order-map="<?php 
        echo \esc_attr( (string) \wp_json_encode( self::order_combos() ) );
        ?>" class="rvp-input w-full">
					<?php 
        self::print_options( self::order_combo_labels(), $combo );
        // A stored pair outside the curated list keeps its own option.
        if ( 'custom' === $combo ) {
            printf( '<option value="custom" selected="selected">%s</option>', \esc_html( sprintf( 
                /* translators: 1: orderby label, 2: direction. */
                \__( 'Custom — %1$s, %2$s', 'wp-auto-republish' ),
                self::orderby_label( $orderby ),
                ( 'new_first' === $order ? \__( 'newest first', 'wp-auto-republish' ) : \__( 'oldest first', 'wp-auto-republish' ) )
             ) ) );
        }
        ?>
				</select>
				<?php 
        if ( self::search_ready() ) {
            ?>
					<?php 
            // Seo\Targeting replaces the order with its own ranking while a target is set.
            ?>
					<p class="rvp-cond mt-1.5 mb-0 w-full text-xs text-ink-500" data-rvp-when='<?php 
            echo self::when_attr( array(
                'rvp_rule[config][search][mode]' => 'declining|striking|seasonal',
            ) );
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in when_attr().
            ?>'><?php 
            \esc_html_e( 'Not used right now: Search Console targeting picks posts in its own order.', 'wp-auto-republish' );
            ?></p>
				<?php 
        }
        ?>
			<?php 
        self::field_close();
        ?>

			<?php 
        self::field_open( \__( 'Post age window', 'wp-auto-republish' ), \__( 'Only posts older than min age and younger than max age are eligible. Leave empty for no limit.', 'wp-auto-republish' ) );
        ?>
				<?php 
        self::render_age_part( 'age_min', self::parse_age( ( isset( $config['age_min'] ) ? $config['age_min'] : '' ) ) );
        ?>
				<span class="mx-1 flex-none text-[13px] text-ink-500"><?php 
        \esc_html_e( 'to', 'wp-auto-republish' );
        ?></span>
				<?php 
        self::render_age_part( 'age_max', self::parse_age( ( isset( $config['age_max'] ) ? $config['age_max'] : '' ) ) );
        ?>
			<?php 
        self::field_close();
        ?>

			<?php 
        self::render_volume_rows( $config, true );
        ?>

			<?php 
        // Collapsed unless one of its filters is in use.
        ?>
			<details class="rvp-setting-details"<?php 
        echo ( array('publish') === array_values( (array) $selected_statuses ) && empty( $taxonomies ) && empty( $authors ) && empty( $config['daily_cap'] ) && empty( $config['exclude_before'] ) && 'enable' !== (( isset( $config['thumbnail'] ) ? $config['thumbnail'] : '' )) && 'enable' !== (( isset( $config['sticky'] ) ? $config['sticky'] : '' )) && 'enable' !== (( isset( $config['unchanged'] ) ? $config['unchanged'] : '' )) && empty( $config['include_ids'] ) && empty( $config['exclude_ids'] ) ? '' : ' open' );
        ?>>
				<summary><span class="dashicons dashicons-filter"></span> <?php 
        \esc_html_e( 'More filters', 'wp-auto-republish' );
        ?></summary>

				<?php 
        self::field_open( \__( 'Post statuses', 'wp-auto-republish' ), \__( 'Filter eligible posts by their current publication status.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'ctrl'   => 'rvp-field__ctrl--full',
        ) );
        ?>
					<div class="flex w-full max-w-full flex-wrap justify-start gap-2">
						<?php 
        foreach ( $statuses as $status => $label ) {
            ?>
							<?php 
            self::chip(
                'rvp_rule[config][post_statuses][]',
                $status,
                $label,
                \in_array( $status, $selected_statuses, true )
            );
            ?>
						<?php 
        }
        ?>
					</div>
				<?php 
        self::field_close();
        ?>

				<?php 
        self::field_open( \__( 'Taxonomies & terms', 'wp-auto-republish' ), \__( 'Include or exclude specific categories, tags, or terms. Leave empty for all.', 'wp-auto-republish' ), array(
            'ctrl' => 'rvp-field__ctrl--full',
        ) );
        ?>
					<div class="rvp-filter-combo">
						<?php 
        self::segment( 'rvp_rule[config][taxonomies_filter]', $include_mode( 'taxonomies_filter' ) );
        ?>
						<select id="rvp-rule-taxonomies" name="rvp_rule[config][taxonomies][]" multiple class="rvp-select2" data-placeholder="<?php 
        \esc_attr_e( 'Search taxonomies & terms…', 'wp-auto-republish' );
        ?>">
							<?php 
        $rendered = array();
        // Free: post categories and tags only (custom taxonomies
        // are premium and listed in the locked row below).
        foreach ( $this->get_taxonomies( array(
            'public' => true,
        ), false, !$premium ) as $taxonomy ) {
            // A taxonomy with no terms would render an empty heading.
            if ( empty( $taxonomy['categories'] ) ) {
                continue;
            }
            echo '<optgroup label="' . \esc_attr( $taxonomy['label'] ) . '">';
            foreach ( (array) $taxonomy['categories'] as $value => $label ) {
                $rendered[] = (string) $value;
                echo '<option value="' . \esc_attr( $value ) . '" ' . \selected( \in_array( (string) $value, $taxonomies, true ), true, false ) . '>' . \esc_html( $label ) . '</option>';
            }
            echo '</optgroup>';
        }
        // Stored terms the list above did not render (deleted term,
        // taxonomy no longer listed) stay selected so the next save
        // does not silently drop them from the rule.
        // Values this build cannot use are left out: saving drops them.
        foreach ( array_filter( array_diff( array_map( 'strval', $taxonomies ), $rendered ), array(RuleStore::class, 'is_allowed_term') ) as $taxonomy ) {
            $data = $this->process_taxonomy( $taxonomy );
            $term = ( \is_array( $data ) && \count( $data ) >= 2 ? \get_term( (int) $data[1] ) : null );
            $label = ( $term && !\is_wp_error( $term ) ? $term->name : $taxonomy );
            echo '<option value="' . \esc_attr( $taxonomy ) . '" selected="selected">' . \esc_html( $label ) . '</option>';
        }
        ?>
						</select>
					</div>
				<?php 
        self::field_close();
        ?>

				<?php 
        $locked_taxonomies = ( $premium ? array() : $this->locked_taxonomies() );
        if ( !empty( $locked_taxonomies ) ) {
            ?>
					<?php 
            self::field_open( \__( 'Custom taxonomies', 'wp-auto-republish' ), \__( 'Include or exclude terms of custom taxonomies, such as product categories.', 'wp-auto-republish' ), array(
                'locked' => true,
                'ctrl'   => 'rvp-field__ctrl--full',
            ) );
            ?>
						<div class="flex w-full max-w-full flex-wrap justify-start gap-2">
							<?php 
            foreach ( $locked_taxonomies as $taxonomy => $label ) {
                ?>
								<?php 
                self::chip(
                    '',
                    $taxonomy,
                    $label,
                    false,
                    true
                );
                ?>
							<?php 
            }
            ?>
						</div>
					<?php 
            self::field_close();
            ?>
				<?php 
        }
        ?>

				<?php 
        self::field_open( \__( 'Author filter', 'wp-auto-republish' ), \__( 'Only republish posts written by specific authors.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'ctrl'   => 'rvp-field__ctrl--full',
        ) );
        ?>
					<div class="rvp-filter-combo">
						<?php 
        self::segment( 'rvp_rule[config][authors_filter]', $include_mode( 'authors_filter' ) );
        ?>
						<select id="rvp-rule-authors" name="rvp_rule[config][authors][]" multiple class="rvp-select2" data-placeholder="<?php 
        \esc_attr_e( 'Search authors…', 'wp-auto-republish' );
        ?>">
							<?php 
        foreach ( $authors as $author_id ) {
            $user = \get_user_by( 'id', $author_id );
            echo '<option value="' . \esc_attr( (string) $author_id ) . '" selected="selected">' . \esc_html( ( $user ? $user->display_name : '#' . $author_id ) ) . '</option>';
        }
        // The select2 has no remote source, so every selectable
        // author has to be rendered as an option up front.
        $rvp_users = \get_users( array(
            'has_published_posts' => true,
            'exclude'             => $authors,
            'orderby'             => 'display_name',
            'order'               => 'ASC',
            'number'              => 500,
            'fields'              => array('ID', 'display_name'),
        ) );
        foreach ( $rvp_users as $rvp_user ) {
            echo '<option value="' . \esc_attr( (string) $rvp_user->ID ) . '">' . \esc_html( $rvp_user->display_name ) . '</option>';
        }
        ?>
						</select>
					</div>
				<?php 
        self::field_close();
        ?>

				<?php 
        self::render_daily_limit_row( $config );
        ?>


				<?php 
        self::field_open( \__( 'Exclude published before', 'wp-auto-republish' ), \__( 'Posts published before this date are never picked. If the Post age window also sets a maximum age, the stricter of the two applies.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        ?>
					<?php 
        // Stored as dd/mm/yyyy; a date field cannot be misread.
        $before = \DateTime::createFromFormat( '!d/m/Y', ( isset( $config['exclude_before'] ) ? (string) $config['exclude_before'] : '' ) );
        ?>
					<input type="date" data-rvp-past-date name="rvp_rule[config][exclude_before]" value="<?php 
        echo \esc_attr( ( $before ? $before->format( 'Y-m-d' ) : '' ) );
        ?>" class="rvp-input w-[160px] flex-none" />
				<?php 
        self::field_close();
        ?>

				<?php 
        self::field_open( \__( 'Force include posts', 'wp-auto-republish' ), \__( 'Comma-separated post IDs that stay eligible even when they do not match the other filters (terms, authors, age and so on). They must still be one of the post types and statuses above; Force exclude, a post\'s own opt-out and posts already waiting to republish still win, and they take their turn in the Pick order.', 'wp-auto-republish' ) );
        ?>
					<input type="text" name="rvp_rule[config][include_ids]" class="rvp-input w-full" value="<?php 
        echo \esc_attr( implode( ',', (array) (( isset( $config['include_ids'] ) ? $config['include_ids'] : array() )) ) );
        ?>" placeholder="<?php 
        \esc_attr_e( 'e.g. 12, 45, 102', 'wp-auto-republish' );
        ?>" />
				<?php 
        self::field_close();
        ?>

				<?php 
        self::field_open( \__( 'Force exclude posts', 'wp-auto-republish' ), \__( 'Comma-separated post IDs that this rule must never pick.', 'wp-auto-republish' ) );
        ?>
					<input type="text" name="rvp_rule[config][exclude_ids]" class="rvp-input w-full" value="<?php 
        echo \esc_attr( implode( ',', (array) (( isset( $config['exclude_ids'] ) ? $config['exclude_ids'] : array() )) ) );
        ?>" placeholder="<?php 
        \esc_attr_e( 'e.g. 7, 88', 'wp-auto-republish' );
        ?>" />
				<?php 
        self::field_close();
        ?>

				<?php 
        self::switch_field(
            'thumbnail',
            $config,
            \__( 'Featured image required', 'wp-auto-republish' ),
            \__( 'Only posts with a featured image will be eligible for republishing.', 'wp-auto-republish' ),
            !$premium
        );
        self::switch_field(
            'sticky',
            $config,
            \__( 'Skip sticky posts', 'wp-auto-republish' ),
            \__( 'Protect sticky posts from being picked or republished by this rule.', 'wp-auto-republish' ),
            !$premium
        );
        self::switch_field(
            'unchanged',
            $config,
            \__( 'Skip unchanged posts', 'wp-auto-republish' ),
            \__( 'Republish a post again only after it has been edited. Search engines give little weight to a new date with no new content. Rules with AI refresh on keep picking posts, because the refresh changes them.', 'wp-auto-republish' ),
            false
        );
        ?>
			</details>
		</div>
		<?php 
    }

    /**
     * Checkbox chip (post types, statuses).
     *
     * @param string $name    Input name.
     * @param string $value   Input value.
     * @param string $label   Visible label.
     * @param bool   $checked Whether the chip is selected.
     * @param bool   $locked  Premium-locked preview: disabled, never submitted.
     *                        Since 2.1.2.
     *
     * @return void
     */
    private static function chip(
        $name,
        $value,
        $label,
        $checked,
        $locked = false
    ) {
        ?>
		<label class="rvp-chip<?php 
        echo ( $checked ? ' is-active' : '' );
        ?>">
			<?php 
        if ( $locked ) {
            ?>
				<input type="checkbox" value="<?php 
            echo \esc_attr( $value );
            ?>" disabled="disabled" />
			<?php 
        } else {
            ?>
				<input type="checkbox" name="<?php 
            echo \esc_attr( $name );
            ?>" value="<?php 
            echo \esc_attr( $value );
            ?>" <?php 
            \checked( $checked );
            ?> />
			<?php 
        }
        ?>
			<span><?php 
        echo \esc_html( $label );
        ?></span>
		</label>
		<?php 
    }

    /**
     * Custom taxonomies the free build lists as a locked premium row in the
     * rule builder: public, non-built-in taxonomies, without the WooCommerce
     * housekeeping and attribute ones.
     *
     * @since 2.1.2
     *
     * @return array<string, string> Labels keyed by taxonomy name.
     */
    private function locked_taxonomies() {
        $skip = array(
            'product_shipping_class',
            'product_visibility',
            'product_type',
            'post_format'
        );
        $out = array();
        foreach ( \get_taxonomies( array(
            'public'   => true,
            '_builtin' => false,
        ), 'objects' ) as $taxonomy ) {
            if ( !\is_object( $taxonomy ) || \in_array( $taxonomy->name, $skip, true ) || 0 === \strpos( $taxonomy->name, 'pa_' ) ) {
                continue;
            }
            $out[$taxonomy->name] = ( isset( $taxonomy->labels->name ) && '' !== (string) $taxonomy->labels->name ? (string) $taxonomy->labels->name : $taxonomy->name );
        }
        return $out;
    }

    /**
     * Field row holding an enable/disable switch for an 'enable'|'disable' key.
     *
     * @param string $key    Config key (also the `rvp_rule_{$key}` id).
     * @param array  $config Rule config.
     * @param string $title  Field title.
     * @param string $desc   Field description.
     * @param bool   $locked Premium-locked.
     *
     * @return void
     */
    private static function switch_field(
        $key,
        array $config,
        $title,
        $desc,
        $locked
    ) {
        self::field_open( $title, $desc, array(
            'locked' => $locked,
        ) );
        ?>
			<span class="rvp-switch rvp-switch--sm">
				<input type="checkbox" id="rvp_rule_<?php 
        echo \esc_attr( $key );
        ?>" name="rvp_rule[config][<?php 
        echo \esc_attr( $key );
        ?>]" value="enable" <?php 
        \checked( 'enable', ( isset( $config[$key] ) ? $config[$key] : 'disable' ) );
        ?> />
				<span class="rvp-switch__ui" aria-hidden="true"></span>
			</span>
		<?php 
        self::field_close();
    }

    /**
     * "Posts per run" and "Daily limit" rows of the Post selection card.
     *
     * @since 2.1.0
     *
     * @param array $config Rule config.
     *
     * @param bool  $skip_daily_limit Leave out the Daily limit row, printed
     *                               under "More filters" instead. Since 2.1.3.
     *
     * @return void
     */
    private static function render_volume_rows( array $config, $skip_daily_limit = false ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        $number = (int) (( isset( $config['number_posts'] ) ? $config['number_posts'] : 1 ));
        self::field_open( \__( 'Posts per run', 'wp-auto-republish' ), \sprintf( 
            /* translators: %d: highest number of posts per run the field accepts. */
            \__( 'How many eligible posts each run picks and republishes, from 1 to %d. 0 picks every eligible post (up to 500 a run). The Daily limit below can lower it.', 'wp-auto-republish' ),
            RuleStore::MAX_POSTS_PER_RUN
         ), array(
            'locked' => !$premium,
        ) );
        ?>
			<?php 
        // Stored 0 (or the legacy -1) means "every eligible post" to RuleStore::sanitize_config() and RuleEngine: show and keep it as 0.
        ?>
			<input type="number" name="rvp_rule[config][number_posts]" min="0" max="<?php 
        echo \esc_attr( (string) RuleStore::MAX_POSTS_PER_RUN );
        ?>" step="1" required class="rvp-input w-20 flex-none" value="<?php 
        echo \esc_attr( (string) (( 0 === $number || -1 === $number ? 0 : max( 1, $number ) )) );
        ?>" />
			<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'posts per run (0 = all eligible)', 'wp-auto-republish' );
        ?></span>
		<?php 
        self::field_close();
        if ( $skip_daily_limit ) {
            return;
        }
        self::render_daily_limit_row( $config );
    }

    /**
     * The Daily limit row (Premium), printed under "More filters".
     *
     * @since 2.1.3
     *
     * @param array $config Rule config.
     *
     * @return void
     */
    private static function render_daily_limit_row( array $config ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        $daily_cap = (int) (( isset( $config['daily_cap'] ) ? $config['daily_cap'] : 0 ));
        self::field_open( \__( 'Daily limit', 'wp-auto-republish' ), \__( 'Most posts this rule may republish per day, counted from midnight. Once it is reached, the rest of that day\'s runs pick nothing. Leave empty for no limit.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        ?>
			<input type="number" name="rvp_rule[config][daily_cap]" min="0" step="1" class="rvp-input w-20 flex-none" value="<?php 
        echo \esc_attr( ( $daily_cap > 0 ? (string) $daily_cap : '' ) );
        ?>" placeholder="<?php 
        \esc_attr_e( 'Unlimited', 'wp-auto-republish' );
        ?>" />
		<?php 
        self::field_close();
    }

    /**
     * Render one half (min or max) of the merged Post age control.
     *
     * The real config keys (age_min/age_max shorthand strings) stay in
     * hidden inputs; the number+unit pair is composed into them by JS.
     *
     * @param string $side age_min|age_max.
     * @param array  $age  array( number, unit-letter ).
     *
     * @return void
     */
    private static function render_age_part( $side, array $age ) {
        $units = array(
            'i' => \__( 'Minutes', 'wp-auto-republish' ),
            'h' => \__( 'Hours', 'wp-auto-republish' ),
            'd' => \__( 'Days', 'wp-auto-republish' ),
            'w' => \__( 'Weeks', 'wp-auto-republish' ),
            'm' => \__( 'Months', 'wp-auto-republish' ),
            'y' => \__( 'Years', 'wp-auto-republish' ),
        );
        ?>
		<input type="hidden" name="rvp_rule[config][<?php 
        echo \esc_attr( $side );
        ?>]" data-rvp-age-value="<?php 
        echo \esc_attr( $side );
        ?>" value="<?php 
        echo \esc_attr( ( '' !== $age[0] ? $age[0] . $age[1] : '' ) );
        ?>" />
		<span class="flex min-w-0 flex-[1_1_0] flex-nowrap items-center gap-1.5">
			<input type="number" min="1" max="9999" name="rvp_rule[config][<?php 
        echo \esc_attr( $side );
        ?>_number]" data-rvp-age-part="<?php 
        echo \esc_attr( $side );
        ?>" class="rvp-input w-[76px]" value="<?php 
        echo \esc_attr( $age[0] );
        ?>" />
			<select name="rvp_rule[config][<?php 
        echo \esc_attr( $side );
        ?>_unit]" data-rvp-age-part="<?php 
        echo \esc_attr( $side );
        ?>" class="rvp-input w-[110px]">
				<?php 
        foreach ( $units as $letter => $label ) {
            printf(
                '<option value="%1$s" %2$s>%3$s</option>',
                \esc_attr( $letter ),
                \selected( $letter, $age[1], false ),
                \esc_html( $label )
            );
        }
        ?>
			</select>
		</span>
		<?php 
    }

    /**
     * "Random delay (Jitter)" row of the Schedule card. The value is rule
     * config (`randomness`, seconds), not schedule config: RuleEngine delays
     * each post a run picks by a random 0..randomness seconds, in every mode.
     *
     * @since 2.1.1
     *
     * @param array $config Rule config.
     *
     * @param bool  $wrap   Print the row's own field box. Since 2.1.3.
     *
     * @return void
     */
    private static function render_jitter_field( array $config, $wrap = true ) {
        $jitter = array(
            '0'     => \__( 'None — exact time', 'wp-auto-republish' ),
            '300'   => \__( 'Up to 5 minutes', 'wp-auto-republish' ),
            '900'   => \__( 'Up to 15 minutes', 'wp-auto-republish' ),
            '1800'  => \__( 'Up to 30 minutes', 'wp-auto-republish' ),
            '3600'  => \__( 'Up to 1 hour', 'wp-auto-republish' ),
            '7200'  => \__( 'Up to 2 hours', 'wp-auto-republish' ),
            '14400' => \__( 'Up to 4 hours', 'wp-auto-republish' ),
            '43200' => \__( 'Up to 12 hours', 'wp-auto-republish' ),
            '86400' => \__( 'Up to 24 hours', 'wp-auto-republish' ),
        );
        // A stored jitter outside this list (legacy rules used 60, 600, 1200,
        // 2700, 21600, 28800) gets its own option, otherwise the select falls
        // back to "None" and the next save wipes it.
        $randomness = ( isset( $config['randomness'] ) ? (int) $config['randomness'] : 0 );
        if ( $randomness > 0 && !isset( $jitter[(string) $randomness] ) ) {
            /* translators: %s: human readable duration, e.g. "10 mins". */
            $jitter[(string) $randomness] = sprintf( \__( 'Up to %s', 'wp-auto-republish' ), \human_time_diff( 0, $randomness ) );
        }
        echo ( $wrap ? '<div class="rvp-fields">' : '' );
        self::field_open( \__( 'Random delay (Jitter)', 'wp-auto-republish' ), \__( 'Each post a run picks republishes at a random moment up to this long after the run, so updates do not all land in the same minute. Applies to every schedule mode, and can go past the end of the Daily window.', 'wp-auto-republish' ) );
        ?>
				<select name="rvp_rule[config][randomness]" class="rvp-input w-full">
					<?php 
        self::print_options( $jitter, (string) $randomness );
        ?>
				</select>
			<?php 
        self::field_close();
        echo ( $wrap ? '</div>' : '' );
    }

    /**
     * Whether Search Console targeting can run (Premium, connected, property
     * chosen), so a target mode really replaces the Pick order.
     *
     * @since 2.1.1
     *
     * @return bool
     */
    private static function search_ready() {
        return false;
    }

    /**
     * Render the behaviour editor.
     *
     * @param array $config Rule config.
     *
     * @return void
     */
    private function render_behaviour_fields( array $config ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        $action = ( isset( $config['republish_action'] ) ? $config['republish_action'] : 'repost' );
        // Cloning is Premium: the free build always shows Republish Original
        // selected. RuleStore::sanitize_config() pins the stored value too, so
        // this only keeps the card in step with what will actually be saved.
        if ( !$premium ) {
            $action = 'repost';
        }
        $position = ( isset( $config['post_position'] ) ? $config['post_position'] : 'one' );
        // Boolean config key, stored as bool or '0'/'1'.
        $is_on = function ( $key ) use($config) {
            return !empty( $config[$key] ) && '0' !== (string) $config[$key];
        };
        ?>
		<div class="grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-2.5" role="radiogroup" aria-label="<?php 
        \esc_attr_e( 'Republish action', 'wp-auto-republish' );
        ?>">
			<?php 
        self::mode_card(
            'rvp_rule[config][republish_action]',
            'repost',
            'repost' === $action,
            'update',
            \__( 'Republish Original', 'wp-auto-republish' ),
            \__( 'Bumps original post to the top by updating its publish date.', 'wp-auto-republish' )
        );
        self::mode_card(
            'rvp_rule[config][republish_action]',
            'clone',
            'clone' === $action,
            'admin-page',
            \__( 'Create Duplicate', 'wp-auto-republish' ),
            \__( 'Publishes a fresh duplicate copy while keeping original untouched.', 'wp-auto-republish' ),
            !$premium
        );
        ?>
		</div>

		<div class="rvp-fields">
			<?php 
        self::field_open( \__( 'Post position', 'wp-auto-republish' ), \__( 'Second position keeps the newest post first and slides the republished post right below it after a short delay.', 'wp-auto-republish' ) );
        self::segment( 'rvp_rule[config][post_position]', array(
            'one' => array(\__( 'Top of the list', 'wp-auto-republish' ), 'two' !== $position),
            'two' => array(\__( 'Below the newest post', 'wp-auto-republish' ), 'two' === $position),
        ) );
        self::field_close();
        ?>

			<?php 
        // Collapsed unless one of its options differs from the default.
        ?>
			<details class="rvp-setting-details"<?php 
        echo ( $is_on( 'silent_publish' ) || $is_on( 'keep_guid' ) ? ' open' : '' );
        ?>>
				<summary><span class="dashicons dashicons-admin-tools"></span> <?php 
        \esc_html_e( 'Advanced', 'wp-auto-republish' );
        ?></summary>
			<?php 
        self::field_open( \__( 'Silent publishing', 'wp-auto-republish' ), \__( 'Skip the WordPress “new post published” event on republish. Third-party publish hooks (e.g. OneSignal) will not fire.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( 'rvp_rule[config][silent_publish]', $is_on( 'silent_publish' ) );
        self::field_close();
        self::field_open( \__( 'Keep post GUID', 'wp-auto-republish' ), \__( 'Keep the original post GUID instead of regenerating it on republish.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( 'rvp_rule[config][keep_guid]', $is_on( 'keep_guid' ) );
        self::field_close();
        ?>
			</details>
		</div>
		<?php 
    }

    /**
     * Render admin notices (styled inline toasts) for the result flags the
     * action handlers append to the redirect URL.
     *
     * @return void
     */
    private function notices() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $success = '';
        $error = '';
        $upgrade = false;
        // When several flags are present the last one in this list wins.
        $success_flags = array(
            'saved'      => \__( 'Rule saved and scheduled.', 'wp-auto-republish' ),
            'deleted'    => \__( 'Rule deleted.', 'wp-auto-republish' ),
            'duplicated' => \__( 'Rule duplicated — review it and enable when ready.', 'wp-auto-republish' ),
            'toggled'    => \__( 'Rule updated.', 'wp-auto-republish' ),
            'imported'   => \__( 'Rule imported — review it and enable when ready.', 'wp-auto-republish' ),
        );
        foreach ( $success_flags as $flag => $message ) {
            if ( isset( $_GET[$flag] ) ) {
                $success = $message;
            }
        }
        $code = ( isset( $_GET['error'] ) && is_string( $_GET['error'] ) ? $_GET['error'] : '' );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only compared against literals.
        switch ( $code ) {
            case 'export':
                $error = \__( 'That rule could not be exported.', 'wp-auto-republish' );
                break;
            case 'import_file':
                $error = \__( 'Choose a .json rule file to import.', 'wp-auto-republish' );
                break;
            case 'import':
                $reason = ( isset( $_GET['reason'] ) ? \sanitize_text_field( \wp_unslash( $_GET['reason'] ) ) : '' );
                $error = ( $reason ? \sprintf( 
                    /* translators: %s: reason the import was rejected. */
                    \__( 'Import failed: %s', 'wp-auto-republish' ),
                    $reason
                 ) : \__( 'Import failed.', 'wp-auto-republish' ) );
                break;
            case 'name':
                $error = \__( 'Please give this rule a name before saving.', 'wp-auto-republish' );
                break;
            case 'missing':
                $error = \__( 'That rule no longer exists. It may have been deleted in another tab.', 'wp-auto-republish' );
                break;
            case 'limit':
                $error = \__( 'The free version allows exactly one Republish Rule. Upgrade to Premium to create unlimited rules.', 'wp-auto-republish' );
                $upgrade = true;
                break;
            case 'template':
                $error = \__( 'That rule could not be created. Please try again, or build the rule yourself.', 'wp-auto-republish' );
                break;
            case 'expired':
                $error = \__( 'This page was open for too long, so nothing was changed. Please try again.', 'wp-auto-republish' );
                break;
            case 'store':
                $error = \__( 'The rule could not be saved to the database. Please try again.', 'wp-auto-republish' );
                break;
            case 'no_run':
                $error = \__( 'Rule saved, but no run is planned: its schedule has no date left. Pick a later date.', 'wp-auto-republish' );
                break;
            case 'run_off':
                $error = \__( 'Turn the rule on first, then run it.', 'wp-auto-republish' );
                break;
            case 'run_busy':
                $error = \__( 'This rule is already running. Try again in a few minutes.', 'wp-auto-republish' );
                break;
            case 'run_skipped':
                $error = \__( 'The rule did not run, because its daily limit is reached. It runs again tomorrow.', 'wp-auto-republish' );
                break;
        }
        // A rule just run by hand ("Republish now").
        if ( isset( $_GET['ran'] ) ) {
            $ran_arg = function ( $key ) {
                return ( isset( $_GET[$key] ) ? \absint( \wp_unslash( $_GET[$key] ) ) : 0 );
            };
            $success = self::ran_message(
                $ran_arg( 'posts' ),
                $ran_arg( 'first' ),
                $ran_arg( 'until' ),
                $ran_arg( 'ran' )
            );
        }
        // phpcs:enable
        if ( $success ) {
            printf( '<div class="notice notice-success is-dismissible rvp-toast" role="status"><p>%s</p></div>', \esc_html( $success ) );
        }
        if ( $error ) {
            printf( '<div class="notice notice-error is-dismissible rvp-toast" role="alert"><p>%1$s%2$s</p></div>', \esc_html( $error ), ( $upgrade ? \sprintf( ' <a href="%1$s" target="_blank" rel="noopener">%2$s</a>', \esc_url( \revivepress_fs()->get_upgrade_url() ), \esc_html__( 'Upgrade to Premium', 'wp-auto-republish' ) ) : '' ) );
        }
    }

    /**
     * Fields of the premium "AI refresh" card.
     *
     * Free builds see the same rows locked (RuleStore::sanitize_config() pins
     * the stored values to "off" there anyway).
     *
     * @param array $config Rule config.
     *
     * @return void
     */
    private function render_ai_refresh_fields( array $config ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        $settings = \wp_parse_args( ( isset( $config['ai_refresh'] ) && \is_array( $config['ai_refresh'] ) ? $config['ai_refresh'] : array() ), RuleStore::ai_refresh_defaults() );
        $field = 'rvp_rule[config][ai_refresh]';
        $tones = array(
            'neutral'      => \__( 'Clear and neutral', 'wp-auto-republish' ),
            'professional' => \__( 'Professional', 'wp-auto-republish' ),
            'friendly'     => \__( 'Friendly', 'wp-auto-republish' ),
            'bold'         => \__( 'Bold (never clickbait)', 'wp-auto-republish' ),
        );
        ?>
		<div class="rvp-fields">
			<?php 
        $this->render_ai_provider_status();
        $level = (string) $settings['level'];
        $levels = array(
            'light'    => array(\__( 'Light', 'wp-auto-republish' ), 'light' === $level),
            'standard' => array(\__( 'Standard', 'wp-auto-republish' ), 'standard' === $level),
            'deep'     => array(\__( 'Deep', 'wp-auto-republish' ), 'deep' === $level),
            'custom'   => array(\__( 'Custom', 'wp-auto-republish' ), !\in_array( $level, array('light', 'standard', 'deep'), true )),
        );
        self::field_open( \__( 'Refresh level', 'wp-auto-republish' ), \__( 'Light: only the "Updated on" note. Standard: a fresh title, note, excerpt and meta description. Deep: all of that, plus outdated facts checked on the web. Custom: pick each part below. Deeper levels use more AI tokens per post.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        ?>
				<div class="contents" data-rvp-refresh-levels="<?php 
        echo \esc_attr( (string) \wp_json_encode( RuleStore::ai_refresh_levels() ) );
        ?>">
					<?php 
        self::segment( $field . '[level]', $levels );
        ?>
				</div>
			<?php 
        self::field_close();
        self::field_open( \__( 'Fresh title', 'wp-auto-republish' ), \__( 'Give the post a new, accurate title that keeps its topic and keywords. A post\'s own alternate titles always take priority.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( $field . '[title]', !empty( $settings['title'] ) );
        self::field_close();
        self::field_open( \__( 'Title tone', 'wp-auto-republish' ), \__( 'Writing style of the new title.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array(
                $field . '[title]' => '1',
            ),
        ) );
        ?>
				<select name="<?php 
        echo \esc_attr( $field . '[tone]' );
        ?>" class="rvp-input w-full">
					<?php 
        self::print_options( $tones, (string) $settings['tone'] );
        ?>
				</select>
			<?php 
        self::field_close();
        // Title A/B test (2.1.1): only for a fresh title applied without review.
        $test_when = array(
            $field . '[title]'  => '1',
            $field . '[review]' => '',
        );
        self::field_open( \__( 'Test the new title', 'wp-auto-republish' ), \__( 'Show the previous title and the AI title in turns, a week each, then keep the one that got more clicks: click-through rate from Search Console when it is connected, otherwise views counted by Insights. Without enough data the test runs once more, then the AI title stays.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => $test_when,
        ) );
        self::bool_switch( $field . '[title_test]', !empty( $settings['title_test'] ) );
        self::field_close();
        $test_days = (int) $settings['test_days'];
        self::field_open( \__( 'Test length', 'wp-auto-republish' ), \__( 'How long the two titles take turns; which one goes first is random. Longer tests collect more data on quieter posts.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array_merge( $test_when, array(
                $field . '[title_test]' => '1',
            ) ),
        ) );
        $lengths = array();
        foreach ( array(14, 21, 28) as $days ) {
            /* translators: %d: number of days. */
            $lengths[$days] = array(\sprintf( \__( '%d days', 'wp-auto-republish' ), $days ), $days === $test_days);
        }
        self::segment( $field . '[test_days]', $lengths );
        self::field_close();
        self::field_open( \__( '"Updated on" note', 'wp-auto-republish' ), \__( 'Add a short note at the top of the post saying it was reviewed and refreshed. An earlier note is replaced, never stacked.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( $field . '[note]', !empty( $settings['note'] ) );
        self::field_close();
        self::field_open( \__( 'Fresh excerpt', 'wp-auto-republish' ), \__( 'Rewrite the excerpt (used as the description in archives and by many SEO plugins).', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( $field . '[excerpt]', !empty( $settings['excerpt'] ) );
        self::field_close();
        self::field_open( \__( 'Outdated facts', 'wp-auto-republish' ), \__( 'Find sentences that look out of date (old years, "currently", prices, versions, statistics) and rewrite them. The AI never invents new facts: without review it only applies confident rewrites that drop the time-bound claim.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( $field . '[facts]', !empty( $settings['facts'] ) );
        self::field_close();
        self::field_open( \__( 'Check facts on the web', 'wp-auto-republish' ), \__( 'Let the AI search the web for the current value of each outdated fact, and use a new value only when a source confirms it. The source is shown with the change. Needs an AI model that can search the web; with one that cannot, the facts are checked without it. Each search may cost extra on your provider account.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array(
                $field . '[facts]' => '1',
            ),
        ) );
        self::bool_switch( $field . '[web_check]', !empty( $settings['web_check'] ) );
        self::field_close();
        self::field_open( \__( 'Meta description', 'wp-auto-republish' ), \__( 'Write a new meta description (up to 155 characters) to your SEO plugin: Yoast SEO, Rank Math, SEOPress or All in One SEO. Without one, the excerpt is used.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( $field . '[meta]', !empty( $settings['meta'] ) );
        self::field_close();
        // Fresh featured image (2.1.1). Not part of the levels.
        $image = (string) $settings['image'];
        // Free shows the locked row with the provider's real ability.
        $can_image = \RevivePress\AI\Support::can_generate_images();
        $image_on = array(
            $field . '[review]' => '',
        );
        self::field_open( \__( 'Fresh featured image', 'wp-auto-republish' ), ( $can_image ? \__( 'Give the post a new featured image. Generate: your AI provider draws one from the title and excerpt, without text, and adds it to the media library (it counts as one more refresh against the daily limit). Media library: use a matching image you already have, no AI cost. Undo puts the previous image back; a generated image stays in the media library.', 'wp-auto-republish' ) : \__( 'Give the post a new featured image. Generate needs an AI provider that can create images (none of your connected providers can), so only Media library is available: a matching image you already have, no AI cost. Undo puts the previous image back.', 'wp-auto-republish' ) ), array(
            'locked' => !$premium,
            'when'   => $image_on,
        ) );
        $image_items = array(
            'off'      => \__( 'Off', 'wp-auto-republish' ),
            'generate' => \__( 'Generate', 'wp-auto-republish' ),
            'library'  => \__( 'Media library', 'wp-auto-republish' ),
        );
        ?>
				<div class="rvp-segment" role="radiogroup">
					<?php 
        foreach ( $image_items as $value => $label ) {
            // A saved "Generate" stays selectable so saving keeps it.
            $off = 'generate' === $value && !$can_image && 'generate' !== $image;
            ?>
						<label class="rvp-segment__item<?php 
            echo ( $value === $image ? ' is-active' : '' );
            echo ( $off ? ' opacity-50 cursor-not-allowed!' : '' );
            ?>"<?php 
            echo ( $off ? ' title="' . \esc_attr__( 'No connected AI provider can create images.', 'wp-auto-republish' ) . '"' : '' );
            ?>>
							<input type="radio" name="<?php 
            echo \esc_attr( $field . '[image]' );
            ?>" value="<?php 
            echo \esc_attr( $value );
            ?>" <?php 
            \checked( $value === $image );
            echo ( $off ? ' disabled="disabled"' : '' );
            ?> /><?php 
            echo \esc_html( $label );
            ?>
						</label>
					<?php 
        }
        ?>
				</div>
			<?php 
        self::field_close();
        self::field_open( \__( 'Image style', 'wp-auto-republish' ), \__( 'Look of a generated image.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array_merge( $image_on, array(
                $field . '[image]' => 'generate',
            ) ),
        ) );
        $image_style = (string) $settings['image_style'];
        $styles = array();
        foreach ( array(
            'photo'        => \__( 'Photo', 'wp-auto-republish' ),
            'illustration' => \__( 'Illustration', 'wp-auto-republish' ),
            'flat'         => \__( 'Flat graphic', 'wp-auto-republish' ),
        ) as $value => $label ) {
            $styles[$value] = array($label, $value === $image_style);
        }
        self::segment( $field . '[image_style]', $styles );
        self::field_close();
        self::field_open( \__( 'Review before applying', 'wp-auto-republish' ), \__( 'Republish the post unchanged and keep the AI changes for your approval in RevivePress → AI Tools → Review queue. Off: changes are applied right away (the previous values are kept, so they can be undone from the editor).', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( $field . '[review]', !empty( $settings['review'] ) );
        self::field_close();
        self::field_open( \__( 'Daily AI refresh limit', 'wp-auto-republish' ), \__( 'Most posts this rule refreshes with AI per day. Posts over the limit are still republished, just unchanged. Only used while at least one part above is on.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        ?>
				<input type="number" name="<?php 
        echo \esc_attr( $field . '[daily_limit]' );
        ?>" min="1" max="100" class="rvp-input w-20 flex-none" value="<?php 
        echo \esc_attr( (string) (int) $settings['daily_limit'] );
        ?>" />
				<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'posts per day', 'wp-auto-republish' );
        ?></span>
			<?php 
        self::field_close();
        ?>
		</div>
		<?php 
        $this->render_ai_select_fields( $config );
        ?>
		<?php 
    }

    /**
     * "Evergreen selection" group of the premium AI card: let the AI skip
     * candidates that are no longer accurate or useful.
     *
     * Free builds see the rows locked (RuleStore::sanitize_config() pins the
     * stored values to "off" there anyway).
     *
     * @param array $config Rule config.
     *
     * @return void
     */
    private function render_ai_select_fields( array $config ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        $settings = \wp_parse_args( ( isset( $config['ai_select'] ) && \is_array( $config['ai_select'] ) ? $config['ai_select'] : array() ), RuleStore::ai_select_defaults() );
        $field = 'rvp_rule[config][ai_select]';
        $on = !empty( $settings['enabled'] );
        $exclude = 'exclude' === (string) $settings['low_action'];
        $when = array(
            $field . '[enabled]' => '1',
        );
        ?>
		<div class="pt-4">
			<h3 class="m-0! mb-2! text-[11px]! uppercase tracking-[0.04em] text-ink-400!"><?php 
        \esc_html_e( 'Evergreen selection', 'wp-auto-republish' );
        ?></h3>
			<div class="rvp-fields">
				<?php 
        self::field_open( \__( 'Pick evergreen posts only', 'wp-auto-republish' ), \__( 'Before each run, the AI scores candidates from 0 to 10 for how accurate and useful they still are, and posts below the minimum are skipped (time-bound news, past events, outdated prices or versions). Scores are kept until the post is edited or for 90 days. If the AI is unavailable, posts are picked as usual.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( $field . '[enabled]', $on );
        self::field_close();
        self::field_open( \__( 'Minimum score', 'wp-auto-republish' ), \__( 'Posts scoring below this are not picked. 6 skips clearly dated posts; raise it to be stricter.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => $when,
        ) );
        ?>
					<input type="number" name="<?php 
        echo \esc_attr( $field . '[min_score]' );
        ?>" min="1" max="10" class="rvp-input w-20 flex-none" value="<?php 
        echo \esc_attr( (string) (int) $settings['min_score'] );
        ?>" />
					<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'out of 10', 'wp-auto-republish' );
        ?></span>
				<?php 
        self::field_close();
        self::field_open( \__( 'Low-scoring posts', 'wp-auto-republish' ), \__( 'Skip: not picked while the score stands (they are scored again once edited). Exclude: also turn off automatic republishing for the post, which you can undo in its RevivePress box.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => $when,
        ) );
        self::segment( $field . '[low_action]', array(
            'skip'    => array(\__( 'Skip', 'wp-auto-republish' ), !$exclude),
            'exclude' => array(\__( 'Exclude', 'wp-auto-republish' ), $exclude),
        ) );
        self::field_close();
        self::field_open( \__( 'Daily AI scoring limit', 'wp-auto-republish' ), \__( 'Most AI scoring requests this rule makes per day; each scores up to 10 posts. Past it, unscored posts are picked as usual. Separate from the Daily AI refresh limit above.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => $when,
        ) );
        ?>
					<input type="number" name="<?php 
        echo \esc_attr( $field . '[daily_limit]' );
        ?>" min="1" max="100" class="rvp-input w-20 flex-none" value="<?php 
        echo \esc_attr( (string) (int) $settings['daily_limit'] );
        ?>" />
					<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'requests per day', 'wp-auto-republish' );
        ?></span>
				<?php 
        self::field_close();
        ?>
			</div>
		</div>
		<?php 
    }

    /**
     * Fields of the premium "Search Console targeting" card.
     *
     * Free builds see the rows locked (RuleStore::sanitize_config() pins the
     * stored values to "off" there anyway). While Search Console is not
     * connected the controls are shown disabled and the saved values ride
     * along in hidden inputs, so saving the rule does not reset them.
     *
     * @param array $config Rule config.
     *
     * @return void
     */
    private function render_search_fields( array $config ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        $settings = RuleStore::sanitize_search( ( isset( $config['search'] ) && \is_array( $config['search'] ) ? $config['search'] : array() ) );
        $field = 'rvp_rule[config][search]';
        $store = '\\RevivePress\\Core\\Premium\\Seo\\Settings';
        $ready = $premium && \class_exists( $store ) && $store::is_ready();
        $page_url = ( $premium && \class_exists( $store ) ? $store::page_url() : '' );
        $mode = (string) $settings['mode'];
        $modes = array(
            'off'       => \__( 'Off', 'wp-auto-republish' ),
            'declining' => \__( 'Losing traffic', 'wp-auto-republish' ),
            'striking'  => \__( 'Striking distance', 'wp-auto-republish' ),
            'seasonal'  => \__( 'Seasonal peak', 'wp-auto-republish' ),
        );
        ?>
		<div class="rvp-fields">
			<?php 
        if ( $premium ) {
            if ( $ready ) {
                $message = \__( 'Uses the daily Search Console sync. Windows end on the latest synced day (Google\'s final data lags 2–3 days).', 'wp-auto-republish' );
            } elseif ( \class_exists( $store ) && $store::is_connected() ) {
                $message = \__( 'Search Console is connected, but no property is chosen yet.', 'wp-auto-republish' );
            } else {
                $message = \__( 'Connect Google Search Console to target posts by clicks and rankings.', 'wp-auto-republish' );
            }
            self::field_open( \__( 'Search Console', 'wp-auto-republish' ), $message );
            ?>
					<span class="rvp-pill <?php 
            echo ( $ready ? 'rvp-pill--connected' : 'rvp-pill--expired' );
            ?>"><?php 
            echo ( $ready ? \esc_html__( 'Connected', 'wp-auto-republish' ) : \esc_html__( 'Not connected', 'wp-auto-republish' ) );
            ?></span>
					<?php 
            if ( !$ready && '' !== $page_url ) {
                ?>
						<a class="button rvp-btn rvp-btn--sm" href="<?php 
                echo \esc_url( $page_url );
                ?>"><?php 
                \esc_html_e( 'Connect Search Console', 'wp-auto-republish' );
                ?></a>
					<?php 
            }
            ?>
				<?php 
            self::field_close();
        }
        if ( $premium && !$ready ) {
            // Disabled controls do not submit: keep the saved values.
            foreach ( $settings as $key => $value ) {
                printf( '<input type="hidden" name="%1$s" value="%2$s" />', \esc_attr( $field . '[' . $key . ']' ), \esc_attr( ( \is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value ) ) );
            }
            // Nothing to choose until it is connected: show the saved
            // target only when one is set, so the rule's state stays clear.
            if ( 'off' !== $mode ) {
                self::field_open( \__( 'Target posts by', 'wp-auto-republish' ), \__( 'Available once Search Console is connected and has synced.', 'wp-auto-republish' ) );
                ?>
					<div class="rvp-segment is-disabled" role="radiogroup" aria-disabled="true">
						<?php 
                foreach ( $modes as $value => $label ) {
                    ?>
							<label class="rvp-segment__item<?php 
                    echo ( $value === $mode ? ' is-active' : '' );
                    ?>">
								<input type="radio" value="<?php 
                    echo \esc_attr( $value );
                    ?>" <?php 
                    \checked( $value === $mode );
                    ?> disabled="disabled" /><?php 
                    echo \esc_html( $label );
                    ?>
							</label>
						<?php 
                }
                ?>
					</div>
					<?php 
                self::field_close();
            }
            ?>
		</div>
				<?php 
            return;
        }
        $items = array();
        foreach ( $modes as $value => $label ) {
            $items[$value] = array($label, $value === $mode);
        }
        self::field_open( \__( 'Target posts by', 'wp-auto-republish' ), \__( 'Losing traffic: posts whose clicks in the last 28 days dropped against the same weeks a year ago, or the 28 days before (biggest drop first). Striking distance: posts ranking just off page one with enough impressions (most impressions first). Seasonal peak: posts that get most of their clicks in one season, picked shortly before it starts. The rule\'s other filters still apply, but the target\'s own order replaces Pick order.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::segment( $field . '[mode]', $items );
        self::field_close();
        self::field_open( \__( 'Minimum drop', 'wp-auto-republish' ), \__( 'Only posts whose clicks fell by at least this much are picked. Posts need 20+ clicks in the earlier period; posts with fewer clicks are judged by impressions (300+ before). Needs 8 weeks of Search Console data.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array(
                $field . '[mode]' => 'declining',
            ),
        ) );
        ?>
				<input type="number" name="<?php 
        echo \esc_attr( $field . '[drop]' );
        ?>" min="1" max="100" class="rvp-input w-20 flex-none" value="<?php 
        echo \esc_attr( (string) (int) $settings['drop'] );
        ?>" />
				<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( '% less traffic', 'wp-auto-republish' );
        ?></span>
			<?php 
        self::field_close();
        self::field_open( \__( 'Republish ahead by', 'wp-auto-republish' ), \__( 'Pick seasonal posts this many days before their busiest season starts (or up to a week after), so search engines see the update in time. The season is found in the last 12 months of Search Console data: a month with at least twice the post\'s average clicks. Needs a year of data.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array(
                $field . '[mode]' => 'seasonal',
            ),
        ) );
        ?>
				<input type="number" name="<?php 
        echo \esc_attr( $field . '[lead_days]' );
        ?>" min="1" max="90" class="rvp-input w-20 flex-none" value="<?php 
        echo \esc_attr( (string) (int) $settings['lead_days'] );
        ?>" />
				<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'days', 'wp-auto-republish' );
        ?></span>
			<?php 
        self::field_close();
        self::field_open( \__( 'Average position', 'wp-auto-republish' ), \__( 'Posts ranking between these positions over the last 28 days. 8 to 20 is the end of page one and page two.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array(
                $field . '[mode]' => 'striking',
            ),
        ) );
        ?>
				<input type="number" name="<?php 
        echo \esc_attr( $field . '[min_position]' );
        ?>" min="1" max="100" step="0.1" class="rvp-input w-20 flex-none" aria-label="<?php 
        \esc_attr_e( 'Best position', 'wp-auto-republish' );
        ?>" value="<?php 
        echo \esc_attr( (string) $settings['min_position'] );
        ?>" />
				<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'to', 'wp-auto-republish' );
        ?></span>
				<input type="number" name="<?php 
        echo \esc_attr( $field . '[max_position]' );
        ?>" min="1" max="100" step="0.1" class="rvp-input w-20 flex-none" aria-label="<?php 
        \esc_attr_e( 'Worst position', 'wp-auto-republish' );
        ?>" value="<?php 
        echo \esc_attr( (string) $settings['max_position'] );
        ?>" />
			<?php 
        self::field_close();
        self::field_open( \__( 'Minimum impressions', 'wp-auto-republish' ), \__( 'Impressions a post needs in the last 28 days, so rarely shown posts are left out.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array(
                $field . '[mode]' => 'striking',
            ),
        ) );
        ?>
				<input type="number" name="<?php 
        echo \esc_attr( $field . '[min_impressions]' );
        ?>" min="0" max="1000000" class="rvp-input w-28 flex-none" value="<?php 
        echo \esc_attr( (string) (int) $settings['min_impressions'] );
        ?>" />
				<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'impressions', 'wp-auto-republish' );
        ?></span>
			<?php 
        self::field_close();
        self::field_open( \__( 'Skip top-ranking posts', 'wp-auto-republish' ), \__( 'Never pick posts that already rank well in Google: a new date gains them nothing and can unsettle the ranking. Uses their average position over the last 28 days (10+ impressions). Works with any target above, including Off.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        self::bool_switch( $field . '[protect_top]', !empty( $settings['protect_top'] ) );
        self::field_close();
        self::field_open( \__( 'Top-ranking means', 'wp-auto-republish' ), \__( 'Average position at or above this. 3 protects the top three results.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array(
                $field . '[protect_top]' => '1',
            ),
        ) );
        ?>
				<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'position', 'wp-auto-republish' );
        ?></span>
				<input type="number" name="<?php 
        echo \esc_attr( $field . '[protect_position]' );
        ?>" min="1" max="20" step="0.1" class="rvp-input w-20 flex-none" value="<?php 
        echo \esc_attr( (string) $settings['protect_position'] );
        ?>" />
				<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'or better', 'wp-auto-republish' );
        ?></span>
			<?php 
        self::field_close();
        self::field_open( \__( 'When data is missing', 'wp-auto-republish' ), \__( 'If Search Console data is unavailable (disconnected, no sync in 60 days, or not enough history yet for this target): pick posts with the rule\'s normal ordering, or pick nothing until it is there.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
            'when'   => array(
                $field . '[mode]' => 'declining|striking|seasonal',
            ),
        ) );
        self::segment( $field . '[fallback]', array(
            '1' => array(\__( 'Use normal ordering', 'wp-auto-republish' ), !empty( $settings['fallback'] )),
            '0' => array(\__( 'Pick nothing', 'wp-auto-republish' ), empty( $settings['fallback'] )),
        ) );
        self::field_close();
        ?>
		</div>
		<?php 
    }

    /**
     * AI provider status row at the top of the AI refresh card.
     *
     * @return void
     */
    private function render_ai_provider_status() {
        $ready = \RevivePress\AI\Support::can_generate_text();
        $link = '';
        if ( $ready ) {
            $message = \__( 'If a refresh fails, the post is still republished unchanged and the reason is logged.', 'wp-auto-republish' );
        } elseif ( \RevivePress\AI\Support::has_ai_client() ) {
            $message = \__( 'No AI provider is connected yet, so posts are republished unchanged.', 'wp-auto-republish' );
            $link = \RevivePress\AI\Support::connectors_url();
        } else {
            $message = \__( 'AI refresh needs WordPress 7.0 or later with an AI provider connected.', 'wp-auto-republish' );
        }
        self::field_open( \__( 'AI provider', 'wp-auto-republish' ), $message );
        ?>
			<span class="rvp-pill <?php 
        echo ( $ready ? 'rvp-pill--connected' : 'rvp-pill--expired' );
        ?>"><?php 
        echo ( $ready ? \esc_html__( 'Connected', 'wp-auto-republish' ) : \esc_html__( 'Not connected', 'wp-auto-republish' ) );
        ?></span>
			<?php 
        if ( '' !== $link ) {
            ?>
				<a class="button rvp-btn rvp-btn--sm" href="<?php 
            echo \esc_url( $link );
            ?>"><?php 
            \esc_html_e( 'Settings → Connectors', 'wp-auto-republish' );
            ?></a>
			<?php 
        }
        ?>
		<?php 
        self::field_close();
    }

    /**
     * WooCommerce product filters (rule config key `woo`).
     *
     * The card shows only while "Products" is one of the rule's post types
     * (post types are a chip group, which `data-rvp-when` cannot express,
     * hence the small script below).
     *
     * @param array $config Rule config.
     *
     * @return void
     */
    private function render_woo_fields( array $config ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        $settings = RuleStore::sanitize_woo( ( isset( $config['woo'] ) && \is_array( $config['woo'] ) ? $config['woo'] : array() ) );
        $field = 'rvp_rule[config][woo]';
        $toggles = array(
            'in_stock_only' => array(\__( 'In stock only', 'wp-auto-republish' ), \__( 'Skip products that are out of stock.', 'wp-auto-republish' )),
            'skip_hidden'   => array(\__( 'Skip hidden products', 'wp-auto-republish' ), \__( 'Skip products whose catalog visibility hides them from the shop or from search results.', 'wp-auto-republish' )),
            'on_sale_only'  => array(\__( 'On sale only', 'wp-auto-republish' ), \__( 'Pick only products that are on sale right now.', 'wp-auto-republish' )),
        );
        ?>
		<div class="rvp-fields">
			<?php 
        foreach ( $toggles as $key => $text ) {
            ?>
				<?php 
            self::field_open( $text[0], $text[1], array(
                'locked' => !$premium,
            ) );
            ?>
					<span class="rvp-switch rvp-switch--sm">
						<input type="checkbox" id="rvp_rule_woo_<?php 
            echo \esc_attr( $key );
            ?>" name="<?php 
            echo \esc_attr( $field . '[' . $key . ']' );
            ?>" value="1" <?php 
            \checked( !empty( $settings[$key] ) );
            ?> />
						<span class="rvp-switch__ui" aria-hidden="true"></span>
					</span>
				<?php 
            self::field_close();
            ?>
			<?php 
        }
        ?>
			<?php 
        self::field_open( \__( 'Minimum rating', 'wp-auto-republish' ), \__( 'Pick only products with at least this average customer rating. 0 turns it off.', 'wp-auto-republish' ), array(
            'locked' => !$premium,
        ) );
        ?>
				<input type="number" name="<?php 
        echo \esc_attr( $field . '[min_rating]' );
        ?>" min="0" max="5" step="0.5" class="rvp-input w-20 flex-none" value="<?php 
        echo \esc_attr( (string) (float) $settings['min_rating'] );
        ?>" />
				<span class="text-[13px] text-ink-500"><?php 
        \esc_html_e( 'out of 5 stars', 'wp-auto-republish' );
        ?></span>
			<?php 
        self::field_close();
        ?>
		</div>
		<script>
			( function () {
				var card = document.querySelector( '[data-rvp-woo-card]' );
				var form = card ? card.closest( 'form' ) : null;
				if ( ! form ) {
					return;
				}
				var sync = function () {
					var chip = form.querySelector( 'input[name="rvp_rule[config][post_types][]"][value="product"]' );
					card.hidden = ! ( chip && chip.checked );

					// A hidden field holding a value the browser rejects would
					// silently block saving the rule: leave it out while hidden.
					card.querySelectorAll( 'input' ).forEach( function ( input ) {
						if ( card.hidden && input.validity && ! input.validity.valid && ! input.disabled ) {
							input.disabled = true;
							input.setAttribute( 'data-rvp-invalid-hidden', '1' );
						} else if ( ! card.hidden && input.hasAttribute( 'data-rvp-invalid-hidden' ) ) {
							input.disabled = false;
							input.removeAttribute( 'data-rvp-invalid-hidden' );
						}
					} );
				};
				form.addEventListener( 'change', sync );
				sync();
			}() );
		</script>
		<?php 
    }

    /**
     * Render the Social sharing field group.
     *
     * Premium: per-provider account checkboxes. Free: the same field, locked,
     * with a static preview of the supported networks.
     *
     * @param array $config Rule config.
     *
     * @return void
     */
    private function render_social_fields( array $config ) {
        $premium = \revivepress_fs()->can_use_premium_code__premium_only();
        if ( !$premium ) {
            $this->render_social_preview();
            return;
        }
        $social = ( isset( $config['social'] ) && \is_array( $config['social'] ) ? $config['social'] : array() );
        $has_kind = \class_exists( Accounts::class ) && Accounts::has_selections();
        ?>
		<div class="rvp-fields">
			<?php 
        // Inside the list so the card body stays a single-child field list (flush layout).
        ?>
			<input type="hidden" name="rvp_rule[config][social]" value="" />
			<?php 
        if ( $has_kind ) {
            ?>
				<?php 
            self::field_open( \__( 'Accounts used by this rule', 'wp-auto-republish' ), \__( 'Pick from the accounts connected in Settings → Social. Nothing is shared while the selection is empty; Posts may still override it individually.', 'wp-auto-republish' ), array(
                'class' => 'rvp-field--stacked',
                'ctrl'  => 'rvp-field__ctrl--full rvp-field__ctrl--stack gap-4!',
            ) );
            ?>
			<?php 
        } else {
            ?>
				<?php 
            // No account yet: one row, not a full empty state, so an unused feature stays small.
            ?>
				<?php 
            self::field_open( \__( 'Accounts used by this rule', 'wp-auto-republish' ), \__( 'Connect a social account in Settings → Social, then pick here which accounts share the posts this rule republishes.', 'wp-auto-republish' ) );
            ?>
					<span class="rvp-pill rvp-pill--expired"><?php 
            \esc_html_e( 'No accounts connected', 'wp-auto-republish' );
            ?></span>
					<a class="button rvp-btn rvp-btn--sm" href="<?php 
            echo \esc_url( \admin_url( 'admin.php?page=revivepress-settings#rvp-sec-social' ) );
            ?>"><?php 
            \esc_html_e( 'Settings → Social', 'wp-auto-republish' );
            ?></a>
			<?php 
        }
        ?>
				<?php 
        foreach ( Accounts::providers() as $provider => $label ) {
            $accounts = Accounts::active( $provider );
            $selected = ( isset( $social[$provider] ) ? array_map( 'strval', (array) $social[$provider] ) : array() );
            // Only currently-active accounts get a checkbox, so a
            // selection whose account is temporarily expired or
            // deactivated would not be posted back and the next save
            // would drop it for good. Round-trip those IDs through a
            // hidden field instead: the selection survives until the
            // account is reconnected (or removed in Settings).
            $active_ids = array_map( 'strval', array_keys( $accounts ) );
            foreach ( array_diff( $selected, $active_ids ) as $carried ) {
                \printf( '<input type="hidden" name="rvp_rule[config][social][%1$s][]" value="%2$s" />', \esc_attr( $provider ), \esc_attr( $carried ) );
            }
            if ( empty( $accounts ) ) {
                continue;
            }
            ?>
					<div data-rvp-provider="<?php 
            echo \esc_attr( $provider );
            ?>">
						<h3 class="m-0! mb-2! text-[11px]! uppercase tracking-[0.04em] text-ink-400!"><?php 
            echo \esc_html( $label );
            ?></h3>
						<div class="grid grid-cols-[repeat(auto-fill,minmax(200px,1fr))] gap-2">
							<?php 
            foreach ( $accounts as $account_id => $account ) {
                ?>
								<?php 
                $rvp_checked = \in_array( (string) $account_id, $selected, true );
                $rvp_account_name = (string) ($account['name'] ?? $account_id);
                $rvp_account_handle = ( !empty( $account['user_name'] ) ? (string) $account['user_name'] : '' );
                ?>
								<label class="rvp-mode-card<?php 
                echo ( $rvp_checked ? ' is-active' : '' );
                ?>">
									<input type="checkbox" name="rvp_rule[config][social][<?php 
                echo \esc_attr( $provider );
                ?>][]" value="<?php 
                echo \esc_attr( (string) $account_id );
                ?>" <?php 
                \checked( $rvp_checked );
                ?> />
									<span class="dashicons dashicons-share"></span>
									<strong title="<?php 
                echo \esc_attr( $rvp_account_name );
                ?>"><?php 
                echo \esc_html( $rvp_account_name );
                ?></strong>
									<?php 
                if ( '' !== $rvp_account_handle ) {
                    ?>
										<small title="@<?php 
                    echo \esc_attr( $rvp_account_handle );
                    ?>">@<?php 
                    echo \esc_html( $rvp_account_handle );
                    ?></small>
									<?php 
                }
                ?>
								</label>
							<?php 
            }
            ?>
						</div>
					</div>
					<?php 
        }
        ?>
			<?php 
        self::field_close();
        ?>
		</div>
		<?php 
    }

    /**
     * Locked Social sharing field for free builds.
     *
     * Renders the real field shape, dimmed and inert, so a free user can see
     * which networks are supported and that the choice is per rule — the same
     * gating (`.rvp-lock`) the rest of the editor uses. The network chips are
     * placeholders, not data: `Social\Accounts` is stripped from the free
     * build, and each chip is labelled by what the network posts to so it
     * cannot be mistaken for a connected account.
     *
     * @return void
     */
    private function render_social_preview() {
        $networks = array(
            array('facebook', \__( 'Facebook', 'wp-auto-republish' ), \__( 'Pages you manage', 'wp-auto-republish' )),
            array('twitter', \__( 'X (Twitter)', 'wp-auto-republish' ), \__( 'Profiles you own', 'wp-auto-republish' )),
            array('pinterest', \__( 'Pinterest', 'wp-auto-republish' ), \__( 'Boards you pin to', 'wp-auto-republish' )),
            array('tumblr', \__( 'Tumblr', 'wp-auto-republish' ), \__( 'Blogs you write on', 'wp-auto-republish' )),
            array('linkedin', \__( 'LinkedIn', 'wp-auto-republish' ), \__( 'Your member feed', 'wp-auto-republish' )),
            array('threads', \__( 'Threads', 'wp-auto-republish' ), \__( 'Your Threads profile', 'wp-auto-republish' )),
            array('instagram', \__( 'Instagram', 'wp-auto-republish' ), \__( 'Professional accounts', 'wp-auto-republish' )),
            array('mastodon', \__( 'Mastodon', 'wp-auto-republish' ), \__( 'Your account on any instance', 'wp-auto-republish' )),
            array('bluesky', \__( 'Bluesky', 'wp-auto-republish' ), \__( 'Your Bluesky profile', 'wp-auto-republish' )),
            array('telegram', \__( 'Telegram', 'wp-auto-republish' ), \__( 'Channels and groups', 'wp-auto-republish' )),
            array('discord', \__( 'Discord', 'wp-auto-republish' ), \__( 'Server channels', 'wp-auto-republish' )),
            array('google_business', \__( 'Google Business Profile', 'wp-auto-republish' ), \__( 'Locations you manage', 'wp-auto-republish' ))
        );
        ?>
		<div class="rvp-fields">
			<?php 
        self::field_open( \__( 'Accounts used by this rule', 'wp-auto-republish' ), \__( 'Premium connects your accounts in Settings → Social, then every rule picks which of them share the posts it republishes.', 'wp-auto-republish' ), array(
            'class'       => 'rvp-field--stacked',
            'locked'      => true,
            'premium_row' => false,
            'ctrl'        => 'rvp-field__ctrl--full rvp-field__ctrl--stack gap-3!',
        ) );
        ?>
				<div class="pointer-events-none flex select-none flex-wrap items-center gap-2 opacity-60">
					<span class="text-[11px] font-semibold uppercase tracking-[0.04em] text-ink-400"><?php 
        \esc_html_e( 'Networks', 'wp-auto-republish' );
        ?></span>
					<?php 
        foreach ( $networks as $network ) {
            ?>
						<?php 
            $mark = SocialIcons::icon( $network[0] );
            // Same brand marks as Settings → Social.
            ?>
						<span class="rvp-net-chip" title="<?php 
            echo \esc_attr( $network[2] );
            ?>">
							<?php 
            if ( '' !== $mark ) {
                ?>
								<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="<?php 
                echo \esc_attr( $mark );
                ?>" /></svg>
							<?php 
            }
            ?>
							<?php 
            echo \esc_html( $network[1] );
            ?>
						</span>
					<?php 
        }
        ?>
				</div>
				<p class="m-0! text-xs! leading-[1.4]! text-ink-500!"><?php 
        \esc_html_e( 'Also in Premium: per-post overrides on any single post, and UTM campaign tagging appended to every shared link.', 'wp-auto-republish' );
        ?></p>
			<?php 
        self::field_close();
        ?>
		</div>
		<?php 
    }

    /**
     * Human label for an after-unit.
     *
     * @param string $unit Unit key.
     *
     * @return string
     */
    public static function unit_label( $unit ) {
        $labels = array(
            'minutes' => \__( 'minutes', 'wp-auto-republish' ),
            'hours'   => \__( 'hours', 'wp-auto-republish' ),
            'days'    => \__( 'days', 'wp-auto-republish' ),
            'weeks'   => \__( 'weeks', 'wp-auto-republish' ),
            'months'  => \__( 'months', 'wp-auto-republish' ),
            'years'   => \__( 'years', 'wp-auto-republish' ),
        );
        return ( isset( $labels[$unit] ) ? $labels[$unit] : $unit );
    }

    /**
     * Human label for a repeat frequency.
     *
     * @param string $repeat Repeat key.
     *
     * @return string
     */
    public static function repeat_label( $repeat ) {
        $labels = array(
            'minutes' => \__( 'Minutes', 'wp-auto-republish' ),
            'hourly'  => \__( 'Hours', 'wp-auto-republish' ),
            'daily'   => \__( 'Days', 'wp-auto-republish' ),
            'weekly'  => \__( 'Weeks', 'wp-auto-republish' ),
            'monthly' => \__( 'Months', 'wp-auto-republish' ),
            'yearly'  => \__( 'Years', 'wp-auto-republish' ),
        );
        return ( isset( $labels[$repeat] ) ? $labels[$repeat] : $repeat );
    }

    /**
     * Human label for an orderby value.
     *
     * @param string $orderby Orderby key.
     *
     * @return string
     */
    public static function orderby_label( $orderby ) {
        $labels = array(
            'date'          => \__( 'Publish date', 'wp-auto-republish' ),
            'ID'            => \__( 'Post ID', 'wp-auto-republish' ),
            'author'        => \__( 'Author', 'wp-auto-republish' ),
            'title'         => \__( 'Title', 'wp-auto-republish' ),
            'name'          => \__( 'Slug', 'wp-auto-republish' ),
            'rand'          => \__( 'Random', 'wp-auto-republish' ),
            'comment_count' => \__( 'Comment count', 'wp-auto-republish' ),
            'relevance'     => \__( 'Relevance', 'wp-auto-republish' ),
            'menu_order'    => \__( 'Menu order', 'wp-auto-republish' ),
        );
        return ( isset( $labels[$orderby] ) ? $labels[$orderby] : $orderby );
    }

    /**
     * Curated "Pick order" combinations: key => array( orderby, order ).
     *
     * The order key uses the stored semantics (old_first/new_first), which
     * the Selector maps onto ASC/DESC.
     *
     * @return array
     */
    public static function order_combos() {
        return array(
            'oldest_first'   => array('date', 'old_first'),
            'newest_first'   => array('date', 'new_first'),
            'title_az'       => array('title', 'old_first'),
            'title_za'       => array('title', 'new_first'),
            'most_commented' => array('comment_count', 'new_first'),
            'random'         => array('rand', 'old_first'),
            'menu_order'     => array('menu_order', 'old_first'),
            'author'         => array('author', 'old_first'),
            'post_id'        => array('ID', 'old_first'),
        );
    }

    /**
     * Human labels for the curated order combinations.
     *
     * @return array
     */
    public static function order_combo_labels() {
        return array(
            'oldest_first'   => \__( 'Oldest first', 'wp-auto-republish' ),
            'newest_first'   => \__( 'Newest first', 'wp-auto-republish' ),
            'title_az'       => \__( 'Title, A to Z', 'wp-auto-republish' ),
            'title_za'       => \__( 'Title, Z to A', 'wp-auto-republish' ),
            'most_commented' => \__( 'Most commented', 'wp-auto-republish' ),
            'random'         => \__( 'Random', 'wp-auto-republish' ),
            'menu_order'     => \__( 'Menu order', 'wp-auto-republish' ),
            'author'         => \__( 'Author', 'wp-auto-republish' ),
            'post_id'        => \__( 'Post ID', 'wp-auto-republish' ),
        );
    }

    /**
     * Resolve the stored orderby/order pair to a combo key ('custom' when
     * the pair is not curated — nothing is ever lost).
     *
     * @param string $orderby Stored orderby.
     * @param string $order   Stored order (old_first|new_first).
     *
     * @return string
     */
    public static function order_combo_key( $orderby, $order ) {
        foreach ( self::order_combos() as $key => $pair ) {
            if ( 0 === strcasecmp( (string) $pair[0], (string) $orderby ) && $pair[1] === (string) $order ) {
                return $key;
            }
        }
        return 'custom';
    }

    /**
     * Parse an age shorthand string into array( number, unit-letter ).
     *
     * @param string $value Stored shorthand, e.g. "30d", "2w", "5" (minutes).
     *
     * @return array array( '', 'd' ) when empty/invalid.
     */
    public static function parse_age( $value ) {
        $value = trim( (string) $value );
        if ( '' === $value || !preg_match( '/^(\\d{1,4})([ymdwhi])?$/i', $value, $m ) ) {
            return array('', 'd');
        }
        return array((string) (int) $m[1], strtolower( ( !empty( $m[2] ) ? $m[2] : 'i' ) ));
    }

    /**
     * Short names of the weekdays a schedule is limited to, in the site's
     * week order; empty when it runs every day.
     *
     * @since 2.1.2
     *
     * @param array $sched Schedule config.
     *
     * @return string[]
     */
    private static function weekday_names( array $sched ) {
        global $wp_locale;
        $keys = array(
            'sun',
            'mon',
            'tue',
            'wed',
            'thu',
            'fri',
            'sat'
        );
        $chosen = \array_intersect( $keys, (array) (( isset( $sched['weekdays'] ) ? $sched['weekdays'] : array() )) );
        if ( empty( $chosen ) || \count( $chosen ) === 7 ) {
            return array();
        }
        $start = (int) \get_option( 'start_of_week', 1 );
        $names = array();
        for ($i = 0; $i < 7; $i++) {
            $index = ($start + $i) % 7;
            if ( \in_array( $keys[$index], $chosen, true ) ) {
                $names[] = $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $index ) );
            }
        }
        return $names;
    }

    /**
     * Human-readable schedule summary.
     *
     * @param array $sched Normalized schedule config.
     *
     * @return string
     */
    public static function schedule_summary( array $sched ) {
        $mode = ( isset( $sched['mode'] ) ? $sched['mode'] : 'disable' );
        switch ( $mode ) {
            case 'after':
                $number = ( isset( $sched['after']['number'] ) ? (int) $sched['after']['number'] : 1 );
                $unit = ( isset( $sched['after']['unit'] ) ? $sched['after']['unit'] : 'days' );
                $once = array();
                /* translators: %s: number of minutes. */
                $once['minutes'] = \_n_noop( 'Once after %s minute', 'Once after %s minutes', 'wp-auto-republish' );
                /* translators: %s: number of hours. */
                $once['hours'] = \_n_noop( 'Once after %s hour', 'Once after %s hours', 'wp-auto-republish' );
                /* translators: %s: number of days. */
                $once['days'] = \_n_noop( 'Once after %s day', 'Once after %s days', 'wp-auto-republish' );
                /* translators: %s: number of weeks. */
                $once['weeks'] = \_n_noop( 'Once after %s week', 'Once after %s weeks', 'wp-auto-republish' );
                /* translators: %s: number of months. */
                $once['months'] = \_n_noop( 'Once after %s month', 'Once after %s months', 'wp-auto-republish' );
                /* translators: %s: number of years. */
                $once['years'] = \_n_noop( 'Once after %s year', 'Once after %s years', 'wp-auto-republish' );
                if ( !isset( $once[$unit] ) ) {
                    return sprintf( 
                        /* translators: 1: number, 2: unit. */
                        \__( 'Once after %1$s %2$s', 'wp-auto-republish' ),
                        \number_format_i18n( $number ),
                        self::unit_label( $unit )
                     );
                }
                return sprintf( \translate_nooped_plural( $once[$unit], $number, 'wp-auto-republish' ), \number_format_i18n( $number ) );
            case 'date':
                $time = ( '' !== (string) (( isset( $sched['at_time'] ) ? $sched['at_time'] : '' )) ? ' ' . $sched['at_time'] : '' );
                return sprintf( 
                    /* translators: %s: date. */
                    \__( 'Once on %s', 'wp-auto-republish' ),
                    (string) (( isset( $sched['on_date'] ) ? $sched['on_date'] : '' )) . $time
                 );
            case 'recurring':
                $repeats = ( isset( $sched['repeats'] ) ? $sched['repeats'] : 'daily' );
                $every = ( isset( $sched['every'] ) ? (int) $sched['every'] : 1 );
                // Daily, hourly and minute runs limited to some weekdays: name
                // the days, as the engine skips the others.
                $days = ( \in_array( $repeats, array('daily', 'hourly', 'minutes'), true ) ? self::weekday_names( $sched ) : array() );
                if ( $days && 'hourly' === $repeats ) {
                    $list = \wp_sprintf( '%l', $days );
                    if ( 1 === $every ) {
                        /* translators: %s: weekday names, such as "Mon, Wed, and Fri". */
                        return sprintf( \__( 'Every hour, on %s', 'wp-auto-republish' ), $list );
                    }
                    return sprintf( 
                        /* translators: 1: number of hours between runs, 2: weekday names, such as "Mon, Wed, and Fri". */
                        \_n(
                            'Every %1$s hour, on %2$s',
                            'Every %1$s hours, on %2$s',
                            $every,
                            'wp-auto-republish'
                        ),
                        \number_format_i18n( $every ),
                        $list
                     );
                }
                if ( $days && 'minutes' === $repeats ) {
                    $list = \wp_sprintf( '%l', $days );
                    if ( 1 === $every ) {
                        /* translators: %s: weekday names, such as "Mon, Wed, and Fri". */
                        return sprintf( \__( 'Every minute, on %s', 'wp-auto-republish' ), $list );
                    }
                    return sprintf( 
                        /* translators: 1: number of minutes between runs, 2: weekday names, such as "Mon, Wed, and Fri". */
                        \_n(
                            'Every %1$s minute, on %2$s',
                            'Every %1$s minutes, on %2$s',
                            $every,
                            'wp-auto-republish'
                        ),
                        \number_format_i18n( $every ),
                        $list
                     );
                }
                if ( $days ) {
                    $list = \wp_sprintf( '%l', $days );
                    if ( 1 === $every ) {
                        /* translators: %s: weekday names, such as "Mon, Wed, and Fri". */
                        return sprintf( \__( 'Every %s', 'wp-auto-republish' ), $list );
                    }
                    return sprintf( 
                        /* translators: 1: number of days between runs, 2: weekday names, such as "Mon, Wed, and Fri". */
                        \_n(
                            'Every %1$s day, on %2$s',
                            'Every %1$s days, on %2$s',
                            $every,
                            'wp-auto-republish'
                        ),
                        \number_format_i18n( $every ),
                        $list
                     );
                }
                // "Every day", "Every 2 days": the count only when it is not 1. The
                // one-run text is its own string: a plural singular without the
                // number is wrong in languages that use it for 21, 31, ...
                $each_one = array(
                    'minutes' => \__( 'Every minute', 'wp-auto-republish' ),
                    'hourly'  => \__( 'Every hour', 'wp-auto-republish' ),
                    'daily'   => \__( 'Every day', 'wp-auto-republish' ),
                    'weekly'  => \__( 'Every week', 'wp-auto-republish' ),
                    'monthly' => \__( 'Every month', 'wp-auto-republish' ),
                    'yearly'  => \__( 'Every year', 'wp-auto-republish' ),
                );
                $each = array();
                /* translators: %s: number of minutes between runs. */
                $each['minutes'] = \_n_noop( 'Every %s minute', 'Every %s minutes', 'wp-auto-republish' );
                /* translators: %s: number of hours between runs. */
                $each['hourly'] = \_n_noop( 'Every %s hour', 'Every %s hours', 'wp-auto-republish' );
                /* translators: %s: number of days between runs. */
                $each['daily'] = \_n_noop( 'Every %s day', 'Every %s days', 'wp-auto-republish' );
                /* translators: %s: number of weeks between runs. */
                $each['weekly'] = \_n_noop( 'Every %s week', 'Every %s weeks', 'wp-auto-republish' );
                /* translators: %s: number of months between runs. */
                $each['monthly'] = \_n_noop( 'Every %s month', 'Every %s months', 'wp-auto-republish' );
                /* translators: %s: number of years between runs. */
                $each['yearly'] = \_n_noop( 'Every %s year', 'Every %s years', 'wp-auto-republish' );
                if ( !isset( $each[$repeats] ) ) {
                    return sprintf( 
                        /* translators: 1: interval count, 2: frequency. */
                        \__( 'Every %1$s %2$s', 'wp-auto-republish' ),
                        \number_format_i18n( $every ),
                        self::repeat_label( $repeats )
                     );
                }
                return ( 1 === $every ? $each_one[$repeats] : sprintf( \translate_nooped_plural( $each[$repeats], $every, 'wp-auto-republish' ), \number_format_i18n( $every ) ) );
            case 'custom':
                $dates = (array) (( isset( $sched['dates'] ) ? $sched['dates'] : array() ));
                return sprintf( 
                    /* translators: %s: number of dates. */
                    \_n(
                        'Custom schedule (%s date)',
                        'Custom schedule (%s dates)',
                        \count( $dates ),
                        'wp-auto-republish'
                    ),
                    \number_format_i18n( \count( $dates ) )
                 );
        }
        return \__( 'No schedule', 'wp-auto-republish' );
    }

}
