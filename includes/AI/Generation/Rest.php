<?php

/**
 * REST routes behind the "Write with AI" editor helpers.
 *
 *   GET  revivepress/v1/ai/write/status
 *   POST revivepress/v1/ai/write/titles
 *   POST revivepress/v1/ai/write/update-note
 *   POST revivepress/v1/ai/write/social-captions   (premium)
 *
 * The routes only translate HTTP to `Writer` calls; prompts, limits and
 * privacy rules live in `Writer`, shared with the abilities.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Generation
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\AI\Generation;

use RevivePress\AI\Admin\EditorBox;
use RevivePress\AI\Settings;
use RevivePress\AI\Support;
defined( 'ABSPATH' ) || exit;
/**
 * Registers and serves the writing routes.
 */
final class Rest {
    /**
     * Route prefix under the plugin namespace.
     */
    const BASE = '/ai/write';

    /**
     * Hook the routes in. Nothing happens on cores without the AI client.
     *
     * @return void
     */
    public function register() {
        if ( !\function_exists( 'wp_ai_client_prompt' ) ) {
            return;
        }
        \add_action( 'rest_api_init', array($this, 'register_routes') );
    }

    /**
     * Register the routes. The status route always exists (the editor needs
     * it to know the helpers are off); the writing routes only when the
     * owner left "Write with AI" on.
     *
     * @return void
     */
    public function register_routes() {
        \register_rest_route( Support::REST_NAMESPACE, self::BASE . '/status', array(
            'methods'             => \WP_REST_Server::READABLE,
            'callback'            => array($this, 'status'),
            'permission_callback' => array($this, 'can_write'),
        ) );
        if ( !Settings::get( 'writer_enabled' ) ) {
            return;
        }
        $common = array(
            'post_id' => array(
                'type'     => 'integer',
                'required' => true,
                'minimum'  => 1,
            ),
            'title'   => array(
                'type'        => 'string',
                'description' => 'Unsaved title from the editor.',
                'maxLength'   => 1000,
            ),
            'content' => array(
                'type'        => 'string',
                'description' => 'Unsaved content from the editor.',
                'maxLength'   => 200000,
            ),
        );
        $tone = array(
            'type' => 'string',
            'enum' => \array_keys( Writer::tones() ),
        );
        \register_rest_route( Support::REST_NAMESPACE, self::BASE . '/titles', array(
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => array($this, 'titles'),
            'permission_callback' => array($this, 'can_edit_post'),
            'args'                => \array_merge( $common, array(
                'tone'     => $tone,
                'keywords' => array(
                    'type'      => 'string',
                    'maxLength' => Writer::INPUT_MAX,
                ),
            ) ),
        ) );
        \register_rest_route( Support::REST_NAMESPACE, self::BASE . '/update-note', array(
            'methods'             => \WP_REST_Server::CREATABLE,
            'callback'            => array($this, 'update_note'),
            'permission_callback' => array($this, 'can_edit_post'),
            'args'                => \array_merge( $common, array(
                'notes' => array(
                    'type'      => 'string',
                    'maxLength' => Writer::INPUT_MAX,
                ),
            ) ),
        ) );
    }

    /**
     * Permission: may write posts at all (status route).
     *
     * @return bool
     */
    public function can_write() {
        return \current_user_can( 'edit_posts' );
    }

    /**
     * Permission: may edit the post the request names.
     *
     * @param \WP_REST_Request $request Request.
     *
     * @return bool|\WP_Error
     */
    public function can_edit_post( \WP_REST_Request $request ) {
        $post = \get_post( (int) $request->get_param( 'post_id' ) );
        if ( !$post ) {
            return new \WP_Error('revivepress_ai_no_post', \__( 'Post not found.', 'wp-auto-republish' ), array(
                'status' => 404,
            ));
        }
        if ( !\current_user_can( 'edit_post', $post->ID ) ) {
            return new \WP_Error('revivepress_ai_forbidden', \__( 'You are not allowed to edit this post.', 'wp-auto-republish' ), array(
                'status' => \rest_authorization_required_code(),
            ));
        }
        // These routes serve the editor's AI box: the post types and roles
        // chosen under AI Tools → In the Editor apply here too, not only to
        // showing the box.
        if ( !EditorBox::allows( $post ) ) {
            return new \WP_Error('revivepress_ai_not_allowed', \__( 'AI writing is not turned on for you or for this post type.', 'wp-auto-republish' ), array(
                'status' => 403,
            ));
        }
        return true;
    }

    /**
     * GET status: whether the helpers can run for this user right now.
     *
     * @return \WP_REST_Response
     */
    public function status() {
        return \rest_ensure_response( array(
            'available'        => Support::can_generate_text(),
            'connectors_url'   => ( \current_user_can( 'manage_options' ) ? Support::connectors_url() : '' ),
            'remaining_budget' => Client::remaining_budget(),
            'writer_enabled'   => (bool) Settings::get( 'writer_enabled' ),
        ) );
    }

    /**
     * POST titles.
     *
     * @param \WP_REST_Request $request Request.
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public function titles( \WP_REST_Request $request ) {
        return $this->respond( Writer::suggest_titles( \get_post( (int) $request['post_id'] ), $this->opts( $request, array(
            'tone',
            'keywords',
            'title',
            'content'
        ) ) ) );
    }

    /**
     * POST update-note.
     *
     * @param \WP_REST_Request $request Request.
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public function update_note( \WP_REST_Request $request ) {
        return $this->respond( Writer::suggest_update_note( \get_post( (int) $request['post_id'] ), $this->opts( $request, array('notes', 'title', 'content') ) ) );
    }

    /**
     * POST social-captions (premium).
     *
     * @param \WP_REST_Request $request Request.
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public function social_captions( \WP_REST_Request $request ) {
        return $this->respond( Writer::suggest_social_captions( \get_post( (int) $request['post_id'] ), (array) $request['platforms'], $this->opts( $request, array(
            'tone',
            'hashtags',
            'title',
            'content'
        ) ) ) );
    }

    /**
     * Options present in the request.
     *
     * @param \WP_REST_Request $request Request.
     * @param string[]         $keys    Accepted keys.
     *
     * @return array
     */
    private function opts( \WP_REST_Request $request, array $keys ) {
        $opts = array();
        foreach ( $keys as $key ) {
            if ( null !== $request->get_param( $key ) ) {
                $opts[$key] = $request->get_param( $key );
            }
        }
        return $opts;
    }

    /**
     * Wrap a Writer result, adding the budget left after the call.
     *
     * @param array|\WP_Error $result Writer result.
     *
     * @return \WP_REST_Response|\WP_Error
     */
    private function respond( $result ) {
        if ( \is_wp_error( $result ) ) {
            return $result;
        }
        $result['remaining_budget'] = Client::remaining_budget();
        return \rest_ensure_response( $result );
    }

}
