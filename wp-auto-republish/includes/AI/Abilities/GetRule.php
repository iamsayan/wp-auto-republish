<?php
/**
 * Ability: one rule in full.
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
 * Get rule.
 */
final class GetRule extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'get-rule';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Get republish rule', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Returns one republish rule in full: summaries, next/last run, and `config` in exactly the shape update-rule accepts '
			. '(post types, term filters "taxonomy|term_id", age window, order, schedule with site-local dates/times, …). '
			. 'Also returns the next scheduled run times (ISO 8601, site timezone), schedule validation warnings, and — unless include_candidates is false — '
			. 'the posts the rule would pick if it ran right now. Use list-rules to find rule ids.';
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema(
			array(
				'rule_id'            => Helpers::id_schema( 'Rule ID (from list-rules).' ),
				'include_candidates' => array(
					'type'        => 'boolean',
					'default'     => true,
					'description' => 'Include the posts the rule would pick if it ran now.',
				),
				'preview_runs'       => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => 20,
					'default'     => 5,
					'description' => 'How many upcoming run times to preview.',
				),
			),
			array( 'rule_id' )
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
		$rule = RuleStore::get( (int) $input['rule_id'] );
		if ( ! $rule ) {
			return self::error( 'rule_not_found', \__( 'Rule not found.', 'wp-auto-republish' ), 404 );
		}

		$out    = Helpers::rule_payload( $rule, true );
		$config = RuleStore::decode_config( $rule );

		$preview             = Helpers::preview_schedule( RuleStore::schedule_from_config( $config ), isset( $input['preview_runs'] ) ? (int) $input['preview_runs'] : 5 );
		$out['upcoming_runs'] = $preview['next_runs'];
		$out['warnings']      = $preview['warnings'];

		if ( ! $out['enabled'] ) {
			$out['warnings'][] = \__( 'The rule is disabled: nothing runs until it is enabled.', 'wp-auto-republish' );
		}

		if ( ! isset( $input['include_candidates'] ) || $input['include_candidates'] ) {
			$number = isset( $config['number_posts'] ) ? (int) $config['number_posts'] : 1;
			$limit  = ( $number <= 0 ) ? 20 : \min( 20, $number );

			$candidates = array();
			foreach ( Helpers::select_posts( RuleStore::sanitize_config( $config ), $limit, (int) $rule['rule_id'] ) as $post_id ) {
				$post = \get_post( $post_id );
				if ( $post ) {
					$candidates[] = array(
						'id'        => (int) $post->ID,
						'title'     => \html_entity_decode( \get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
						'type'      => $post->post_type,
						'published' => self::iso( $post->post_date_gmt ),
					);
				}
			}

			$out['next_run_candidates'] = $candidates;
		}

		return $out;
	}
}
