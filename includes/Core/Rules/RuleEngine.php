<?php
/**
 * Rule execution engine.
 *
 * Bridges the durable schedule rows to the rules table: resolves rule
 * schedule configs for the scheduling core, runs a rule tick (claim →
 * select eligible posts → schedule per-post one-shots → bookkeeping →
 * re-arm), and cleans up when rules are deleted. Shipped in the free
 * build since the Global → Rule unification (Free = 1 rule).
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Core\Rules
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Core\Rules;

use RevivePress\Engine\Clock;
use RevivePress\Engine\DailyCounter;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Engine\ScheduleStore;
use RevivePress\Engine\Selector;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\Logger;
use RevivePress\Helpers\SettingsData;

defined( 'ABSPATH' ) || exit;

/**
 * Rule engine class.
 */
final class RuleEngine {

	use Hooker;
	use SettingsData;
	use Logger;

	/**
	 * Option: why each rule's last run picked no post, keyed by rule ID
	 * (`reason`, `at`). Not autoloaded.
	 *
	 * @since 2.1.3
	 */
	const EMPTY_RUNS_OPTION = 'rvp_rule_empty_runs';

	/**
	 * Schedule manager used to arm, re-arm and disarm rule actions.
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
	 * Register functions.
	 *
	 * @return void
	 */
	public function register() {
		$this->filter( 'revivepress/rule_selection_config', 'resolve_selection_config', 10, 2 );
		$this->action( 'revivepress/rule_deleted', 'on_rule_deleted' );
	}

	/**
	 * Supply the selection config of a rule to the Selector.
	 *
	 * @param array|null $config  Null default.
	 * @param int        $rule_id Rule ID.
	 *
	 * @return array|null
	 */
	public function resolve_selection_config( $config, $rule_id ) {
		if ( null !== $config ) {
			return $config;
		}

		$rule = RuleStore::get( (int) $rule_id );

		if ( ! $rule || 1 !== (int) $rule['enabled'] ) {
			return null;
		}

		return RuleStore::decode_config( $rule );
	}

