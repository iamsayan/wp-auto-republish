<?php
/**
 * Ability: pending republishes, soonest first.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Engine\ScheduleStore;

defined( 'ABSPATH' ) || exit;

/**
 * List upcoming republishes.
 */
final class ListUpcomingRepublishes extends Ability {

	/**
	 * Schedule rows scanned per call (the store is read in id order, then
	 * sorted by run time here).
	 */
	const SCAN = 1000;

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'list-upcoming-republishes';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'List upcoming republishes', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Lists posts that are queued to be republished, soonest first: post id/title/type/URLs, run_at (ISO 8601, site timezone), '
			. 'engine state (active/queued/running) and who scheduled it (a rule, the post\'s own schedule, …). '
			. 'Also lists the upcoming rule runs (when each enabled rule will next pick posts) unless include_rule_runs is false. '
			. 'Filter with post_type, rule_id or before (date-time; no offset = site-local time).';
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema(
			array(
				'limit'             => Helpers::limit_schema( 20, 100 ),
				'post_type'         => array(
					'type'        => 'string',
					'maxLength'   => 20,
					'description' => 'Only this post type.',
				),
				'rule_id'           => Helpers::id_schema( 'Only posts queued by this rule.' ),
				'before'            => Helpers::datetime_schema( 'Only runs at or before this date-time.' ),
				'include_rule_runs' => array(
					'type'        => 'boolean',
					'default'     => true,
					'description' => 'Also list the next run of each armed rule.',
				),
			)
		);
	}

	/**
	 * Run.
	 *
	 * @param array $input Input.
	 *
	 * @return array|\WP_Error
	 */
	protected function run( array $input ) {
		$limit  = isset( $input['limit'] ) ? (int) $input['limit'] : 20;
		$before = null;

		if ( ! empty( $input['before'] ) ) {
			$before = Helpers::to_utc( $input['before'] );
			if ( null === $before ) {
				return self::error( 'invalid_date', \__( 'Could not parse "before".', 'wp-auto-republish' ) );
			}
		}

		$states = array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING );
		$rows    = ScheduleStore::rows( 'post', $states, self::SCAN );
		$scanned = \count( $rows );
		$source  = empty( $input['rule_id'] ) ? null : 'rule:' . (int) $input['rule_id'];

		$rows = \array_filter(
			$rows,
			function ( $row ) use ( $before, $source ) {
				return $row['run_at_gmt'] > 0
					&& ( null === $before || $row['run_at_gmt'] <= $before )
					&& ( null === $source || $row['source'] === $source );
			}
		);

		\usort(
			$rows,
			function ( $a, $b ) {
				return $a['run_at_gmt'] - $b['run_at_gmt'];
			}
		);

		$items = array();
		$total = 0;
		foreach ( $rows as $row ) {
			$post = \get_post( (int) $row['object_id'] );
			if ( ! $post || ( ! empty( $input['post_type'] ) && $post->post_type !== $input['post_type'] ) ) {
				continue;
			}

			++$total;
			if ( \count( $items ) >= $limit ) {
				continue;
			}

			$items[] = array(
				'post'   => self::post_summary( $post ),
				'run_at' => self::iso( $row['run_at_gmt'] ),
				'state'  => (string) $row['state'],
				'source' => Helpers::source_info( $row['source'] ),
			);
		}

		$out = array(
			'republishes' => $items,
			'total'       => $total,
			'truncated'   => $scanned >= self::SCAN,
		);

		if ( ! isset( $input['include_rule_runs'] ) || $input['include_rule_runs'] ) {
			$rule_rows = \array_filter(
				ScheduleStore::rows( 'rule', $states, 200 ),
				function ( $row ) use ( $before, $input ) {
					return $row['run_at_gmt'] > 0
						&& ( null === $before || $row['run_at_gmt'] <= $before )
						&& ( empty( $input['rule_id'] ) || (int) $row['object_id'] === (int) $input['rule_id'] );
				}
			);

			\usort(
				$rule_rows,
				function ( $a, $b ) {
					return $a['run_at_gmt'] - $b['run_at_gmt'];
				}
			);

			$out['rule_runs'] = \array_values(
				\array_map(
					function ( $row ) {
						return array(
							'rule'   => Helpers::source_info( 'rule:' . (int) $row['object_id'] ),
							'run_at' => self::iso( $row['run_at_gmt'] ),
							'state'  => (string) $row['state'],
						);
					},
					$rule_rows
				)
			);
		}

		return $out;
	}
}
