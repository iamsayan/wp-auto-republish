<?php
/**
 * URLs and discovery documents of the MCP OAuth server.
 *
 *  - Protected Resource Metadata (RFC 9728) describes the MCP endpoint and
 *    names us as its authorization server.
 *  - Authorization Server Metadata (RFC 8414) lists our endpoints.
 *
 * The issuer is the REST base `…/wp-json/revivepress/v1/oauth`, so the RFC
 * "path insert" URLs are:
 *
 *   /.well-known/oauth-protected-resource/wp-json/revivepress/v1/mcp
 *   /.well-known/oauth-authorization-server/wp-json/revivepress/v1/oauth
 *
 * Both are also served at REST URLs (always reachable, even where the web
 * server keeps `/.well-known/` away from WordPress) and, unless filtered
 * off, at the bare root paths for clients that ignore the path component.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Mcp\OAuth
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Mcp\OAuth;

use RevivePress\AI\Support;
use RevivePress\AI\Settings;
use RevivePress\AI\Mcp\Server as McpServer;
use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Discovery URLs and documents.
 */
final class Metadata {

	use Hooker;

	/**
	 * Well-known suffixes.
	 */
	const PRM = 'oauth-protected-resource';
	const ASM = 'oauth-authorization-server';

	/**
	 * Query var of the front-end authorization endpoint.
	 */
	const AUTHORIZE_VAR = 'revivepress_oauth';

	/**
	 * Issuer identifier (no trailing slash).
	 *
	 * @return string
	 */
	public static function issuer() {
		return \untrailingslashit( \rest_url( Support::REST_NAMESPACE . '/oauth' ) );
	}

	/**
	 * Resource identifier: the MCP endpoint URL.
	 *
	 * @return string
	 */
	public static function resource() {
		return McpServer::endpoint_url();
	}

	/**
	 * Whether two resource identifiers are the same (trailing slash and
	 * scheme/host case ignored).
	 *
	 * @param string $a First.
	 * @param string $b Second.
	 *
	 * @return bool
	 */
	public static function same_resource( $a, $b ) {
		$norm = function ( $url ) {
			$url   = \untrailingslashit( \trim( (string) $url ) );
			$parts = \explode( '://', $url, 2 );
			if ( 2 !== \count( $parts ) ) {
				return $url;
			}
			$slash = \strpos( $parts[1], '/' );
			$host  = false === $slash ? $parts[1] : \substr( $parts[1], 0, $slash );
			$rest  = false === $slash ? '' : \substr( $parts[1], $slash );
			return \strtolower( $parts[0] ) . '://' . \strtolower( $host ) . $rest;
		};

		return \hash_equals( $norm( $a ), $norm( $b ) );
	}

	/**
	 * RFC 8615 "path insert" URL for a document about `$url`, or '' when the
	 * URL carries a query string (plain permalinks), which the well-known
	 * scheme cannot express.
	 *
	 * @param string $suffix Well-known suffix (self::PRM or self::ASM).
	 * @param string $url    Resource or issuer URL.
	 *
	 * @return string
	 */
	public static function well_known_url( $suffix, $url ) {
		$parts = \wp_parse_url( $url );

		if ( ! \is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['query'] ) ) {
			return '';
		}

		$origin = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$path   = isset( $parts['path'] ) ? \untrailingslashit( $parts['path'] ) : '';