	/**
	 * Run one rule tick.
	 *
	 * Claims the due rule action, selects eligible posts (bounded by the
	 * per-run number and the daily cap), schedules a one-shot per post with
	 * optional jitter, records the run and re-arms or finishes the series.
	 *
	 * Called by Coordinator::on_rule_tick() (Action Scheduler deliveries)
	 * and run_now().
	 *
	 * @since 2.1.1 Called directly instead of through the `revivepress/run_rule` filter.
	 *
	 * @param int $rule_id Rule ID.
	 *
	 * @return void
	 */
	public function run_rule( $rule_id ) {
		$rule_id = (int) $rule_id;
		$rule    = RuleStore::get( $rule_id );

		if ( ! $rule || 1 !== (int) $rule['enabled'] ) {
			// Disarm, or the reconciler keeps recreating the due action for a
			// rule that was deleted/disabled outside the Rules page toggle.
			if ( ! $rule ) {
				ScheduleStore::delete( 'rule', $rule_id );
			} else {
				$this->manager->disable( 'rule', $rule_id );
			}

			return; // Nothing to run.
		}

		// Atomic claim (duplicate deliveries / concurrent workers lose here).
		$row = ScheduleStore::claim( 'rule', $rule_id, Clock::now(), 15 * MINUTE_IN_SECONDS );
		if ( null === $row ) {
			return; // Already running or not due.
		}

		try {
			$this->run_claimed( $rule_id, $rule );
		} catch ( \Throwable $e ) {
			// A selection listener or third-party query hook threw: never
			// leave the rule claimed. The series moves on to its next run.
			\error_log( sprintf( 'RevivePress rule %d: %s', $rule_id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

			$schedule = RuleStore::schedule_from_config( RuleStore::decode_config( $rule ) );
			if ( Config::is_enabled( $schedule ) && Config::is_recurring( $schedule ) ) {
				$this->manager->re_arm( 'rule', $rule_id, $schedule, (int) $rule['occurrences'], 'rule' );
			} else {
				$this->manager->disable( 'rule', $rule_id );
			}
		}
	}

	/**
	 * The rule tick after its schedule row was claimed: select posts, queue
	 * them and arm the rule's next run.
	 *
	 * @since 2.1.2 Split out of run_rule().
	 *
	 * @param int   $rule_id Rule ID.
	 * @param array $rule    Rule row.
	 *
	 * @return void
	 */
	private function run_claimed( $rule_id, array $rule ) {
		// Decode the row loaded above rather than re-querying it.
		$config   = RuleStore::decode_config( $rule );
		$schedule = RuleStore::schedule_from_config( $config );

		$randomness = (int) ( isset( $config['randomness'] ) ? $config['randomness'] : 0 );
		$number     = (int) ( isset( $config['number_posts'] ) ? $config['number_posts'] : 1 );
		// Unified unlimited semantics (Global parity): 0/-1 means "all due
		// posts", bounded per tick; the queued-state exclusion in the
		// selection acts as the cursor across ticks.
		$limit = ( 0 === $number || -1 === $number ) ? 500 : max( 1, $number );

		// Per-rule daily cap (Global parity, legacy number_of_posts_day): the
		// posts this rule picked since the local midnight. Counted per pick,
		// not per schedule row: a row is also updated when yesterday's pick
		// runs after midnight, which would use up today's cap.
		$daily_cap = (int) ( isset( $config['daily_cap'] ) ? $config['daily_cap'] : 0 );
		if ( $daily_cap > 0 ) {
			$used      = DailyCounter::get( 'wpar_daily_rule_', $rule_id );
			$remaining = max( 0, $daily_cap - $used );

			if ( 0 === $remaining ) {
				// Cap reached: skip this tick but keep the series alive. A
				// one-time run has no next occurrence, so it moves to just
				// after midnight, when the count starts again.
				if ( Config::is_recurring( $schedule ) ) {
					$this->manager->re_arm( 'rule', $rule_id, $schedule, (int) $rule['occurrences'], 'rule' );
				} else {
					$this->manager->schedule_once( 'rule', $rule_id, ( new \DateTimeImmutable( 'tomorrow', \wp_timezone() ) )->getTimestamp() + MINUTE_IN_SECONDS, 'rule' );
				}

				return;
			}

			$limit = min( $limit, $remaining );
		}

		$selector = new Selector();
		// `live`: a real run (previews leave it off), so selection listeners
		// that cost something, such as AI evergreen selection, may act.
		$post_ids = $selector->select_for_rule( $rule_id, $limit, Clock::now(), array( 'live' => true ) );

		foreach ( $post_ids as $post_id ) {
			$run_at = Clock::now() + ( $randomness > 0 ? wp_rand( 0, $randomness ) : 0 );

			$this->manager->schedule_once( 'post', (int) $post_id, (int) $run_at, 'rule:' . $rule_id );

			$this->log( (int) $post_id, array(
				'timestamp' => Clock::utc_to_local( $run_at ),
				'action'    => 'cron',
				'rule_id'   => (int) $rule_id,
			) );
		}

		if ( ! empty( $post_ids ) ) {
			DailyCounter::add( 'wpar_daily_rule_', $rule_id, count( $post_ids ) );
		}

		RuleStore::mark_run( $rule_id );
		self::record_picks( $rule_id, $post_ids, $selector );

		// Recorded on the schedule row too: if this process dies before the
		// re-arm below, the reconciler finalizes the tick instead of running
		// it again (and picking another batch of posts).
		ScheduleStore::update( 'rule', $rule_id, array( 'last_run_gmt' => Clock::now() ) );

		// Next rule occurrence. Re-read the row for the occurrence count
		// mark_run() just incremented, and the schedule as it is now (the
		// rule may have been edited or deleted while this tick ran).
		$rule_row = RuleStore::get( $rule_id );
		$schedule = $rule_row ? RuleStore::schedule_from_config( RuleStore::decode_config( $rule_row ) ) : Config::defaults();

		if ( Config::is_enabled( $schedule ) && Config::is_recurring( $schedule ) ) {
			$this->manager->re_arm( 'rule', $rule_id, $schedule, $rule_row ? (int) $rule_row['occurrences'] : 0, 'rule' );
		} else {
			// One-shot rule schedule: finished.
			$this->manager->disable( 'rule', $rule_id );
		}
	}

	/**
	 * Run an enabled rule now, outside its schedule ("Run now" of the
	 * run-rule-now ability and `wp revivepress rule run`).
	 *
	 * Arms the rule's row for now and runs the rule tick (run_rule(), the
	 * path Action Scheduler deliveries take through
	 * Coordinator::on_rule_tick()), so the run claims the row,
	 * honors the daily cap, records the run and re-arms like a scheduled one.
	 * A pending run of a one-time rule schedule is kept.
	 *
	 * A run already in progress (row running, lease not expired) is left
	 * alone: re-arming it would release its claim and run the rule twice.
	 *
	 * The caller checks that the rule exists and is enabled.
	 *
	 * @since 2.1.1
	 *
	 * @param int $rule_id Rule ID.
	 *
	 * @return array{ran: bool, queued: array[], reason: string} `queued`: the
	 *         post rows this run armed (ScheduleStore rows). `reason` when the
	 *         rule did not run: `running` (another run holds the rule) or
	 *         `skipped` (daily cap reached, or the claim was lost).
	 */
	public static function run_now( $rule_id ) {
		$rule_id  = (int) $rule_id;
		$rule     = RuleStore::get( $rule_id );
		$before   = $rule ? (int) $rule['occurrences'] : 0;
		$schedule = $rule ? RuleStore::schedule_from_config( RuleStore::decode_config( $rule ) ) : Config::defaults();
		$previous = ScheduleStore::row( 'rule', $rule_id );
		$start    = Clock::now();

		if ( $previous && ScheduleStore::RUNNING === $previous['state'] && (int) $previous['lease_gmt'] > $start ) {
			return array(
				'ran'    => false,
				'queued' => array(),
				'reason' => 'running',
			);
		}

		$pending = $previous
			&& \in_array( $previous['state'], array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED ), true )
			&& $previous['run_at_gmt'] > $start;

		$manager = new Manager();
		$manager->schedule_once( 'rule', $rule_id, $start, 'rule' );

		( new self() )->run_rule( $rule_id );

		// A one-shot rule schedule is finished by the tick; keep the run the
		// user had already scheduled.
		if ( $pending && ! Config::is_recurring( $schedule ) ) {
			$manager->schedule_once( 'rule', $rule_id, (int) $previous['run_at_gmt'], 'rule' );
		}

		$after = RuleStore::get( $rule_id );
		$ran   = $after && (int) $after['occurrences'] > $before;

		return array(
			'ran'    => $ran,
			'queued' => $ran ? ScheduleStore::list_rows( 'post', array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING ), 1000, 'rule:' . $rule_id, $start ) : array(),
			'reason' => $ran ? '' : 'skipped',
		);
	}

