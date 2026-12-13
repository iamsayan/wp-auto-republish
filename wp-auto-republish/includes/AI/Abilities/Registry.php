<?php

/**
 * Registers RevivePress abilities with the core Abilities API and hands
 * them to the MCP server and the Assistant.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\AI\Abilities;

use RevivePress\AI\Support;
defined( 'ABSPATH' ) || exit;
/**
 * Single source of truth for which abilities exist.
 */
final class Registry {
    /**
     * Ability category slug.
     */
    const CATEGORY = 'revivepress';

    /**
     * Built ability objects, keyed by full name. Null until first use.
     *
     * @var Ability[]|null
     */
    private static $instances = null;

    /**
     * Hook into the Abilities API. No-op on cores without it.
     *
     * @return void
     */
    public static function boot() {
        if ( !Support::has_abilities() ) {
            return;
        }
        \add_action( 'wp_abilities_api_categories_init', array(__CLASS__, 'register_category') );
        \add_action( 'wp_abilities_api_init', array(__CLASS__, 'register_abilities') );
    }

    /**
     * Ability classes, in the order clients list them.
     *
     * @return string[]
     */
    public static function classes() {
        $classes = array(
            // Read.
            SiteOverview::class,
            ListRules::class,
            GetRule::class,
            PreviewRuleSchedule::class,
            ListUpcomingRepublishes::class,
            ListRecentRepublishes::class,
            FindStalePosts::class,
            GetPostRepublishInfo::class,
            Diagnostics::class,
            // Write.
            CreateRule::class,
            UpdateRule::class,
            SetRuleEnabled::class,
            DeleteRule::class,
            RunRuleNow::class,
            CancelPostRepublish::class,
            // AI writing (needs a connected provider).
            SuggestTitles::class,
            SuggestUpdateNote::class,
        );
        /**
         * Filters the RevivePress ability classes. Each must extend
         * RevivePress\AI\Abilities\Ability.
         *
         * @since 2.1.0
         *
         * @param string[] $classes Fully qualified class names.
         */
        return (array) \apply_filters( 'revivepress/ai/ability_classes', $classes );
    }

    /**
     * Built abilities keyed by full name (`revivepress/<slug>`). Classes that
     * are missing or do not extend Ability are skipped.
     *
     * @return Ability[]
     */
    public static function instances() {
        if ( null !== self::$instances ) {
            return self::$instances;
        }
        self::$instances = array();
        foreach ( self::classes() as $class ) {
            if ( !\class_exists( $class ) || !\is_subclass_of( $class, Ability::class ) ) {
                continue;
            }
            $ability = new $class();
            if ( $ability->is_premium() && !Support::is_premium() ) {
                continue;
            }
            if ( $ability->requires_text_generation() && !Support::can_generate_text() ) {
                continue;
            }
            self::$instances[$ability->name()] = $ability;
        }
        return self::$instances;
    }

    /**
     * One ability object by full or short name.
     *
     * @param string $name `revivepress/list-rules` or `list-rules`.
     *
     * @return Ability|null
     */
    public static function find( $name ) {
        $name = ( false === \strpos( $name, '/' ) ? Support::ABILITY_NAMESPACE . '/' . $name : $name );
        $all = self::instances();
        return ( isset( $all[$name] ) ? $all[$name] : null );
    }

    /**
     * Registered core WP_Ability objects for our namespace, in our order.
     * Empty before `wp_abilities_api_init` has run or on old cores.
     *
     * @return \WP_Ability[]
     */
    public static function core_abilities() {
        if ( !Support::has_abilities() ) {
            return array();
        }
        $out = array();
        foreach ( \array_keys( self::instances() ) as $name ) {
            $ability = \wp_get_ability( $name );
            if ( $ability ) {
                $out[$name] = $ability;
            }
        }
        return $out;
    }

    /**
     * Register the category.
     *
     * @return void
     */
    public static function register_category() {
        \wp_register_ability_category( self::CATEGORY, array(
            'label'       => \__( 'RevivePress', 'wp-auto-republish' ),
            'description' => \__( 'Republish rules, schedules and refresh tools for old posts.', 'wp-auto-republish' ),
        ) );
    }

    /**
     * Register every ability.
     *
     * @return void
     */
    public static function register_abilities() {
        foreach ( self::instances() as $ability ) {
            $ability->register( self::CATEGORY );
        }
    }

}
