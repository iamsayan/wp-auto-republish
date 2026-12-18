<?php
/**
 * Undo the last republish of one post.
 *
 * Every republish of an existing post records the dates it replaced in
 * `_rvp_restore`. Undoing puts the publish date back, as long as the post
 * still carries the date that republish gave it; anything changed since is
 * left alone. Listeners of `revivepress/restored` undo what they added at the
 * same time (Premium: the AI refresh of that republish).
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Core
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Core;

use WP_Error;
use WP_Post;
use RevivePress\Engine\SaveFilters;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\HelperFunctions;
use RevivePress\Helpers\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Restore class.
 */
class Restore {

	use Hooker;
	use HelperFunctions;
	use Logger;

	/**
	 * Post meta holding the record of the last republish.
	 *
	 * @var string
	 */
	const META = '_rvp_restore';

	/**
	 * admin-post action of the undo form.
	 *
	 * @var string
	 */
	const ACTION = 'rvp_restore_post';

	/**
	 * Extra facts about the republish running now, per post ID, merged into
	 * its undo record by record() (see note()).
	 *
	 * @since 2.1.2
	 * @var array
	 */
	private static $notes = array();

	/**
	 * Register hooks (admin only: row actions and the admin-post handler).
	 */
	public function register() {
		$this->filter( 'post_row_actions', 'row_actions', 30, 2 );
		$this->filter( 'page_row_actions', 'row_actions', 30, 2 );
		$this->action( 'admin_post_' . self::ACTION, 'handle' );
	}

	/**
	 * Remember the dates a republish is about to replace.
	 *
	 * Called by the update strategy once the new date is saved. Only the last
	 * republish is kept: undo goes one step back, never further.
	 *
	 * @param WP_Post $before  The post as it was before the republish.
	 * @param array   $dates   New dates: post_date and post_date_gmt.
	 * @param int     $rule_id Rule that republished it (0 = none).
	 *
	 * @return void
	 */
	public static function record( WP_Post $before, array $dates, $rule_id = 0 ) {
		$note = isset( self::$notes[ $before->ID ] ) ? self::$notes[ $before->ID ] : array();
		unset( self::$notes[ $before->ID ] );

		if ( empty( $dates['post_date'] ) || '0000-00-00 00:00:00' === $before->post_date ) {
			return;
		}

		$extra = array();

		// The republish swapped in another title (Premium: alternate titles):
		// remember the title and slug on both sides, so undo can put them
		// back while nobody has changed them since (2.1.2).
		if ( ! empty( $note['title'] ) ) {
			// wp_update_post() cleaned the cache: this is the saved post.
			$after = \get_post( $before->ID );

			if ( $after instanceof WP_Post ) {
				$extra = array(
					'title'    => (string) $before->post_title,
					'title_to' => (string) $after->post_title,
					'name'     => (string) $before->post_name,
					'name_to'  => (string) $after->post_name,
				);
			}

			if ( isset( $note['consumed'] ) && \is_string( $note['consumed'] ) && '' !== $note['consumed'] ) {
				$extra['consumed'] = $note['consumed'];
			}
		}

		\update_post_meta( $before->ID, self::META, $extra + array(
			'from'     => (string) $before->post_date,
			'from_gmt' => (string) $before->post_date_gmt,
			'to'       => (string) $dates['post_date'],
			// The last-modified date before the republish, put back by undo
			// while nobody has edited the post since (2.1.1).
			'modified'     => (string) $before->post_modified,
			'modified_gmt' => (string) $before->post_modified_gmt,
			'time'     => \time(),
			'rule_id'  => (int) $rule_id,
			// This republish stored the original date, so undoing it means
			// the post was never republished.
			'first'    => '' === (string) \get_post_meta( $before->ID, '_wpar_original_pub_date', true ),
		) );
	}

	/**
	 * Drop a note left by an earlier save that recorded nothing (a
	 * scheduled post, a failed save), so it is not used by the next run.
	 *
	 * @since 2.1.2
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	public static function forget( $post_id ) {
		unset( self::$notes[ (int) $post_id ] );
	}

	/**
	 * Note what the republish running now changes besides the date, for its
	 * undo record. Called while the republish prepares its update; record()
	 * picks it up once the update is saved.
	 *
	 * @since 2.1.2
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data    title (bool: the title was replaced) and
	 *                       consumed (string|null: alternate title removed
	 *                       from the post's list).
	 *
	 * @return void
	 */
	public static function note( $post_id, array $data ) {
		$post_id = (int) $post_id;
		if ( $post_id ) {
			self::$notes[ $post_id ] = \array_merge( isset( self::$notes[ $post_id ] ) ? self::$notes[ $post_id ] : array(), $data );
		}
	}

