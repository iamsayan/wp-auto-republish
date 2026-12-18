<?php
/**
 * Ability: health checks of the republish engine.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\AI\Support;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\Clock;
use RevivePress\Engine\Coordinator;
use RevivePress\Engine\Migration;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\ScheduleStore;
use RevivePress\Engine\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Diagnostics.
 */
final class Diagnostics extends Ability {

	/**
	 * A run this late (seconds) counts as overdue.
	 */
	const OVERDUE_AFTER = 600;

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'diagnostics';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'RevivePress diagnostics', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Read-only health check of the republish engine. Returns `checks` (each with id, status ok|warning|error, a plain-language message and, when relevant, a fix hint) '
			. 'covering: background processing (Action Scheduler, WP-Cron, the recurring engine tick), overdue or stuck republishes, failed republishes, '
			. 'enabled rules that have no upcoming run or select no post types, and the data migration; plus `environment` facts (versions, timezone, edition). '
			. 'Use when the user asks why posts are not being republished. Takes no input.';
	}

	/**
	 * Input schema: none.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema( array() );
	}

	/**
	 * Run.
	 *
	 * @param array $input Input.
	 *
	 * @return array
	 */
	protected function run( array $input ) {
		$now    = Clock::now();
		$checks = array();

		// Background processing.
		$has_as   = \function_exists( 'as_schedule_single_action' ) && \class_exists( '\ActionScheduler' );
		$checks[] = $has_as
			? self::check( 'action_scheduler', 'ok', 'Action Scheduler is available.' )
			: self::check( 'action_scheduler', 'error', 'Action Scheduler is not loaded, so nothing can be republished in the background.', 'Reinstall RevivePress or check for a plugin conflict.' );

		$checks[] = Coordinator::v2_enabled()
			? self::check( 'engine', 'ok', 'The durable republish engine is active.' )
			: self::check( 'engine', 'warning', 'The schedule data migration has not finished yet; the engine takes over when it completes.', 'Keep the site receiving traffic or run WP-Cron so the migration batches can run.' );

		if ( $has_as ) {
			$tick     = \as_next_scheduled_action( Scheduler::HOOK_TICK, array(), Scheduler::GROUP );
			$checks[] = $tick
				? self::check( 'engine_tick', 'ok', 'The recurring engine tick is scheduled.' )
				: self::check( 'engine_tick', 'warning', 'The recurring engine tick is not scheduled; it is recreated on the next page load.', 'Load any admin page once.' );

			$late = \as_get_scheduled_actions(
				array(
					'group'        => Scheduler::GROUP,
					'status'       => \ActionScheduler_Store::STATUS_PENDING,
					'date'         => \gmdate( 'Y-m-d H:i:s', $now - self::OVERDUE_AFTER ),
					'date_compare' => '<=',
					'per_page'     => 100,
				),
				'ids'
			);
			$late = \is_array( $late ) ? \count( $late ) : 0;

			$checks[] = 0 === $late
				? self::check( 'queue_runner', 'ok', 'No RevivePress background task is waiting past its due time.' )
				: self::check(
					'queue_runner',
					'error',
					\sprintf( '%d RevivePress background task(s) are more than 10 minutes overdue: the background queue is not running.', $late ),
					( \defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON )
						? 'DISABLE_WP_CRON is set: make sure a real server cron calls wp-cron.php every few minutes.'
						: 'The site needs regular visits for WP-Cron to run; set up a server cron that calls wp-cron.php.'
				);
		}

		// Engine rows.
		$overdue  = ScheduleStore::due( $now - self::OVERDUE_AFTER, 100 );
		$checks[] = empty( $overdue )
			? self::check( 'overdue', 'ok', 'No republish is overdue.' )
			: self::check( 'overdue', 'warning', \sprintf( '%d scheduled republish(es) or rule run(s) are more than 10 minutes overdue.', \count( $overdue ) ), 'They catch up automatically once the background queue runs.' );

		$stale    = ScheduleStore::stale_running( $now, 100 );
		$checks[] = empty( $stale )
			? self::check( 'stuck', 'ok', 'No republish is stuck mid-run.' )
			: self::check( 'stuck', 'warning', \sprintf( '%d republish(es) stopped mid-run (worker crash or timeout); they are retried automatically.', \count( $stale ) ) );

		$failed   = ScheduleStore::rows( 'post', array( ScheduleStore::FAILED ), 100 );
		$checks[] = empty( $failed )
			? self::check( 'failed', 'ok', 'No republish has failed permanently.' )
			: self::check( 'failed', 'warning', \sprintf( '%d post(s) failed to republish after all retries (post IDs: %s).', \count( $failed ), \implode( ', ', \array_slice( \wp_list_pluck( $failed, 'object_id' ), 0, 20 ) ) ), 'Check get-post-republish-info for those posts.' );

		// Rules.
		$rules = RuleStore::all( true, 200 );
		if ( empty( $rules ) ) {
			$checks[] = self::check( 'rules', 'warning', 'No rule is enabled, so nothing is republished automatically.', 'Create or enable a rule.' );
		}

		foreach ( $rules as $rule ) {
			$config   = RuleStore::decode_config( $rule );
			$schedule = RuleStore::schedule_from_config( $config );
			$label    = \sprintf( 'Rule #%d "%s"', (int) $rule['rule_id'], $rule['name'] );
			$row      = ScheduleStore::row( 'rule', (int) $rule['rule_id'] );
			$armed    = $row && \in_array( $row['state'], array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING ), true ) && $row['run_at_gmt'] > 0;

			if ( empty( $config['post_types'] ) ) {
				$checks[] = self::check( 'rule_' . (int) $rule['rule_id'] . '_post_types', 'error', $label . ' has no post types selected, so it never picks a post.', 'Set post_types with update-rule.' );
			}

			if ( ! Config::is_enabled( $schedule ) ) {
				$checks[] = self::check( 'rule_' . (int) $rule['rule_id'] . '_schedule', 'warning', $label . ' is enabled but its schedule is off.', 'Give it a schedule with update-rule.' );
			} elseif ( ! $armed ) {
				$checks[] = self::check( 'rule_' . (int) $rule['rule_id'] . '_schedule', 'warning', $label . ' has no upcoming run (the schedule may have finished or be invalid).', 'Check it with preview-rule-schedule, then save it again with update-rule.' );
			}
		}

		// Migration.
		$migration = (string) \get_option( Migration::STATE_OPTION, '' );
		if ( 'ready' !== $migration ) {
			$checks[] = self::check( 'migration', 'warning', 'Schedule data from an older RevivePress version is still being migrated.' );
		}

		$summary = array( 'ok' => 0, 'warning' => 0, 'error' => 0 );
		foreach ( $checks as $check ) {
			++$summary[ $check['status'] ];
		}

		return array(
			'status'      => $summary['error'] > 0 ? 'error' : ( $summary['warning'] > 0 ? 'warning' : 'ok' ),
			'summary'     => $summary,
			'checks'      => $checks,
			'environment' => array(
				'plugin_version'   => \defined( 'REVIVEPRESS_VERSION' ) ? (string) REVIVEPRESS_VERSION : '',
				'edition'          => Support::is_premium() ? 'premium' : 'free',
				'wordpress'        => \get_bloginfo( 'version' ),
				'php'              => PHP_VERSION,
				'timezone'         => \wp_timezone_string(),
				'site_time'        => Helpers::iso( $now ),
				'wp_cron_disabled' => \defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			),
		);
	}

	/**
	 * One check entry.
	 *
	 * @param string $id      Check ID.
	 * @param string $status  ok|warning|error.
	 * @param string $message Message.
	 * @param string $fix     Optional fix hint.
	 *
	 * @return array
	 */
	private static function check( $id, $status, $message, $fix = '' ) {
		$check = array(
			'id'      => $id,
			'status'  => $status,
			'message' => $message,
		);

		if ( '' !== $fix ) {
			$check['fix'] = $fix;
		}

		return $check;
	}
}
