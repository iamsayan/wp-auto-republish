<?php
/**
 * Action Scheduler primitives for the durable schedule rows.
 *
 * The rows in Engine\ScheduleStore are the source of truth; this class only
 * creates/cancels/verifies the derived AS notifications. Every action is
 * unique (same hook + args + group), so AS itself rejects duplicate pending
 * actions for the same object — recreation attempts are idempotent by
 * construction.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduler class.
 */
final class Scheduler {

	// Action Scheduler hooks (args: run = [post_id, source], rule_tick =
	// [rule_id], migrate_batch = ['kick'], tick = []) and the shared group.
	const HOOK_RUN     = 'revivepress/run';
	const HOOK_RULE    = 'revivepress/rule_tick';
	const HOOK_MIGRATE = 'revivepress/migrate_batch';
	const HOOK_TICK    = 'revivepress/tick';
	const GROUP        = 'revivepress';

	/**
	 * Hook for an object type.
	 *
	 * @param string $object_type post|rule.
	 *
	 * @return string
	 */
	public static function hook_for( $object_type ) {
		return ( 'rule' === ScheduleStore::sanitize_type( $object_type ) ) ? self::HOOK_RULE : self::HOOK_RUN;
	}

	/**
	 * AS arguments for an object.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param string $source      Scheduling source (posts only).
	 *
	 * @return array
	 */
	public static function args_for( $object_type, $object_id, $source = '' ) {
		if ( 'rule' === ScheduleStore::sanitize_type( $object_type ) ) {
			return array( (int) $object_id );
		}

		return array( (int) $object_id, (string) $source );
	}

	/**
	 * Create the unique AS action for an object.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param int    $run_at_utc  UTC epoch of the run time.
	 * @param string $source      Scheduling source (posts only).
	 * @param bool   $unique      Whether AS should reject the action while a
	 *                            pending OR running action with the same
	 *                            hook+group+args exists. Pass false only when
	 *                            re-arming an object from inside its own
	 *                            callback (see Manager::arm()).
	 *
	 * @return int Action ID (0 on failure).
	 */
	public function create( $object_type, $object_id, $run_at_utc, $source = '', $unique = true ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return 0;
		}

		// Action Scheduler throws on a database error (deadlock, lock
		// timeout, missing table). The row stays armed and the reconciler
		// creates the action on its next pass.
		try {
			$action_id = \as_schedule_single_action(
				max( 1, (int) $run_at_utc ),
				self::hook_for( $object_type ),
				self::args_for( $object_type, $object_id, $source ),
				self::GROUP,
				(bool) $unique
			);
		} catch ( \Throwable $e ) {
			$action_id = 0;
		}

		return (int) $action_id;
	}

	/**
	 * Whether a pending action exists for an object.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param string $source      Scheduling source (posts only).
	 *
	 * @return bool
	 */
	public function exists( $object_type, $object_id, $source = '' ) {
		// Action Scheduler not loaded yet: nothing can be pending.
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}

		return (bool) \as_has_scheduled_action( self::hook_for( $object_type ), self::args_for( $object_type, $object_id, $source ), self::GROUP );
	}

	/**
	 * Next scheduled timestamp for an object's action.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param string $source      Scheduling source (posts only).
	 *
	 * @return int|null
	 */
	public function next( $object_type, $object_id, $source = '' ) {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return null;
		}

		$next = \as_next_scheduled_action( self::hook_for( $object_type ), self::args_for( $object_type, $object_id, $source ), self::GROUP );

		return $next ? (int) $next : null;
	}

	/**
	 * Cancel the next pending action for an object.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param string $source      Scheduling source (posts only).
	 *
	 * @return void
	 */
	public function cancel_object( $object_type, $object_id, $source = '' ) {
		if ( ! function_exists( 'as_unschedule_action' ) ) {
			return;
		}

		try {
			\as_unschedule_action( self::hook_for( $object_type ), self::args_for( $object_type, $object_id, $source ), self::GROUP );
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Intentionally ignored.
		}
	}

	/**
	 * Cancel a specific action by ID.
	 *
	 * Errors are ignored: the action may already be running, complete or
	 * deleted.
	 *
	 * @param int $action_id Action ID.
	 *
	 * @return void
	 */
	public function cancel_action_id( $action_id ) {
		$action_id = (int) $action_id;

		// Action Scheduler has no public cancel-by-ID function, so go through
		// the store. This matters for actions recorded under a different
		// source (e.g. "rule:5" before the post got a "single" schedule):
		// cancel_object() cannot match their args, and left alive they would
		// later claim the row under the wrong source. Pending actions only —
		// the running action that is re-arming itself must not be touched.
		if ( ! $action_id || ! class_exists( '\ActionScheduler' ) || ! \ActionScheduler::is_initialized() ) {
			return;
		}

		try {
			$store = \ActionScheduler::store();

			if ( \ActionScheduler_Store::STATUS_PENDING === $store->get_status( $action_id ) ) {
				$store->cancel_action( $action_id );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore
			// Intentionally ignored.
		}
	}

	/**
	 * Find the ID of a pending action for an object (orphan recovery).
	 *
	 * Covers the crash window where an action was created but the row update
	 * recording its ID never happened.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param string $source      Scheduling source (posts only).
	 *
	 * @return int 0 when none found.
	 */
	public function pending_action_id( $object_type, $object_id, $source = '' ) {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}

		$actions = \as_get_scheduled_actions(
			array(
				'hook'     => self::hook_for( $object_type ),
				'args'     => self::args_for( $object_type, $object_id, $source ),
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);

		if ( is_array( $actions ) && ! empty( $actions ) ) {
			return (int) reset( $actions );
		}

		return 0;
	}
}
