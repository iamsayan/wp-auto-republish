<?php
/**
 * Shared plumbing for republish strategies.
 *
 * Every strategy (update, clone, rewrite) loads a post, re-validates it,
 * and writes post dates derived from a UTC epoch (the write itself runs
 * through SaveFilters::suspend()). Those steps live here so the strategies
 * only contain what makes them different.
 *
 * The host class must also use the Hooker and HelperFunctions traits
 * (for do_filter() and get_meta()).
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * StrategyHelpers trait.
 */
trait StrategyHelpers {

	/**
	 * Error returned when the post to act on no longer exists.
	 *
	 * @return \WP_Error
	 */
	private function missing_post_error() {
		return new \WP_Error( 'revivepress_missing_post', \__( 'The post no longer exists.', 'wp-auto-republish' ) );
	}

	/**
	 * Error returned when the post fails execution-time validation.
	 *
	 * The 'revivepress_ineligible' code tells the Runner not to retry.
	 *
	 * @return \WP_Error
	 */
	private function ineligible_error() {
		return new \WP_Error( 'revivepress_ineligible', \__( 'The post is no longer eligible for republishing.', 'wp-auto-republish' ) );
	}

	/**
	 * Execution-time eligibility validation.
	 *
	 * Selection decided eligibility hours earlier; this re-check guards
	 * against a post being excluded or unpublished in between.
	 *
	 * @param WP_Post $post          Post object.
	 * @param array   $ctx           Run context; may carry a rule's `statuses`.
	 * @param array   $site_statuses Site-wide allowed statuses (no rule).
	 *
	 * @return bool
	 */
	private function is_post_executable( WP_Post $post, array $ctx, array $site_statuses ) {
		if ( $this->get_meta( $post->ID, '_wpar_exclude_auto_republish' ) ) {
			return false;
		}

		// A rule-driven run carries the rule's own status list (the same one
		// the Selector used to pick this post); it wins over the site default
		// in every build, since rules ship in the free build too.
		$statuses = ( ! empty( $ctx['statuses'] ) && is_array( $ctx['statuses'] ) ) ? $ctx['statuses'] : $site_statuses;

		$statuses = array_values( array_filter( array_map( 'sanitize_key', $statuses ) ) );
		$statuses = $this->do_filter( 'executable_statuses', $statuses, $post );

		return in_array( $post->post_status, $statuses, true );
	}

	/**
	 * The time a run dates the post with: its scheduled time when the run
	 * is on time or a little late (it keeps its slot, such as a random
	 * delay inside a daily window), otherwise now. A run held up for longer
	 * (site offline, WP-Cron not firing on a quiet site) would otherwise
	 * date the post in the past, below the posts published since.
	 *
	 * @since 2.1.2
	 *
	 * @param int $run_at_utc Scheduled UTC epoch (0 = now).
	 *
	 * @return int UTC epoch.
	 */
	private function run_time( $run_at_utc ) {
		$now        = Clock::now();
		$run_at_utc = (int) $run_at_utc;

		if ( $run_at_utc <= 0 || $run_at_utc > $now || $now - $run_at_utc > 15 * MINUTE_IN_SECONDS ) {
			return $now;
		}

		return $run_at_utc;
	}

	/**
	 * Build the post_date / post_date_gmt pair for a UTC epoch.
	 *
	 * The GMT value is derived from the epoch rather than re-parsed from the
	 * local string: a local wall time is ambiguous in the DST fall-back hour.
	 *
	 * @param int $epoch UTC epoch.
	 *
	 * @return array{post_date: string, post_date_gmt: string}
	 */
	private function post_dates( $epoch ) {
		return array(
			'post_date'     => Clock::utc_to_local( $epoch ),
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $epoch ),
		);
	}
}
