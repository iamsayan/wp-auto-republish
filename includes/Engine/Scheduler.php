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
	 * Group of the social, email and database tool tasks before 2.1.3. Only
	 * merge_old_group() uses it.
	 *
	 * @since 2.1.3
	 */
	const OLD_GROUP = 'wp-auto-republish';

	/**
	 * Option with the version that last moved the tasks of the old group.
	 *
	 * @since 2.1.3
	 */
	const MERGED_OPTION = 'rvp_task_group_merged';

	/**
	 * The plugin's repeating tasks (none has arguments). Each must be queued
	 * once: see cancel_duplicates().
	 *
	 * @since 2.1.3
	 */
	const RECURRING = array(
		self::HOOK_TICK,
		'revivepress/logs/cleanup',
		'revivepress/insights/cleanup',
		'revivepress/insights/weekly_report',
		'revivepress/seo/sync',
		'revivepress/social/maintenance',
		'revivepress/social/queue',
	);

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

	/**
	 * How many RevivePress background tasks are still pending long after
	 * their due time, a sign the queue is not being run (no WP-Cron).
	 *
	 * @since 2.1.3
	 *
	 * @param int $grace Seconds past due before a task counts as late.
	 * @param int $limit Most tasks to count.
	 *
	 * @return int
	 */
	public static function late_tasks( $grace, $limit = 100 ) {
		if ( ! \function_exists( 'as_get_scheduled_actions' ) || ! \class_exists( '\ActionScheduler_Store' ) ) {
			return 0;
		}

		$ids = \as_get_scheduled_actions(
			array(
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => \gmdate( 'Y-m-d H:i:s', Clock::now() - (int) $grace ),
				'date_compare' => '<=',
				'per_page'     => (int) $limit,
			),
			'ids'
		);

		return \is_array( $ids ) ? \count( $ids ) : 0;
	}

	/**
	 * Move the tasks of the old group into GROUP, once per version: going
	 * back to 2.1.2 for a while queues tasks in the old group again.
	 *
	 * Tasks queued before the update would otherwise not be found by the
	 * checks for an existing task, and be queued again. Finished tasks move
	 * too, so the Scheduled Tasks screen keeps its history.
	 *
	 * Runs on `init` before anything looks for or queues a task.
	 *
	 * @since 2.1.3
	 *
	 * @return void
	 */
	public static function merge_old_group() {
		global $wpdb;

		if ( REVIVEPRESS_VERSION === \get_option( self::MERGED_OPTION ) || ! \class_exists( '\ActionScheduler_Store' ) ) {
			return;
		}

		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		$actions = $wpdb->prefix . 'actionscheduler_actions';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$suppress = $wpdb->suppress_errors();
		$ids      = $wpdb->get_results( $wpdb->prepare( "SELECT slug, group_id FROM {$groups} WHERE slug IN ( %s, %s )", self::GROUP, self::OLD_GROUP ), OBJECT_K );
		$done     = '' === $wpdb->last_error;

		if ( $done && isset( $ids[ self::OLD_GROUP ] ) ) {
			$old = (int) $ids[ self::OLD_GROUP ]->group_id;

			$done = false !== ( isset( $ids[ self::GROUP ] )
				? $wpdb->update( $actions, array( 'group_id' => (int) $ids[ self::GROUP ]->group_id ), array( 'group_id' => $old ), '%d', '%d' )
				: $wpdb->update( $groups, array( 'slug' => self::GROUP ), array( 'group_id' => $old ), '%s', '%d' ) );
		}
		$wpdb->suppress_errors( $suppress );
		// phpcs:enable

		// A failed query (missing tables) is tried again on the next request.
		if ( $done ) {
			\update_option( self::MERGED_OPTION, REVIVEPRESS_VERSION, true );
		}
	}

	/**
	 * Cancel extra copies of the plugin's repeating tasks.
	 *
	 * Two requests at the same moment can both queue a task, and Action
	 * Scheduler then repeats each copy forever: the copies it queues after a
	 * run are not checked for uniqueness. One copy is kept: the running one,
	 * which queues its own next run, or else the earliest pending one.
	 *
	 * Cancelled rather than deleted: a copy may already be claimed by the
	 * queue run in progress, which skips cancelled actions.
	 *
	 * @since 2.1.3
	 *
	 * @return int Copies cancelled.
	 */
	public static function cancel_duplicates() {
		if ( ! \function_exists( 'as_get_scheduled_actions' ) || ! \class_exists( '\ActionScheduler_Store' ) ) {
			return 0;
		}

		$cancelled = 0;

		foreach ( self::RECURRING as $hook ) {
			$query = array(
				'hook'     => $hook,
				'args'     => array(),
				'group'    => self::GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'orderby'  => 'date',
				'order'    => 'ASC',
				'per_page' => 50,
			);

			$pending = (array) \as_get_scheduled_actions( $query, 'ids' );
			if ( empty( $pending ) ) {
				continue;
			}

			$query['status']   = \ActionScheduler_Store::STATUS_RUNNING;
			$query['per_page'] = 5;

			// Running ones first: the first repeating copy is the one kept.
			$ids = \array_merge( (array) \as_get_scheduled_actions( $query, 'ids' ), $pending );
			if ( \count( $ids ) < 2 ) {
				continue;
			}

			$store = \ActionScheduler_Store::instance();
			$kept  = false;

			foreach ( $ids as $action_id ) {
				try {
					$schedule = $store->fetch_action( $action_id )->get_schedule();

					// A one-off run of the same task (such as the tick queued
					// by the database tools) is no copy: it does not repeat.
					if ( ! $schedule || ! $schedule->is_recurring() ) {
						continue;
					}

					if ( ! $kept ) {
						$kept = true;
					} elseif ( \in_array( $action_id, $pending, false ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.FoundNonStrictFalse
						$store->cancel_action( $action_id );
						++$cancelled;
					}
				} catch ( \Exception $e ) {
					continue; // Already gone.
				}
			}
		}

		return $cancelled;
	}
}
