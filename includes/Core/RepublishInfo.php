<?php

/**
 * Show Original Republish Data.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Core
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Core;

use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\SettingsData;
defined( 'ABSPATH' ) || exit;
/**
 * Republish info class.
 *
 * Prints the post's original publish date before or after its content.
 */
class RepublishInfo {
    use Hooker;
    use SettingsData;
    /**
     * Register hooks.
     */
    public function register() {
        $this->filter( 'the_content', 'show_republish_info', $this->do_filter( 'published_date_priority', 10 ) );
    }

    /**
     * Add the original publish date line to a republished post's content.
     *
     * Runs for every post rendered on the front end, so the cheap per-post
     * checks come first and the date line is only built when it is printed.
     *
     * @param string $content Original content.
     *
     * @return string Filtered content.
     */
    public function show_republish_info( $content ) {
        // Other filters can hand `the_content` a null; a `string` hint fatals on it.
        $content = (string) $content;
        // Auto-generated excerpts run the_content too; keep the dateline out of them.
        if ( doing_filter( 'get_the_excerpt' ) ) {
            return $content;
        }
        $post_id = get_the_ID();
        $wpar_original_pub_date = $this->get_meta( $post_id, '_wpar_original_pub_date' );
        // strtotime() fails on a malformed value, and date_i18n( false ) prints today's date.
        $original_ts = ( !empty( $wpar_original_pub_date ) && is_string( $wpar_original_pub_date ) ? strtotime( $wpar_original_pub_date ) : false );
        if ( false === $original_ts ) {
            return $content;
        }
        // The post-type selector is a premium field; the free build keeps its
        // default (posts only) instead of stamping pages and every other type.
        if ( !in_array( get_post_type(), (array) $this->get_data( 'wpar_post_types_display', array('post') ), true ) ) {
            return $content;
        }
        $wpar_show_pubdate = $this->get_data( 'wpar_republish_position' );
        if ( 'before_content' !== $wpar_show_pubdate && 'after_content' !== $wpar_show_pubdate ) {
            return $content;
        }
        // WordPress date and time formats, unless premium overrides them.
        $format = get_option( 'date_format' ) . ' @ ' . get_option( 'time_format' );
        $wpar_text = wp_kses_post( $this->get_data( 'wpar_republish_position_text' ) );
        $local_date = date_i18n( $this->do_filter( 'published_date_format', $format ), $original_ts );
        $dateline = '<p id="rvp-pubdate">';
        $dateline .= '<span class="rvp-label">' . $wpar_text . '</span><span>' . esc_html( $local_date ) . '</span>';
        $dateline .= '</p>';
        return ( 'before_content' === $wpar_show_pubdate ? $dateline . $content : $content . $dateline );
    }

}
