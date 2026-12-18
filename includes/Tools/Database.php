<?php

/**
 * Plugin Tools.
 *
 * @since      1.1.8
 * @package    RevivePress
 * @subpackage RevivePress\Tools
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Tools;

use WP_REST_Server;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\Scheduler;
use RevivePress\Helpers\HelperFunctions;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Base\Uninstall;
use RevivePress\Engine\ScheduleStore;
use RevivePress\Engine\SaveFilters;
use RevivePress\Engine\Scheduler as EngineScheduler;
defined( 'ABSPATH' ) || exit;
/**
 * Tools page maintenance actions (reset, cleanup, de-schedule, re-generate,
 * table re-creation), exposed through one REST route.
 */
class Database {
    use Hooker;
    use HelperFunctions;
    use Scheduler;
    /**
     * Rows handled per maintenance batch.
     */
    const CLEANUP_BATCH_SIZE = 2000;

    /**
     * Maximum delete batches per cleanup request (bounds one page load).
     */
    const CLEANUP_MAX_BATCHES = 20;

    /**
     * Tool action => method that runs it and returns the message shown.
     *
     * @since 2.1.1
     */
    const TOOLS = array(
        'remove_data'         => 'remove_data',
        'remove_meta'         => 'run_cleanup',
        'deschedule_posts'    => 'deschedule_posts',
        'regenerate_schedule' => 'regenerate_schedule',
        'recreate_tables'     => 'maybe_recreate_actionscheduler_tables',
    );

    /**
     * Register hooks.
     */
    public function register() {
        $this->action( 'rest_api_init', 'register_routes' );
        $this->action( 'revivepress/deschedule_posts_task', 'deschedule_posts_task' );
    }

    /**
     * Register the `revivepress/v1/toolsAction` route (administrators only).
     */
    public function register_routes() {
        register_rest_route( 'revivepress/v1', '/toolsAction', array(
            'methods'             => WP_REST_Server::EDITABLE,
            'callback'            => array($this, 'tools_actions'),
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
        ) );
    }

    /**
     * Tools actions.
     *
     * @param \WP_REST_Request $request Full details about the request.
     *
     * @return string|\WP_Error Result message, or WP_Error for an unknown action.
     */
    public function tools_actions( \WP_REST_Request $request ) {
        $action = \sanitize_key( (string) $request->get_param( 'action' ) );
        if ( !isset( self::TOOLS[$action] ) ) {
            return new \WP_Error('revivepress_invalid_tool', \__( 'Unknown maintenance action.', 'wp-auto-republish' ), array(
                'status' => 400,
            ));
        }
        return $this->{self::TOOLS[$action]}();
    }

    /**
     * Keys of the `rvp_seo` option that make up the Google connection and
     * the IndexNow key; a settings reset keeps them.
     *
     * @since 2.1.0
     */
    const SEO_CONNECTION_KEYS = array(
        'client_id',
        'client_secret',
        'access_token',
        'token_expires',
        'refresh_token',
        'status',
        'property',
        'properties',
        'last_sync',
        'synced_through',
        'indexnow_key'
    );

    /**
     * Options holding connected accounts and app credentials, which a
     * settings reset keeps (uninstall still removes them).
     *
     * @since 2.1.0
     *
     * @return array
     */
    public static function connection_options() {
        return array(
            'rvp_social_accounts',
            'rvp_social_health',
            'wpar_social_credentials',
            'wpar_facebook_accounts_db',
            'wpar_twitter_accounts_db',
            'wpar_linkedin_accounts_db',
            'wpar_pinterest_accounts_db',
            'wpar_tumblr_accounts_db',
            'rvp_seo',
            // Newsletter digest API keys (2.1.1).
            'rvp_digest_keys',
        );
    }

    /**
     * Reset plugin settings and state.
     *
     * @return string Result message.
     */
    public function remove_data() {
        // Engine bookkeeping is not a setting. The rules/schedules tables survive
        // a reset, so wiping it re-ran the 2.0 migration and the Global → Rule
        // seed: legacy rules the user had deleted were re-imported and a fresh,
        // enabled "Global Republish" rule was created and armed.
        //
        // Connections are not settings either: the reset used to sign out
        // every social account and the Search Console connection, which the
        // user then had to set up again on each network's developer site.
        //
        // Nor is the AI usage journal: a reset must not erase the cost history
        // or the month's spend that the monthly token limit counts against.
        $history = array('rvp_ai_usage', 'rvp_ai_usage_log');
        foreach ( array_diff(
            Uninstall::get_options(),
            Uninstall::get_engine_options(),
            self::connection_options(),
            $history
        ) as $option ) {
            delete_option( $option );
        }
        // Search & SEO keeps its Google connection and IndexNow key; its
        // settings (IndexNow on/off, sitemap dates) go back to defaults.
        $seo = get_option( 'rvp_seo' );
        if ( is_array( $seo ) ) {
            update_option( 'rvp_seo', array_intersect_key( $seo, array_flip( self::SEO_CONNECTION_KEYS ) ) );
        }
        // Delete state transients set by the plugin (includes the Tumblr temp OAuth token).
        Uninstall::remove_transients();
        return __( 'Settings were reset to their defaults.', 'wp-auto-republish' );
    }

