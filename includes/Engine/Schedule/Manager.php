<?php
/**
 * Schedule lifecycle orchestration.
 *
 * Single entry point for arming, disarming, re-arming and reconciling a
 * schedule. Every write follows the durable contract:
 *
 *   persistent row (truth) → Action Scheduler action (notification)
 *
 * Re-arming is disarm-then-arm (row updated before the old action is
 * cancelled, the new action created after) so the AS cancel hook can never
 * observe a row that still references the cancelled action — re-entrancy is
 * impossible by ordering, not by flags.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine\Schedule
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine\Schedule;

use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\Clock;
use RevivePress\Engine\Recurrence;
use RevivePress\Engine\SaveFilters;
use RevivePress\Engine\ScheduleStore;
use RevivePress\Engine\Scheduler;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\Logger;
use RevivePress\Helpers\SettingsData;

defined( 'ABSPATH' ) || exit;

/**
 * Schedule manager class.
 */
final class Manager {

	use Hooker;
	use Logger;
	use SettingsData;

	/**
	 * Action Scheduler wrapper (public: Runner and Reconciler use it too).
	 *
	 * @var Scheduler
	 */
	public $scheduler;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->scheduler = new Scheduler();
	}

	/**
	 * Arm (or re-arm) the schedule for an object from its config.
	 *
	 * @param string     $object_type post|rule.
	 * @param int        $object_id   Post or rule ID.
	 * @param array|null $config      Normalized config (resolved when null).
	 * @param string     $source      Scheduling source (posts).
	 *
	 * @return array|null The armed row, or null when disarmed/not schedulable.
	 */
	public function enable( $object_type, $object_id, $config = null, $source = '' ) {
		$object_type = ScheduleStore::sanitize_type( $object_type );
		$object_id   = (int) $object_id;

		if ( null === $config ) {
			$config = $this->resolve_config( $object_type, $object_id );
		}

		if ( ! is_array( $config ) || ! Config::is_enabled( $config ) ) {
			$this->disable_own( $object_type, $object_id, $source );
			return null;
		}

		$now = Clock::now();

		// A rule keeps counting its runs across saves (the builder resets
		// the count when the schedule changes), so a series that already
		// ended after N runs stays ended. A post's schedule saved in the
		// editor is a new series and counts from zero (see below).
		$rule        = 'rule' === $object_type ? RuleStore::get( $object_id ) : null;
		$occurrences = $rule ? (int) $rule['occurrences'] : 0;

		$run_at = Recurrence::first( $config, $now, $occurrences );

		/**
		 * Filters a slot the series has already used up (a run moved earlier
		 * in the content calendar ran in its place): a repeating schedule
		 * starts after it instead of running that occurrence again.
		 *
		 * @since 2.1.2
		 *
		 * @param int    $after       0 (no override).
		 * @param string $object_type post|rule.
		 * @param int    $object_id   Object ID.
		 */
		$after = (int) $this->do_filter( 'enable_after', 0, $object_type, $object_id );
		if ( null !== $run_at && $after > $now && $run_at <= $after && Config::is_recurring( $config ) ) {
			$run_at = Recurrence::next( $config, $after, $occurrences );
		}

		// A rule's one-time date that has already run stays finished:
		// re-enabling the rule, "Regenerate schedule" or an update that
		// keeps the date must not run it again a minute later.
		if ( null !== $run_at && $rule && isset( $config['mode'] ) && 'date' === $config['mode'] ) {
			// Only while the run count stands: saving a changed schedule
			// resets it, so a newly chosen date runs even if it is earlier
			// than the last run.
			if ( (int) $rule['occurrences'] > 0 && (int) $rule['last_run_gmt'] >= $run_at ) {
				$run_at = null;
			}
		}

		if ( null === $run_at ) {
			// Custom list exhausted or an unschedulable config.
			$this->disable_own( $object_type, $object_id, $source );
			return null;
		}

		// Ensure schedules due immediately or in the past run soon rather than being dropped.
		if ( $run_at <= $now ) {
			$run_at = $now + 60;
		}

		$row = $this->arm( $object_type, $object_id, $run_at, self::mode_for( $config ), 0, $source );

		if ( $row && 'post' === $object_type ) {
			// The row's count also holds earlier rule and manual runs of the
			// post; "end after N runs" of this schedule starts from zero.
			$row = ScheduleStore::update( 'post', $object_id, array( 'occurrences' => 0 ) );

			$this->log( $object_id, array(
				'action' => 'single_cron',
				'info'   => sprintf(
					/* translators: Date & time in localized format. */
					\__( 'Single Scheduled at: %s', 'wp-auto-republish' ),
					\wp_date( Clock::display_format(), (int) $row['run_at_gmt'] )
				),
			) );
		}

		return $row;
	}

	/**
	 * Disarm a schedule: row goes idle, then the AS action is cancelled.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 *
	 * @return void
	 */
	public function disable( $object_type, $object_id ) {
		$object_type = ScheduleStore::sanitize_type( $object_type );
		$object_id   = (int) $object_id;

		$row = ScheduleStore::row( $object_type, $object_id );

		// Update the truth first: the cancel hook must not observe a queued
		// row pointing at the action it is being told was cancelled.
		ScheduleStore::update( $object_type, $object_id, array(
			'state'      => ScheduleStore::IDLE,
			'run_at_gmt' => 0,
			'action_id'  => 0,
		) );

		if ( $row && ! empty( $row['action_id'] ) ) {
			$this->scheduler->cancel_action_id( (int) $row['action_id'] );
		}

		$this->scheduler->cancel_object( $object_type, $object_id, $row && ! empty( $row['source'] ) ? (string) $row['source'] : '' );
	}

	/**
	 * Disarm an object on behalf of a per-post schedule.
	 *
	 * A per-post ("single") schedule that is off or exhausted only owns a
	 * pending run it armed itself. Saving a post with its schedule off used to
	 * cancel the run a republish rule had already scheduled for it.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param string $source      Source the caller arms for.
	 *
	 * @return void
	 */
	private function disable_own( $object_type, $object_id, $source ) {
		if ( 'post' === $object_type && in_array( (string) $source, array( 'single', 'legacy-single' ), true ) ) {
			$row = ScheduleStore::row( $object_type, $object_id );

			if ( $row
				&& in_array( $row['state'], array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING ), true )
				&& ( ScheduleStore::rule_id_from_source( $row['source'] ) || 'global' === (string) $row['source'] )
			) {
				return; // Pending run owned by a rule (or the v1 global cycle).
			}
		}

		$this->disable( $object_type, $object_id );
	}

	/**
	 * Arm the next occurrence after a successful run (recurring series).
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param array  $config      Normalized config.
	 * @param int    $occurrences Executed occurrence count (already incremented).
	 * @param string $source      Scheduling source (posts).
	 *
	 * @param bool   $finish      Apply the series' "when finished" status when
	 *                            it ends (since 2.1.2; false after a run that
	 *                            did not republish).
	 *
	 * @return array|null Row when re-armed, null when the series finished.
	 */
	public function re_arm( $object_type, $object_id, array $config, $occurrences, $source = '', $finish = true ) {
		$object_type = ScheduleStore::sanitize_type( $object_type );
		$object_id   = (int) $object_id;

		$from = Clock::now();

		/**
		 * Filters the cursor the next occurrence is computed after.
		 *
		 * A run moved earlier (content calendar) still stands for its original
		 * slot: computing from "now" would hand that very slot back and run
		 * the occurrence twice. Return the original slot's UTC epoch to resume
		 * the series after it; values at or before now are ignored.
		 *
		 * @since 2.1.0
		 *
		 * @param int    $from        0 (no override).
		 * @param string $object_type post|rule.
		 * @param int    $object_id   Object ID.
		 */
		$moved_from = (int) $this->do_filter( 'rearm_from', 0, $object_type, $object_id );
		if ( $moved_from > $from ) {
			$from = $moved_from;
		}

		$next = Recurrence::next( $config, $from, (int) $occurrences );

		if ( null === $next ) {
			$this->disable( $object_type, $object_id );

			if ( $finish ) {
				$this->finish_series( $object_type, $object_id, $config );
			}

			return null;
		}

		return $this->arm( $object_type, $object_id, $next, 'recurring', 0, $source );
	}

	/**
	 * Reconcile one row: make sure a valid pending AS action exists for it.
	 *
	 * Called by the reconciler for armed rows. Idempotent and safe to run
	 * on every row on every tick.
	 *
	 * @param array $row           Schedule row.
	 * @param bool  $verify_exists Whether to verify the recorded action still
	 *                             exists in Action Scheduler.
	 *
	 * @return bool True when the row is consistent afterwards.
	 */
	public function ensure_action( array $row, $verify_exists = true ) {
		$object_type = (string) $row['object_type'];
		$object_id   = (int) $row['object_id'];
		$source      = (string) ( isset( $row['source'] ) ? $row['source'] : '' );

		if ( ! in_array( $row['state'], array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED ), true ) ) {
			return false;
		}

		if ( $row['run_at_gmt'] <= 0 ) {
			return false;
		}

		$action_id = (int) $row['action_id'];

		// Every write below is compare-and-set against the row as it was
		// read: a worker may have run (or re-armed) the object meanwhile,
		// and a blind write would bring a finished row back as pending.
		$expect = array(
			'state'      => $row['state'],
			'action_id'  => $action_id,
			'run_at_gmt' => (int) $row['run_at_gmt'],
		);

		if ( $action_id > 0 ) {
			if ( ! $verify_exists || $this->scheduler->exists( $object_type, $object_id, $source ) ) {
				// Action exists; make sure the row reflects the queued state.
				if ( ScheduleStore::ACTIVE === $row['state'] ) {
					ScheduleStore::update( $object_type, $object_id, array(
						'state'     => ScheduleStore::QUEUED,
						'action_id' => $action_id,
					), $expect );
				}

				return true;
			}

			// The recorded action was lost (DB restore, external cleanup,
			// AS retention). Disarm the stale pointer; recreation follows.
			if ( ! ScheduleStore::update( $object_type, $object_id, array(
				'state'     => ScheduleStore::ACTIVE,
				'action_id' => 0,
			), $expect ) ) {
				return false; // The row moved on meanwhile.
			}

			$expect['state']     = ScheduleStore::ACTIVE;
			$expect['action_id'] = 0;
		}

		$new_id = $this->create_or_find_action( $object_type, $object_id, (int) $row['run_at_gmt'], $source );

		if ( ! $new_id ) {
			// Action Scheduler is temporarily unavailable. The row stays
			// active; the next reconciliation pass retries creation.
			return false;
		}

		// If the row moved on meanwhile, the new action finds nothing to
		// claim and completes as a no-op.
		return (bool) ScheduleStore::update( $object_type, $object_id, array(
			'state'     => ScheduleStore::QUEUED,
			'action_id' => (int) $new_id,
		), $expect );
	}

	/**
	 * Re-arm a failed occurrence with backoff.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param array  $config      Normalized config.
	 * @param int    $attempt     Retry attempt number (1-based).
	 * @param string $source      Scheduling source (posts).
	 *
	 * @return array|null Row.
	 */
	public function retry( $object_type, $object_id, array $config, $attempt, $source = '' ) {
		$attempt = max( 1, (int) $attempt );
		$backoff = min( 300 * pow( 2, $attempt - 1 ), DAY_IN_SECONDS );
		$backoff = (int) $this->do_filter( 'backoff_seconds', $backoff, $attempt, (int) $object_id );

		return $this->arm(
			ScheduleStore::sanitize_type( $object_type ),
			(int) $object_id,
			Clock::now() + $backoff,
			self::mode_for( $config ),
			$attempt,
			(string) $source
		);
	}

	/**
	 * Resolve the schedule config for an object.
	 *
	 * Posts read their config meta; rules read their row (a disabled rule
	 * resolves to the defaults, which disarm it).
	 *
	 * @since 2.1.1 Rules read RuleStore directly instead of the `revivepress/rule_schedule_config` filter.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 *
	 * @return array|null
	 */
	public function resolve_config( $object_type, $object_id ) {
		if ( 'rule' === ScheduleStore::sanitize_type( $object_type ) ) {
			$rule = RuleStore::get( (int) $object_id );

			if ( ! $rule ) {
				return null;
			}

			if ( 1 !== (int) $rule['enabled'] ) {
				return Config::defaults(); // Disabled rule → disarm.
			}

			return RuleStore::schedule_from_config( RuleStore::decode_config( $rule ) );
		}

		return Config::get( (int) $object_id );
	}

	/**
	 * Resolve the personal schedule config that governs a run of an object.
	 *
	 * A post picked by a republish rule (or by the migrated v1 global
	 * cycle) runs as an engine-internal one-shot: its own per-post config
	 * must not re-arm the row as a personal series or restore a "last
	 * status" — that config belongs to the post's own (already finished or
	 * never armed) single schedule.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param string $source      Scheduling source of the row.
	 *
	 * @return array|null Null when the run is not governed by a personal config.
	 */
	public function resolve_run_config( $object_type, $object_id, $source ) {
		$source = (string) $source;

		if ( 'post' === ScheduleStore::sanitize_type( $object_type ) && ( ScheduleStore::rule_id_from_source( $source ) || 'global' === $source ) ) {
			return null;
		}

		return $this->resolve_config( $object_type, $object_id );
	}

	/**
	 * Terminal series bookkeeping.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param array  $config      Normalized config.
	 *
	 * @return void
	 */
	private function finish_series( $object_type, $object_id, array $config ) {
		$this->do_action( 'schedule_finished', $object_type, $object_id, $config );

		if ( 'post' === $object_type ) {
			$this->restore_last_status( $object_id, $config );
		}
	}

	/**
	 * Apply a one-shot config's "after the last run, set status to" option.
	 *
	 * Runs AFTER the final republish (the legacy engine restored before
	 * executing, which could re-date an already-unpublished post).
	 *
	 * @param int   $post_id Post ID.
	 * @param array $config  Normalized config.
	 *
	 * @return void
	 */
	public function restore_last_status( $post_id, array $config ) {
		$status = isset( $config['last_status'] ) ? (string) $config['last_status'] : 'default';

		if ( 'default' === $status || ! \get_post_status_object( $status ) ) {
			return;
		}

		// Never take a post out of the Trash (or touch an unsaved one).
		$current = \get_post_status( (int) $post_id );
		if ( ! $current || in_array( $current, array( 'trash', 'auto-draft' ), true ) ) {
			return;
		}

		// This runs from Action Scheduler (no user), where kses is active:
		// re-saving the post would strip iframes/scripts from its content.
		SaveFilters::suspend( function () use ( $post_id, $status ) {
			return \wp_update_post( array(
				'ID'            => (int) $post_id,
				'post_status'   => $status,
				'page_template' => '', // Keep the stored template (see StrategyUpdate::execute()).
			) );
		} );
	}

	/**
	 * Row mode for a config.
	 *
	 * @param array $config Normalized config.
	 *
	 * @return string recurring|once
	 */
	private static function mode_for( array $config ) {
		return Config::is_recurring( $config ) ? 'recurring' : 'once';
	}

	/**
	 * Arm an engine-internal one-shot (global cycle picks, rule tick picks).
	 *
	 * These posts carry no personal schedule config; the row exists so the
	 * dedup/claim/idempotency machinery applies uniformly.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param int    $run_at_utc  UTC epoch of the run.
	 * @param string $source      Scheduling source.
	 *
	 * @return array|null Row.
	 */
	public function schedule_once( $object_type, $object_id, $run_at_utc, $source = '' ) {
		return $this->arm( ScheduleStore::sanitize_type( $object_type ), (int) $object_id, (int) $run_at_utc, 'once', 0, (string) $source );
	}

	/**
	 * Move the pending run of an armed row to another time (one occurrence).
	 *
	 * Keeps the row's mode, source, retry attempt and occurrence count, so a
	 * recurring series continues from its own anchor after the moved run:
	 * re_arm() computes the following occurrence from the recurrence config,
	 * not from this run's time. Callers validate the target time.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param int    $run_at_utc  New UTC epoch of the pending run.
	 *
	 * @return array|null Row, null when the object has no pending run.
	 */
	public function move( $object_type, $object_id, $run_at_utc ) {
		$object_type = ScheduleStore::sanitize_type( $object_type );
		$object_id   = (int) $object_id;
		$row         = ScheduleStore::row( $object_type, $object_id );

		if ( ! $row || ! in_array( $row['state'], array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED ), true ) || (int) $row['run_at_gmt'] <= 0 ) {
			return null;
		}

		return $this->arm( $object_type, $object_id, (int) $run_at_utc, (string) $row['mode'], (int) $row['attempt'], (string) $row['source'] );
	}

	/**
	 * Core arm routine (disarm-then-arm ordering).
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param int    $run_at_utc  UTC epoch of the first/next run.
	 * @param string $mode        once|recurring.
	 * @param int    $attempt     Retry attempt.
	 * @param string $source      Scheduling source (posts).
	 *
	 * @return array|null Row.
	 */
	private function arm( $object_type, $object_id, $run_at_utc, $mode, $attempt, $source ) {
		$run_at_utc = max( 1, (int) $run_at_utc );

		$row           = ScheduleStore::row( $object_type, $object_id );
		$old_action_id = ( $row && ! empty( $row['action_id'] ) ) ? (int) $row['action_id'] : 0;

		// 1. Truth first: armed, pointing at no action yet. The cancel hook
		//    observes state=active and stays a no-op.
		ScheduleStore::upsert( $object_type, $object_id, array(
			'state'      => ScheduleStore::ACTIVE,
			'mode'       => (string) $mode,
			'run_at_gmt' => $run_at_utc,
			'action_id'  => 0,
			'attempt'    => (int) $attempt,
			'source'     => (string) $source,
		) );

		// 2. Cancel stale actions (recorded pointer + same-args strays).
		if ( $old_action_id ) {
			$this->scheduler->cancel_action_id( $old_action_id );
		}
		$this->scheduler->cancel_object( $object_type, $object_id, $source );

		// 3. Create the fresh unique action (safe: no pending action with
		//    these args exists anymore). An untracked pending twin that
		//    survived the cancel (race/fallback store) is adopted instead.
		$action_id = $this->create_or_find_action( $object_type, $object_id, $run_at_utc, $source );

		if ( ! $action_id ) {
			// The identity is still held by the occurrence currently running:
			// we are re-arming this object from inside its own Action Scheduler
			// callback. The next occurrence must still be created, and a
			// non-unique insert is safe because any stale pending twin was
			// cancelled above.
			$action_id = $this->scheduler->create( $object_type, $object_id, $run_at_utc, $source, false );
		}

		if ( $action_id ) {
			// 4. Record the notification.
			return ScheduleStore::update( $object_type, $object_id, array(
				'state'     => ScheduleStore::QUEUED,
				'action_id' => (int) $action_id,
			) );
		}

		// AS unavailable: the row remains armed; the reconciler will keep
		// retrying creation until it succeeds.
		return ScheduleStore::row( $object_type, $object_id );
	}

	/**
	 * Create the unique AS action for a row, or adopt the pending one.
	 *
	 * Actions are unique-flagged, so create() returns 0 when a pending
	 * action with identical args already exists (or AS is unavailable); its
	 * ID is then looked up so the row can record it instead of a dupe.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param int    $run_at_utc  UTC epoch of the run.
	 * @param string $source      Scheduling source (posts).
	 *
	 * @return int Action ID, 0 when none could be created or found.
	 */
	private function create_or_find_action( $object_type, $object_id, $run_at_utc, $source ) {
		$action_id = $this->scheduler->create( $object_type, $object_id, $run_at_utc, $source );

		return $action_id ? $action_id : $this->scheduler->pending_action_id( $object_type, $object_id, $source );
	}
}
