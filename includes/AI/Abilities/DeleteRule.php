<?php
/**
 * Ability: delete a republish rule.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Core\Rules\RuleStore;
use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Delete rule.
 */
final class DeleteRule extends Ability {

	use Hooker;

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'delete-rule';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Delete republish rule', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Permanently deletes a republish rule and cancels its pending rule runs. Cannot be undone; posts are not deleted, and posts the rule already queued still run. '
			. 'Confirm with the user first; to stop a rule temporarily use set-rule-enabled instead. Returns the deleted rule\'s id and name.';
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
	 * Removes a rule for good.
	 *
	 * @return bool
	 */
	public function is_destructive() {
		return true;
	}

	/**
	 * Deleting twice ends in the same state (the second call reports not found).
	 *
	 * @return bool
	 */
	public function is_idempotent() {
		return true;
	}

	/**
	 * Run: mirrors RulesPage::delete().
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

		// Same hook as the Rules page: RuleEngine disarms and drops the
		// rule's schedule row before the rule itself goes.
		$this->do_action( 'rule_deleted', $rule_id );
		RuleStore::delete( $rule_id );

		return array(
			'deleted' => true,
			'rule_id' => $rule_id,
			'name'    => (string) $rule['name'],
		);
	}
}
