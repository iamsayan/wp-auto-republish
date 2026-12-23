<?php
/**
 * OAuth 2.1 authorization server for URL-only MCP clients (Claude.ai custom
 * connectors, ChatGPT, …).
 *
 * Endpoints (all only while MCP is enabled):
 *  - discovery documents, at the RFC well-known paths and at REST copies:
 *      GET  revivepress/v1/oauth/protected-resource   (RFC 9728)
 *      GET  revivepress/v1/oauth/metadata             (RFC 8414)
 *  - POST revivepress/v1/oauth/register   Dynamic Client Registration (RFC 7591)
 *  - GET|POST /?revivepress_oauth=authorize   consent screen (front end, see Authorize)
 *  - POST revivepress/v1/oauth/token      authorization_code + refresh_token
 *  - POST revivepress/v1/oauth/revoke     token revocation (RFC 7009)
 *
 * The tokens it issues are accepted by Mcp\Auth on the MCP endpoint only.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Mcp\OAuth
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Mcp\OAuth;

use RevivePress\AI\Support;
use RevivePress\AI\Settings;
use RevivePress\AI\Mcp\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * Routes and well-known handling.
 */
final class Server {

	/**
	 * Loader hook (called by AI\Module).
	 *
	 * @return void
	 */
	public function register() {
		\add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// Before core serves REST (parse_request, 10) and before WP decides
		// the request is a 404.
		\add_action( 'parse_request', array( $this, 'maybe_serve_front' ), 0 );
		\add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
		\add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
	}

	/**
	 * Self-heal the table while MCP is enabled (or in wp-admin).
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( \is_admin() || Settings::get( 'mcp_enabled' ) ) {
			Store::maybe_install();
		}
	}

	/**
	 * Register REST routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$ns = Support::REST_NAMESPACE;

		\register_rest_route(
			$ns,
			'/oauth/protected-resource',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_protected_resource' ),
				'permission_callback' => '__return_true',
			)
		);

		\register_rest_route(
			$ns,
			'/oauth/metadata',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_authorization_server' ),
				'permission_callback' => '__return_true',
			)
		);

		\register_rest_route(
			$ns,
			'/oauth/register',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_register' ),
				'permission_callback' => '__return_true',
			)
		);

		\register_rest_route(
			$ns,
			'/oauth/token',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_token' ),
				'permission_callback' => '__return_true',
			)
		);

		\register_rest_route(
			$ns,
			'/oauth/revoke',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_revoke' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Front-end: well-known documents and the authorization endpoint
	 * ------------------------------------------------------------------ */

