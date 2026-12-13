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
		$this->filter( 'revivepress/rule_schedule_config', 'resolve_schedule_config', 10, 2 );
		$this->filter( 'revivepress/rule_selection_config', 'resolve_selection_config', 10, 2 );
		$this->filter( 'revivepress/run_rule', 'run_rule', 10, 2 );
		$this->action( 'revivepress/rule_deleted', 'on_rule_deleted' );
	}

	/**
	 * Supply the schedule config of a rule to the scheduling core.
	 *
	 * @param array|null $config  Null default.
	 * @param int        $rule_id Rule ID.
	 *
	 * @return array|null
	 */
	public function resolve_schedule_config( $config, $rule_id ) {
		if ( null !== $config ) {
			return $config;
		}

		$rule = RuleStore::get( (int) $rule_id );

		if ( ! $rule ) {
			return $config;
		}

		if ( 1 !== (int) $rule['enabled'] ) {
			return Config::defaults(); // Disabled rule → disarm.
		}

		return RuleStore::schedule_from_config( RuleStore::decode_config( $rule ) );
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
	 * @param bool $handled Whether a previous listener handled the tick.
	 * @param int  $rule_id Rule ID.
	 *
	 * @return bool True when the tick was handled.
	 */
	public function run_rule( $handled, $rule_id ) {
		if ( $handled ) {
			return $handled;
		}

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

			return true; // Consumed: nothing to run.
		}

		// Atomic claim (duplicate deliveries / concurrent workers lose here).
		$row = ScheduleStore::claim( 'rule', $rule_id, Clock::now(), 15 * MINUTE_IN_SECONDS );
		if ( null === $row ) {
			return true; // Already running or not due.
		}

		// Decode the row loaded above rather than re-querying it.
		$config   = RuleStore::decode_config( $rule );
		$schedule = RuleStore::schedule_from_config( $config );

		$randomness = (int) ( isset( $config['randomness'] ) ? $config['randomness'] : 0 );
		$number     = (int) ( isset( $config['number_posts'] ) ? $config['number_posts'] : 1 );
		// Unified unlimited semantics (Global parity): 0/-1 means "all due
		// posts", bounded per tick; the queued-state exclusion in the
		// selection acts as the cursor across ticks.
		$limit = ( 0 === $number || -1 === $number ) ? 500 : max( 1, $number );

		// Per-rule daily cap (Global parity, legacy number_of_posts_day):
		// counts posts this rule has scheduled or run since the local midnight.
		// count_scheduled_since() counts rows, so a post the rule picks a
		// second time the same day (one row, re-armed) only counted once and a
		// rule with fewer eligible posts than its cap never reached it. The
		// per-day pick counter below closes that gap.
		$picks_key = 'wpar_daily_rule_' . $rule_id . '_' . Clock::utc_to_local( Clock::now(), 'Ymd' );
		$daily_cap = (int) ( isset( $config['daily_cap'] ) ? $config['daily_cap'] : 0 );
		if ( $daily_cap > 0 ) {
			$day_start = Clock::local_to_utc( Clock::utc_to_local( Clock::now(), 'Y-m-d' ) . ' 00:00:00' );
			$used      = max(
				ScheduleStore::count_scheduled_since( 'rule:' . $rule_id, (int) $day_start ),
				(int) \get_transient( $picks_key )
			);
			$remaining = max( 0, $daily_cap - $used );

			if ( 0 === $remaining ) {
				// Cap reached: skip this tick but keep the series alive.
				$this->manager->re_arm( 'rule', $rule_id, $schedule, (int) $rule['occurrences'], 'rule' );

				return true;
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
			\set_transient( $picks_key, (int) \get_transient( $picks_key ) + count( $post_ids ), 2 * DAY_IN_SECONDS );
		}

		RuleStore::mark_run( $rule_id );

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

		return true;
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
	}
}
