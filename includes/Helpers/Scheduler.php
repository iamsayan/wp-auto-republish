<?php
/**
 * Action Scheduler functions.
 *
 * @since      1.3.2
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Thin Action Scheduler wrappers for the plugin's background tasks.
 *
 * They use the group of Engine\Scheduler (GROUP), which the durable engine
 * schedules through directly.
 */
trait Scheduler
{

	/**
	 * Schedule a one-off action.
	 *
	 * @param int    $timestamp UTC epoch to run at.
	 * @param string $hook      Hook.
	 * @param array  $args      Parameters.
	 * @param int    $priority  Load order priority.
	 * @param bool   $unique    Whether the action should be unique.
	 * @param string $group     Group name.
	 *
	 * @return int Action ID (0 when it could not be scheduled).
	 */
	protected function schedule_single_action( $timestamp, $hook, $args = array(), $priority = 5, $unique = false, $group = 'revivepress' ) {
		return \as_schedule_single_action( $timestamp, $hook, $args, $group, $unique, $priority ); // @phpstan-ignore-line
	}

	/**
	 * Cancel every pending action for a hook (and args).
	 *
	 * @param string $hook  Hook.
	 * @param array  $args  Parameters.
	 * @param string $group Group name.
	 *
	 * @return void
	 */
	protected function unschedule_all_actions( string $hook, array $args = array(), string $group = 'revivepress' ) {
		\as_unschedule_all_actions( $hook, $args, $group ); // @phpstan-ignore-line
	}

	/**
	 * Create a repeating action, unless the same one is already queued.
	 *
	 * @since 2.1.3 The action is unique.
	 *
	 * @param int    $timestamp First run (UTC epoch).
	 * @param int    $interval  Seconds between runs.
	 * @param string $hook      Hook.
	 * @param array  $args      Parameters.
	 * @param int    $priority  Load order priority.
	 * @param string $group     Group name.
	 *
	 * @return int Action ID (0 when it could not be scheduled).
	 */
	protected function schedule_recurring_action( $timestamp, $interval, $hook, $args = array(), $priority = 10, $group = 'revivepress' ) {
		return \as_schedule_recurring_action( $timestamp, $interval, $hook, $args, $group, true, $priority ); // @phpstan-ignore-line
	}

	/**
	 * Whether a pending or running action already exists for this hook.
	 *
	 * @param string     $hook  Hook.
	 * @param array|null $args  Parameters, or null for any.
	 * @param string     $group Group name.
	 *
	 * @return bool False as well when Action Scheduler is not loaded.
	 */
	protected function has_scheduled_action( string $hook, $args = null, string $group = 'revivepress' ) {
		if ( ! \function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}

		return (bool) \as_has_scheduled_action( $hook, $args, $group ); // @phpstan-ignore-line
	}

	/**
	 * Split IDs into chunks and schedule one action per chunk, spaced
	 * $interval seconds apart (the first runs $interval seconds from now).
	 *
	 * @since 1.3.2
	 *
	 * @param array  $post_ids   Post IDs.
	 * @param string $name       Hook name.
	 * @param int    $chunk_size IDs per action.
	 * @param int    $interval   Seconds between two batch actions.
	 * @param array  $args       Extra args appended after the chunk.
	 *
	 * @return void
	 */
	protected function schedule_batch_actions( array $post_ids, string $name, int $chunk_size = 50, int $interval = 10, array $args = array() ) {
		if ( empty( $post_ids ) ) {
			return;
		}

		$counter = 0;

		foreach ( \array_chunk( $post_ids, $chunk_size ) as $chunk ) {
			++$counter;
			$this->schedule_single_action( time() + ( $interval * $counter ), $name, array_merge( array( $chunk ), $args ) );
		}
	}
}
