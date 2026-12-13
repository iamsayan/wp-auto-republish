<?php
/**
 * Ability: give one post its own republish schedule (premium).
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Core\ScheduleRest;
use RevivePress\Core\Rules\RulesPage;
use RevivePress\Engine\Clock;
use RevivePress\Engine\Recurrence;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\ScheduleStore;

defined( 'ABSPATH' ) || exit;

/**
 * Schedule a post republish.
 */
final class SchedulePostRepublish extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'schedule-post-republish';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Schedule a post republish', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Sets the republish schedule of one post (the per-post schedule from the post editor), replacing any schedule it had. '
			. 'Simplest form: {"post_id": 12, "at": "2026-12-24T09:00"} republishes once at that time (no offset = site-local time). '
			. 'Or pass `schedule` for a delay ({"mode":"after","after":{"number":3,"unit":"days"}}), a recurring series, or a list of dates. '
			. 'Needs per-post republishing enabled in RevivePress settings for this post type, and permission to edit the post. '
			. 'Returns the schedule summary and the next run (ISO 8601, site timezone). To remove a schedule use cancel-post-republish.';
	}

	/**
	 * Premium only.
	 *
	 * @return bool
	 */
	public function is_premium() {
		return true;
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		$schedule = Helpers::schedule_schema();

		$schedule['properties']['mode']['enum'] = \array_values( \array_diff( $schedule['properties']['mode']['enum'], array( 'disable' ) ) );
		$schedule['description']               .= ' Keys you leave out keep the post\'s current schedule values.';

		return Helpers::object_schema(
			array(
				'post_id'  => Helpers::id_schema( 'Post ID.' ),
				'at'       => Helpers::datetime_schema( 'Republish once at this future date-time. Shortcut for a "date" schedule; ignored when schedule is given.' ),
				'schedule' => $schedule,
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
	 * Same input, same schedule.
	 *
	 * @return bool
	 */
	public function is_idempotent() {
		return true;
	}

	/**
	 * The caller must be able to edit the post; the per-post feature gates
	 * are checked in run() so their reason reaches the caller.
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
	 * Run: the same validate → store → arm path as the post editor
	 * (ScheduleRest::save_schedule()).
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

		if ( isset( $input['schedule'] ) && \is_array( $input['schedule'] ) ) {
			$schedule = Helpers::schedule_from_input( $input['schedule'], Config::get( $post->ID ) );
		} elseif ( ! empty( $input['at'] ) ) {
			$at = Helpers::to_utc( $input['at'] );
			if ( null === $at ) {
				return self::error( 'invalid_date', \__( 'Could not parse "at".', 'wp-auto-republish' ) );
			}

			$schedule = Helpers::schedule_from_input(
				array(
					'mode'    => 'date',
					'on_date' => Clock::utc_to_local( $at, 'Y-m-d' ),
					'at_time' => Clock::utc_to_local( $at, 'H:i:s' ),
				),
				Config::get( $post->ID )
			);
		} else {
			return self::error( 'missing_schedule', \__( 'Pass "at" or "schedule".', 'wp-auto-republish' ) );
		}

		if ( ! Config::is_enabled( $schedule ) ) {
			return self::error( 'schedule_disabled', \__( 'This schedule would never run. To remove a post\'s schedule use cancel-post-republish.', 'wp-auto-republish' ) );
		}

		$now   = Clock::now();
		$first = Recurrence::first( $schedule, $now );
		if ( null === $first || ( ! Config::is_recurring( $schedule ) && $first <= $now ) ) {
			return self::error( 'schedule_in_past', \__( 'This schedule has no run in the future. Pick a later date or time.', 'wp-auto-republish' ) );
		}

		$request = new \WP_REST_Request( 'POST', '/' . ScheduleRest::REST_NAMESPACE . '/schedule/post/' . $post->ID );
		$request->set_param( 'object_type', 'post' );
		$request->set_param( 'object_id', (int) $post->ID );
		$request->set_param( 'config', $schedule );

		$rest = new ScheduleRest();

		// Same gates as the editor: premium, per-post schedules enabled,
		// post type allowed, user can edit the post.
		$allowed = $rest->can_edit_schedule( $request );
		if ( \is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( true !== $allowed ) {
			return self::error( 'forbidden', \__( 'You are not allowed to schedule this post.', 'wp-auto-republish' ), 403 );
		}

		$saved = $rest->save_schedule( $request );
		if ( \is_wp_error( $saved ) ) {
			return $saved;
		}

		$stored  = Config::get( $post->ID );
		$row     = ScheduleStore::get( $post->ID );
		$preview = Helpers::preview_schedule( $stored, 3 );

		return array(
			'post'      => self::post_summary( $post ),
			'summary'   => RulesPage::schedule_summary( $stored ),
			'next_run'  => ( $row && $row['run_at_gmt'] > 0 ) ? self::iso( $row['run_at_gmt'] ) : null,
			'next_runs' => $preview['next_runs'],
			'schedule'  => \array_intersect_key( $stored, Helpers::schedule_schema()['properties'] ),
			'warnings'  => $preview['warnings'],
		);
	}
}