    /**
     * Re-arm every enabled rule and queue a reconciliation pass.
     *
     * @return string Result message.
     */
    public function regenerate_schedule() {
        // The durable rows are the source of truth: re-arm every enabled
        // rule and run a reconciliation pass to rebuild missing actions.
        $manager = new Manager();
        foreach ( RuleStore::enabled_ids( 200 ) as $rule_id ) {
            // A rule whose one-time schedule already ran (idle row, run
            // counted) stays finished instead of running again. One left idle
            // without having run (an interrupted write) is repaired.
            $row = ScheduleStore::row( 'rule', (int) $rule_id );
            $rule = RuleStore::get( (int) $rule_id );
            if ( $row && ScheduleStore::IDLE === $row['state'] && $rule && (int) $rule['occurrences'] > 0 && !Config::is_recurring( RuleStore::schedule_from_config( RuleStore::config( (int) $rule_id ) ) ) ) {
                continue;
            }
            $manager->enable(
                'rule',
                (int) $rule_id,
                null,
                'rule'
            );
        }
        // One engine cycle now, in the engine's own group (like
        // SingleRepublish): the legacy default group left a stray tick
        // beside the recurring one.
        $this->schedule_single_action(
            time() + 2,
            EngineScheduler::HOOK_TICK,
            array(),
            5,
            false,
            EngineScheduler::GROUP
        );
        return __( 'Republish Schedule re-generation started. It might take a couple of minutes.', 'wp-auto-republish' );
    }

    /**
     * Post meta cleanup.
     *
     * Deletes by meta-key prefix in bounded batches. The previous version
     * loaded every post ID on the site into an IN(...) clause, which exhausts
     * memory (or max_allowed_packet) on large installs — exactly the sites
     * this plugin targets.
     *
     * @return string Result message.
     */
    public function run_cleanup() {
        global $wpdb;
        // Disarm the durable per-post schedules too. They live in their own
        // table with their own Action Scheduler actions, so deleting the post
        // metas alone left every queued republish to run anyway. disable()
        // moves each row to idle, so the next read returns the remaining rows.
        $manager = new Manager();
        for ($loop = 0; $loop < self::CLEANUP_MAX_BATCHES; $loop++) {
            $rows = ScheduleStore::rows( 'post', array(ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::FAILED), 200 );
            if ( empty( $rows ) ) {
                break;
            }
            foreach ( $rows as $row ) {
                $manager->disable( 'post', (int) $row['object_id'] );
            }
        }
        $condition = Uninstall::post_meta_condition();
        // Bounded loop: each pass deletes at most one batch, so a single
        // request never builds an unbounded statement.
        for ($loop = 0; $loop < self::CLEANUP_MAX_BATCHES; $loop++) {
            $deleted = (int) $wpdb->query( 
                // Same keys as uninstall, including the hidden `_rvp_*` metas.
                $wpdb->prepare( 
                    "DELETE FROM {$wpdb->postmeta} WHERE {$condition} LIMIT %d",
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    self::CLEANUP_BATCH_SIZE
                 )
             );
            if ( $deleted < self::CLEANUP_BATCH_SIZE ) {
                break;
            }
        }
        return __( 'Cleanup task started. It might take a couple of minutes.', 'wp-auto-republish' );
    }

