<?php
/**
 * Ability: dry-run a schedule.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\Schedule\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Preview a rule schedule without saving.
 */
final class PreviewRuleSchedule extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'preview-rule-schedule';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Preview a rule schedule', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Validates a schedule and lists its next run times without saving anything (the same check as the rule builder\'s live preview). '
			. 'Pass `schedule` alone to test a new schedule, `rule_id` alone to preview a stored rule, or both to see how the given schedule keys would change that rule. '
			. 'Returns valid (true when it will produce runs), a human summary, warnings to fix, and next_runs as ISO 8601 in the site timezone. '
			. 'Schedule dates/times you pass are site-local wall time. Use before create-rule / update-rule.';
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema(
			array(
				'rule_id'  => Helpers::id_schema( 'Stored rule to start from (optional).' ),
				'schedule' => Helpers::schedule_schema(),
				'count'    => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => 20,
					'default'     => 5,
					'description' => 'Number of upcoming runs to list.',
				),
			)
		);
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
				'valid'     => array( 'type' => 'boolean' ),
				'summary'   => array( 'type' => 'string' ),
				'warnings'  => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'next_runs' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'schedule'  => array( 'type' => 'object' ),
			),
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
		$has_rule     = ! empty( $input['rule_id'] );
		$has_schedule = isset( $input['schedule'] ) && \is_array( $input['schedule'] );

		if ( ! $has_rule && ! $has_schedule ) {
			return self::error( 'missing_schedule', \__( 'Pass a schedule, a rule_id, or both.', 'wp-auto-republish' ) );
		}

		$base = Config::defaults();

		if ( $has_rule ) {
			$rule = RuleStore::get( (int) $input['rule_id'] );
			if ( ! $rule ) {
				return self::error( 'rule_not_found', \__( 'Rule not found.', 'wp-auto-republish' ), 404 );
			}

			$base = RuleStore::schedule_from_config( RuleStore::decode_config( $rule ) );
		}

		$schedule = $has_schedule ? Helpers::schedule_from_input( $input['schedule'], $base ) : $base;
		$preview  = Helpers::preview_schedule( $schedule, isset( $input['count'] ) ? (int) $input['count'] : 5 );

		$schema_keys         = \array_keys( Helpers::schedule_schema()['properties'] );
		$preview['schedule'] = \array_intersect_key( $schedule, \array_flip( $schema_keys ) );

		return $preview;
	}
}
