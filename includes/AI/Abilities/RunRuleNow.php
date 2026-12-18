<?php
/**
 * Ability: run a republish rule immediately.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Core\Rules\RuleEngine;
use RevivePress\Core\Rules\RuleStore;

defined( 'ABSPATH' ) || exit;

/**
 * Run rule now.
 */
final class RunRuleNow extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'run-rule-now';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Run a rule now', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Runs an enabled republish rule right now instead of waiting for its next scheduled run: the rule picks its eligible posts (same limits as a scheduled run, '
			. 'including posts per run and the daily cap) and queues them for republishing at once (spread over the rule\'s randomness window, if any). '
			. 'The republish itself is done by the background queue, usually within a minute. A recurring schedule keeps its next regular run; '
			. 'a one-time schedule keeps its pending run. Counts as one run of the rule. '
			. 'Pass dry_run: true to only see which posts would be picked, without changing anything. '
			. 'Returns the queued posts with run_at (ISO 8601, site timezone) and the rule\'s next run.';
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema(
			array(
				'rule_id' => Helpers::id_schema( 'Rule ID (from list-rules). The rule must be enabled.' ),
				'dry_run' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Only list the posts that would be picked.',
				),
			),
			array( 'rule_id' )
		);
	}

	/**
	 * Write ability.
	 *
	 * @return bool
	 */
	public function is_readonly() {
		return false;
	}

	/**
	 * Each call is another run.
	 *
	 * @return bool
	 */
	public function is_idempotent() {
		return false;
	}

	/**
	 * Run: arm the rule's row for "now" and run the engine's own rule tick
	 * (RuleEngine::run_now(), the path Action Scheduler deliveries take
	 * through Coordinator::on_rule_tick()).
	 *
	 * @param array $input Input.
	 *
	 * @return array|\WP_Error
	 */
	protected function run( array $input ) {
		$rule_id = (int) $input['rule_id'];
		$rule    = RuleStore::get( $rule_id );
		if ( ! $rule ) {
			return self::error( 'rule_not_found', \__( 'Rule not found.', 'wp-auto-republish' ), 404 );
		}

		if ( 1 !== (int) $rule['enabled'] ) {
			return self::error( 'rule_disabled', \__( 'The rule is disabled. Enable it first (set-rule-enabled).', 'wp-auto-republish' ), 409 );
		}

		$config = RuleStore::sanitize_config( RuleStore::decode_config( $rule ) );
		if ( empty( $config['post_types'] ) ) {
			return self::error( 'rule_no_post_types', \__( 'The rule has no post types selected, so it cannot pick any post.', 'wp-auto-republish' ), 409 );
		}

		if ( ! empty( $input['dry_run'] ) ) {
			$number = (int) $config['number_posts'];
			$limit  = $number <= 0 ? 50 : \min( 50, $number );
			$posts  = array();

			foreach ( Helpers::select_posts( $config, $limit, $rule_id ) as $post_id ) {
				$post = \get_post( $post_id );
				if ( $post ) {
					$posts[] = self::post_summary( $post );
				}
			}

			return array(
				'dry_run' => true,
				'posts'   => $posts,
				'note'    => 'Nothing was changed. The daily cap, if any, is applied only on a real run.',
			);
		}

		// Shared with `wp revivepress rule run`.
		$result = RuleEngine::run_now( $rule_id );
		$after  = RuleStore::get( $rule_id );
		$ran    = $result['ran'];

		$queued = array();
		foreach ( $result['queued'] as $row ) {
			$post = \get_post( (int) $row['object_id'] );
			if ( $post ) {
				$queued[] = array(
					'post'   => self::post_summary( $post ),
					'run_at' => Helpers::iso( $row['run_at_gmt'] ),
				);
			}
		}

		$out = array(
			'ran'      => $ran,
			'queued'   => $queued,
			'next_run' => $after ? Helpers::rule_payload( $after )['next_run'] : null,
		);

		if ( ! $ran ) {
			$reason = isset( $result['reason'] ) ? (string) $result['reason'] : '';
			if ( 'running' === $reason ) {
				$out['note'] = 'The rule did not run: another run of it is in progress. Try again in a few minutes.';
			} else {
				$out['note'] = 'The rule did not run: its daily cap is reached or another run claimed it first.';
			}
		} elseif ( empty( $queued ) ) {
			$out['note'] = 'The rule ran but found no eligible post (all are too new, excluded, or already queued). Try find-stale-posts with this rule_id.';
		}

		return $out;
	}
}