	/**
	 * Title and slug an undo would put back: each only while the post still
	 * has the value the republish gave it. Records written before 2.1.2
	 * hold neither.
	 *
	 * @since 2.1.2
	 *
	 * @param WP_Post $post   Post.
	 * @param array   $record Undo record.
	 *
	 * @return array post_title and/or post_name, raw (unslashed).
	 */
	private static function fields_to_restore( WP_Post $post, array $record ) {
		$fields = array();

		if ( isset( $record['title'], $record['title_to'] ) && (string) $record['title'] !== (string) $record['title_to'] && (string) $post->post_title === (string) $record['title_to'] ) {
			$fields['post_title'] = (string) $record['title'];
		}

		if ( isset( $record['name'], $record['name_to'] ) && '' !== (string) $record['name'] && (string) $record['name'] !== (string) $record['name_to'] && (string) $post->post_name === (string) $record['name_to'] ) {
			$fields['post_name'] = (string) $record['name'];
		}

		return $fields;
	}

	/**
	 * The undo record of a post, or null when there is none.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return array|null
	 */
	public static function get( $post_id ) {
		$record = \get_post_meta( (int) $post_id, self::META, true );

		if ( ! \is_array( $record ) || empty( $record['from'] ) || empty( $record['to'] ) ) {
			return null;
		}

		return $record;
	}

	/**
	 * Whether the last republish of a post can be undone now.
	 *
	 * @param int|WP_Post $post Post.
	 *
	 * @return true|WP_Error
	 */
	public static function check( $post ) {
		$post   = \get_post( $post );
		$record = $post ? self::get( $post->ID ) : null;

		if ( ! $post instanceof WP_Post || null === $record ) {
			return new WP_Error( 'revivepress_restore_none', \__( 'There is no republish to undo for this post.', 'wp-auto-republish' ) );
		}

		if ( (string) $post->post_date !== (string) $record['to'] ) {
			return new WP_Error( 'revivepress_restore_changed', \__( 'The publish date was changed after the republish, so it cannot be undone.', 'wp-auto-republish' ) );
		}

		return true;
	}

	/**
	 * What an undo would put back, one line each, for the confirmation screen.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string[]
	 */
	public static function preview( $post_id ) {
		$record = self::get( $post_id );
		if ( null === $record ) {
			return array();
		}

		$format = \get_option( 'date_format' ) . ' ' . \get_option( 'time_format' );
		$lines  = array(
			\sprintf(
				/* translators: 1: date the republish set, 2: date before the republish. */
				\__( 'The publish date goes back from %1$s to %2$s.', 'wp-auto-republish' ),
				\mysql2date( $format, $record['to'] ),
				\mysql2date( $format, $record['from'] )
			),
		);

		$post   = \get_post( (int) $post_id );
		$fields = $post instanceof WP_Post ? self::fields_to_restore( $post, $record ) : array();

		if ( isset( $fields['post_title'] ) ) {
			$lines[] = \sprintf(
				/* translators: 1: title the republish set, 2: title before the republish. */
				\__( 'The title goes back from “%1$s” to “%2$s”.', 'wp-auto-republish' ),
				\wp_strip_all_tags( $record['title_to'] ),
				\wp_strip_all_tags( $record['title'] )
			);
		}

		if ( isset( $fields['post_name'] ) ) {
			$lines[] = \sprintf(
				/* translators: 1: slug the republish set, 2: slug before the republish. */
				\__( 'The URL slug goes back from %1$s to %2$s.', 'wp-auto-republish' ),
				\urldecode( $record['name_to'] ),
				\urldecode( $record['name'] )
			);
		}

		if ( ! empty( $record['consumed'] ) && \is_string( $record['consumed'] ) ) {
			$lines[] = \sprintf(
				/* translators: %s: alternate title. */
				\__( '“%s” goes back into the alternate titles list.', 'wp-auto-republish' ),
				\wp_strip_all_tags( $record['consumed'] )
			);
		}

		/**
		 * Lines describing what else an undo restores (Premium adds the AI
		 * changes made during the same republish).
		 *
		 * @param string[] $lines   Lines, plain text.
		 * @param int      $post_id Post ID.
		 * @param array    $record  Undo record.
		 */
		return (array) self::do_filter( 'restore_preview', $lines, (int) $post_id, $record );
	}

