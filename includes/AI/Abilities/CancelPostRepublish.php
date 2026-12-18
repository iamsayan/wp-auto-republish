<?php
/**
 * Ability: cancel a post's pending republish.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\AI\Support;
use RevivePress\Core\ScheduleRest;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Engine\ScheduleStore;

defined( 'ABSPATH' ) || exit;

/**
 * Cancel a post republish.
 */
final class CancelPostRepublish extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'cancel-post-republish';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Cancel a post republish', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		$text = 'Cancels the pending republish of one post (whether a rule queued it or it has its own schedule) — see list-upcoming-republishes. '
			. 'The post itself is not changed and stays eligible for future rule runs. Does nothing (cancelled: false) when the post has no pending republish. '
			. 'Requires permission to edit the post.';

		if ( Support::is_premium() ) {
			$text .= ' A post\'s own schedule is switched off as if it were turned off in the post editor.';
		}

		return $text;
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema(
			array(
				'post_id' => Helpers::id_schema( 'Post ID.' ),
			),
			array( 'post_id' )
		);
	}

	/**
	 * Write ability.
	 *
	 * @return bool
	 */
	public function is_readonly() {
		return false;
	}

	/**
	 * Cancelling twice is a no-op.
	 *
	 * @return bool
	 */
	public function is_idempotent() {
		return true;
	}

	/**
	 * The caller must be able to edit the post.
	 *
	 * @param array $input Input.
	 *
	 * @return bool
	 */
	protected function authorize( array $input ) {
		$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;

		if ( ! $post_id || ! \get_post( $post_id ) ) {
			return true;
		}

		return \current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Run.
	 *
	 * @param array $input Input.
	 *
	 * @return array|\WP_Error
	 */
	protected function run( array $input ) {
		$post = \get_post( (int) $input['post_id'] );
		if ( ! $post ) {
			return self::error( 'post_not_found', \__( 'Post not found.', 'wp-auto-republish' ), 404 );
		}

		$row     = ScheduleStore::get( $post->ID );
		$pending = $row && \in_array( $row['state'], array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::FAILED ), true );

		if ( ! $pending ) {
			return array(
				'cancelled' => false,
				'post_id'   => (int) $post->ID,
				'note'      => $row && ScheduleStore::RUNNING === $row['state']
					? 'The republish is running right now and can no longer be cancelled.'
					: 'The post has no pending republish.',
			);
		}

		$source = Helpers::source_info( $row['source'] );

		if ( 'post_schedule' === $source['kind'] && Support::is_premium() && Config::is_enabled( Config::get( $post->ID ) ) ) {
			// The post's own schedule: switch it off through the editor's
			// save path, so the stored config and the metabox agree.
			$request = new \WP_REST_Request( 'POST', '/' . ScheduleRest::REST_NAMESPACE . '/schedule/post/' . $post->ID );
			$request->set_param( 'object_type', 'post' );
			$request->set_param( 'object_id', (int) $post->ID );
			$request->set_param( 'config', \array_merge( Config::get( $post->ID ), array( 'mode' => 'disable' ) ) );

			$rest    = new ScheduleRest();
			$allowed = $rest->can_edit_schedule( $request );

			if ( true === $allowed ) {
				$saved = $rest->save_schedule( $request );
				if ( \is_wp_error( $saved ) ) {
					return $saved;
				}
			} else {
				// Per-post schedules were switched off in settings since this
				// one was armed: just disarm the row.
				( new Manager() )->disable( 'post', $post->ID );
			}
		} else {
			// Engine-internal one-shot (a rule pick): disarm the row and
			// cancel its Action Scheduler action.
			( new Manager() )->disable( 'post', $post->ID );
		}

		return array(
			'cancelled'  => true,
			'post_id'    => (int) $post->ID,
			'title'      => \html_entity_decode( \get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'was_run_at' => Helpers::iso( $row['run_at_gmt'] ),
			'source'     => $source,
		);
	}
}
