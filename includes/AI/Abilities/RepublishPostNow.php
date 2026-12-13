<?php

/**
 * Ability: republish one post immediately (premium).
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\AI\Abilities;

use RevivePress\Engine\Coordinator;
use RevivePress\Engine\Runner;
defined( 'ABSPATH' ) || exit;
/**
 * Republish a post now.
 */
final class RepublishPostNow extends Ability {
    /**
     * Slug.
     *
     * @return string
     */
    public function slug() {
        return 'republish-post-now';
    }

    /**
     * Label.
     *
     * @return string
     */
    public function label() {
        return \__( 'Republish a post now', 'wp-auto-republish' );
    }

    /**
     * Description.
     *
     * @return string
     */
    public function description() {
        return 'Republishes one post immediately, like the "Republish" / "Clone" one-click links: action "republish" gives the post a fresh publish date ' . '(it moves to the top of the blog and feeds; its URL stays the same unless the permalink contains the date), action "clone" publishes a new copy. ' . 'Any pending republish of the post is replaced. Follow-up actions run as for a scheduled republish (social sharing, notifications, cache purge). ' . 'Cannot be undone automatically: confirm with the user first. Needs one-click republishing enabled in RevivePress settings for this post type and action, ' . 'the user\'s role allowed there, and permission to edit the post. Returns the resulting post with its new publish date (ISO 8601, site timezone).';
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
     * Input schema.
     *
     * @return array
     */
    public function input_schema() {
        return Helpers::object_schema( array(
            'post_id' => Helpers::id_schema( 'Post ID.' ),
            'action'  => array(
                'type'        => 'string',
                'enum'        => array('republish', 'clone'),
                'default'     => 'republish',
                'description' => 'republish = re-date the post; clone = publish a new copy.',
            ),
        ), array('post_id') );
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
     * Changes a published post's date (or publishes a copy) immediately.
     *
     * @return bool
     */
    public function is_destructive() {
        return true;
    }

    /**
     * Each call republishes again.
     *
     * @return bool
     */
    public function is_idempotent() {
        return false;
    }

    /**
     * The caller must be able to edit the post; feature gates are checked
     * in run() so their reason reaches the caller.
     *
     * @param array $input Input.
     *
     * @return bool
     */
    protected function authorize( array $input ) {
        $post_id = ( isset( $input['post_id'] ) ? (int) $input['post_id'] : 0 );
        if ( !$post_id || !\get_post( $post_id ) ) {
            return true;
        }
        return \current_user_can( 'edit_post', $post_id );
    }

    /**
     * Run: same gates and engine call as
     * InstantRepublish::one_click_republish().
     *
     * @param array $input Input.
     *
     * @return array|\WP_Error
     */
    protected function run( array $input ) {
        $post = \get_post( (int) $input['post_id'] );
        if ( !$post ) {
            return self::error( 'post_not_found', \__( 'Post not found.', 'wp-auto-republish' ), 404 );
        }
        $action = ( isset( $input['action'] ) ? (string) $input['action'] : 'republish' );
        $denied = $this->gate( $post, $action );
        if ( \is_wp_error( $denied ) ) {
            return $denied;
        }
        $coordinator = Coordinator::instance();
        $runner = ( $coordinator instanceof Coordinator ? $coordinator->runner() : new Runner() );
        $result = $runner->run_now( (int) $post->ID, ( 'republish' === $action ? 'repost' : 'clone' ) );
        if ( \is_wp_error( $result ) ) {
            return self::error( 'republish_failed', $result->get_error_message(), 422 );
        }
        $result_id = (int) $result;
        if ( !$result_id ) {
            return self::error( 'republish_failed', \__( 'An error occurred while performing RevivePress Actions.', 'wp-auto-republish' ), 500 );
        }
        // Same event as the one-click links (InstantRepublish::one_click_republish()).
        \do_action( 'revivepress/do_one_click_process', $action, $result_id );
        \clean_post_cache( $result_id );
        $new = \get_post( $result_id );
        return array(
            'action'    => $action,
            'post'      => ( $new ? self::post_summary( $new ) : array(
                'id' => $result_id,
            ) ),
            'source_id' => (int) $post->ID,
        );
    }

    /**
     * Feature gates of the one-click links (settings, roles, post type,
     * status, allowed action).
     *
     * @param \WP_Post $post   Post.
     * @param string   $action republish|clone.
     *
     * @return true|\WP_Error
     */
    private function gate( \WP_Post $post, $action ) {
        $forbidden = self::error( 'forbidden', \__( 'You are not allowed to perform this action.', 'wp-auto-republish' ), 403 );
        if ( !Helpers::setting_on( 'enable_instant_republishing', true ) ) {
            return self::error( 'instant_disabled', \__( 'One-click republishing is turned off in RevivePress settings.', 'wp-auto-republish' ), 403 );
        }
        $role_ok = false;
        if ( !$role_ok || !\current_user_can( 'edit_post', $post->ID ) ) {
            return $forbidden;
        }
        $post_types = (array) Helpers::setting( 'post_types_list_instant', array('post') );
        if ( !\in_array( $post->post_type, $post_types, true ) ) {
            return self::error( 'post_type_not_allowed', \__( 'One-click republishing is not enabled for this post type.', 'wp-auto-republish' ), 403 );
        }
        // Same filter as InstantRepublish::one_click_republish().
        $not_allowed = (array) \apply_filters( 'revivepress/not_allowed_post_statuses', array('trash', 'auto-draft', 'future') );
        if ( \in_array( $post->post_status, $not_allowed, true ) ) {
            return self::error( 'status_not_allowed', \__( 'Posts with this status cannot be republished.', 'wp-auto-republish' ), 409 );
        }
        $enabled_links = (array) Helpers::setting( 'allowed_actions', array('republish', 'clone') );
        if ( !\in_array( $action, $enabled_links, true ) ) {
            return self::error( 'action_not_allowed', \__( 'This one-click action is turned off in RevivePress settings.', 'wp-auto-republish' ), 403 );
        }
        return true;
    }

}
