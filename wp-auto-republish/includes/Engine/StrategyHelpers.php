<?php
/**
 * Shared plumbing for republish strategies.
 *
 * Every strategy (update, clone, rewrite) loads a post, re-validates it,
 * writes post dates derived from a UTC epoch and performs its write with
 * kses (and sometimes the revision hook) suspended. Those steps live here
 * so the strategies only contain what makes them different.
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

	/**
	 * Run a post write with kses (and optionally revisions) suspended.
	 *
	 * Only what was active beforehand is restored: re-adding filters/hooks
	 * that were not registered would change the behaviour of later saves in
	 * this request (kses for unfiltered_html users, revisions when disabled).
	 * Restoration runs in a `finally` so a throwing callback cannot leave
	 * the request with kses disabled.
	 *
	 * @param callable $callback         Performs the write; its return value is passed through.
	 * @param bool     $skip_revision    Also detach wp_save_post_revision from post_updated.
	 * @param int|null $request_post_id  When set, temporarily force $_POST['ID'] to this value
	 *                                   (Yoast SEO and others ignore updates whose
	 *                                   $_POST['ID'] differs from the saved post).
	 *
	 * @return mixed Whatever $callback returns.
	 */
	private function with_save_filters_suspended( callable $callback, $skip_revision = false, $request_post_id = null ) {
		$had_kses     = false !== \has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$had_revision = $skip_revision && false !== \has_action( 'post_updated', 'wp_save_post_revision' );

		\kses_remove_filters();

		if ( $skip_revision ) {
			\remove_action( 'post_updated', 'wp_save_post_revision', 10 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$swap_post_id = null !== $request_post_id;
		$had_post_id  = $swap_post_id && isset( $_POST['ID'] );
		$previous_id  = $had_post_id ? $_POST['ID'] : null;

		if ( $swap_post_id ) {
			$_POST['ID'] = $request_post_id;
		}

		try {
			return $callback();
		} finally {
			if ( $had_post_id ) {
				$_POST['ID'] = $previous_id;
			} elseif ( $swap_post_id ) {
				unset( $_POST['ID'] );
			}
			// phpcs:enable

			if ( $had_revision ) {
				\add_action( 'post_updated', 'wp_save_post_revision', 10, 1 );
			}
			if ( $had_kses ) {
				\kses_init_filters();
			}
		}
	}
}