	/**
	 * Undo the last republish of a post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return true|WP_Error
	 */
	public function restore( $post_id ) {
		$post  = \get_post( (int) $post_id );
		$check = self::check( $post );

		if ( \is_wp_error( $check ) ) {
			return $check;
		}

		$record   = self::get( $post->ID );
		$from_gmt = ! empty( $record['from_gmt'] ) && '0000-00-00 00:00:00' !== $record['from_gmt'] ? $record['from_gmt'] : \get_gmt_from_date( $record['from'] );

		// Like the republish itself: kses would strip iframes and scripts
		// that an author without unfiltered_html could not have added.
		// The title and slug an alternate title replaced go back too, while
		// they are still the ones the republish set (2.1.2).
		$fields = self::fields_to_restore( $post, $record );

		$result = SaveFilters::suspend( function () use ( $post, $record, $from_gmt, $fields ) {
			return \wp_update_post( \wp_slash( $fields ) + array(
				'ID'            => $post->ID,
				'post_date'     => $record['from'],
				'post_date_gmt' => $from_gmt,
				'edit_date'     => true,
				'page_template' => '', // Keep the stored template (see StrategyUpdate::execute()).
			), true );
		} );

		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		// wp_update_post() stamps the undo time as the last-modified date,
		// so Content Health and the editor badge would call a stale post
		// "updated today". Put back the date it had before the republish,
		// unless someone edited the post after it (its modified date then no
		// longer matches the one the republish left).
		$left = (string) \get_post_meta( $post->ID, \RevivePress\Engine\Selector::UNCHANGED_META, true );
		if ( ! empty( $record['modified'] ) && ! empty( $record['modified_gmt'] ) && '' !== $left && $left === (string) $post->post_modified_gmt ) {
			global $wpdb;
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->posts,
				array(
					'post_modified'     => $record['modified'],
					'post_modified_gmt' => $record['modified_gmt'],
				),
				array( 'ID' => $post->ID ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			\clean_post_cache( $post->ID );
		}

		\delete_post_meta( $post->ID, self::META );
		// The republish is gone, so the post counts as never republished
		// for "Skip posts not updated since their last republish".
		\delete_post_meta( $post->ID, \RevivePress\Engine\Selector::UNCHANGED_META );

		if ( ! empty( $record['first'] ) ) {
			\delete_post_meta( $post->ID, '_wpar_original_pub_date' );
		}

		/**
		 * The last republish of a post was undone.
		 *
		 * @param array $payload post_id and the undo record.
		 */
		$this->do_action( 'restored', array(
			'post_id' => (int) $post->ID,
			'record'  => $record,
		) );

		$this->log( $post->ID, array(
			'action' => 'restore',
			'info'   => \sprintf(
				/* translators: %s: restored publish date. */
				\__( 'Republish undone. Publish date restored to %s.', 'wp-auto-republish' ),
				$record['from']
			),
		) );

		return true;
	}

	/**
	 * Who may undo a republish of a post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return bool
	 */
	public static function user_can( $post_id ) {
		return \current_user_can( 'edit_post', (int) $post_id )
			&& \current_user_can( self::do_filter( 'manage_options_capability', 'manage_options' ) );
	}

	/**
	 * URL of the confirmation screen for one post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return string
	 */
	public static function confirm_url( $post_id ) {
		return \add_query_arg(
			array(
				'page'    => 'revivepress-health',
				'restore' => (int) $post_id,
			),
			\admin_url( 'admin.php' )
		);
	}

	/**
	 * "Undo republish" in the posts list, for a post that can be undone.
	 *
	 * @param array   $actions Row actions.
	 * @param WP_Post $post    Post.
	 *
	 * @return array
	 */
	public function row_actions( $actions, $post ) {
		if ( ! $post instanceof WP_Post || null === self::get( $post->ID ) || true !== self::check( $post ) || ! self::user_can( $post->ID ) ) {
			return $actions;
		}

		$actions['rvp_restore'] = \sprintf(
			'<a href="%s" aria-label="%s">%s</a>',
			\esc_url( self::confirm_url( $post->ID ) ),
			/* translators: %s: post title. */
			\esc_attr( \sprintf( \__( 'Undo the last republish of “%s”', 'wp-auto-republish' ), \_draft_or_post_title( $post ) ) ),
			\esc_html__( 'Undo republish', 'wp-auto-republish' )
		);

		return $actions;
	}

	/**
	 * admin-post handler of the confirmation form.
	 *
	 * @return void
	 */
	public function handle() {
		$post_id = isset( $_POST['post_id'] ) ? \absint( $_POST['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.

		\check_admin_referer( 'rvp_restore_' . $post_id );

		if ( ! $post_id || ! self::user_can( $post_id ) ) {
			\wp_die( \esc_html__( 'Sorry, you are not allowed to undo this republish.', 'wp-auto-republish' ), 403 );
		}

		$result = $this->restore( $post_id );

		\wp_safe_redirect( \add_query_arg(
			array(
				'page'         => 'revivepress-health',
				'view'         => 'republished',
				'rvp_restored' => \is_wp_error( $result ) ? 'error' : $post_id,
				'rvp_reason'   => \is_wp_error( $result ) ? $result->get_error_code() : false,
			),
			\admin_url( 'admin.php' )
		) );
		exit;
	}
}
