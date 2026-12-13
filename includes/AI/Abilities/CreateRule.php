<?php
/**
 * Ability: create a republish rule.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\AI\Support;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Create rule.
 */
final class CreateRule extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'create-rule';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Create republish rule', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		$text = 'Creates a republish rule: on its schedule the rule picks eligible old posts and republishes them (moves them back to the top with a fresh date). '
			. 'Give it a name, the posts to pick (post_types — default ["post"] —, age_min such as "6m", term filters "taxonomy|term_id", order, …) and a schedule '
			. '(e.g. {"mode":"recurring","repeats":"daily","every":1,"at_time":"09:00"}; times are site-local; a recurring schedule without start_date starts today). '
			. 'Without a schedule the rule never runs. The rule is enabled by default and armed immediately. '
			. 'Check the schedule first with preview-rule-schedule and the picks with find-stale-posts. Returns the saved rule, its next run (ISO 8601, site timezone) and schedule warnings.';

		if ( ! Support::is_premium() ) {
			$text .= ' The free version allows exactly one rule (check can_create in list-rules) and republishes one post per run.';
		}

		return $text;
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		$properties = array(
			'name'    => array(
				'type'        => 'string',
				'minLength'   => 1,
				'maxLength'   => 190,
				'description' => 'Rule name shown in the admin.',
			),
			'enabled' => array(
				'type'        => 'boolean',
				'default'     => true,
				'description' => 'Start enabled (armed now) or paused.',
			),
		);

		$properties             = \array_merge( $properties, Helpers::rule_properties() );
		$properties['schedule'] = Helpers::schedule_schema();

		return Helpers::object_schema( $properties, array( 'name' ) );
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
	 * Each call creates another rule.
	 *
	 * @return bool
	 */
	public function is_idempotent() {
		return false;
	}

	/**
	 * Run: mirrors RulesPage::persist() for a new rule.
	 *
	 * @param array $input Input.
	 *
	 * @return array|\WP_Error
	 */
	protected function run( array $input ) {
		$name = RuleStore::sanitize_name( isset( $input['name'] ) ? $input['name'] : '' );
		if ( '' === $name ) {
			return self::error( 'rule_name', \__( 'Please give this rule a name before saving.', 'wp-auto-republish' ) );
		}

		// License limit (Free = 1 rule, Premium = unlimited).
		if ( ! RuleStore::can_create_rules() ) {
			return self::error( 'rule_limit', \__( 'The free version allows exactly one Republish Rule. Upgrade to Premium to create unlimited rules.', 'wp-auto-republish' ), 403 );
		}

		$valid = Helpers::check_post_types( $input );
		if ( \is_wp_error( $valid ) ) {
			return $valid;
		}

		if ( ! isset( $input['post_types'] ) ) {
			$input['post_types'] = array( 'post' );
		}

		$enabled = ! isset( $input['enabled'] ) || (bool) $input['enabled'];
		$config  = Helpers::config_from_input( $input, Helpers::default_config() );

		$rule_id = RuleStore::create( $name, $config, $enabled );
		if ( ! $rule_id ) {
			return self::error( 'rule_save_failed', \__( 'The rule could not be saved.', 'wp-auto-republish' ), 500 );
		}

		// Arm the rule's durable schedule (same as the rule builder).
		$manager = new Manager();
		if ( $enabled && Config::is_enabled( $config['schedule'] ) ) {
			$manager->enable( 'rule', $rule_id, $config['schedule'], 'rule' );
		} else {
			$manager->disable( 'rule', $rule_id );
		}

		$rule    = RuleStore::get( $rule_id );
		$preview = Helpers::preview_schedule( $config['schedule'], 3 );

		return array(
			'rule'     => Helpers::rule_payload( $rule, true ),
			'warnings' => $preview['warnings'],
		);
	}
}
