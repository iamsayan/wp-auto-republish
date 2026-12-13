<?php
/**
 * Ability: one-call snapshot of RevivePress on this site.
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
use RevivePress\Engine\ScheduleStore;

defined( 'ABSPATH' ) || exit;

/**
 * Site overview.
 */
final class SiteOverview extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'site-overview';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'RevivePress overview', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Snapshot of RevivePress on this site: edition (free/premium) and rule limit, current site time and timezone, '
			. 'how many republish rules exist and are enabled, the next rule run, how many post republishes are pending and when the next one is, '
			. 'how many posts were republished in the last 7 days, and whether the background engine is healthy. '
			. 'Call this first to orient yourself before using the other RevivePress abilities. Takes no input. Dates are ISO 8601 in the site timezone.';
	}

	/**
	 * Input schema: none (defaults to `{}` so a call without input works).
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema( array() );
	}

	/**
	 * Output schema.
	 *
	 * @return array
	 */
	public function output_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'edition'     => array( 'type' => 'string', 'enum' => array( 'free', 'premium' ) ),
				'version'     => array( 'type' => 'string' ),
				'site_time'   => array( 'type' => 'string' ),
				'timezone'    => array( 'type' => 'string' ),
				'rules'       => array( 'type' => 'object' ),
				'republishes' => array( 'type' => 'object' ),
				'engine'      => array( 'type' => 'object' ),
			),
		);
	}

	/**
	 * Run.
	 *
	 * @param array $input Input.
	 *
	 * @return array
	 */
	protected function run( array $input ) {
		$rules   = RuleStore::all( false, 200 );
		$enabled = 0;

		foreach ( $rules as $rule ) {
			if ( 1 === (int) $rule['enabled'] ) {
				++$enabled;
			}
		}

		$pending_states = array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING );

		$next_rule = null;
		foreach ( ScheduleStore::rows( 'rule', $pending_states, 200 ) as $row ) {
			if ( $row['run_at_gmt'] > 0 && ( null === $next_rule || $row['run_at_gmt'] < $next_rule['run_at_gmt'] ) ) {
				$next_rule = $row;
			}
		}

		$post_rows = ScheduleStore::rows( 'post', $pending_states, 1000 );
		$next_post = null;
		foreach ( $post_rows as $row ) {
			if ( $row['run_at_gmt'] > 0 && ( null === $next_post || $row['run_at_gmt'] < $next_post['run_at_gmt'] ) ) {
				$next_post = $row;
			}
		}

		$limit = RuleStore::rule_limit();

		return array(
			'edition'     => Support::is_premium() ? 'premium' : 'free',
			'version'     => \defined( 'REVIVEPRESS_VERSION' ) ? (string) REVIVEPRESS_VERSION : '',
			'site_time'   => self::iso( Clock::now() ),
			'timezone'    => \wp_timezone_string(),
			'rules'       => array(
				'total'      => \count( $rules ),
				'enabled'    => $enabled,
				'limit'      => 0 === $limit ? null : $limit,
				'can_create' => RuleStore::can_create_rules(),
				'next_run'   => $next_rule ? array(
					'rule'   => Helpers::source_info( 'rule:' . (int) $next_rule['object_id'] ),
					'run_at' => self::iso( $next_rule['run_at_gmt'] ),
				) : null,
			),
			'republishes' => array(
				'pending'        => \count( $post_rows ),
				'next'           => $next_post ? $this->next_post( $next_post ) : null,
				'last_7_days'    => $this->recent_count( 7 ),
				'failed_pending' => \count( ScheduleStore::rows( 'post', array( ScheduleStore::FAILED ), 1000 ) ),
			),
			'engine'      => array(
				'durable_engine'   => Coordinator::v2_enabled(),
				'action_scheduler' => \function_exists( 'as_schedule_single_action' ),
				'overdue'          => \count( ScheduleStore::due( Clock::now() - 10 * MINUTE_IN_SECONDS, 100 ) ),
				'hint'             => 'Use revivepress/diagnostics for details when overdue > 0.',
			),
		);
	}

	/**
	 * Next pending post republish.
	 *
	 * @param array $row Schedule row.
	 *
	 * @return array
	 */
	private function next_post( array $row ) {
		$post = \get_post( (int) $row['object_id'] );

		return array(
			'post_id' => (int) $row['object_id'],
			'title'   => $post ? \html_entity_decode( \get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) : null,
			'run_at'  => self::iso( $row['run_at_gmt'] ),
			'source'  => Helpers::source_info( $row['source'] ),
		);
	}

	/**
	 * Posts republished (re-dated) within the last N days.
	 *
	 * @param int $days Days.
	 *
	 * @return int
	 */
	private function recent_count( $days ) {
		$query = new \WP_Query(
			array(
				'post_type'      => 'any',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_wpar_original_pub_date',
						'compare' => 'EXISTS',
					),
				),
				'date_query'     => array(
					array(
						'column' => 'post_date_gmt',
						'after'  => \gmdate( 'Y-m-d H:i:s', Clock::now() - (int) $days * DAY_IN_SECONDS ),
					),
				),
			)
		);

		return (int) $query->found_posts;
	}
}
