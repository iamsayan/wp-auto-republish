<?php

/**
 * Entry point of the AI layer.
 *
 * One service in the Loader boots every AI component. Each component is
 * independent and checks its own requirements, so on an older WordPress the
 * whole layer quietly does nothing:
 *
 *  - Abilities\Registry  RevivePress abilities in the core Abilities API (6.9+)
 *  - Mcp\Server          MCP endpoint for AI apps (Claude, ChatGPT, Cursor…)
 *  - Mcp\OAuth\Server    OAuth 2.1 sign-in for URL-only MCP clients
 *  - Generation\Rest     "Write with AI" routes (core AI client, 7.0+)
 *  - Generation\RuleDrafter "Describe with AI" rule drafts for the builder
 *  - Core\Premium\Assistant\Rest  in-dashboard Assistant (Premium only; AI + abilities as tools)
 *  - Admin\SettingsRest  the AI screen's settings route
 *  - Admin\Page          the AI screen under RevivePress
 *  - Admin\Editor        editor sidebar / metabox helpers
 *  - Admin\EditorBox     the RevivePress AI box (classic editor)
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\AI;

defined( 'ABSPATH' ) || exit;
/**
 * Boots the AI components.
 */
final class Module {
    /**
     * Components with a `register()` method, in boot order. Admin-only ones
     * are skipped outside wp-admin. 'rest' ones only add `rest_api_init`
     * routes, so they are created when that hook fires instead of on every
     * request.
     *
     * @return array<string, bool|string> Class => admin only (or 'rest').
     */
    private static function components() {
        $components = array(
            Mcp\OAuth\Server::class       => false,
            Mcp\Server::class             => false,
            Generation\Rest::class        => 'rest',
            Generation\RuleDrafter::class => 'rest',
            Admin\SettingsRest::class     => 'rest',
            Admin\Page::class             => true,
            Admin\Editor::class           => true,
            Admin\EditorBox::class        => true,
        );
        return $components;
    }

    /**
     * Loader hook.
     *
     * @return void
     */
    public function register() {
        Abilities\Registry::boot();
        $is_admin = \is_admin();
        $rest = array();
        foreach ( self::components() as $class => $admin_only ) {
            if ( 'rest' === $admin_only ) {
                $rest[] = $class;
                continue;
            }
            if ( $admin_only && !$is_admin || !\class_exists( $class ) ) {
                continue;
            }
            self::boot( $class );
        }
        // PHP_INT_MIN: the components' own rest_api_init callbacks (default
        // priority) are added while the hook runs and still fire in it.
        \add_action( 'rest_api_init', static function () use(&$rest) {
            // Once: a second rest_api_init (a rebuilt server) reuses the
            // callbacks the first one added.
            $classes = $rest;
            $rest = array();
            foreach ( $classes as $class ) {
                if ( \class_exists( $class ) ) {
                    self::boot( $class );
                }
            }
        }, PHP_INT_MIN );
    }

    /**
     * Instantiate a component and run its register().
     *
     * @param string $class Component class.
     *
     * @return void
     */
    private static function boot( $class ) {
        $component = new $class();
        if ( \method_exists( $component, 'register' ) ) {
            $component->register();
        }
    }

}
