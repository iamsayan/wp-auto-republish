<?php

/**
 * Existing-post republish strategy.
 *
 * Re-dates an existing post. Validates eligibility at execution time,
 * propagates WP_Error from wp_update_post(), and writes history metas only
 * after a successful update.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Engine;

use WP_Post;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\HelperFunctions;
use RevivePress\Helpers\Logger;
defined( 'ABSPATH' ) || exit;
/**
 * StrategyUpdate class.
 */
final class StrategyUpdate implements Strategy {
    use Hooker;
    use HelperFunctions;
    use Logger;
    use StrategyHelpers;
    /**
     * Re-date an existing post.
     *
     * @param int   $post_id Post ID.
     * @param array $ctx     Context: run_at_utc (int), position (string),
     *                       statuses (string[] for rule-driven runs).
     *
     * @return int|\WP_Error
     */
    public function execute( $post_id, array $ctx ) {
        $post = \get_post( (int) $post_id );
        if ( !$post instanceof WP_Post ) {
            return $this->missing_post_error();
        }
        if ( !$this->is_post_executable( $post, $ctx, $this->site_statuses() ) ) {
            return $this->ineligible_error();
        }
        $run_at = ( isset( $ctx['run_at_utc'] ) ? (int) $ctx['run_at_utc'] : 0 );
        $position = ( isset( $ctx['position'] ) ? (string) $ctx['position'] : '' );
        $new_epoch = $this->publish_time( $post, $run_at, $position );
        $dates = $this->post_dates( $new_epoch );
        $result = SaveFilters::suspend( function () use($post, $dates, $ctx) {
            $args = array(
                'ID'            => $post->ID,
                'post_date'     => $dates['post_date'],
                'post_date_gmt' => $dates['post_date_gmt'],
                'edit_date'     => true,
            );
            $args = $this->do_filter(
                'update_process_args',
                $args,
                $post->ID,
                $post,
                $ctx
            );
            return \wp_update_post( $args, true );
        } );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        // Remember the dates this republish replaced, so it can be undone.
        // Before the original date is stored: the record notes whether this
        // was the post's first republish.
        if ( 'future' !== $post->post_status ) {
            \RevivePress\Core\Restore::record( $post, $dates, ( isset( $ctx['rule_id'] ) ? (int) $ctx['rule_id'] : 0 ) );
        }
        // "Skip posts not updated since their last republish" compares the
        // post's modified date with the one this republish left.
        \RevivePress\Engine\Selector::mark_republished( $post->ID );
        // Keep the original publish date so Tools can restore it later.
        if ( !$this->get_meta( $post->ID, '_wpar_original_pub_date' ) && 'future' !== $post->post_status ) {
            $this->update_meta( $post->ID, '_wpar_original_pub_date', $post->post_date );
        }
        $this->log( $post->ID, array(
            'action'    => 'republish',
            'timestamp' => $dates['post_date'],
            'info'      => \__( 'Post Updated.', 'wp-auto-republish' ),
            'rule_id'   => ( isset( $ctx['rule_id'] ) ? (int) $ctx['rule_id'] : 0 ),
        ) );
        return $post->ID;
    }

    /**
     * Site-wide statuses a post may have to be republished without a rule.
     *
     * @return string[]
     */
    private function site_statuses() {
        // Free default first, then the premium override: the premium block is
        // stripped from the free build, so nothing may live in an `else`.
        $statuses = array('publish');
        return $statuses;
    }

    /**
     * Resolve the new publish date.
     *
     * The scheduled time is used when it has already passed (a late run keeps
     * its slot); otherwise "now". Position "two" instead slots the post just
     * after the current second-newest post.
     *
     * @param WP_Post $post       Post object.
     * @param int     $run_at_utc Scheduled UTC epoch (0 = now).
     * @param string  $position   Rule position ('one'|'two'); empty = site setting.
     *
     * @return int New publish time as a UTC epoch.
     */
    private function publish_time( WP_Post $post, $run_at_utc, $position = '' ) {
        $now = Clock::now();
        $new = ( $run_at_utc > 0 && $now >= $run_at_utc ? $run_at_utc : $now );
        // The schedule context carries the per-rule position when the run is
        // rule-driven; single/manual runs fall back to the stored setting.
        if ( !in_array( $position, array('one', 'two'), true ) ) {
            $position = $this->get_data( 'wpar_republish_post_position', 'one' );
        }
        if ( 'one' === $position ) {
            return (int) $new;
        }
        $interval = max( 1, (int) $this->do_filter( 'second_position_interval', wp_rand( 1, 15 ) ) );
        $args = (array) $this->do_filter( 'republish_position_args', array(
            'post_type'   => $post->post_type,
            'numberposts' => 1,
            'offset'      => 1,
            'post_status' => 'publish',
            'order'       => 'DESC',
            'orderby'     => 'date',
            'fields'      => 'ids',
        ), $post );
        $lastposts = $this->get_posts( $args );
        if ( empty( $lastposts ) ) {
            return (int) $new;
        }
        $candidate = Clock::local_to_utc( \get_post_time( 'Y-m-d H:i:s', false, $lastposts[0] ) );
        if ( null === $candidate ) {
            $candidate = $now;
        }
        $candidate += $interval * MINUTE_IN_SECONDS;
        // Never place the "republished" post in the past: on slow blogs the
        // second-newest post may be months old.
        return (int) max( $candidate, $now );
    }

}
