<?php
/**
 * Dynamic Client Registration (RFC 7591) rules and redirect URI matching.
 *
 * Only public clients are registered (`token_endpoint_auth_method: none`):
 * every MCP client that registers itself runs on a user's machine or as a
 * hosted connector, and PKCE (mandatory, S256) is what binds a code to the
 * client that started the flow.
 *
 * Accepted redirect URIs (no fragment, no user info, at most 2,000 chars):
 *  - `https://` with any host — hosted connectors such as Claude.ai and
 *    ChatGPT;
 *  - `http://` only on the loopback hosts `localhost`, `127.0.0.1` and
 *    `[::1]` — desktop apps and CLIs (RFC 8252 §7.3). As RFC 8252 requires,
 *    the port of a loopback URI may differ at authorization time; scheme,
 *    host and path must still match exactly;
 *  - private-use (custom) schemes in reverse-DNS form, i.e. containing a
 *    dot, such as `com.example.app:/callback` (RFC 8252 §7.1), plus a short
 *    filterable allow-list of well-known editor schemes without a dot
 *    (`cursor`, `vscode`, `vscode-insiders`). Any app on a machine can claim
 *    a custom scheme, so the consent screen names the scheme prominently and
 *    PKCE keeps an intercepted code useless.
 * `javascript:`, `data:`, `file:` and other schemes are always refused.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Mcp\OAuth
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Mcp\OAuth;


use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;

/**
 * Client metadata validation.
 */
final class Clients {

	use Hooker;

	/**
	 * Maximum redirect URIs per client.
	 */
	const MAX_REDIRECT_URIS = 10;

	/**
	 * Schemes that are never acceptable, even through the filter.
	 */
	const FORBIDDEN_SCHEMES = array( 'javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'ftp', 'ws', 'wss', 'mailto', 'tel' );

	/**
	 * Whether a host is a loopback host.
	 *
	 * @param string $host Host (IPv6 with or without brackets).
	 *
	 * @return bool
	 */
	public static function is_loopback_host( $host ) {
		$host = \strtolower( \trim( (string) $host, '[]' ) );

		return \in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true );
	}

	/**
	 * Custom schemes without a dot that are accepted anyway (filterable).
	 *
	 * @return string[]
	 */
	private static function allowed_plain_schemes() {
		/**
		 * Filters the private-use URI schemes without a dot that RevivePress
		 * accepts as OAuth redirect URIs.
		 *
		 * @since 2.1.0
		 *
		 * @param string[] $schemes Default: cursor, vscode, vscode-insiders.
		 */
		$schemes = (array) self::do_filter( 'mcp/oauth_custom_schemes', array( 'cursor', 'vscode', 'vscode-insiders' ) );

		return \array_map( 'strtolower', \array_map( 'strval', $schemes ) );
	}

	/**
	 * Validate one redirect URI.
	 *
	 * @param mixed $uri Candidate.
	 *
	 * @return true|string True, or a reason for the error description.
	 */
	public static function validate_redirect_uri( $uri ) {
		if ( ! \is_string( $uri ) || '' === $uri || \strlen( $uri ) > 2000 ) {
			return 'redirect_uris must be non-empty strings.';
		}

		if ( \preg_match( '/[\x00-\x20\x7f"<>\\\\^`{|}]/', $uri ) ) {
			return 'redirect_uris must not contain spaces or control characters.';
		}

		if ( false !== \strpos( $uri, '#' ) ) {
			return 'redirect_uris must not contain a fragment.';
		}

		if ( ! \preg_match( '/^([a-zA-Z][a-zA-Z0-9+.\-]*):(.*)$/', $uri, $m ) ) {
			return 'redirect_uris must be absolute URIs.';
		}

		$scheme = \strtolower( $m[1] );

		if ( \in_array( $scheme, self::FORBIDDEN_SCHEMES, true ) ) {
			return 'This redirect URI scheme is not allowed.';
		}

		if ( 'https' === $scheme || 'http' === $scheme ) {
			$parts = \wp_parse_url( $uri );

			if ( empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return 'redirect_uris must have a host and no user info.';
			}

			if ( 'http' === $scheme && ! self::is_loopback_host( $parts['host'] ) ) {
				return 'http:// redirect URIs are only allowed for localhost, 127.0.0.1 and [::1]. Use https://.';
			}

			return true;
		}

		// Private-use scheme: reverse-DNS (contains a dot) or allow-listed.
		if ( false === \strpos( $scheme, '.' ) && ! \in_array( $scheme, self::allowed_plain_schemes(), true ) ) {
			return 'Custom URI schemes must be in reverse-DNS form (e.g. com.example.app:/callback).';
		}

		return true;
	}

