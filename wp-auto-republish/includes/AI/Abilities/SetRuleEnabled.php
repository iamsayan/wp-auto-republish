<?php
/**
 * Ability: enable or pause a republish rule.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\Schedule\Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Set rule enabled.
 */
final class SetRuleEnabled extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'set-rule-enabled';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Enable or pause a rule', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Enables (enabled: true) or pauses (enabled: false) a republish rule without touching its settings — the same as the on/off switch in the rules list. '
			. 'Enabling arms the next run from the rule\'s schedule; pausing cancels the pending rule run (posts it already queued still run; cancel them with cancel-post-republish). '
			. 'Setting the state it already has changes nothing. Returns the rule with its next run (ISO 8601, site timezone).';
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema(
			array(
				'rule_id' => Helpers::id_schema( 'Rule ID (from list-rules).' ),
				'enabled' => array(
					'type'        => 'boolean',
					'description' => 'true = enable, false = pause.',
				),
			),
			array( 'rule_id', 'enabled' )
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
	 * Same input, same end state.
	 *
	 * @return bool
	 */
	public function is_idempotent() {
		return true;
	}

	/**
	 * Run: mirrors RulesPage::toggle() with an explicit target state.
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

		$enabled = (bool) $input['enabled'];
		$changed = ( 1 === (int) $rule['enabled'] ) !== $enabled;

		if ( $changed ) {
			RuleStore::update( $rule_id, array( 'enabled' => $enabled ? 1 : 0 ) );

			$manager = new Manager();
			if ( $enabled ) {
				$manager->enable( 'rule', $rule_id, null, 'rule' );
			} else {
				$manager->disable( 'rule', $rule_id );
			}
		}

		return array(
			'changed' => $changed,
			'rule'    => Helpers::rule_payload( RuleStore::get( $rule_id ) ),
		);
	}
}
