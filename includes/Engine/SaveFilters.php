<?php
/**
 * Post writes with kses (and optionally revisions) suspended.
 *
 * Every RevivePress write that re-saves an existing post (strategies, undo,
 * the last-status restore, the Tools "de-schedule" task, title tests) runs
 * from Action Scheduler or another context where kses is active: re-saving
 * would strip iframes and scripts an author without unfiltered_html could
 * not have added. This is the one place that suspends and restores the
 * save filters.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * SaveFilters class.
 */
final class SaveFilters {

	/**
	 * Run a post write with kses (and optionally revisions) suspended.
	 *
	 * Only what was active beforehand is restored: re-adding filters/hooks
	 * that were not registered would change the behaviour of later saves in
	 * this request (kses for unfiltered_html users, revisions when disabled).
	 * Restoration runs in a `finally` so a throwing callback cannot leave
	 * the request with kses disabled.
	 *
	 * @since 2.1.1
	 *
	 * @param callable $callback Performs the write; its return value is passed through.
	 * @param array    $args {
	 *     Optional.
	 *
	 *     @type bool          $revision      Also detach wp_save_post_revision from post_updated. Default false.
	 *     @type int|null      $post_id       When set, temporarily force $_POST['ID'] to this value
	 *                                        (Yoast SEO and others ignore updates whose
	 *                                        $_POST['ID'] differs from the saved post). Default null.
	 *     @type \WP_Post|null $keep_modified Keep this post's last-modified date through the write. Default null.
	 * }
	 *
	 * @return mixed Whatever $callback returns.
	 */
	public static function suspend( callable $callback, array $args = array() ) {
		$skip_revision   = ! empty( $args['revision'] );
		$request_post_id = isset( $args['post_id'] ) ? $args['post_id'] : null;
		$keep            = ( isset( $args['keep_modified'] ) && $args['keep_modified'] instanceof \WP_Post ) ? $args['keep_modified'] : null;

		$had_kses     = false !== \has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		$had_revision = $skip_revision && false !== \has_action( 'post_updated', 'wp_save_post_revision' );

		\kses_remove_filters();

		if ( $skip_revision ) {
			\remove_action( 'post_updated', 'wp_save_post_revision', 10 );
		}

		$keep_modified = null;
		if ( $keep ) {
			$keep_modified = function ( $data, $postarr ) use ( $keep ) {
				if ( isset( $postarr['ID'] ) && (int) $postarr['ID'] === (int) $keep->ID ) {
					$data['post_modified']     = $keep->post_modified;
					$data['post_modified_gmt'] = $keep->post_modified_gmt;
				}
				return $data;
			};
			\add_filter( 'wp_insert_post_data', $keep_modified, 99, 2 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$swap_post_id = null !== $request_post_id;
		$had_post_id  = $swap_post_id && isset( $_POST['ID'] );
		$previous_id  = $had_post_id ? $_POST['ID'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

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

			if ( $keep_modified ) {
				\remove_filter( 'wp_insert_post_data', $keep_modified, 99 );
			}
			if ( $had_revision ) {
				\add_action( 'post_updated', 'wp_save_post_revision', 10, 1 );
			}
			if ( $had_kses ) {
				\kses_init_filters();
			}
		}
	}
}
