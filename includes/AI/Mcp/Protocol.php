<?php
/**
 * JSON-RPC 2.0 / MCP method dispatch for one authenticated request.
 *
 * Batches (JSON arrays) are rejected: they were removed from MCP in
 * 2025-06-18 and no supported revision needs them from us.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Mcp
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Mcp;

use RevivePress\AI\Settings;
use RevivePress\AI\Mcp\OAuth\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Method dispatcher.
 */
final class Protocol {

	/**
	 * Credential context from Auth::context().
	 *
	 * @var array
	 */
	private $auth;

	/**
	 * Constructor.
	 *
	 * @param array $auth Credential context.
	 */
	public function __construct( array $auth ) {
		$this->auth = $auth;
	}

	/**
	 * Handle a raw request body.
	 *
	 * @param string $body Body.
	 *
	 * @return \WP_REST_Response
	 */
	public function dispatch( $body ) {
		$message = \json_decode( $body, true );

		if ( null === $message && JSON_ERROR_NONE !== \json_last_error() || '' === \trim( $body ) ) {
			return Server::rpc_error( null, Server::PARSE_ERROR, 'Parse error: the body is not valid JSON.', 400 );
		}

		if ( ! \is_array( $message ) ) {
			return Server::rpc_error( null, Server::INVALID_REQUEST, 'Invalid request: expected a JSON-RPC object.', 400 );
		}

		if ( \wp_is_numeric_array( $message ) ) {
			return Server::rpc_error( null, Server::INVALID_REQUEST, 'Invalid request: JSON-RPC batches are not supported.', 400 );
		}

		$has_id = \array_key_exists( 'id', $message );
		$id     = $has_id ? $message['id'] : null;

		if ( $has_id && ! \is_string( $id ) && ! \is_int( $id ) ) {
			return Server::rpc_error( null, Server::INVALID_REQUEST, 'Invalid request: id must be a string or an integer.', 400 );
		}

		if ( ! isset( $message['jsonrpc'] ) || '2.0' !== $message['jsonrpc'] ) {
			return Server::rpc_error( $id, Server::INVALID_REQUEST, 'Invalid request: jsonrpc must be "2.0".', 400 );
		}

		// A response or error sent to us (we never send requests): accept.
		if ( ! isset( $message['method'] ) && ( \array_key_exists( 'result', $message ) || \array_key_exists( 'error', $message ) ) ) {
			return self::accepted();
		}

		if ( ! isset( $message['method'] ) || ! \is_string( $message['method'] ) || '' === $message['method'] ) {
			return Server::rpc_error( $id, Server::INVALID_REQUEST, 'Invalid request: method is required.', 400 );
		}

		$params = isset( $message['params'] ) ? $message['params'] : array();
		if ( ! \is_array( $params ) || ( $params && \wp_is_numeric_array( $params ) ) ) {
			return $has_id
				? Server::rpc_error( $id, Server::INVALID_PARAMS, 'Invalid params: params must be an object.' )
				: self::accepted();
		}

		// Notifications get no response body.
		if ( ! $has_id ) {
			return self::accepted();
		}

		switch ( $message['method'] ) {
			case 'initialize':
				return $this->initialize( $id, $params );

			case 'ping':
				return self::result( $id, new \stdClass() );

			case 'tools/list':
				return self::result( $id, array( 'tools' => Tools::definitions( $this->can_write() ) ) );

			case 'tools/call':
				return $this->call_tool( $id, $params );
		}

		return Server::rpc_error( $id, Server::METHOD_NOT_FOUND, 'Method not found: ' . \sanitize_text_field( $message['method'] ) );
	}

	/**
	 * initialize.
	 *
	 * @param string|int $id     Request ID.
	 * @param array      $params Params.
	 *
	 * @return \WP_REST_Response
	 */
	private function initialize( $id, array $params ) {
		$asked   = isset( $params['protocolVersion'] ) && \is_string( $params['protocolVersion'] ) ? $params['protocolVersion'] : '';
		$version = \in_array( $asked, Server::PROTOCOL_VERSIONS, true ) ? $asked : Server::PROTOCOL_VERSIONS[0];

		$response = self::result(
			$id,
			array(
				'protocolVersion' => $version,
				'capabilities'    => array(
					'tools' => array( 'listChanged' => false ),
				),
				'serverInfo'      => array(
					'name'    => 'revivepress',
					'title'   => 'RevivePress',
					'version' => \defined( 'REVIVEPRESS_VERSION' ) ? REVIVEPRESS_VERSION : '0',
				),
				'instructions'    => $this->instructions(),
			)
		);
		$response->header( 'MCP-Protocol-Version', $version );

		return $response;
	}

