<?php
/**
 * Who is calling the MCP endpoint, and with what credential.
 *
 * Two credentials are accepted, both only on the MCP route:
 *  - WordPress Application Passwords (HTTP Basic), authenticated by core;
 *    detected through `rest_get_authenticated_app_password()`.
 *  - OAuth bearer tokens issued by Mcp\OAuth, resolved here on
 *    `determine_current_user` (late, so core's handlers run first) for
 *    requests to the MCP route only.
 *
 * Browser cookie sessions are never accepted on the MCP route, even with a
 * valid REST nonce: an MCP client is not a browser tab, and refusing cookies
 * closes the CSRF door entirely.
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
 * Credential detection for the MCP route.
 */
final class Auth {

	/**
	 * Bearer tokens with this prefix are never valid and never count as a
	 * failed attempt: the self-test uses one to see whether the
	 * Authorization header reaches PHP.
	 */
	const PROBE_PREFIX = 'rvp_selftest_';

	/**
	 * Bearer resolution result for this request.
	 *
	 * @var array{state:string,user_id:int,scope:string,client_id:string}|null
	 */
	private static $bearer = null;

	/**
	 * Hook into core authentication.
	 *
	 * @return void
	 */
	public static function register() {
		\add_filter( 'determine_current_user', array( __CLASS__, 'determine_user' ), 100 );
		\add_filter( 'application_password_is_api_request', array( __CLASS__, 'app_password_request' ) );
	}

