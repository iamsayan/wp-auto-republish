<?php

/**
 * Register all classes
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Core
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress;

/**
 * Service loader: instantiates every service class and runs its register().
 */
final class Loader {
    /**
     * Services whose register() only adds wp-admin hooks (admin menus, admin
     * notices, admin scripts, plugin row links, `wp_ajax_*` handlers, the
     * upgrade routines on admin_init). None of those hooks fire outside
     * wp-admin, so these are skipped there to save the autoload and
     * instantiation on every front-end, REST and cron request.
     *
     * admin-ajax.php and admin-post.php are is_admin() requests, so AJAX
     * handlers still load.
     */
    const ADMIN_ONLY_SERVICES = array(
        Pages\Dashboard::class,
        Base\Enqueue::class,
        Base\Admin::class,
        Base\RatingNotice::class,
        Tools\Updates::class,
        Pages\ResultsTeaser::class,
        // Admin menu, admin_init actions and wp_ajax_* handlers only. Its
        // static helpers (schedule_summary() etc.) still autoload on demand.
        Core\Rules\RulesPage::class,
        // Content Health screen; Restore's register() adds only row actions
        // and an admin-post handler (record() is static, used by the engine).
        Pages\ContentHealth::class,
        Core\Restore::class,
        Pages\HealthBadge::class,
    );

    /**
     * Options that are stored with autoload off but read on every request
     * (settings, engine state, schema/caps markers, Freemius' logger/cache
     * flags). Several of them may not exist at all. Loaded together by
     * prime_options() so each costs no separate query; missing ones are
     * remembered in `notoptions` the same way get_option() would.
     */
    const PRIME_OPTIONS = array(
        'fs_storage_logger',
        'fs_clone_management',
        'fs_cache_5789',
        // Freemius cache for plugin id 5789 (freemius.php).
        'wpar_plugin_settings',
        'revivepress_state',
        'rvp_schedules_state',
        'rvp_social_accounts',
        'wpar_caps_version',
        'rvp_seo',
        'rvp_insights',
        // Autoloaded once maybe_upgrade() has rewritten them; listed for the
        // first request after an update, when they still are not.
        'rvp_schedules_schema',
        'rvp_rules_schema',
    );

    /**
     * Further options read on every wp-admin request (upgrade routines,
     * notices, one-time migrations' done flags).
     */
    const PRIME_ADMIN_OPTIONS = array(
        'revivepress_version',
        'revivepress_db_version',
        'rvp_log_migrated',
        'rvp_log_shares_normalized',
        'rvp_log_queue_normalized',
        'rvp_log_hooks_retired',
        'rvp_logs_schema',
        'rvp_settings_layout',
        'rvp_social_health',
        'revivepress_hide_permalink_notice',
        'rvp_rating_notice'
    );

    /**
     * Load the PRIME_OPTIONS (plus PRIME_ADMIN_OPTIONS in wp-admin) into the
     * options cache with one query instead of one query per option.
     *
     * Pure cache warm-up: get_option() returns exactly what it would have.
     * wp_prime_option_caches() exists since WordPress 6.4; older cores just
     * keep querying each option on first read.
     *
     * @return void
     */
    public static function prime_options() {
        if ( !function_exists( 'wp_prime_option_caches' ) ) {
            return;
        }
        wp_prime_option_caches( ( is_admin() ? array_merge( self::PRIME_OPTIONS, self::PRIME_ADMIN_OPTIONS ) : self::PRIME_OPTIONS ) );
    }

    /**
     * Services skipped outside wp-admin.
     *
     * @return array
     */
    public static function admin_only_services() {
        $services = self::ADMIN_ONLY_SERVICES;
        return $services;
    }