	/**
	 * Instructions for the model.
	 *
	 * @return string
	 */
	private function instructions() {
		$site = \wp_specialchars_decode( \get_bloginfo( 'name' ), ENT_QUOTES );

		$text = \sprintf(
			'RevivePress is a WordPress plugin on the site "%1$s" (%2$s) that keeps old posts fresh by republishing them: '
			. 'resetting the publish date (or creating an updated copy) so evergreen content returns to the front page, archives and feeds. '
			. 'Republish rules choose which posts are eligible and when they run; posts can also be scheduled individually. '
			. 'Call `site-overview` first to learn the current setup, then use the other tools. Dates are in the site timezone unless stated.',
			$site,
			\home_url( '/' )
		);

		if ( $this->can_write() ) {
			$text .= ' Write tools change the live site: confirm with the user before creating, changing or deleting rules or republishing posts.';
		} else {
			$text .= ' This connection is read-only; write tools are not available.';
		}

		return $text;
	}

	/**
	 * tools/call.
	 *
	 * @param string|int $id     Request ID.
	 * @param array      $params Params.
	 *
	 * @return \WP_REST_Response
	 */
	private function call_tool( $id, array $params ) {
		$name = isset( $params['name'] ) && \is_string( $params['name'] ) ? $params['name'] : '';
		if ( '' === $name ) {
			return Server::rpc_error( $id, Server::INVALID_PARAMS, 'Invalid params: name is required.' );
		}

		$arguments = isset( $params['arguments'] ) ? $params['arguments'] : array();
		if ( null === $arguments ) {
			$arguments = array();
		}

		if ( ! \is_array( $arguments ) || ( $arguments && \wp_is_numeric_array( $arguments ) ) ) {
			return Server::rpc_error( $id, Server::INVALID_PARAMS, 'Invalid params: arguments must be an object.' );
		}

		if ( ! isset( Tools::available()[ $name ] ) ) {
			return Server::rpc_error( $id, Server::INVALID_PARAMS, 'Unknown tool: ' . \sanitize_text_field( $name ) );
		}

		$user_id = \get_current_user_id();
		$wait    = RateLimiter::attempt( 'call', 'user:' . $user_id );
		if ( $wait ) {
			return self::result(
				$id,
				Tools::error_result(
					\sprintf(
						/* translators: %d: seconds. */
						\__( 'Rate limit reached for RevivePress tool calls. Wait %d seconds before calling another tool.', 'wp-auto-republish' ),
						$wait
					)
				)
			);
		}

		$result = Tools::call( $name, $arguments, $this->can_write(), $this->why_no_write() );

		return self::result( $id, $result );
	}

	/**
	 * Whether this session may see and run write tools.
	 *
	 * @return bool
	 */
	private function can_write() {
		if ( ! Settings::get( 'mcp_allow_write' ) ) {
			return false;
		}

		if ( 'oauth' === $this->auth['type'] ) {
			return Store::scope_allows_write( $this->auth['scope'] );
		}

		return 'app_password' === $this->auth['type'];
	}

	/**
	 * Explanation for a refused write tool.
	 *
	 * @return string
	 */
	private function why_no_write() {
		if ( ! Settings::get( 'mcp_allow_write' ) ) {
			return \__( 'This tool changes the site, and changes by AI apps are turned off. A site administrator can turn on "Allow changes" under RevivePress → AI Tools; then reconnect this app and grant write access.', 'wp-auto-republish' );
		}

		return \__( 'This tool changes the site, but this connection was approved for read-only access. Disconnect and reconnect the app, and tick "Also allow changes" on the approval screen.', 'wp-auto-republish' );
	}

	/**
	 * JSON-RPC success response.
	 *
	 * @param string|int $id     Request ID.
	 * @param mixed      $result Result.
	 *
	 * @return \WP_REST_Response
	 */
	private static function result( $id, $result ) {
		$response = new \WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * 202 Accepted with no body (notifications and responses).
	 *
	 * @return \WP_REST_Response
	 */
	private static function accepted() {
		return new \WP_REST_Response( null, 202 );
	}
}