	/**
	 * REST route of the current HTTP request ('' when not a REST request),
	 * worked out from the raw request so it works before REST has booted.
	 *
	 * @return string E.g. `/revivepress/v1/mcp`.
	 */
	public static function current_route() {
		if ( ! self::is_front_controller() ) {
			return '';
		}

		// Same precedence as WP::parse_request(): a `rest_route` in the POST
		// body, then in the query string, overrides the /wp-json/ path. Missing
		// the POST case would let a bearer token sent to /wp-json/<ns>/mcp
		// authenticate whatever route the body names.
		// phpcs:disable WordPress.Security.NonceVerification
		foreach ( array( $_POST, $_GET ) as $source ) {
			if ( isset( $source['rest_route'] ) ) {
				return \is_string( $source['rest_route'] ) ? '/' . \trim( \wp_unslash( $source['rest_route'] ), '/' ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared, never output.
			}
		}
		// phpcs:enable

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? \wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$path = (string) \wp_parse_url( $uri, PHP_URL_PATH );
		$pre  = \preg_quote( \trim( \rest_get_url_prefix(), '/' ), '#' );
		$home = \preg_quote( \untrailingslashit( (string) \wp_parse_url( \home_url(), PHP_URL_PATH ) ), '#' );

		// Anchored at the site root, as core's own rewrite rule is.
		if ( \preg_match( '#^' . $home . '/(?:index\.php/)?' . $pre . '(/.*)?$#', $path, $m ) ) {
			return '/' . \trim( isset( $m[1] ) ? \rawurldecode( $m[1] ) : '', '/' );
		}

		return '';
	}

	/**
	 * Whether this request runs through WordPress' front controller
	 * (index.php), the only entry point that serves REST. Any other PHP file
	 * of the install (admin-ajax.php, wp-comments-post.php, wp-login.php, …)
	 * may carry `/wp-json/…/mcp` as PATH_INFO or a `rest_route` parameter,
	 * but must never be authenticated by a bearer token.
	 *
	 * @return bool
	 */
	private static function is_front_controller() {
		$file = isset( $_SERVER['SCRIPT_FILENAME'] ) && \is_string( $_SERVER['SCRIPT_FILENAME'] ) ? \wp_normalize_path( \wp_unslash( $_SERVER['SCRIPT_FILENAME'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( '' === $file ) {
			return true;
		}

		// The front controller is the install's index.php, or the one a level
		// up when WordPress lives in a subdirectory. Other index.php files
		// (wp-admin/index.php, "silence is golden" stubs) are not it.
		$abs  = \trailingslashit( \wp_normalize_path( ABSPATH ) );
		$root = \trailingslashit( \wp_normalize_path( \dirname( ABSPATH ) ) );

		if ( $abs . 'index.php' === $file || $root . 'index.php' === $file ) {
			return true;
		}

		// Scripts outside the install (WP-CLI, test runners) are not web entry points.
		return 0 !== \strpos( $file, $root );
	}

	/**
	 * Whether the current request targets the MCP route.
	 *
	 * @return bool
	 */
	public static function is_mcp_request() {
		return '/' . Support::REST_NAMESPACE . '/mcp' === \untrailingslashit( self::current_route() );
	}

	/**
	 * Whether the current request targets one of the OAuth REST routes.
	 *
	 * @return bool
	 */
	public static function is_oauth_request() {
		return 0 === \strpos( self::current_route(), '/' . Support::REST_NAMESPACE . '/oauth/' );
	}

	/**
	 * Let core try Application Passwords on the MCP route even if it looks
	 * at the user before REST_REQUEST is defined; keep it off the OAuth
	 * routes, where `Authorization: Basic client_id:` is a client
	 * identifier, not a WordPress login.
	 *
	 * @param bool $is_api Core's verdict.
	 *
	 * @return bool
	 */
	public static function app_password_request( $is_api ) {
		if ( self::is_oauth_request() ) {
			return false;
		}

		return self::is_mcp_request() ? true : $is_api;
	}

	/**
	 * The raw Authorization header, including servers that only pass it on
	 * as REDIRECT_HTTP_AUTHORIZATION (Apache + CGI/FastCGI rewrites).
	 *
	 * @return string
	 */
	public static function authorization_header() {
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) && \is_string( $_SERVER[ $key ] ) ) {
				return \trim( \wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}

		if ( \function_exists( 'getallheaders' ) ) {
			foreach ( (array) \getallheaders() as $name => $value ) {
				if ( 'authorization' === \strtolower( (string) $name ) && \is_string( $value ) && '' !== $value ) {
					return \trim( $value );
				}
			}
		}

		return '';
	}

	/**
	 * Whether any Authorization credential reached PHP.
	 *
	 * @return bool
	 */
	public static function header_seen() {
		return '' !== self::authorization_header() || isset( $_SERVER['PHP_AUTH_USER'] );
	}

	/**
	 * Bearer token from the Authorization header ('' when none).
	 *
	 * @return string
	 */
	public static function bearer_token() {
		$header = self::authorization_header();

		if ( \preg_match( '/^Bearer\s+([A-Za-z0-9\-._~+\/]+=*)$/i', $header, $m ) ) {
			return $m[1];
		}

		return '';
	}

	/**
	 * `determine_current_user` callback: resolve an OAuth bearer token on
	 * the MCP route. A bearer header always wins over a cookie; an invalid
	 * one leaves the request anonymous.
	 *
	 * @param int|false $user_id User found by earlier handlers.
	 *
	 * @return int|false
	 */
	public static function determine_user( $user_id ) {
		if ( ! self::is_mcp_request() ) {
			return $user_id;
		}

		$token = self::bearer_token();
		if ( '' === $token ) {
			return $user_id;
		}

		self::$bearer = array(
			'state'     => 'invalid',
			'user_id'   => 0,
			'scope'     => '',
			'client_id' => '',
		);

		if ( 0 === \strpos( $token, self::PROBE_PREFIX ) ) {
			self::$bearer['state'] = 'probe';
			return false;
		}

		// Tokens are kept while MCP is off, but not honoured.
		if ( ! Settings::get( 'mcp_enabled' ) ) {
			return false;
		}

		$row = Store::find_access_token( $token );
		if ( ! $row || ! \get_userdata( (int) $row['user_id'] ) ) {
			return false;
		}

		self::$bearer = array(
			'state'     => 'valid',
			'user_id'   => (int) $row['user_id'],
			'scope'     => (string) $row['scope'],
			'client_id' => (string) $row['client_id'],
		);

		// The bearer token, not a cookie, authenticated this request: stop
		// core's cookie/nonce check from logging the user back out.
		$GLOBALS['wp_rest_auth_cookie'] = false; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		return (int) $row['user_id'];
	}

	/**
	 * The credential behind the current request.
	 *
	 * @return array{type:string,user_id:int,scope:string,client_id:string}
	 *         type: 'oauth' | 'app_password' | 'invalid_bearer' | 'probe' | 'cookie' | 'none'.
	 */
	public static function context() {
		// Make sure the user (and our bearer state) has been determined.
		$user_id = \get_current_user_id();

		if ( null !== self::$bearer ) {
			if ( 'valid' === self::$bearer['state'] && $user_id === self::$bearer['user_id'] ) {
				return array(
					'type'      => 'oauth',
					'user_id'   => $user_id,
					'scope'     => self::$bearer['scope'],
					'client_id' => self::$bearer['client_id'],
				);
			}

			return array(
				'type'      => 'probe' === self::$bearer['state'] ? 'probe' : 'invalid_bearer',
				'user_id'   => 0,
				'scope'     => '',
				'client_id' => '',
			);
		}

		if ( $user_id && \function_exists( 'rest_get_authenticated_app_password' ) && \rest_get_authenticated_app_password() ) {
			return array(
				'type'      => 'app_password',
				'user_id'   => $user_id,
				'scope'     => '',
				'client_id' => '',
			);
		}

		return array(
			'type'      => $user_id ? 'cookie' : 'none',
			'user_id'   => 0,
			'scope'     => '',
			'client_id' => '',
		);
	}

	/**
	 * Forget the bearer state (tests, or a new request in the same process).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$bearer = null;
	}

	/**
	 * Value of the `WWW-Authenticate` challenge on a 401.
	 *
	 * @param string $error       Optional RFC 6750 error code (e.g. invalid_token).
	 * @param string $description Optional description.
	 *
	 * @return string
	 */
	public static function challenge( $error = '', $description = '' ) {
		$parts = array(
			'realm="RevivePress MCP"',
			'resource_metadata="' . OAuth\Metadata::protected_resource_metadata_url() . '"',
			'scope="' . \implode( ' ', OAuth\Metadata::advertised_scopes() ) . '"',
		);

		if ( '' !== $error ) {
			$parts[] = 'error="' . $error . '"';
		}

		if ( '' !== $description ) {
			$parts[] = 'error_description="' . \str_replace( array( '"', '\\' ), '', $description ) . '"';
		}

		return 'Bearer ' . \implode( ', ', $parts );
	}
}
