<?php
/**
 * Ability: suggest fresh titles for republishing a post.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\AI\Generation\Writer;

defined( 'ABSPATH' ) || exit;

/**
 * `revivepress/suggest-titles`.
 */
final class SuggestTitles extends Ability {

	/**
	 * {@inheritDoc}
	 */
	public function slug() {
		return 'suggest-titles';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return \__( 'Suggest republish titles', 'wp-auto-republish' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return \sprintf(
			'Writes %d fresh, accurate alternative titles (with a one-line reason each) for republishing an existing post, in the post\'s language, keeping its keywords and search intent. Uses the site\'s connected AI provider and counts against the user\'s hourly AI limit. Does not change the post: apply a title with your own update step. Fails for password-protected posts.',
			Writer::TITLE_COUNT
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'post_id'  => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'ID of the post to suggest titles for.',
				),
				'tone'     => array(
					'type'        => 'string',
					'enum'        => \array_keys( Writer::tones() ),
					'description' => 'Optional tone. Default neutral.',
				),
				'keywords' => array(
					'type'        => 'string',
					'maxLength'   => Writer::INPUT_MAX,
					'description' => 'Optional focus keyword(s) the titles must keep.',
				),
			),
			'required'             => array( 'post_id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function output_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'post'      => array( 'type' => 'object' ),
				'titles'    => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'title'  => array( 'type' => 'string' ),
							'reason' => array( 'type' => 'string' ),
						),
					),
				),
				'language'  => array( 'type' => 'string' ),
				'year_hint' => array( 'type' => array( 'integer', 'null' ) ),
			),
		);
	}

	/**
	 * Generating spends AI budget but changes nothing on the site.
	 *
	 * @return bool
	 */
	public function is_readonly() {
		return true;
	}

	/**
	 * Every call produces new suggestions.
	 *
	 * @return bool
	 */
	public function is_idempotent() {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function capability() {
		return 'edit_posts';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function authorize( array $input ) {
		return self::authorize_post( $input );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function run( array $input ) {
		$post = \get_post( isset( $input['post_id'] ) ? (int) $input['post_id'] : 0 );
		if ( ! $post ) {
			return self::error( 'ai_no_post', \__( 'Post not found.', 'wp-auto-republish' ), 404 );
		}

		$result = Writer::suggest_titles( $post, \array_intersect_key( $input, \array_flip( array( 'tone', 'keywords' ) ) ) );
		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		return array( 'post' => self::post_summary( $post ) ) + $result;
	}

	/**
	 * `edit_post` on the post the input names, plus the editor AI limits
	 * (shared by the writing abilities).
	 *
	 * @param array $input Input.
	 *
	 * @return true|\WP_Error
	 */
	public static function authorize_post( array $input ) {
		$post = \get_post( isset( $input['post_id'] ) ? (int) $input['post_id'] : 0 );

		if ( ! $post ) {
			return self::error( 'ai_no_post', \__( 'Post not found.', 'wp-auto-republish' ), 404 );
		}

		if ( ! \current_user_can( 'edit_post', $post->ID ) ) {
			return self::error( 'ai_forbidden', \__( 'You are not allowed to edit this post.', 'wp-auto-republish' ), 403 );
		}

		// Same limits as the editor's AI box (Write with AI switch, In the
		// Editor roles and post types); people who manage RevivePress keep
		// access for the Assistant.
		if ( ! \current_user_can( \RevivePress\AI\Support::manage_capability() )
			&& ( ! \RevivePress\AI\Settings::get( 'writer_enabled' ) || ! \RevivePress\AI\Admin\EditorBox::allows( $post ) ) ) {
			return self::error( 'ai_not_allowed', \__( 'AI writing is not turned on for you or for this post type.', 'wp-auto-republish' ), 403 );
		}

		return true;
	}

	/**
	 * Needs a connected AI provider.
	 *
	 * @return bool
	 */
	public function requires_text_generation() {
		return true;
	}
}