	/**
	 * Validate a registration request and build the metadata we store.
	 *
	 * @param array $body Request body.
	 *
	 * @return array|\WP_Error Metadata, or an error whose code is the OAuth
	 *                         error (`invalid_redirect_uri`, `invalid_client_metadata`).
	 */
	public static function validate_registration( array $body ) {
		$uris = isset( $body['redirect_uris'] ) ? $body['redirect_uris'] : null;

		if ( ! \is_array( $uris ) || ! $uris || ! \wp_is_numeric_array( $uris ) ) {
			return new \WP_Error( 'invalid_redirect_uri', 'redirect_uris is required and must be a non-empty array.' );
		}

		if ( \count( $uris ) > self::MAX_REDIRECT_URIS ) {
			return new \WP_Error( 'invalid_redirect_uri', 'Too many redirect_uris.' );
		}

		foreach ( $uris as $uri ) {
			$valid = self::validate_redirect_uri( $uri );
			if ( true !== $valid ) {
				return new \WP_Error( 'invalid_redirect_uri', $valid );
			}
		}

		$grant_types = isset( $body['grant_types'] ) ? (array) $body['grant_types'] : array( 'authorization_code', 'refresh_token' );
		if ( \array_diff( $grant_types, array( 'authorization_code', 'refresh_token' ) ) ) {
			return new \WP_Error( 'invalid_client_metadata', 'Only the authorization_code and refresh_token grant types are supported.' );
		}

		$response_types = isset( $body['response_types'] ) ? (array) $body['response_types'] : array( 'code' );
		if ( \array_diff( $response_types, array( 'code' ) ) ) {
			return new \WP_Error( 'invalid_client_metadata', 'Only the code response type is supported.' );
		}

		$name = isset( $body['client_name'] ) && \is_string( $body['client_name'] ) ? \sanitize_text_field( $body['client_name'] ) : '';
		$name = '' === $name ? 'MCP client' : \mb_substr( $name, 0, 100 );

		$client_uri = '';
		if ( isset( $body['client_uri'] ) && \is_string( $body['client_uri'] ) && 0 === \stripos( $body['client_uri'], 'https://' ) ) {
			$client_uri = \esc_url_raw( \mb_substr( $body['client_uri'], 0, 500 ), array( 'https' ) );
		}

		return array(
			'client_name'                => $name,
			'client_uri'                 => $client_uri,
			'redirect_uris'              => \array_values( \array_unique( \array_map( 'strval', $uris ) ) ),
			// Public clients only: whatever was asked for, no secret is issued.
			'token_endpoint_auth_method' => 'none',
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
		);
	}

	/**
	 * Whether a redirect URI from an authorization request matches one the
	 * client registered: exact string match, except that a loopback http
	 * URI may use any port (RFC 8252 §7.3).
	 *
	 * @param array  $client Client row (decoded).
	 * @param string $uri    Redirect URI from the request.
	 *
	 * @return bool
	 */
	public static function redirect_matches( array $client, $uri ) {
		$uri        = (string) $uri;
		$registered = isset( $client['data']['redirect_uris'] ) ? (array) $client['data']['redirect_uris'] : array();

		foreach ( $registered as $candidate ) {
			$candidate = (string) $candidate;

			if ( \hash_equals( $candidate, $uri ) ) {
				return true;
			}

			$a = \wp_parse_url( $candidate );
			$b = \wp_parse_url( $uri );

			if ( ! \is_array( $a ) || ! \is_array( $b ) || empty( $a['host'] ) || empty( $b['host'] ) ) {
				continue;
			}

			if ( 'http' !== \strtolower( (string) $a['scheme'] ) || ! self::is_loopback_host( $a['host'] ) ) {
				continue;
			}

			// Loopback: compare everything but the port.
			$strip = function ( $parts ) {
				unset( $parts['port'] );
				$parts['scheme'] = \strtolower( (string) $parts['scheme'] );
				$parts['host']   = \strtolower( (string) $parts['host'] );
				return $parts;
			};

			if ( $strip( $a ) === $strip( $b ) ) {
				return true;
			}
		}

		return false;
	}
}
