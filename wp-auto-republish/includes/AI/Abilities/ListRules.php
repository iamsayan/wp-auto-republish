<?php
/**
 * Ability: list republish rules.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Core\Rules\RuleStore;

defined( 'ABSPATH' ) || exit;

/**
 * List rules.
 */
final class ListRules extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'list-rules';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'List republish rules', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Lists the republish rules (each rule periodically picks old posts and republishes them). '
			. 'Each item has the rule id, name, enabled flag, a human schedule summary, a human summary of which posts it picks, '
			. 'next_run / last_run (ISO 8601, site timezone; next_run is null when nothing is armed), total runs and the admin edit URL. '
			. 'Use get-rule for a rule\'s full configuration. Also returns the licence rule limit and whether another rule can be created.';
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema(
			array(
				'enabled_only' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Only return enabled rules.',
				),
				'limit'        => Helpers::limit_schema( 50, 200 ),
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
				'rules'      => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
				'total'      => array( 'type' => 'integer' ),
				'limit'      => array( 'type' => array( 'integer', 'null' ) ),
				'can_create' => array( 'type' => 'boolean' ),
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
		$limit = isset( $input['limit'] ) ? (int) $input['limit'] : 50;
		$rows  = RuleStore::all( ! empty( $input['enabled_only'] ), $limit );

		$rules = array();
		foreach ( $rows as $row ) {
			$rules[] = Helpers::rule_payload( $row );
		}

		$rule_limit = RuleStore::rule_limit();

		return array(
			'rules'      => $rules,
			'total'      => RuleStore::count(),
			'limit'      => 0 === $rule_limit ? null : $rule_limit,
			'can_create' => RuleStore::can_create_rules(),
		);
	}
}
