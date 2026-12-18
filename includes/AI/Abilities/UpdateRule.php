<?php
/**
 * Ability: change a republish rule.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Update rule.
 */
final class UpdateRule extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'update-rule';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Update republish rule', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Changes an existing republish rule. Only the fields you pass change (partial update); inside `schedule`, only the keys you pass change too. '
			. 'Field names and formats are the same as create-rule and as the `config` returned by get-rule. Lists (post_types, taxonomies, include_ids, …) are replaced, not merged. '
			. 'Saving re-arms the rule: its next run is recomputed from the (new) schedule. Returns the saved rule with its next run (ISO 8601, site timezone) and schedule warnings.';
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		$properties = array(
			'rule_id' => Helpers::id_schema( 'Rule ID (from list-rules).' ),
			'name'    => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 190,
			),
			'enabled' => array(
				'type'        => 'boolean',
				'description' => 'Enable (arm) or pause the rule. Omit to keep the current state.',
			),
		);

		$properties             = \array_merge( $properties, Helpers::rule_properties() );
		$properties['schedule'] = Helpers::schedule_schema();

		return Helpers::object_schema( $properties, array( 'rule_id' ) );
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
	 * Re-sending the same changes leaves the rule as it is.
	 *
	 * @return bool
	 */
	public function is_idempotent() {
		return true;
	}

	/**
	 * Run: mirrors RulesPage::persist() for an existing rule.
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

		$fields = array();

		if ( isset( $input['name'] ) ) {
			$name = RuleStore::sanitize_name( $input['name'] );
			if ( '' === $name ) {
				return self::error( 'rule_name', \__( 'Please give this rule a name before saving.', 'wp-auto-republish' ) );
			}
			$fields['name'] = $name;
		}

		$valid = Helpers::check_post_types( $input );
		if ( \is_wp_error( $valid ) ) {
			return $valid;
		}

		$enabled = isset( $input['enabled'] ) ? (bool) $input['enabled'] : 1 === (int) $rule['enabled'];
		$config  = Helpers::config_from_input( $input, RuleStore::sanitize_config( RuleStore::decode_config( $rule ) ) );

		$fields['enabled'] = $enabled ? 1 : 0;

		// A new schedule starts its "end after N runs" count again (same as
		// the rule builder, RulesPage::persist()).
		if ( Config::starts_new_series( RuleStore::schedule_from_config( RuleStore::decode_config( $rule ) ), $config['schedule'] ) ) {
			$fields['occurrences'] = 0;
		}

		RuleStore::update( $rule_id, $fields );
		RuleStore::save_config( $rule_id, $config );

		// Re-arm the rule's durable schedule (same as the rule builder).
		$manager = new Manager();
		if ( $enabled && Config::is_enabled( $config['schedule'] ) ) {
			$manager->enable( 'rule', $rule_id, $config['schedule'], 'rule' );
		} else {
			$manager->disable( 'rule', $rule_id );
		}

		$preview = Helpers::preview_schedule( $config['schedule'], 3 );

		return array(
			'rule'     => Helpers::rule_payload( RuleStore::get( $rule_id ), true ),
			'warnings' => $preview['warnings'],
		);
	}
}