	/**
	 * Remember why a run picked no post, for the rule's card; a run that
	 * picked posts clears it.
	 *
	 * @since 2.1.3
	 *
	 * @param int      $rule_id  Rule ID.
	 * @param int[]    $post_ids Posts the run picked.
	 * @param Selector $selector Selector of the run.
	 *
	 * @return void
	 */
	private static function record_picks( $rule_id, array $post_ids, Selector $selector ) {
		$empty = \get_option( self::EMPTY_RUNS_OPTION, array() );
		$empty = \is_array( $empty ) ? $empty : array();

		if ( ! empty( $post_ids ) ) {
			if ( isset( $empty[ $rule_id ] ) ) {
				unset( $empty[ $rule_id ] );
				\update_option( self::EMPTY_RUNS_OPTION, $empty, false );
			}

			return;
		}

		$empty[ $rule_id ] = array(
			'reason' => $selector->explain_empty( $rule_id, Clock::now() ),
			'at'     => Clock::now(),
		);
		\update_option( self::EMPTY_RUNS_OPTION, $empty, false );
	}

	/**
	 * Why the rule's last run picked no post: a reason key of
	 * Selector::explain_empty(). '' when it picked posts, has not run, or
	 * was edited since (the reason may no longer hold).
	 *
	 * @since 2.1.3
	 *
	 * @param array $rule Rule row.
	 *
	 * @return string
	 */
	public static function empty_reason( array $rule ) {
		$empty = \get_option( self::EMPTY_RUNS_OPTION, array() );
		$id    = isset( $rule['rule_id'] ) ? (int) $rule['rule_id'] : 0;

		if ( ! \is_array( $empty ) || ! isset( $empty[ $id ]['reason'], $empty[ $id ]['at'] ) ) {
			return '';
		}
		if ( (int) $empty[ $id ]['at'] < (int) ( isset( $rule['updated_gmt'] ) ? $rule['updated_gmt'] : 0 ) ) {
			return '';
		}

		return (string) $empty[ $id ]['reason'];
	}

	/**
	 * Clean up everything for a deleted rule.
	 *
	 * @param int $rule_id Rule ID.
	 *
	 * @return void
	 */
	public function on_rule_deleted( $rule_id ) {
		$rule_id = (int) $rule_id;

		$this->manager->disable( 'rule', $rule_id );
		ScheduleStore::delete( 'rule', $rule_id );
		\delete_option( Selector::CYCLE_OPTION . $rule_id );
		DailyCounter::forget( $rule_id );

		$empty = \get_option( self::EMPTY_RUNS_OPTION, array() );
		if ( \is_array( $empty ) && isset( $empty[ $rule_id ] ) ) {
			unset( $empty[ $rule_id ] );
			\update_option( self::EMPTY_RUNS_OPTION, $empty, false );
		}
	}
}
