<?php
/**
 * Ability (premium): suggest social captions for a post.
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
 * `revivepress/suggest-social-captions`.
 */
final class SuggestSocialCaptions extends Ability {

	/**
	 * {@inheritDoc}
	 */
	public function slug() {
		return 'suggest-social-captions';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return \__( 'Suggest social captions', 'wp-auto-republish' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return 'Writes one caption per social network for sharing a post, in the post\'s language, each cut to that network\'s real limit with room left for the post link (X uses its weighted length). Without "platforms" it writes for every network this post would be shared to; list-social-accounts shows them. Uses the site\'s connected AI provider and counts against the user\'s hourly AI limit. Does not share or change anything. Fails for password-protected posts.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'post_id'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'ID of the post.',
				),
				'platforms' => array(
					'type'        => 'array',
					'items'       => self::platform_item(),
					'maxItems'    => 10,
					'description' => 'Optional network slugs. Default: the networks this post shares to.',
				),
				'tone'      => array(
					'type' => 'string',
					'enum' => \array_keys( Writer::tones() ),
				),
				'hashtags'  => array(
					'type'        => 'boolean',
					'description' => 'Allow up to three hashtags. Default true.',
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
				'post'     => array( 'type' => 'object' ),
				'captions' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'platform' => array( 'type' => 'string' ),
							'label'    => array( 'type' => 'string' ),
							'text'     => array( 'type' => 'string' ),
							'length'   => array( 'type' => 'integer' ),
							'limit'    => array( 'type' => 'integer' ),
							'budget'   => array( 'type' => 'integer' ),
						),
					),
				),
				'language' => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Schema of one platform slug (an enum when the networks are known).
	 *
	 * @return array
	 */
	private static function platform_item() {
		$slugs = \array_keys( Writer::social_platforms() );

		return $slugs ? array(
			'type' => 'string',
			'enum' => $slugs,
		) : array( 'type' => 'string' );
	}

	/**
	 * Premium only.
	 *
	 * @return bool
	 */
	public function is_premium() {
		return true;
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
	 * Every call produces new captions.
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
		return SuggestTitles::authorize_post( $input );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function run( array $input ) {
		$post = \get_post( isset( $input['post_id'] ) ? (int) $input['post_id'] : 0 );
		if ( ! $post ) {
			return self::error( 'ai_no_post', \__( 'Post not found.', 'wp-auto-republish' ), 404 );
		}

		$result = Writer::suggest_social_captions(
			$post,
			isset( $input['platforms'] ) ? (array) $input['platforms'] : array(),
			\array_intersect_key( $input, \array_flip( array( 'tone', 'hashtags' ) ) )
		);
		if ( \is_wp_error( $result ) ) {
			return $result;
		}

		return array( 'post' => self::post_summary( $post ) ) + $result;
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
