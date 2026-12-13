<?php
/**
 * RevivePress MCP server (Model Context Protocol, Streamable HTTP transport).
 *
 * One REST route, `POST revivepress/v1/mcp`, speaks JSON-RPC 2.0 and answers
 * with plain JSON (no SSE stream, no session ID: every request stands on
 * its own). GET and DELETE answer 405, as the transport allows for servers
 * that offer no server-initiated stream and no sessions.
 *
 * Methods: initialize, ping, tools/list, tools/call; every notification is
 * acknowledged with 202 and an empty body. Tools are RevivePress abilities
 * (see Tools).
 *
 * Access (checked in this order):
 *  1. `Origin`, when sent, must be this site (DNS-rebinding guard) → 403.
 *  2. MCP must be turned on in RevivePress → AI → 403.
 *  3. Failed-auth lockout per IP → 429 + Retry-After.
 *  4. A credential: Application Password or OAuth bearer (see Auth); cookie
 *     sessions are refused → 401 + WWW-Authenticate pointing at the
 *     protected resource metadata.
 *  5. The user must be able to manage RevivePress → 401 (OAuth: the token
 *     no longer represents an admin) / 403 (Application Password).
 * Write tools additionally need "Allow changes" in the settings and, for
 * OAuth, the `revivepress:write` scope; otherwise they are hidden from
 * tools/list and refused by tools/call.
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

defined( 'ABSPATH' ) || exit;

/**
 * MCP endpoint.
 */
final class Server {

	/**
	 * Supported protocol revisions, newest first.
	 */
	const PROTOCOL_VERSIONS = array( '2025-11-25', '2025-06-18', '2025-03-26' );

	/**
	 * Route below the REST namespace.
	 */
	const ROUTE = '/mcp';

	/**
	 * JSON-RPC error codes.
	 */
	const PARSE_ERROR      = -32700;
	const INVALID_REQUEST  = -32600;
	const METHOD_NOT_FOUND = -32601;
	const INVALID_PARAMS   = -32602;
	const INTERNAL_ERROR   = -32603;
	const UNAUTHORIZED     = -32001;
	const FORBIDDEN        = -32003;
	const RATE_LIMITED     = -32029;

	/**
	 * Loader hook (called by AI\Module).
	 *
	 * @return void
	 */
	public function register() {
		Auth::register();

		\add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		\add_filter( 'rest_request_after_callbacks', array( $this, 'rewrite_invalid_json' ), 10, 3 );
		// After core's own rest_post_dispatch callbacks (e.g. the Allow header).
		\add_filter( 'rest_post_dispatch', array( $this, 'rewrite_core_errors' ), 20, 3 );
		\add_filter( 'rest_pre_serve_request', array( $this, 'serve_empty_202' ), 10, 4 );

		( new AdminRest() )->register();
	}

