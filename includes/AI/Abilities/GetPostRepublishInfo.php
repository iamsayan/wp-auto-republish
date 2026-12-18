<?php
/**
 * Ability: republish state of one post.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\AI\Support;
use RevivePress\Core\Rules\RulesPage;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\ScheduleStore;

defined( 'ABSPATH' ) || exit;

/**
 * Get post republish info.
 */
final class GetPostRepublishInfo extends Ability {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'get-post-republish-info';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'Get post republish info', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		$text = 'Returns the RevivePress state of one post: the post (id, title, status, dates, URLs), original_published (date before its first republish, null if never republished), '
			. 'whether it is excluded from automatic republishing, and the engine schedule (pending?, run_at, state, what scheduled it, runs so far, last run). '
			. 'Dates are ISO 8601 in the site timezone. Requires permission to edit the post.';

		if ( Support::is_premium() ) {
			$text .= ' Premium: also the post\'s own republish schedule (summary and settings) and its latest RevivePress log entries.';
		}

		return $text;
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		return Helpers::object_schema(
			array(
				'post_id' => Helpers::id_schema( 'Post ID.' ),
			),
			array( 'post_id' )
		);
	}

	/**
	 * The caller must be able to edit the post. A missing post passes here
	 * and gets a clear "not found" from run() (core turns any permission
	 * failure into a generic message).
	 *
	 * @param array $input Input.
	 *
	 * @return bool
	 */
	protected function authorize( array $input ) {
		$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;

		if ( ! $post_id || ! \get_post( $post_id ) ) {
			return true;
		}

		return \current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Run.
	 *
	 * @param array $input Input.
	 *
	 * @return array|\WP_Error
	 */
	protected function run( array $input ) {
		$post = \get_post( (int) $input['post_id'] );
		if ( ! $post ) {
			return self::error( 'post_not_found', \__( 'Post not found.', 'wp-auto-republish' ), 404 );
		}

		$row = ScheduleStore::get( $post->ID );

		$out = array(
			'post'               => self::post_summary( $post ),
			'original_published' => Helpers::iso( Helpers::original_published( $post->ID ) ),
			'excluded'           => '' !== (string) \get_post_meta( $post->ID, '_wpar_exclude_auto_republish', true ),
			'schedule'           => $row ? Helpers::schedule_row_payload( $row ) : null,
		);

		if ( Support::is_premium() ) {
			$config = Config::get( $post->ID );

			$out['post_schedule'] = array(
				'enabled'           => Config::is_enabled( $config ),
				'summary'           => RulesPage::schedule_summary( $config ),
				'config'            => \array_intersect_key( $config, Helpers::schedule_schema()['properties'] ),
				'times_republished' => (int) \get_post_meta( $post->ID, 'wpar_post_republish_count', true ),
			);

			$out['recent_log'] = $this->recent_log( $post->ID );
		}

		return $out;
	}

	/**
	 * Latest log entries for the post (premium log store).
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return array[]
	 */
	private function recent_log( $post_id ) {
		$store = '\RevivePress\Core\Premium\LogStore';
		if ( ! \class_exists( $store ) ) {
			return array();
		}

		$result = $store::query(
			array(
				'post_id'  => (int) $post_id,
				'per_page' => 5,
			)
		);

		$entries = array();
		foreach ( (array) $result['rows'] as $row ) {
			$entries[] = array(
				'at'      => Helpers::iso( isset( $row['created_at_gmt'] ) ? $row['created_at_gmt'] : '' ),
				'event'   => isset( $row['event'] ) ? (string) $row['event'] : '',
				'ok'      => ! isset( $row['level'] ) || (int) $row['level'] < 3,
				// Log lines can name e-mail recipients; they are not needed here.
				'message' => isset( $row['message'] ) ? \preg_replace( '/[^\s@<>"\',;:]+@[^\s@<>"\',;:]+\.[a-z]{2,}/i', '[email]', \wp_strip_all_tags( (string) $row['message'] ) ) : '',
			);
		}

		return $entries;
	}
}