		return $origin . '/.well-known/' . $suffix . $path;
	}

	/**
	 * URL advertised in `WWW-Authenticate: Bearer resource_metadata=…`.
	 *
	 * The REST copy is used because it works on every server configuration;
	 * the well-known copies serve clients that probe on their own.
	 *
	 * @return string
	 */
	public static function protected_resource_metadata_url() {
		return \rest_url( Support::REST_NAMESPACE . '/oauth/protected-resource' );
	}

	/**
	 * Canonical Authorization Server Metadata URL (well-known form when the
	 * permalink structure allows it, REST copy otherwise).
	 *
	 * @return string
	 */
	public static function authorization_server_metadata_url() {
		$url = self::well_known_url( self::ASM, self::issuer() );

		return '' !== $url ? $url : \rest_url( Support::REST_NAMESPACE . '/oauth/metadata' );
	}

	/**
	 * Front-end authorization endpoint. Not a REST route: it needs the
	 * normal wp-login cookie flow.
	 *
	 * @return string
	 */
	public static function authorize_url() {
		return \add_query_arg( self::AUTHORIZE_VAR, 'authorize', \home_url( '/' ) );
	}

	/**
	 * Token endpoint.
	 *
	 * @return string
	 */
	public static function token_url() {
		return \rest_url( Support::REST_NAMESPACE . '/oauth/token' );
	}

	/**
	 * Registration endpoint.
	 *
	 * @return string
	 */
	public static function registration_url() {
		return \rest_url( Support::REST_NAMESPACE . '/oauth/register' );
	}

	/**
	 * Revocation endpoint.
	 *
	 * @return string
	 */
	public static function revocation_url() {
		return \rest_url( Support::REST_NAMESPACE . '/oauth/revoke' );
	}

	/**
	 * Scopes to advertise: write only while the owner allows write tools.
	 *
	 * @return string[]
	 */
	public static function advertised_scopes() {
		$scopes = array( Store::SCOPE_READ );

		if ( Settings::get( 'mcp_allow_write' ) ) {
			$scopes[] = Store::SCOPE_WRITE;
		}

		return $scopes;
	}

	/**
	 * Protected Resource Metadata document (RFC 9728).
	 *
	 * @return array
	 */
	public static function protected_resource() {
		return array(
			'resource'                              => self::resource(),
			'authorization_servers'                 => array( self::issuer() ),
			'scopes_supported'                      => self::advertised_scopes(),
			'bearer_methods_supported'              => array( 'header' ),
			'resource_name'                         => \sprintf( 'RevivePress on %s', \wp_specialchars_decode( \get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'resource_documentation'                => \RevivePress\Helpers\Docs::BASE . 'ai/mcp/',
		);
	}

	/**
	 * Authorization Server Metadata document (RFC 8414).
	 *
	 * @return array
	 */
	public static function authorization_server() {
		return array(
			'issuer'                                         => self::issuer(),
			'authorization_endpoint'                         => self::authorize_url(),
			'token_endpoint'                                 => self::token_url(),
			'registration_endpoint'                          => self::registration_url(),
			'revocation_endpoint'                            => self::revocation_url(),
			'scopes_supported'                               => array( Store::SCOPE_READ, Store::SCOPE_WRITE ),
			'response_types_supported'                       => array( 'code' ),
			'response_modes_supported'                       => array( 'query' ),
			'grant_types_supported'                          => array( 'authorization_code', 'refresh_token' ),
			'token_endpoint_auth_methods_supported'          => array( 'none' ),
			'revocation_endpoint_auth_methods_supported'     => array( 'none' ),
			'code_challenge_methods_supported'               => array( 'S256' ),
			'authorization_response_iss_parameter_supported' => true,
			'service_documentation'                          => \RevivePress\Helpers\Docs::BASE . 'ai/mcp/',
		);
	}

	/**
	 * Which document (if any) a request path asks for.
	 *
	 * Matches the path-insert forms at the origin root and, for sites whose
	 * home URL lives in a subdirectory, below that directory too. The bare
	 * root forms match unless filtered off.
	 *
	 * @param string $path Request path (no query string).
	 *
	 * @return string self::PRM, self::ASM or ''.
	 */
	public static function match_path( $path ) {
		$path = '/' . \ltrim( (string) $path, '/' );
		$path = '/' === $path ? $path : \untrailingslashit( $path );

		$home_path = (string) \wp_parse_url( \home_url( '/' ), PHP_URL_PATH );
		$home_path = \untrailingslashit( $home_path );
		$prefixes  = \array_unique( array( '', $home_path ) );

		$docs = array(
			self::PRM => (string) \wp_parse_url( self::resource(), PHP_URL_PATH ),
			self::ASM => (string) \wp_parse_url( self::issuer(), PHP_URL_PATH ),
		);

		/**
		 * Filters whether the OAuth discovery documents are also served at the
		 * bare root paths `/.well-known/oauth-protected-resource` and
		 * `/.well-known/oauth-authorization-server` (only while MCP is on).
		 * Turn off when another plugin owns those paths.
		 *
		 * @since 2.1.0
		 *
		 * @param bool $serve Default true.
		 */
		$serve_root = (bool) self::do_filter( 'mcp/serve_root_metadata', true );

		foreach ( $docs as $suffix => $doc_path ) {
			foreach ( $prefixes as $prefix ) {
				$base = $prefix . '/.well-known/' . $suffix;

				if ( $path === $base . \untrailingslashit( $doc_path ) ) {
					return $suffix;
				}

				if ( $serve_root && $path === $base ) {
					return $suffix;
				}
			}
		}

		return '';
	}
}
