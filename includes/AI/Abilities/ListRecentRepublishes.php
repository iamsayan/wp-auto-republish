<?php
/**
 * Ability: recently republished posts.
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
 * List recent republishes.
 */
final class ListRecentRepublishes extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'list-recent-republishes';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'List recent republishes', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Lists published posts that RevivePress has republished, most recent first. Each item has the post (id, title, type, URLs), '
			. 'republished_at (its current publish date, ISO 8601 site timezone), original_published (the date before the first republish), '
			. 'and the last engine run with what triggered it (rule or per-post schedule) when known. '
			. 'Filter with post_type and since (date-time; no offset = site-local time). Posts republished as a new copy (clone) appear as the new post.';
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema(
			array(
				'limit'     => Helpers::limit_schema( 20, 100 ),
				'post_type' => array(
					'type'        => 'string',
					'maxLength'   => 20,
					'description' => 'Only this post type (default: any).',
				),
				'since'     => Helpers::datetime_schema( 'Only posts republished at or after this date-time.' ),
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
		$args = array(
			'post_type'           => empty( $input['post_type'] ) ? 'any' : \sanitize_key( $input['post_type'] ),
			'post_status'         => 'publish',
			'posts_per_page'      => isset( $input['limit'] ) ? (int) $input['limit'] : 20,
			'orderby'             => 'date',
			'order'               => 'DESC',
			'ignore_sticky_posts' => true,
			'meta_query'          => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => '_wpar_original_pub_date',
					'compare' => 'EXISTS',
				),
			),
		);

		if ( ! empty( $input['since'] ) ) {
			$since = Helpers::to_utc( $input['since'] );
			if ( null === $since ) {
				return self::error( 'invalid_date', \__( 'Could not parse "since".', 'wp-auto-republish' ) );
			}

			$args['date_query'] = array(
				array(
					'column'    => 'post_date_gmt',
					'after'     => \gmdate( 'Y-m-d H:i:s', $since ),
					'inclusive' => true,
				),
			);
		}

		$query = new \WP_Query( $args );
		$items = array();

		foreach ( $query->posts as $post ) {
			$row  = ScheduleStore::get( $post->ID );
			$item = array(
				'post'               => self::post_summary( $post ),
				'republished_at'     => Helpers::iso( $post->post_date_gmt ),
				'original_published' => Helpers::iso( Helpers::original_published( $post->ID ) ),
				'last_engine_run'    => null,
			);

			if ( $row && $row['last_run_gmt'] > 0 ) {
				$item['last_engine_run'] = array(
					'at'     => Helpers::iso( $row['last_run_gmt'] ),
					'source' => Helpers::source_info( $row['source'] ),
				);
			}

			$items[] = $item;
		}

		return array(
			'republishes' => $items,
			'total'       => (int) $query->found_posts,
		);
	}
}
