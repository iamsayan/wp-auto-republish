<?php
/**
 * REST routes behind the MCP section of the RevivePress → AI Tools screen.
 *
 *  GET  revivepress/v1/ai/mcp/status
 *  GET  revivepress/v1/ai/mcp/self-test
 *  POST revivepress/v1/ai/mcp/clients/<client_id>/revoke
 *  POST revivepress/v1/ai/mcp/revoke-all
 *
 * Every route needs the RevivePress manage capability and a valid
 * `wp_rest` nonce (X-WP-Nonce), i.e. a request from the admin screen.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Mcp
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Mcp;

use RevivePress\AI\Support;
use RevivePress\AI\Settings;
use RevivePress\AI\Mcp\OAuth\Store;
use RevivePress\AI\Mcp\OAuth\Metadata;

defined( 'ABSPATH' ) || exit;

/**
 * Admin REST controller.
 */
final class AdminRest {

	/**
	 * Hook routes.
	 *
	 * @return void
	 */
	public function register() {
		\add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$ns   = Support::REST_NAMESPACE;
		$perm = array( $this, 'permission' );

		\register_rest_route(
			$ns,
			'/ai/mcp/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'status' ),
				'permission_callback' => $perm,
			)
		);

		\register_rest_route(
			$ns,
			'/ai/mcp/self-test',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'self_test' ),
				'permission_callback' => $perm,
			)
		);

		\register_rest_route(
			$ns,
			'/ai/mcp/clients/(?P<client_id>[A-Za-z0-9_-]+)/revoke',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'revoke_client' ),
				'permission_callback' => $perm,
			)
		);

		\register_rest_route(
			$ns,
			'/ai/mcp/revoke-all',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'revoke_all' ),
				'permission_callback' => $perm,
			)
		);
	}

	/**
	 * Manage capability plus a REST nonce.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return bool|\WP_Error
	 */
	public function permission( \WP_REST_Request $request ) {
		if ( ! \current_user_can( Support::manage_capability() ) ) {
			return new \WP_Error( 'rest_forbidden', \__( 'You are not allowed to manage RevivePress.', 'wp-auto-republish' ), array( 'status' => \rest_authorization_required_code() ) );
		}

		$nonce = (string) $request->get_header( 'x_wp_nonce' );
		if ( '' === $nonce ) {
			$nonce = (string) $request->get_param( '_wpnonce' );
		}

		if ( ! \wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error( 'rest_cookie_invalid_nonce', \__( 'Your session expired. Reload the page and try again.', 'wp-auto-republish' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * GET status.
	 *
	 * @return \WP_REST_Response
	 */
	public function status() {
		return \rest_ensure_response( self::status_data() );
	}

	/**
	 * MCP status: the status route's body, also printed into the AI Tools
	 * screen.
	 *
	 * @since 2.1.1
	 *
	 * @return array
	 */
	public static function status_data() {
		Store::maybe_install();

		return array(
			'enabled'                 => (bool) Settings::get( 'mcp_enabled' ),
			'allow_write'             => (bool) Settings::get( 'mcp_allow_write' ),
			'endpoint'                => Server::endpoint_url(),
			'oauth_metadata_url'      => Metadata::authorization_server_metadata_url(),
			'app_passwords_available' => \function_exists( 'wp_is_application_passwords_available' ) && \wp_is_application_passwords_available(),
			'app_passwords_url'       => \admin_url( 'profile.php#application-passwords-section' ),
			'clients'                 => Store::list_clients(),
		);
	}

	/**
	 * GET self-test.
	 *
	 * @return \WP_REST_Response
	 */
	public function self_test() {
		return \rest_ensure_response( SelfTest::run() );
	}

	/**
	 * POST revoke one client.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revoke_client( \WP_REST_Request $request ) {
		$client_id = (string) $request->get_param( 'client_id' );

		if ( ! Store::revoke_client( $client_id ) ) {
			return new \WP_Error( 'revivepress_mcp_client_not_found', \__( 'That app is not connected.', 'wp-auto-republish' ), array( 'status' => 404 ) );
		}

		return \rest_ensure_response(
			array(
				'revoked' => true,
				'clients' => Store::list_clients(),
			)
		);
	}

	/**
	 * POST revoke everything.
	 *
	 * @return \WP_REST_Response
	 */
	public function revoke_all() {
		Store::revoke_all();

		return \rest_ensure_response(
			array(
				'revoked' => true,
				'clients' => array(),
			)
		);
	}
}
