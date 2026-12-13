<?php

/**
 * Clear Site Cache.
 *
 * @since      1.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Core
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Core;

use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;
/**
 * Site cache class.
 *
 * Purges the page caches of the common caching plugins after a republish,
 * so the new date and order show up immediately.
 */
class SiteCache {
    use Hooker;
    /**
     * Register hooks (free build, or premium without an active licence).
     */
    public function register() {
        // `revivepress/republished` is the real 2.0 event (Runner::fire_events),
        // replacing the old, never-fired `clear_site_cache` action.
        //
        // Premium ships SingleCache (a targeted per-post purge), so only the
        // free build needs the heavier full-site purge. Gate on the same licence
        // check the Loader uses to register SingleCache: the premium build with
        // a lapsed licence has the class file but never registers it, so a
        // class_exists() check left it with no cache purge at all.
        $single_cache = false;
        if ( !$single_cache ) {
            $this->action(
                'revivepress/republished',
                'purge_site_cache',
                20,
                0
            );
        }
    }

    /**
     * Purge the object cache and every supported page cache, at most once per request.
     *
     * The purge runs at shutdown: one Action Scheduler request republishes
     * many posts, and purging right after the first one (then skipping the
     * rest) left every later republish of the batch cached with its old date.
     */
    public function purge_site_cache() {
        if ( !\has_action( 'shutdown', array($this, 'flush_caches') ) ) {
            \add_action( 'shutdown', array($this, 'flush_caches') );
        }
    }

    /**
     * Flush the object cache and every supported page cache (once per request).
     */
    public function flush_caches() {
        // One flush clears every cached page, so a batch that republishes many
        // posts must not flush once per post in the same request.
        static $done = false;
        if ( $done ) {
            return;
        }
        $done = true;
        // WordPress default cache
        if ( function_exists( 'wp_cache_flush' ) ) {
            wp_cache_flush();
        }
        // Purge all W3 Total Cache
        if ( function_exists( 'w3tc_pgcache_flush' ) ) {
            w3tc_pgcache_flush();
        }
        // Purge WP Super Cache
        if ( function_exists( 'wp_cache_clear_cache' ) ) {
            wp_cache_clear_cache();
        }
        // Purge WP Rocket
        if ( function_exists( 'rocket_clean_domain' ) ) {
            rocket_clean_domain();
        }
        // Purge Wp Fastest Cache
        if ( function_exists( 'wpfc_clear_all_cache' ) ) {
            wpfc_clear_all_cache( true );
        }
        // Purge Cachify
        if ( function_exists( 'cachify_flush_cache' ) ) {
            cachify_flush_cache();
        }
        // Purge Comet Cache
        if ( class_exists( 'comet_cache' ) && method_exists( 'comet_cache', 'clear' ) ) {
            \comet_cache::clear();
        }
        // Purge Zen Cache
        if ( class_exists( 'zencache' ) && method_exists( 'zencache', 'clear' ) ) {
            \zencache::clear();
        }
        // Purge LiteSpeed Cache
        if ( class_exists( '\\LiteSpeed\\Purge' ) && method_exists( '\\LiteSpeed\\Purge', 'purge_all' ) ) {
            \LiteSpeed\Purge::purge_all();
        }
        // Purge Cache Enabler
        if ( has_action( 'ce_clear_cache' ) ) {
            \do_action( 'ce_clear_cache' );
        }
        // Purge Hyper Cache
        if ( class_exists( 'HyperCache' ) ) {
            $hyper_cache = new \HyperCache();
            if ( method_exists( $hyper_cache, 'clean' ) ) {
                $hyper_cache->clean();
            }
        }
        // Purge Autoptimize Cache
        if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
            \autoptimizeCache::clearall();
        }
        // Purge SG Optimizer
        if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
            sg_cachepress_purge_cache();
        }
        // Purge Breeze Cache
        if ( class_exists( 'Breeze_PurgeCache' ) && method_exists( 'Breeze_PurgeCache', 'breeze_cache_flush' ) ) {
            \Breeze_PurgeCache::breeze_cache_flush();
        }
        // Purge Swift Cache
        if ( class_exists( 'Swift_Performance_Cache' ) && method_exists( 'Swift_Performance_Cache', 'clear_all_cache' ) ) {
            \Swift_Performance_Cache::clear_all_cache();
        }
    }

}
