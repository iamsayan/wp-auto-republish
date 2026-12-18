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
     *                       statuses (string[] for rule-driven runs),
     *                       exact_utc (int, since 2.1.2: use this date as is).
     *
     * @return int|\WP_Error
     */
    public function execute( $post_id, array $ctx ) {
        $post = \get_post( (int) $post_id );
        if ( !$post instanceof WP_Post ) {
            return $this->missing_post_error();
        }
        // Undo notes come from this run's save only.
        \RevivePress\Core\Restore::forget( $post->ID );
        if ( !$this->is_post_executable( $post, $ctx, $this->site_statuses() ) ) {
            return $this->ineligible_error();
        }
        $run_at = ( isset( $ctx['run_at_utc'] ) ? (int) $ctx['run_at_utc'] : 0 );
        $position = ( isset( $ctx['position'] ) ? (string) $ctx['position'] : '' );
        $new_epoch = $this->publish_time( $post, $run_at, $position );
        // An exact date given by the caller (a translation takes its source
        // post's new date, which may be placed in the past by "Below the
        // newest post"): no late-run or position adjustment.
        if ( !empty( $ctx['exact_utc'] ) ) {
            $new_epoch = (int) $ctx['exact_utc'];
        }
        $dates = $this->post_dates( $new_epoch );
        $write = function () use($post, $dates, $ctx) {
            $args = array(
                'ID'            => $post->ID,
                'post_date'     => $dates['post_date'],
                'post_date_gmt' => $dates['post_date_gmt'],
                'edit_date'     => true,
                'page_template' => '',
            );
            $args = $this->do_filter(
                'update_process_args',
                $args,
                $post->ID,
                $post,
                $ctx
            );
            return \wp_update_post( $args, true );
        };
        // A pending post keeps its slug: core empties it when the current
        // user cannot publish the post, and a scheduled run has no user.
        $keep_slug = static function ( $data, $postarr ) use($post) {
            if ( isset( $postarr['ID'] ) && (int) $postarr['ID'] === (int) $post->ID && 'pending' === $data['post_status'] && '' === $data['post_name'] ) {
                $data['post_name'] = $post->post_name;
            }
            return $data;
        };
        \add_filter(
            'wp_insert_post_data',
            $keep_slug,
            10,
            2
        );
        try {
            $result = SaveFilters::suspend( $write );
        } catch ( \Throwable $error ) {
            $result = new \WP_Error('revivepress_exception', $error->getMessage());
        } finally {
            \remove_filter( 'wp_insert_post_data', $keep_slug, 10 );
        }
        if ( is_wp_error( $result ) ) {
            // Another plugin's save hook can fail after core already saved
            // the new date. Retrying would date the post again and record
            // the new date as its original, so a saved date counts as done.
            \clean_post_cache( $post->ID );
            $saved = \get_post( $post->ID );
            if ( !$saved || $saved->post_date_gmt !== $dates['post_date_gmt'] ) {
                return $result;
            }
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
     * The scheduled time when the run is on time or at most 15 minutes late
     * (see run_time()); otherwise "now". Position "two" instead dates the post just
     * below the newest other post, so that post stays first.
     *
     * @param WP_Post $post       Post object.
     * @param int     $run_at_utc Scheduled UTC epoch (0 = now).
     * @param string  $position   Rule position ('one'|'two'); empty = site setting.
     *
     * @return int New publish time as a UTC epoch.
     */
    private function publish_time( WP_Post $post, $run_at_utc, $position = '' ) {
        $new = $this->run_time( $run_at_utc );
        // The schedule context carries the per-rule position when the run is
        // rule-driven; single/manual runs fall back to the stored setting.
        if ( !in_array( $position, array('one', 'two'), true ) ) {
            $position = $this->get_data( 'wpar_republish_post_position', 'one' );
        }
        if ( 'one' === $position ) {
            return (int) $new;
        }
        $interval = max( 1, (int) $this->do_filter( 'second_position_interval', wp_rand( 1, 15 ) ) );
        // The two newest published posts other than this one.
        $args = (array) $this->do_filter( 'republish_position_args', array(
            'post_type'   => $post->post_type,
            'numberposts' => 2,
            'exclude'     => array((int) $post->ID),
            'post_status' => 'publish',
            'order'       => 'DESC',
            'orderby'     => 'date',
            'fields'      => 'ids',
        ), $post );
        $lastposts = array_values( (array) $this->get_posts( $args ) );
        if ( empty( $lastposts ) ) {
            return (int) $new;
        }
        $newest = Clock::local_to_utc( \get_post_time( 'Y-m-d H:i:s', false, $lastposts[0] ) );
        if ( null === $newest || $newest >= $new ) {
            // Nothing to sit below: the post goes to the top.
            return (int) $new;
        }
        // Just after the second-newest post, and always before the newest
        // one, so the newest post stays first (1.x behaviour). With only one
        // other post, a few minutes before it.
        $second = ( isset( $lastposts[1] ) ? Clock::local_to_utc( \get_post_time( 'Y-m-d H:i:s', false, $lastposts[1] ) ) : null );
        $candidate = ( null !== $second ? $second + $interval * MINUTE_IN_SECONDS : $newest - $interval * MINUTE_IN_SECONDS );
        return (int) min( $candidate, $newest - 1 );
    }

}
