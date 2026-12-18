<?php
/**
 * Reconciler — keeps durable rows and Action Scheduler actions consistent.
 *
 * "Action Scheduler can disappear; the RevivePress schedule cannot."
 *
 * Every pass is bounded and idempotent, so it can run on every tick:
 *
 *   1. Stale-running reclaim — rows whose worker lease expired. If the run
 *      actually completed (last_run >= run_at) the occurrence is finalized
 *      without re-executing; otherwise the row is re-armed (with an attempt
 *      guard against crash loops).
 *   2. Catch-up — due rows get their (possibly missing) AS action ensured,
 *      so an overdue schedule fires immediately once AS is available again.
 *   3. Lost-action scan — future queued rows whose action no longer exists
 *      are re-created (rotating, bounded sample).
 *   4. Prune — rows for deleted objects are removed.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Reconciler class.
 */
final class Reconciler {

	use Hooker;
	use Logger;

	/**
	 * Schedule manager (owns the Action Scheduler wrapper).
	 *
	 * @var Manager
	 */
	private $manager;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->manager = new Manager();
	}

	/**
	 * Run one reconciliation pass.
	 *
	 * @param bool $light True for request-context passes: only fix work that
	 *                     a cheap indexed pre-check proves is pending (skip
	 *                     the rotating lost-action scan and prune, which the
	 *                     tick covers).
	 *
	 * @return void
	 */
	public function run( $light = false ) {
		$this->guarded( 'reclaim', function () {
			$this->reclaim_stale_running( Clock::now() );
		} );

		$this->guarded( 'catch_up', function () {
			$this->catch_up( Clock::now() );
		} );

		if ( $light ) {
			return;
		}

		$this->guarded( 'lost_actions', function () {
			$this->scan_lost_actions();
		} );

		$this->guarded( 'unscheduled', function () {
			$this->release_unscheduled();
		} );

		$this->guarded( 'prune', function () {
			ScheduleStore::prune( $this->batch_size() );
		} );
	}

	/**
	 * Run one pass in isolation: a failing pass is reported and must not
	 * stop the passes after it (or the tick that called us).
	 *
	 * @param string   $pass     Pass name (used in the error report).
	 * @param callable $callback Pass body.
	 *
	 * @return void
	 */
	private function guarded( $pass, callable $callback ) {
		try {
			$callback();
		} catch ( \Throwable $e ) { // phpcs:ignore
			$this->reconcile_error( $pass, $e );
		}
	}

	/**
	 * Pass 1: running rows with an expired lease.
	 *
	 * @param int $now Current UTC epoch.
	 *
	 * @return void
	 */
	private function reclaim_stale_running( $now ) {
		$rows = ScheduleStore::stale_running( $now, $this->batch_size() );

		foreach ( $rows as $row ) {
			$object_type = (string) $row['object_type'];
			$object_id   = (int) $row['object_id'];

			if ( (int) $row['last_run_gmt'] >= (int) $row['run_at_gmt'] ) {
				// The strategy completed but the worker crashed before it
				// could finish the state machine. Finalize without
				// re-executing: bookkeeping was already persisted.
				$this->finalize_completed( $object_type, $object_id, $row );
				continue;
			}

			$attempt = (int) $row['attempt'] + 1;

			// Only act on the row as read: two passes (or the worker itself,
			// finishing late) must not both write it.
			$expect = array(
				'state'     => ScheduleStore::RUNNING,
				'lease_gmt' => (int) $row['lease_gmt'],
			);

			if ( $attempt > Runner::MAX_ATTEMPTS ) {
				// A worker keeps crashing on this occurrence. A recurring
				// series (rule or post) skips it and continues with its next
				// one, as after any failed run; a one-time run stops here.
				$source = (string) $row['source'];
				$config = $this->manager->resolve_run_config( $object_type, $object_id, $source );

				if ( is_array( $config ) && Config::is_recurring( $config ) ) {
					if ( ScheduleStore::update( $object_type, $object_id, array( 'state' => ScheduleStore::ACTIVE, 'attempt' => 0, 'lease_gmt' => 0 ), $expect ) ) {
						$this->manager->re_arm( $object_type, $object_id, $config, (int) $row['occurrences'], $source, false );
					}
					continue;
				}

				ScheduleStore::update( $object_type, $object_id, array(
					'state'      => ScheduleStore::FAILED,
					'run_at_gmt' => 0,
					'action_id'  => 0,
					'attempt'    => $attempt,
					'lease_gmt'  => 0,
				), $expect );
				continue;
			}

			// Re-arm the overdue occurrence (runs on the next delivery). The
			// recorded action is the one whose worker died (AS has marked it
			// failed), so drop the pointer: ensure_action() without the
			// existence check would otherwise just flag the row queued
			// against that dead action and the retry would wait a full tick.
			$this->recreate_action( $object_type, $object_id, array(
				'attempt'   => $attempt,
				'lease_gmt' => 0,
			), $expect );
		}
	}

	/**
	 * Point a row at no action and create a fresh one for its run time.
	 *
	 * The existence check is skipped: the caller already knows the recorded
	 * action is dead or missing.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param array  $fields      Extra columns to reset in the same write.
	 * @param array  $expect      Column values the row must still hold
	 *                            (compare-and-set; since 2.1.2).
	 *
	 * @return void
	 */
	private function recreate_action( $object_type, $object_id, array $fields = array(), array $expect = array() ) {
		$row = ScheduleStore::update( $object_type, $object_id, array_merge( array(
			'state'     => ScheduleStore::ACTIVE,
			'action_id' => 0,
		), $fields ), $expect ? $expect : null );

		// update() already re-reads the row; no second lookup needed.
		if ( $row ) {
			$this->manager->ensure_action( $row, false );
		}
	}

	/**
	 * Finalize a run that completed but whose worker died afterwards.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param array  $row         Row.
	 *
	 * @return void
	 */
	private function finalize_completed( $object_type, $object_id, array $row ) {
		$source  = (string) $row['source'];
		$config  = $this->manager->resolve_run_config( $object_type, $object_id, $source );
		$enabled = is_array( $config ) && Config::is_enabled( $config );

		$expect = array(
			'state'     => ScheduleStore::RUNNING,
			'lease_gmt' => (int) $row['lease_gmt'],
		);

		if ( $enabled && Config::is_recurring( $config ) ) {
			if ( ScheduleStore::update( $object_type, $object_id, array( 'state' => ScheduleStore::ACTIVE, 'lease_gmt' => 0 ), $expect ) ) {
				// A rule counts its runs in the rules table (RuleStore::mark_run()).
				$rule        = 'rule' === $object_type ? \RevivePress\Core\Rules\RuleStore::get( $object_id ) : null;
				$occurrences = $rule ? (int) $rule['occurrences'] : (int) $row['occurrences'];

				$this->manager->re_arm( $object_type, $object_id, $config, $occurrences, $source );
			}
			return;
		}

		if ( ! ScheduleStore::update( $object_type, $object_id, array(
			'state'      => ScheduleStore::IDLE,
			'run_at_gmt' => 0,
			'action_id'  => 0,
			'lease_gmt'  => 0,
		), $expect ) ) {
			return;
		}

		if ( 'post' === $object_type && $enabled ) {
			$this->do_action( 'schedule_finished', $object_type, $object_id, $config );
		}
	}

	/**
	 * Pass 2: due rows get a valid pending action (creation retry + catch-up).
	 *
	 * @param int $now Current UTC epoch.
	 *
	 * @return void
	 */
	private function catch_up( $now ) {
		$rows = ScheduleStore::due( $now, $this->batch_size() );

		foreach ( $rows as $row ) {
			$this->manager->ensure_action( $row );
		}
	}

	/**
	 * Release rows that would otherwise keep a post out of every rule:
	 * failed rows older than a week, and rows marked pending that have no
	 * run time (left by an interrupted write), which never run.
	 *
	 * @since 2.1.2
	 *
	 * @return void
	 */
	private function release_unscheduled() {
		// A failed run is retried by nothing; after a week the post may be
		// picked by its rules again (they skip failed posts meanwhile).
		foreach ( ScheduleStore::failed_before( Clock::now() - WEEK_IN_SECONDS, $this->batch_size() ) as $row ) {
			ScheduleStore::update( (string) $row['object_type'], (int) $row['object_id'], array( 'state' => ScheduleStore::IDLE ), array( 'state' => ScheduleStore::FAILED ) );
		}

		foreach ( ScheduleStore::unscheduled( $this->batch_size() ) as $row ) {
			ScheduleStore::update( (string) $row['object_type'], (int) $row['object_id'], array(
				'state'     => ScheduleStore::IDLE,
				'action_id' => 0,
			), array(
				'state'      => $row['state'],
				'run_at_gmt' => 0,
			) );
		}
	}

	/**
	 * Pass 3: verify future queued rows still have their pending action
	 * (rotating bounded sample so large sites rotate through over ticks).
	 *
	 * @return void
	 */
	private function scan_lost_actions() {
		$rows  = ScheduleStore::queued( $this->scan_size() );
		$total = count( $rows );

		if ( 0 === $total ) {
			return;
		}

		$size   = (int) $this->do_filter( 'reconcile_scan_size', min( $total, 50 ) );
		$size   = max( 1, min( $total, $size ) );
		$cursor = (int) get_option( 'rvp_reconcile_cursor', 0 );

		// The queued set shrinks and grows between ticks; wrap a cursor that
		// now points past its end.
		if ( $cursor >= $total ) {
			$cursor = 0;
		}

		$sample = array_slice( $rows, $cursor, $size );
		$cursor = $cursor + $size;
		update_option( 'rvp_reconcile_cursor', $cursor >= $total ? 0 : $cursor, false );

		foreach ( $sample as $row ) {
			$object_type = (string) $row['object_type'];
			$object_id   = (int) $row['object_id'];

			if ( (int) $row['action_id'] > 0 && ! $this->manager->scheduler->exists( $object_type, $object_id, (string) $row['source'] ) ) {
				// Lost action: drop the stale pointer so the action is
				// recreated at the row's configured time.
				$this->recreate_action( $object_type, $object_id, array(), array(
					'state'     => ScheduleStore::QUEUED,
					'action_id' => (int) $row['action_id'],
				) );
			}
		}
	}

	/**
	 * Rate-limited error reporting (never breaks the tick).
	 *
	 * @param string     $pass Pass name.
	 * @param \Throwable $e    Error.
	 *
	 * @return void
	 */
	private function reconcile_error( $pass, $e ) {
		$key = 'rvp_reconcile_error_' . $pass;

		if ( \get_transient( $key ) ) {
			return;
		}

		\set_transient( $key, 1, 5 * MINUTE_IN_SECONDS );
		\error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			sprintf( 'RevivePress reconciler (%s): %s', $pass, $e->getMessage() )
		);
	}

	/**
	 * Rows processed per pass.
	 *
	 * @return int
	 */
	private function batch_size() {
		return (int) $this->do_filter( 'reconcile_batch_size', 100 );
	}

	/**
	 * Rows loaded for the rotating lost-action sample.
	 *
	 * @return int
	 */
	private function scan_size() {
		return (int) $this->do_filter( 'reconcile_scan_window', 200 );
	}
}
