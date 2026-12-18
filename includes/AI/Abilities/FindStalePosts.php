<?php
/**
 * Ability: find old posts worth republishing.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\Clock;

defined( 'ABSPATH' ) || exit;

/**
 * Find stale posts.
 */
final class FindStalePosts extends Ability {

	/**
	 * Minimum age applied when neither a rule nor age_min is given.
	 */
	const DEFAULT_AGE = '6m';

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'find-stale-posts';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Find stale posts', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Finds old posts eligible for republishing, using the same selection engine the rules use (so posts opted out of republishing, '
			. 'posts already queued, and pending rewrites are skipped). Either pass rule_id to see exactly which posts that rule would pick next (in pick order), '
			. 'or pass filters (post_types, age_min/age_max like "6m" or "90d", taxonomies "taxonomy|term_id", order, …) for an ad-hoc search; '
			. 'with no rule and no age_min, posts older than 6 months are returned. The filters use the same names as create-rule, so a good search can become a rule. '
			. 'Returns posts with their publish date (ISO 8601, site timezone), age in days and whether they were republished before. Read-only.';
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		$properties = array(
			'rule_id' => Helpers::id_schema( 'Use this rule\'s selection settings (other filters are then ignored).' ),
		);

		$properties          = \array_merge( $properties, Helpers::rule_properties( true ) );
		$properties['limit'] = Helpers::limit_schema( 20, 100 );

		return Helpers::object_schema( $properties );
	}

	/**
	 * Run.
	 *
	 * @param array $input Input.
	 *
	 * @return array|\WP_Error
	 */
	protected function run( array $input ) {
		$limit   = isset( $input['limit'] ) ? (int) $input['limit'] : 20;
		$rule_id = 0;

		if ( ! empty( $input['rule_id'] ) ) {
			$rule = RuleStore::get( (int) $input['rule_id'] );
			if ( ! $rule ) {
				return self::error( 'rule_not_found', \__( 'Rule not found.', 'wp-auto-republish' ), 404 );
			}

			$rule_id = (int) $rule['rule_id'];
			$config  = RuleStore::sanitize_config( RuleStore::decode_config( $rule ) );
		} else {
			$valid = Helpers::check_post_types( $input );
			if ( \is_wp_error( $valid ) ) {
				return $valid;
			}

			if ( ! isset( $input['post_types'] ) ) {
				$input['post_types'] = array( 'post' );
			}

			if ( ! isset( $input['age_min'] ) ) {
				$input['age_min'] = self::DEFAULT_AGE;
			}

			$config = Helpers::config_from_input( $input, Helpers::default_config() );
		}

		$now   = Clock::now();
		$posts = array();

		foreach ( Helpers::select_posts( $config, $limit, $rule_id ) as $post_id ) {
			$post = \get_post( $post_id );
			if ( ! $post ) {
				continue;
			}

			$published = (int) \strtotime( $post->post_date_gmt . ' UTC' );
			$original  = Helpers::original_published( $post->ID );

			$posts[] = array(
				'id'                 => (int) $post->ID,
				'title'              => \html_entity_decode( \get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'type'               => $post->post_type,
				'published'          => Helpers::iso( $post->post_date_gmt ),
				'age_days'           => $published > 0 ? (int) \floor( ( $now - $published ) / DAY_IN_SECONDS ) : null,
				'republished_before' => $original > 0,
				'original_published' => Helpers::iso( $original ),
				'comments'           => (int) $post->comment_count,
				'url'                => \get_permalink( $post ),
				'edit_url'           => \get_edit_post_link( $post->ID, 'raw' ),
			);
		}

		return array(
			'criteria' => $rule_id
				? Helpers::selection_summary( $config, false ) . ' (rule #' . $rule_id . ')'
				: Helpers::selection_summary( $config, false ),
			'posts'    => $posts,
			'count'    => \count( $posts ),
		);
	}
}
