<?php
/**
 * REST routes of the RevivePress Assistant.
 *
 *  GET  revivepress/v1/ai/assistant/history  stored chat + parked action
 *  POST revivepress/v1/ai/assistant/chat     { message }
 *  POST revivepress/v1/ai/assistant/approve  { token }
 *  POST revivepress/v1/ai/assistant/reject   { token }
 *  POST revivepress/v1/ai/assistant/reset    start over (the chat stays in History)
 *  GET  revivepress/v1/ai/assistant/chats    past chats of the user
 *  POST revivepress/v1/ai/assistant/open     { id } reopen a past chat
 *  POST revivepress/v1/ai/assistant/delete   { id } delete a past chat
 *
 * Every route needs the RevivePress manage capability and a REST nonce
 * (cookie auth); the conversation is always the current user's own.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Assistant
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Assistant;

use RevivePress\AI\Settings;
use RevivePress\AI\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and serves the Assistant routes.
 */
final class Rest {

	/**
	 * Route base under the shared namespace.
	 */
	const BASE = '/ai/assistant';

	/**
	 * Loader hook.
	 *
	 * @return void
	 */
	public function register() {
		// Needs the AI client and the Abilities API; nothing to expose without them.
		if ( ! Support::has_abilities() || ! \function_exists( 'wp_ai_client_prompt' ) ) {
			return;
		}

		\add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function routes() {
		$token = array(
			'token' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);

		$chat = array(
			'id' => array(
				'type'              => 'string',
				'required'          => true,
				// IDs are mixed-case letters and digits (sanitize_key would lowercase them).
				'sanitize_callback' => static function ( $value ) {
					return (string) \preg_replace( '/[^A-Za-z0-9]/', '', (string) $value );
				},
			),
		);

		$routes = array(
			'history' => array( \WP_REST_Server::READABLE, 'history', array() ),
			'chat'    => array(
				\WP_REST_Server::CREATABLE,
				'chat',
				array(
					'message' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			),
			'approve' => array( \WP_REST_Server::CREATABLE, 'approve', $token ),
			'reject'  => array( \WP_REST_Server::CREATABLE, 'reject', $token ),
			'reset'   => array( \WP_REST_Server::CREATABLE, 'reset', array() ),
			'chats'   => array( \WP_REST_Server::READABLE, 'chats', array() ),
			'open'    => array( \WP_REST_Server::CREATABLE, 'open', $chat ),
			'delete'  => array( \WP_REST_Server::CREATABLE, 'forget', $chat ),
		);

		foreach ( $routes as $path => $route ) {
			\register_rest_route(
				Support::REST_NAMESPACE,
				self::BASE . '/' . $path,
				array(
					'methods'             => $route[0],
					'callback'            => array( $this, $route[1] ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $route[2],
				)
			);
		}
	}

	/**
	 * Permission callback.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_manage() {
		if ( \current_user_can( Support::manage_capability() ) ) {
			return true;
		}

		return new \WP_Error( 'rest_forbidden', \__( 'Sorry, you are not allowed to use the Assistant.', 'wp-auto-republish' ), array( 'status' => \rest_authorization_required_code() ) );
	}

	/**
	 * GET history.
	 *
	 * @return \WP_REST_Response
	 */
	public function history() {
		$ready = Assistant::check_available();
		$data  = ( new Assistant() )->history();

		$data['available'] = true === $ready;
		$data['reason']    = \is_wp_error( $ready ) ? $ready->get_error_message() : '';

		return \rest_ensure_response( $data );
	}

	/**
	 * POST chat.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function chat( \WP_REST_Request $request ) {
		$ready = Assistant::check_available();
		if ( \is_wp_error( $ready ) ) {
			return $ready;
		}

		return \rest_ensure_response( ( new Assistant() )->chat( (string) $request->get_param( 'message' ) ) );
	}

	/**
	 * POST approve.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function approve( \WP_REST_Request $request ) {
		$ready = Assistant::check_available();
		if ( \is_wp_error( $ready ) ) {
			return $ready;
		}

		return \rest_ensure_response( ( new Assistant() )->approve( (string) $request->get_param( 'token' ) ) );
	}

	/**
	 * POST reject. Works while the Assistant is switched on even if the
	 * provider went away, so a parked action can always be dismissed.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reject( \WP_REST_Request $request ) {
		if ( ! Settings::get( 'assistant_enabled' ) ) {
			return Assistant::check_available();
		}

		return \rest_ensure_response( ( new Assistant() )->reject( (string) $request->get_param( 'token' ) ) );
	}

	/**
	 * POST reset.
	 *
	 * @return \WP_REST_Response
	 */
	public function reset() {
		return \rest_ensure_response( ( new Assistant() )->reset() );
	}

	/**
	 * GET chats.
	 *
	 * @since 2.1.0
	 *
	 * @return \WP_REST_Response
	 */
	public function chats() {
		return \rest_ensure_response( ( new Assistant() )->chats() );
	}

	/**
	 * POST open.
	 *
	 * @since 2.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function open( \WP_REST_Request $request ) {
		$result = ( new Assistant() )->open( (string) $request->get_param( 'id' ) );

		return \is_wp_error( $result ) ? $result : \rest_ensure_response( $result );
	}

	/**
	 * POST delete.
	 *
	 * @since 2.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function forget( \WP_REST_Request $request ) {
		$result = ( new Assistant() )->forget( (string) $request->get_param( 'id' ) );

		return \is_wp_error( $result ) ? $result : \rest_ensure_response( $result );
	}
}