	/**
	 * Public URL of the MCP endpoint.
	 *
	 * @return string
	 */
	public static function endpoint_url(): string {
		return \rest_url( Support::REST_NAMESPACE . self::ROUTE );
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function register_routes() {
		\register_rest_route(
			Support::REST_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'handle' ),
					// Authorization is part of the protocol response (401 with
					// WWW-Authenticate, JSON-RPC error bodies), so it is done
					// in handle() rather than by a permission callback.
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'GET, DELETE',
					'callback'            => array( $this, 'method_not_allowed' ),
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * GET/DELETE: no SSE stream, no sessions.
	 *
	 * @return \WP_REST_Response
	 */
	public function method_not_allowed() {
		$response = self::rpc_error( null, self::INVALID_REQUEST, 'Method not allowed. Send JSON-RPC requests with POST.', 405 );
		$response->header( 'Allow', 'POST' );

		return $response;
	}

	/**
	 * POST handler.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response
	 */
	public function handle( \WP_REST_Request $request ) {
		// 1. DNS-rebinding guard.
		if ( ! self::origin_allowed( (string) $request->get_header( 'origin' ) ) ) {
			return self::rpc_error( null, self::FORBIDDEN, 'Origin not allowed.', 403 );
		}

		// 2. Switched on?
		if ( ! Settings::get( 'mcp_enabled' ) ) {
			return self::rpc_error( null, self::FORBIDDEN, 'The RevivePress MCP server is turned off. A site administrator can turn it on under RevivePress → AI.', 403 );
		}

		// 3 + 4. Credential.
		$auth = Auth::context();
		$ip   = RateLimiter::ip();

		if ( \in_array( $auth['type'], array( 'oauth', 'app_password', 'invalid_bearer' ), true ) ) {
			$wait = RateLimiter::blocked_for( 'auth', $ip );
			if ( $wait ) {
				return self::too_many( $wait );
			}
		}

		if ( 'invalid_bearer' === $auth['type'] ) {
			RateLimiter::hit( 'auth', $ip );
			return self::unauthorized( 'The access token is invalid or expired.', 'invalid_token' );
		}

		if ( 'probe' === $auth['type'] ) {
			return self::unauthorized( 'The access token is invalid or expired.', 'invalid_token' );
		}

		if ( 'cookie' === $auth['type'] ) {
			return self::unauthorized( 'Browser sessions cannot use the MCP endpoint. Connect with OAuth or a WordPress Application Password.' );
		}

		if ( 'none' === $auth['type'] ) {
			return self::unauthorized( 'Authentication required. Connect with OAuth or a WordPress Application Password.' );
		}

		// 5. Still allowed to manage RevivePress?
		if ( ! \current_user_can( Support::manage_capability() ) ) {
			if ( 'oauth' === $auth['type'] ) {
				return self::unauthorized( 'The user behind this token can no longer manage RevivePress.', 'invalid_token' );
			}

			return self::rpc_error( null, self::FORBIDDEN, 'This account cannot manage RevivePress.', 403 );
		}

		if ( 'oauth' === $auth['type'] ) {
			Store::mark_used( $auth['client_id'] );
		}

		// Protocol revision header (sent by clients after initialize).
		$header_version = \trim( (string) $request->get_header( 'mcp_protocol_version' ) );
		if ( '' !== $header_version && ! \in_array( $header_version, self::PROTOCOL_VERSIONS, true ) ) {
			return self::rpc_error( null, self::INVALID_REQUEST, 'Unsupported MCP-Protocol-Version. Supported: ' . \implode( ', ', self::PROTOCOL_VERSIONS ), 400 );
		}

		$response = ( new Protocol( $auth ) )->dispatch( (string) $request->get_body() );

		if ( ! $response->get_headers() || ! isset( $response->get_headers()['MCP-Protocol-Version'] ) ) {
			$response->header( 'MCP-Protocol-Version', '' !== $header_version ? $header_version : self::PROTOCOL_VERSIONS[0] );
		}

		return $response;
	}

	/**
	 * Whether an Origin header is acceptable: absent, or this site.
	 *
	 * @param string $origin Origin header.
	 *
	 * @return bool
	 */
	public static function origin_allowed( $origin ) {
		$origin = \strtolower( \trim( $origin ) );
		if ( '' === $origin ) {
			return true;
		}

		$allowed = array();
		foreach ( array( \home_url(), \site_url() ) as $url ) {
			$parts = \wp_parse_url( $url );
			if ( ! empty( $parts['host'] ) ) {
				$allowed[] = \strtolower( $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
			}
		}

		/**
		 * Filters the browser origins allowed to call the MCP endpoint
		 * (requests without an Origin header are always allowed).
		 *
		 * @since 2.1.0
		 *
		 * @param string[] $allowed Origins like `https://example.com`.
		 */
		$allowed = (array) \apply_filters( 'revivepress/mcp/allowed_origins', $allowed );

		return \in_array( $origin, \array_map( 'strtolower', $allowed ), true );
	}

	/**
	 * Core rejects a malformed JSON body (sent as application/json) before
	 * the callback runs; answer with a JSON-RPC parse error instead.
	 *
	 * @param \WP_REST_Response|\WP_Error|mixed $response Result so far.
	 * @param array                            $handler  Route handler.
	 * @param \WP_REST_Request                 $request  Request.
	 *
	 * @return \WP_REST_Response|\WP_Error|mixed
	 */
	public function rewrite_invalid_json( $response, $handler, $request ) {
		if ( \is_wp_error( $response ) && 'rest_invalid_json' === $response->get_error_code() && $request instanceof \WP_REST_Request
			&& '/' . Support::REST_NAMESPACE . self::ROUTE === \untrailingslashit( $request->get_route() ) ) {
			return self::rpc_error( null, self::PARSE_ERROR, 'Parse error: the body is not valid JSON.', 400 );
		}

		return $response;
	}

	/**
	 * Turn errors core produces before our callback runs (bad Application
	 * Password, malformed JSON body) into MCP-shaped responses.
	 *
	 * @param \WP_HTTP_Response $response Response.
	 * @param \WP_REST_Server   $server   Server.
	 * @param \WP_REST_Request  $request  Request.
	 *
	 * @return \WP_HTTP_Response
	 */
	public function rewrite_core_errors( $response, $server, $request ) {
		if ( ! $request instanceof \WP_REST_Request || '/' . Support::REST_NAMESPACE . self::ROUTE !== \untrailingslashit( $request->get_route() ) ) {
			return $response;
		}

		if ( $response instanceof \WP_HTTP_Response ) {
			// Only POST is meaningful to clients; GET/DELETE exist to answer 405.
			$response->header( 'Allow', 'POST' );
		}

		if ( ! $response instanceof \WP_REST_Response || $response->get_status() < 400 ) {
			return $response;
		}

		$data = $response->get_data();
		$code = \is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';

		// Already one of ours.
		if ( '' === $code ) {
			return $response;
		}

		if ( 'rest_invalid_json' === $code ) {
			return self::rpc_error( null, self::PARSE_ERROR, 'Parse error: the body is not valid JSON.', 400 );
		}

		if ( \in_array( $code, array( 'invalid_username', 'invalid_email', 'incorrect_password', 'application_passwords_disabled', 'application_passwords_disabled_for_user', 'rest_not_logged_in' ), true ) || 401 === $response->get_status() ) {
			$ip   = RateLimiter::ip();
			$wait = RateLimiter::blocked_for( 'auth', $ip );
			if ( $wait ) {
				return self::too_many( $wait );
			}

			RateLimiter::hit( 'auth', $ip );

			return self::unauthorized( 'The username or Application Password is not valid.' );
		}

		return $response;
	}

	/**
	 * Send 202 responses (notifications) with no body at all.
	 *
	 * @param bool              $served  Whether already served.
	 * @param \WP_HTTP_Response $result  Response.
	 * @param \WP_REST_Request  $request Request.
	 * @param \WP_REST_Server   $server  Server.
	 *
	 * @return bool
	 */
	public function serve_empty_202( $served, $result, $request, $server ) {
		if ( $served || ! $request instanceof \WP_REST_Request || ! $result instanceof \WP_HTTP_Response ) {
			return $served;
		}

		if ( 202 === $result->get_status() && '/' . Support::REST_NAMESPACE . self::ROUTE === \untrailingslashit( $request->get_route() ) && null === $result->get_data() ) {
			return true;
		}

		return $served;
	}

	/* ------------------------------------------------------------------ *
	 * Response helpers
	 * ------------------------------------------------------------------ */

	/**
	 * JSON-RPC error response.
	 *
	 * @param mixed  $id      Request ID (null when unknown).
	 * @param int    $code    JSON-RPC error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @param mixed  $data    Optional `error.data`.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rpc_error( $id, $code, $message, $status = 200, $data = null ) {
		$error = array(
			'code'    => (int) $code,
			'message' => $message,
		);

		if ( null !== $data ) {
			$error['data'] = $data;
		}

		$response = new \WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => $error,
			),
			$status
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * 401 with the OAuth discovery challenge.
	 *
	 * The body tells the self-test (and humans debugging with curl) whether
	 * an Authorization header reached PHP at all, the most common reason
	 * Application Passwords and bearer tokens "do not work" on some hosts.
	 *
	 * @param string $message Message.
	 * @param string $error   RFC 6750 error code ('' for a bare challenge).
	 *
	 * @return \WP_REST_Response
	 */
	public static function unauthorized( $message, $error = '' ) {
		$response = self::rpc_error(
			null,
			self::UNAUTHORIZED,
			$message,
			401,
			array(
				'auth_header_seen'  => Auth::header_seen(),
				'resource_metadata' => OAuth\Metadata::protected_resource_metadata_url(),
			)
		);
		$response->header( 'WWW-Authenticate', Auth::challenge( $error, '' !== $error ? $message : '' ) );

		return $response;
	}

	/**
	 * 429 for the failed-auth lockout.
	 *
	 * @param int $wait Seconds.
	 *
	 * @return \WP_REST_Response
	 */
	private static function too_many( $wait ) {
		$response = self::rpc_error( null, self::RATE_LIMITED, 'Too many failed authentication attempts from this address. Try again later.', 429, array( 'retry_after' => (int) $wait ) );
		$response->header( 'Retry-After', (string) (int) $wait );

		return $response;
	}
}