	/**
	 * Serve a well-known document or the authorization endpoint.
	 *
	 * @return void
	 */
	public function maybe_serve_front() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing only; Authorize verifies its own nonce.
		if ( isset( $_GET[ Metadata::AUTHORIZE_VAR ] ) && 'authorize' === $_GET[ Metadata::AUTHORIZE_VAR ] ) {
			( new Authorize() )->handle();
			exit;
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? \wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path = (string) \wp_parse_url( $uri, PHP_URL_PATH );

		if ( false === \strpos( $path, '/.well-known/oauth-' ) || ! Settings::get( 'mcp_enabled' ) ) {
			return;
		}

		$doc = Metadata::match_path( $path );
		if ( '' === $doc ) {
			return;
		}

		\status_header( 'OPTIONS' === self::method() ? 204 : 200 );
		\header( 'Content-Type: application/json; charset=utf-8' );
		\header( 'Access-Control-Allow-Origin: *' );
		\header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
		\header( 'Access-Control-Allow-Headers: Content-Type, MCP-Protocol-Version' );
		\header( 'Cache-Control: public, max-age=60' );
		\header( 'X-Content-Type-Options: nosniff' );

		if ( 'OPTIONS' !== self::method() ) {
			echo \wp_json_encode( Metadata::PRM === $doc ? Metadata::protected_resource() : Metadata::authorization_server(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		}

		exit;
	}

	/**
	 * Request method.
	 *
	 * @return string
	 */
	private static function method() {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? \strtoupper( \sanitize_text_field( \wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	}

	/* ------------------------------------------------------------------ *
	 * REST callbacks
	 * ------------------------------------------------------------------ */

	/**
	 * GET oauth/protected-resource.
	 *
	 * @return \WP_REST_Response
	 */
	public function rest_protected_resource() {
		if ( ! Settings::get( 'mcp_enabled' ) ) {
			return self::disabled();
		}

		return self::document( Metadata::protected_resource() );
	}

	/**
	 * GET oauth/metadata.
	 *
	 * @return \WP_REST_Response
	 */
	public function rest_authorization_server() {
		if ( ! Settings::get( 'mcp_enabled' ) ) {
			return self::disabled();
		}

		return self::document( Metadata::authorization_server() );
	}

	/**
	 * POST oauth/register (RFC 7591).
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response
	 */
	public function rest_register( \WP_REST_Request $request ) {
		if ( ! Settings::get( 'mcp_enabled' ) ) {
			return self::disabled();
		}

		$wait = RateLimiter::attempt( 'register', RateLimiter::ip() );
		if ( $wait ) {
			$response = self::error( 'too_many_requests', 'Too many client registrations from this address. Try again later.', 429 );
			$response->header( 'Retry-After', (string) $wait );
			return $response;
		}

		Store::maybe_install();
		Store::maybe_prune();

		$metadata = Clients::validate_registration( self::body( $request ) );
		if ( \is_wp_error( $metadata ) ) {
			return self::error( $metadata->get_error_code(), $metadata->get_error_message(), 400 );
		}

		if ( Store::count_clients() >= Store::max_clients() ) {
			Store::prune();

			// Still full: make room by dropping the oldest clients that never
			// completed an authorization, so junk registrations cannot block
			// new connections (2.1.2). Authorized clients are kept; refuse
			// only when every stored client was authorized.
			$evictions = 0;
			while ( Store::count_clients() >= Store::max_clients() && $evictions < 20 && Store::evict_unauthorized_client() ) {
				++$evictions;
			}

			if ( Store::count_clients() >= Store::max_clients() ) {
				return self::error( 'temporarily_unavailable', 'This site has reached its limit of registered MCP clients. Remove unused clients in RevivePress → AI Tools.', 503 );
			}
		}

		$client_id = Store::create_client( $metadata );
		if ( ! $client_id ) {
			return self::error( 'server_error', 'The client could not be stored.', 500 );
		}

		$client   = Store::get_client( $client_id );
		$response = self::no_store(
			\array_merge(
				array(
					'client_id'           => $client_id,
					'client_id_issued_at' => $client ? $client['created_at'] : \time(),
				),
				$metadata
			),
			201
		);

		return $response;
	}

	/**
	 * POST oauth/token.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response
	 */
	public function rest_token( \WP_REST_Request $request ) {
		if ( ! Settings::get( 'mcp_enabled' ) ) {
			return self::error( 'access_denied', 'MCP is turned off on this site.', 403 );
		}

		$params = self::body( $request );
		$grant  = self::param( $params, 'grant_type' );

		if ( 'authorization_code' === $grant ) {
			$result = $this->exchange_code( $params );
		} elseif ( 'refresh_token' === $grant ) {
			$result = $this->exchange_refresh( $params );
		} else {
			return self::error( 'unsupported_grant_type', 'grant_type must be authorization_code or refresh_token.', 400 );
		}

		if ( \is_wp_error( $result ) ) {
			$data   = $result->get_error_data();
			$status = \is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;

			// The failed-attempt lockout only refuses further failures (2.1.2):
			// a valid code or refresh token is honoured even when others
			// behind the same egress IP have been locked out.
			if ( \in_array( $result->get_error_code(), array( 'invalid_grant', 'invalid_client' ), true ) ) {
				$ip   = RateLimiter::ip();
				$wait = RateLimiter::blocked_for( 'auth', $ip );
				if ( $wait ) {
					$response = self::error( 'slow_down', 'Too many failed attempts from this address. Try again later.', 429 );
					$response->header( 'Retry-After', (string) $wait );
					return $response;
				}

				RateLimiter::hit( 'auth', $ip );
			}

			return self::error( $result->get_error_code(), $result->get_error_message(), $status );
		}

		return self::no_store( $result );
	}

	/**
	 * POST oauth/revoke (RFC 7009). Always 200 for well-formed requests,
	 * whether or not the token existed.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response
	 */
	public function rest_revoke( \WP_REST_Request $request ) {
		$params = self::body( $request );
		$token  = self::param( $params, 'token' );

		if ( '' === $token ) {
			return self::error( 'invalid_request', 'token is required.', 400 );
		}

		Store::revoke_token( $token, self::param( $params, 'client_id' ) );

		return self::no_store( new \stdClass() );
	}

	/* ------------------------------------------------------------------ *
	 * Grants
	 * ------------------------------------------------------------------ */

	/**
	 * authorization_code grant.
	 *
	 * @param array $params Body.
	 *
	 * @return array|\WP_Error Token response.
	 */
	private function exchange_code( array $params ) {
		$code      = self::param( $params, 'code' );
		$client_id = self::param( $params, 'client_id' );
		$redirect  = self::param( $params, 'redirect_uri' );
		$verifier  = self::param( $params, 'code_verifier' );
		$resource  = self::param( $params, 'resource' );

		if ( '' === $code || '' === $client_id || '' === $redirect || '' === $verifier ) {
			return new \WP_Error( 'invalid_request', 'code, client_id, redirect_uri and code_verifier are required.' );
		}

		if ( ! \preg_match( '/^[A-Za-z0-9\-._~]{43,128}$/', $verifier ) ) {
			return new \WP_Error( 'invalid_request', 'code_verifier must be 43-128 characters of [A-Za-z0-9-._~].' );
		}

		$client = Store::get_client( $client_id );
		if ( ! $client ) {
			return new \WP_Error( 'invalid_client', 'Unknown client_id.', array( 'status' => 401 ) );
		}

		$row = Store::consume_code( $code );
		if ( ! $row ) {
			return new \WP_Error( 'invalid_grant', 'The authorization code is invalid, expired or already used.' );
		}

		$data      = $row['data'];
		$challenge = isset( $data['code_challenge'] ) ? (string) $data['code_challenge'] : '';
		$computed  = \rtrim( \strtr( \base64_encode( \hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$ok = \hash_equals( (string) $row['client_id'], $client_id )
			&& isset( $data['redirect_uri'] ) && \hash_equals( (string) $data['redirect_uri'], $redirect )
			&& '' !== $challenge && \hash_equals( $challenge, $computed );

		if ( $ok && '' !== $resource ) {
			$ok = isset( $data['resource'] ) && Metadata::same_resource( $data['resource'], $resource );
		}

		if ( ! $ok ) {
			Store::revoke_grant( $row['grant_id'] );
			return new \WP_Error( 'invalid_grant', 'The authorization code does not match this client, redirect_uri, code_verifier or resource.' );
		}

		if ( ! \user_can( (int) $row['user_id'], Support::manage_capability() ) ) {
			Store::revoke_grant( $row['grant_id'] );
			return new \WP_Error( 'invalid_grant', 'The approving user can no longer manage RevivePress.' );
		}

		$tokens = Store::issue_tokens( $client_id, (int) $row['user_id'], $row['scope'], $row['grant_id'], isset( $data['resource'] ) ? (string) $data['resource'] : Metadata::resource() );

		return $tokens ? $tokens : new \WP_Error( 'server_error', 'Tokens could not be issued.', array( 'status' => 500 ) );
	}

	/**
	 * refresh_token grant, with rotation.
	 *
	 * @param array $params Body.
	 *
	 * @return array|\WP_Error Token response.
	 */
	private function exchange_refresh( array $params ) {
		$token     = self::param( $params, 'refresh_token' );
		$client_id = self::param( $params, 'client_id' );
		$resource  = self::param( $params, 'resource' );
		$scope     = self::param( $params, 'scope' );

		if ( '' === $token || '' === $client_id ) {
			return new \WP_Error( 'invalid_request', 'refresh_token and client_id are required.' );
		}

		if ( ! Store::get_client( $client_id ) ) {
			return new \WP_Error( 'invalid_client', 'Unknown client_id.', array( 'status' => 401 ) );
		}

		$row = Store::consume_refresh( $token );
		if ( ! $row ) {
			return new \WP_Error( 'invalid_grant', 'The refresh token is invalid, expired or already used.' );
		}

		$data      = $row['data'];
		$stored_rs = isset( $data['resource'] ) ? (string) $data['resource'] : Metadata::resource();

		if ( ! \hash_equals( (string) $row['client_id'], $client_id ) || ( '' !== $resource && ! Metadata::same_resource( $stored_rs, $resource ) ) ) {
			Store::revoke_grant( $row['grant_id'] );
			return new \WP_Error( 'invalid_grant', 'The refresh token was not issued to this client or resource.' );
		}

		if ( ! \user_can( (int) $row['user_id'], Support::manage_capability() ) ) {
			Store::revoke_grant( $row['grant_id'] );
			return new \WP_Error( 'invalid_grant', 'The approving user can no longer manage RevivePress.' );
		}

		// Optional down-scoping: the new scope may only narrow the grant.
		$granted = $row['scope'];
		if ( '' !== $scope ) {
			$asked = Store::normalize_scope( $scope );
			// Asking for more gets what was granted (the response names it):
			// the token is already used up here, so an error would
			// disconnect the app.
			if ( ! Store::scope_allows_write( $asked ) || Store::scope_allows_write( $granted ) ) {
				$granted = $asked;
			}
		}

		$tokens = Store::issue_tokens( $client_id, (int) $row['user_id'], $granted, $row['grant_id'], $stored_rs );

		return $tokens ? $tokens : new \WP_Error( 'server_error', 'Tokens could not be issued.', array( 'status' => 500 ) );
	}

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Body parameters only (form or JSON), never the query string.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return array
	 */
	private static function body( \WP_REST_Request $request ) {
		$json   = $request->get_json_params();
		$form   = $request->get_body_params();
		$params = \array_merge( \is_array( $form ) ? $form : array(), \is_array( $json ) ? $json : array() );

		// Some public clients send `client_id:` as HTTP Basic credentials
		// instead of in the body. Accept the ID from there (the secret, if
		// any, is ignored: public clients have none).
		if ( ! isset( $params['client_id'] ) ) {
			$basic = self::basic_client_id( (string) $request->get_header( 'authorization' ) );
			if ( '' !== $basic ) {
				$params['client_id'] = $basic;
			}
		}

		return $params;
	}

	/**
	 * Client ID from an `Authorization: Basic` header ('' when none).
	 *
	 * @param string $header Authorization header.
	 *
	 * @return string
	 */
	private static function basic_client_id( $header ) {
		if ( 0 !== \stripos( $header, 'basic ' ) ) {
			return '';
		}

		$decoded = \base64_decode( \trim( \substr( $header, 6 ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $decoded || false === \strpos( $decoded, ':' ) ) {
			return '';
		}

		return \rawurldecode( \strstr( $decoded, ':', true ) );
	}

	/**
	 * One string parameter ('' when absent or not a string).
	 *
	 * @param array  $params Params.
	 * @param string $key    Key.
	 *
	 * @return string
	 */
	private static function param( array $params, $key ) {
		return isset( $params[ $key ] ) && \is_scalar( $params[ $key ] ) ? \trim( (string) $params[ $key ] ) : '';
	}

	/**
	 * JSON response with no-store caching (token endpoint rules).
	 *
	 * @param mixed $data   Body.
	 * @param int   $status HTTP status.
	 *
	 * @return \WP_REST_Response
	 */
	private static function no_store( $data, $status = 200 ) {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}

	/**
	 * Public discovery document response.
	 *
	 * @param array $doc Document.
	 *
	 * @return \WP_REST_Response
	 */
	private static function document( array $doc ) {
		$response = new \WP_REST_Response( $doc, 200 );
		$response->header( 'Access-Control-Allow-Origin', '*' );
		$response->header( 'Cache-Control', 'public, max-age=60' );

		return $response;
	}

	/**
	 * OAuth error response (RFC 6749 §5.2).
	 *
	 * @param string $code        Error code.
	 * @param string $description Description.
	 * @param int    $status      HTTP status.
	 *
	 * @return \WP_REST_Response
	 */
	private static function error( $code, $description, $status = 400 ) {
		$response = self::no_store(
			array(
				'error'             => $code,
				'error_description' => $description,
			),
			$status
		);

		return $response;
	}

	/**
	 * Response for any OAuth endpoint while MCP is off.
	 *
	 * @return \WP_REST_Response
	 */
	private static function disabled() {
		return self::error( 'not_found', 'MCP is turned off on this site. The owner can turn it on under RevivePress → AI Tools.', 404 );
	}
}