    /**
     * Restore original publish dates.
     *
     * Paginates the candidate query instead of loading every matching post at
     * once. The `revivepress/deschedule_posts_args` filter still receives the
     * full query args; only the paging keys are applied on top.
     *
     * @return string Result message.
     */
    public function deschedule_posts() {
        $args = $this->do_filter( 'deschedule_posts_args', array(
            'post_type'   => $this->get_post_types( true ),
            'post_status' => array('publish', 'future', 'private'),
            'fields'      => 'ids',
            'orderby'     => 'ID',
            'order'       => 'ASC',
            'meta_query'  => array(array(
                'key'     => '_wpar_original_pub_date',
                'compare' => 'EXISTS',
            )),
        ) );
        $page = 0;
        // Batch actions are spaced from one running counter across pages, so
        // a later page does not start back at the first slot and overlap the
        // batches already queued.
        $slot = 0;
        do {
            $batch = $this->get_posts( array_merge( $args, array(
                'numberposts' => self::CLEANUP_BATCH_SIZE,
                'offset'      => $page * self::CLEANUP_BATCH_SIZE,
            ) ) );
            $batch = array_map( 'intval', ( is_array( $batch ) ? $batch : array() ) );
            if ( empty( $batch ) ) {
                break;
            }
            // Same chunks and spacing as schedule_batch_actions() (50 IDs,
            // 10 seconds apart), with the slot carried over between pages.
            foreach ( array_chunk( $batch, 50 ) as $chunk ) {
                ++$slot;
                $this->schedule_single_action( time() + 10 * $slot, 'revivepress/deschedule_posts_task', array($chunk) );
            }
            ++$page;
        } while ( count( $batch ) === self::CLEANUP_BATCH_SIZE );
        return __( 'Post de-scheduling started. It might take a couple of minutes.', 'wp-auto-republish' );
    }

    /**
     * Action Scheduler task: restore the original publish date of each post
     * and drop the stored copy.
     *
     * @param array $post_ids Post IDs of one batch.
     */
    public function deschedule_posts_task( array $post_ids ) {
        foreach ( $post_ids as $post_id ) {
            // An empty date would make wp_update_post() stamp the post with
            // the current time instead of restoring anything.
            $pub_date = $this->get_valid_original_pub_date( $post_id );
            if ( '' === $pub_date ) {
                continue;
            }
            // Runs from Action Scheduler (no user), where kses is active:
            // re-saving the post would strip iframes/scripts from its content.
            SaveFilters::suspend( function () use($post_id, $pub_date) {
                return \wp_update_post( array(
                    'ID'            => $post_id,
                    'post_date'     => $pub_date,
                    'post_date_gmt' => \get_gmt_from_date( $pub_date ),
                ) );
            } );
            $this->delete_meta( $post_id, '_wpar_original_pub_date' );
        }
    }

    /**
     * Re-create the plugin's own tables, and Action Scheduler's when any of
     * them is missing.
     *
     * @return string Result message.
     */
    public function maybe_recreate_actionscheduler_tables() {
        global $wpdb;
        ScheduleStore::install();
        RuleStore::install();
        if ( $this->is_woocommerce_active() || !class_exists( 'ActionScheduler_HybridStore' ) || !class_exists( 'ActionScheduler_StoreSchema' ) || !class_exists( 'ActionScheduler_LoggerSchema' ) ) {
            return __( 'Table re-creation completed.', 'wp-auto-republish' );
        }
        $required_tables = array(
            $wpdb->prefix . 'actionscheduler_actions',
            $wpdb->prefix . 'actionscheduler_logs',
            $wpdb->prefix . 'actionscheduler_groups',
            $wpdb->prefix . 'actionscheduler_claims'
        );
        $found_tables = $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}actionscheduler%'" );
        if ( array_diff( $required_tables, $found_tables ) ) {
            $this->recreate_actionscheduler_tables();
        }
        return __( 'Table re-creation started. It might take a couple of minutes.', 'wp-auto-republish' );
    }

    /**
     * Force Action Scheduler to (re)create its store and logger tables.
     */
    private function recreate_actionscheduler_tables() {
        $store = new \ActionScheduler_HybridStore();
        // @phpstan-ignore-line
        add_action(
            'action_scheduler/created_table',
            array($store, 'set_autoincrement'),
            10,
            2
        );
        $store_schema = new \ActionScheduler_StoreSchema();
        // @phpstan-ignore-line
        $logger_schema = new \ActionScheduler_LoggerSchema();
        // @phpstan-ignore-line
        $store_schema->register_tables( true );
        // @phpstan-ignore-line
        $logger_schema->register_tables( true );
        // @phpstan-ignore-line
        remove_action( 'action_scheduler/created_table', array($store, 'set_autoincrement'), 10 );
    }

    /**
     * Whether WooCommerce is active (it then owns the Action Scheduler tables).
     *
     * @return bool
     */
    private function is_woocommerce_active() {
        return class_exists( 'WooCommerce' );
    }

}