    /**
     * Full list of service classes, in registration order.
     *
     * @return array Full list of classes
     */
    public static function get_services() {
        $services = array(
            Pages\Dashboard::class,
            Base\Enqueue::class,
            Base\Admin::class,
            Base\Localization::class,
            Base\RatingNotice::class,
            Core\RewritePermalinks::class,
            Core\SiteCache::class,
            Core\RepublishInfo::class,
            // "From the archive" block + shortcode (front end and editor).
            Core\ArchiveBlock::class,
            // Rule system: shipped in the free build too (Free = 1 rule,
            // Premium = multiple rules).
            Core\Rules\RuleEngine::class,
            Core\Rules\RulesPage::class,
            // Content Health (stale content, exclusions) and Undo republish.
            Pages\ContentHealth::class,
            Core\Restore::class,
            Pages\HealthBadge::class,
            // WPML/Polylang: republish translations together.
            Core\TranslationSync::class,
            Core\ScheduleRest::class,
            Engine\Coordinator::class,
            // Free-build Results teaser (sample data + upgrade button). The
            // premium block below swaps it for the real Insights screen.
            Pages\ResultsTeaser::class,
            // AI layer: abilities, MCP, Write with AI, Assistant. Each part
            // checks its own WordPress requirements and is a no-op on cores
            // without the Abilities API / AI client.
            AI\Module::class,
            Tools\Database::class,
            Tools\Updates::class,
        );
        return $services;
    }

    /**
     * Instantiate every service and run its register() method.
     *
     * Admin-only services are skipped outside wp-admin; the relative order of
     * the remaining ones (which decides same-priority hook order) is kept.
     */
    public static function register_services() {
        // Static-only services are booted directly; they hold no state and
        // must not be instantiated. The log store ships only in the premium
        // build, so this is a file-presence check, not a licence check — the
        // free build simply has no subscriber for `revivepress/log`.
        if ( class_exists( Core\Premium\LogStore::class ) ) {
            Core\Premium\LogStore::register();
        }
        $is_admin = is_admin();
        $admin_only = ( $is_admin ? array() : self::admin_only_services() );
        $lazy = ( self::is_page_view() ? self::lazy_services() : array() );
        $deferred = array();
        foreach ( self::get_services() as $class ) {
            if ( !$is_admin && in_array( $class, $admin_only, true ) ) {
                continue;
            }
            if ( in_array( $class, $lazy, true ) ) {
                $deferred[] = $class;
                continue;
            }
            self::boot_service( $class );
        }
        if ( $deferred ) {
            $boot = static function () use(&$deferred) {
                $classes = $deferred;
                $deferred = array();
                foreach ( $classes as $class ) {
                    self::boot_service( $class );
                }
            };
            // PHP_INT_MIN: the services' own rest_api_init callbacks (default
            // priority) are added while the hook runs and still fire in it.
            add_action( 'rest_api_init', $boot, PHP_INT_MIN );
            add_action( 'action_scheduler_before_process_queue', $boot, PHP_INT_MIN );
        }
        // `wp revivepress …` commands: WP-CLI only, never on a web request.
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            Cli\Commands::register();
        }
    }

    /**
     * Instantiate one service and run its register().
     *
     * @param string $class Service class.
     *
     * @return void
     */
    private static function boot_service( $class ) {
        $service = new $class();
        if ( method_exists( $service, 'register' ) ) {
            $service->register();
        }
    }

    /**
     * Whether this is a request that can only be a front-end page view or a
     * REST call: not wp-admin (admin-ajax / admin-post included), not
     * WP-Cron, not WP-CLI.
     *
     * @return bool
     */
    private static function is_page_view() {
        return !is_admin() && !wp_doing_cron() && !(defined( 'WP_CLI' ) && WP_CLI);
    }

    /**
     * Services whose hooks only ever fire inside a REST request (routes), in wp-admin
     * or from an Action Scheduler job (share retries, deferred publishes,
     * tool batches). On front-end page views and REST requests they are
     * instantiated on `rest_api_init` or when an Action Scheduler queue run
     * starts, so an ordinary page view never loads them; wp-admin, WP-Cron
     * and WP-CLI load them up front as before.
     *
     * @return array
     */
    public static function lazy_services() {
        $services = array(
            Core\ScheduleRest::class,
            Tools\Database::class,
            // Hooks only republish/undo events and rule selections.
            Core\TranslationSync::class,
        );
        return $services;
    }

}
