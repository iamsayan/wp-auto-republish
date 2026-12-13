<?php
/**
 * Ability: suggest an "Updated on …" note and a refreshed intro.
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
 * `revivepress/suggest-update-note`.
 */
final class SuggestUpdateNote extends Ability {

	/**
	 * {@inheritDoc}
	 */
	public function slug() {
		return 'suggest-update-note';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return \__( 'Suggest update note', 'wp-auto-republish' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return 'Writes a one-sentence "Updated on <today>" note for readers and a refreshed opening paragraph for an existing post, in the post\'s language, as plain text and as a safe HTML paragraph. Pass "notes" with what actually changed so the note does not stay generic. Uses the site\'s connected AI provider and counts against the user\'s hourly AI limit. Does not change the post. Fails for password-protected posts.';
	}

	/**
	 * {@inheritDoc}
	 */
	public function input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'post_id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'ID of the post.',
				),
				'notes'   => array(
					'type'        => 'string',
					'maxLength'   => Writer::INPUT_MAX,
					'description' => 'Optional: what was changed or checked in this update.',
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
				'post'       => array( 'type' => 'object' ),
				'note'       => array( 'type' => 'string' ),
				'note_html'  => array( 'type' => 'string' ),
				'intro'      => array( 'type' => 'string' ),
				'intro_html' => array( 'type' => 'string' ),
				'date'       => array( 'type' => 'string' ),
				'language'   => array( 'type' => 'string' ),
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
	 * Every call produces a new suggestion.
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

		$result = Writer::suggest_update_note( $post, \array_intersect_key( $input, \array_flip( array( 'notes' ) ) ) );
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
