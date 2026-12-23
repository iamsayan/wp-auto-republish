<?php

/**
 * Links to the RevivePress documentation site.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     WPHouse
 */
namespace RevivePress\Helpers;

use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;
/**
 * One place for every docs URL the plugin prints, so a moved page or a new
 * docs domain is a one-line change.
 *
 * Paths are the docs site's page slugs, e.g. `rules/schedule/` for
 * https://wprevivepress.com/docs/rules/schedule/. Keep them in step with the
 * docs in the website repository (see "Keeping the docs in sync" in AGENTS.md).
 */
class Docs {
    use Hooker;
    /**
     * Docs site root, with a trailing slash.
     */
    const BASE = 'https://wprevivepress.com/docs/';

    /**
     * Docs page for each social network, keyed by the network's settings key.
     */
    const NETWORKS = array(
        'facebook'        => 'social-networks/facebook/',
        'twitter'         => 'social-networks/x-twitter/',
        'linkedin'        => 'social-networks/linkedin/',
        'pinterest'       => 'social-networks/pinterest/',
        'tumblr'          => 'social-networks/tumblr/',
        'threads'         => 'social-networks/threads/',
        'instagram'       => 'social-networks/instagram/',
        'mastodon'        => 'social-networks/mastodon/',
        'bluesky'         => 'social-networks/bluesky/',
        'telegram'        => 'social-networks/telegram/',
        'discord'         => 'social-networks/discord/',
        'google_business' => 'social-networks/google-business-profile/',
    );

    /**
     * Full URL of a docs page.
     *
     * @param string $path   Page slug relative to the docs root, optionally with a #fragment.
     * @param string $source Where the link is shown (utm_content), e.g. "rules".
     *
     * @return string
     */
    public static function url( $path = '', $source = 'plugin' ) {
        $fragment = '';
        $hash = strpos( $path, '#' );
        if ( false !== $hash ) {
            $fragment = substr( $path, $hash );
            $path = substr( $path, 0, $hash );
        }
        $url = \add_query_arg( self::utm( $source ), self::BASE . \ltrim( $path, '/' ) );
        /**
         * Filters a documentation link printed by the plugin.
         *
         * @since 2.1.0
         *
         * @param string $url    Full URL, without the fragment.
         * @param string $path   Requested docs path.
         * @param string $source Screen the link is shown on.
         */
        return (string) self::do_filter(
            'docs_url',
            $url,
            $path,
            $source
        ) . $fragment;
    }

    /**
     * Campaign tags for a link to the RevivePress website, so its analytics
     * show visits from the plugin as one source: utm_source "wp-admin",
     * utm_medium "plugin", utm_campaign the edition (free or premium) and
     * utm_content the screen the link is on.
     *
     * @since 2.1.3
     *
     * @param string $source Screen the link is shown on.
     *
     * @return array<string, string>
     */
    public static function utm( $source = 'plugin' ) {
        $edition = 'free';
        return array(
            'utm_source'   => 'wp-admin',
            'utm_medium'   => 'plugin',
            'utm_campaign' => $edition,
            'utm_content'  => \sanitize_key( $source ),
        );
    }

    /**
     * Docs page for a social network's setup guide.
     *
     * @param string $network Network settings key (facebook, twitter, …).
     *
     * @return string
     */
    public static function network_url( $network ) {
        $path = ( isset( self::NETWORKS[$network] ) ? self::NETWORKS[$network] : 'social/connect-accounts/' );
        return self::url( $path, 'settings-social' );
    }

    /**
     * Print the page-head "Documentation" button. Opens in a new tab.
     *
     * @param string $path    Docs page slug.
     * @param string $source  Screen the button is on (utm_content).
     * @param bool   $compact Icon-only button, for page heads that are already full.
     *
     * @return void
     */
    public static function button( $path, $source, $compact = false ) {
        $label = \__( 'Documentation', 'wp-auto-republish' );
        ?>
		<a href="<?php 
        echo \esc_url( self::url( $path, $source ) );
        ?>" target="_blank" rel="noopener" class="button rvp-btn<?php 
        echo ( $compact ? ' rvp-btn--icon' : '' );
        ?>"<?php 
        echo ( $compact ? ' title="' . \esc_attr( $label ) . '"' : '' );
        ?>>
			<span class="dashicons dashicons-editor-help" aria-hidden="true"></span><?php 
        if ( $compact ) {
            ?><span class="screen-reader-text"><?php 
            echo \esc_html( $label );
            ?></span><?php 
        } else {
            echo \esc_html( $label );
        }
        ?>
			<span class="screen-reader-text"><?php 
        \esc_html_e( '(opens in a new tab)', 'wp-auto-republish' );
        ?></span>
		</a>
		<?php 
    }

}
