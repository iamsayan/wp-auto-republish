<?php
/**
 * Connection self-test for the MCP endpoint, run from the AI screen.
 *
 * Talks to the site over loopback HTTP the way an AI app would and reports
 * what would break a connection: the endpoint not reachable, a missing
 * OAuth challenge, discovery documents that are unreachable or
 * inconsistent, the Authorization header being stripped by the web server
 * (which breaks Application Passwords and bearer tokens alike), plain
 * permalinks, and a site that remote apps cannot reach over HTTPS.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Mcp
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Mcp;

use RevivePress\AI\Settings;
use RevivePress\AI\Mcp\OAuth\Metadata;

defined( 'ABSPATH' ) || exit;

/**
 * Loopback checks.
 */
final class SelfTest {

	/**
	 * Run every check.
	 *
	 * @return array{verdict:string, checks:array[]} verdict: pass|warn|fail.
	 */
	public static function run(): array {
		$enabled  = (bool) Settings::get( 'mcp_enabled' );
		$endpoint = Server::endpoint_url();
		$checks   = array();

		// 1 + 2. Endpoint reachable, unauthenticated request challenged.
		$plain = self::post( $endpoint, array() );

		if ( \is_wp_error( $plain ) ) {
			$checks[] = self::check( 'endpoint', \__( 'MCP endpoint reachable', 'wp-auto-republish' ), 'fail', \sprintf( /* translators: %s: error message. */ \__( 'The site could not reach its own MCP endpoint: %s. Loopback requests may be blocked by the host or a firewall.', 'wp-auto-republish' ), $plain->get_error_message() ) );
		} else {
			$code = (int) \wp_remote_retrieve_response_code( $plain );
			$body = \json_decode( (string) \wp_remote_retrieve_body( $plain ), true );
			$rpc  = \is_array( $body ) && isset( $body['jsonrpc'] );

			if ( ! $enabled && 403 === $code && $rpc ) {
				$checks[] = self::check( 'endpoint', \__( 'MCP endpoint reachable', 'wp-auto-republish' ), 'warn', \__( 'The endpoint answers, but MCP is turned off. Turn it on to let AI apps connect.', 'wp-auto-republish' ) );
			} elseif ( $rpc && \in_array( $code, array( 401, 403 ), true ) ) {
				$checks[] = self::check( 'endpoint', \__( 'MCP endpoint reachable', 'wp-auto-republish' ), 'pass', \sprintf( /* translators: %s: URL. */ \__( 'The endpoint answers at %s.', 'wp-auto-republish' ), $endpoint ) );
			} else {
				$checks[] = self::check( 'endpoint', \__( 'MCP endpoint reachable', 'wp-auto-republish' ), 'fail', \sprintf( /* translators: %d: HTTP status. */ \__( 'Unexpected response (HTTP %d). A security plugin, cache or the REST API being disabled may be in the way.', 'wp-auto-republish' ), $code ) );
			}

			if ( $enabled ) {
				$www = (string) \wp_remote_retrieve_header( $plain, 'www-authenticate' );
				if ( 401 === $code && false !== \stripos( $www, 'resource_metadata=' ) ) {
					$checks[] = self::check( 'challenge', \__( 'Sign-in challenge', 'wp-auto-republish' ), 'pass', \__( 'Unauthenticated requests get 401 with a WWW-Authenticate header that points AI apps to the OAuth sign-in.', 'wp-auto-republish' ) );
				} else {
					$checks[] = self::check( 'challenge', \__( 'Sign-in challenge', 'wp-auto-republish' ), 'fail', \__( 'Unauthenticated requests did not get 401 with a WWW-Authenticate header. Something between the web server and WordPress may be rewriting error responses.', 'wp-auto-republish' ) );
				}
			}
		}

		// 3. Authorization header reaches PHP.
		if ( $enabled ) {
			$probe = self::post( $endpoint, array( 'Authorization' => 'Bearer ' . Auth::PROBE_PREFIX . \wp_generate_password( 12, false ) ) );
			$body  = \is_wp_error( $probe ) ? null : \json_decode( (string) \wp_remote_retrieve_body( $probe ), true );
			$seen  = \is_array( $body ) && ! empty( $body['error']['data']['auth_header_seen'] );

			if ( $seen ) {
				$checks[] = self::check( 'auth_header', \__( 'Authorization header', 'wp-auto-republish' ), 'pass', \__( 'The web server passes the Authorization header to WordPress.', 'wp-auto-republish' ) );
			} else {
				$checks[] = self::check( 'auth_header', \__( 'Authorization header', 'wp-auto-republish' ), 'fail', \__( 'The web server strips the Authorization header, so neither Application Passwords nor OAuth tokens can work. On Apache add "CGIPassAuth On" (or a SetEnvIf Authorization rule) to .htaccess; on other servers ask your host to pass the header to PHP.', 'wp-auto-republish' ) );
			}
		}

		// 4 + 5. Discovery documents.
		if ( $enabled ) {
			$checks[] = self::check_protected_resource();
			$checks[] = self::check_authorization_server();
		} else {
			$checks[] = self::check( 'oauth_metadata', \__( 'OAuth discovery', 'wp-auto-republish' ), 'warn', \__( 'Discovery documents are only published while MCP is on.', 'wp-auto-republish' ) );
		}

		// 6. Application Passwords.
		$app_pw = \function_exists( 'wp_is_application_passwords_available' ) && \wp_is_application_passwords_available();
		$checks[] = $app_pw
			? self::check( 'app_passwords', \__( 'Application Passwords', 'wp-auto-republish' ), 'pass', \__( 'Available: apps that ask for a username and password (Claude Desktop, Cursor, Claude Code) can use one.', 'wp-auto-republish' ) )
			: self::check( 'app_passwords', \__( 'Application Passwords', 'wp-auto-republish' ), 'warn', \__( 'Application Passwords are unavailable (they need HTTPS, or were disabled by a plugin). OAuth sign-in still works.', 'wp-auto-republish' ) );

		// 7. Permalinks.
		$checks[] = \get_option( 'permalink_structure' )
			? self::check( 'permalinks', \__( 'Pretty permalinks', 'wp-auto-republish' ), 'pass', \__( 'Pretty permalinks are on, so the standard OAuth discovery URLs can be served.', 'wp-auto-republish' ) )
			: self::check( 'permalinks', \__( 'Pretty permalinks', 'wp-auto-republish' ), 'warn', \__( 'Plain permalinks are in use. Application Passwords work, but apps that discover OAuth through /.well-known/ URLs may not. Choose any other structure in Settings → Permalinks.', 'wp-auto-republish' ) );

		// 8. Public HTTPS.
		$https = 'https' === \wp_parse_url( $endpoint, PHP_URL_SCHEME );
		$local = \in_array( \wp_get_environment_type(), array( 'local', 'development' ), true ) || \preg_match( '/(^localhost$|\.local$|\.test$|^127\.)/', (string) \wp_parse_url( $endpoint, PHP_URL_HOST ) );
		if ( $https && ! $local ) {
			$checks[] = self::check( 'https', \__( 'Public HTTPS', 'wp-auto-republish' ), 'pass', \__( 'The endpoint uses HTTPS.', 'wp-auto-republish' ) );
		} else {
			$checks[] = self::check( 'https', \__( 'Public HTTPS', 'wp-auto-republish' ), 'warn', \__( 'Web apps such as Claude.ai and ChatGPT connect from the internet and need a public HTTPS address. Apps on your own computer can still connect.', 'wp-auto-republish' ) );
		}

		$statuses = \wp_list_pluck( $checks, 'status' );
		$verdict  = \in_array( 'fail', $statuses, true ) ? 'fail' : ( \in_array( 'warn', $statuses, true ) ? 'warn' : 'pass' );

		return array(
			'verdict' => $verdict,
			'checks'  => $checks,
		);
	}

	/**
	 * Protected Resource Metadata: REST copy must be consistent; the
	 * well-known copy should be reachable.
	 *
	 * @return array
	 */
	private static function check_protected_resource() {
		$label = \__( 'Protected resource metadata', 'wp-auto-republish' );
		$doc   = self::get_json( Metadata::protected_resource_metadata_url() );

		if ( ! \is_array( $doc ) ) {
			return self::check( 'oauth_resource', $label, 'fail', \__( 'The protected resource metadata could not be loaded.', 'wp-auto-republish' ) );
		}

		$ok = isset( $doc['resource'], $doc['authorization_servers'] )
			&& Metadata::same_resource( $doc['resource'], Server::endpoint_url() )
			&& \in_array( Metadata::issuer(), (array) $doc['authorization_servers'], true );

		if ( ! $ok ) {
			return self::check( 'oauth_resource', $label, 'fail', \__( 'The protected resource metadata does not match the endpoint URL. A plugin may be filtering the REST URL inconsistently.', 'wp-auto-republish' ) );
		}

		$well_known = Metadata::well_known_url( Metadata::PRM, Server::endpoint_url() );
		if ( '' === $well_known || ! \is_array( self::get_json( $well_known ) ) ) {
			return self::check( 'oauth_resource', $label, 'warn', \__( 'Served at its REST address (which AI apps are pointed to), but not at the /.well-known/ address. Most apps still connect.', 'wp-auto-republish' ) );
		}

		return self::check( 'oauth_resource', $label, 'pass', \sprintf( /* translators: %s: URL. */ \__( 'Served and consistent at %s.', 'wp-auto-republish' ), $well_known ) );
	}

	/**
	 * Authorization Server Metadata: the well-known copy is what clients
	 * look for; it must be reachable and name our endpoints.
	 *
	 * @return array
	 */
	private static function check_authorization_server() {
		$label = \__( 'Authorization server metadata', 'wp-auto-republish' );
		$url   = Metadata::authorization_server_metadata_url();
		$doc   = self::get_json( $url );

		if ( ! \is_array( $doc ) ) {
			return self::check( 'oauth_server', $label, 'fail', \sprintf( /* translators: %s: URL. */ \__( 'Could not load %s. The web server may not route /.well-known/ requests to WordPress; AI apps that use OAuth will fail to connect.', 'wp-auto-republish' ), $url ) );
		}

		$ok = isset( $doc['issuer'], $doc['authorization_endpoint'], $doc['token_endpoint'], $doc['code_challenge_methods_supported'] )
			&& Metadata::issuer() === $doc['issuer']
			&& Metadata::token_url() === $doc['token_endpoint']
			&& \in_array( 'S256', (array) $doc['code_challenge_methods_supported'], true );

		if ( ! $ok ) {
			return self::check( 'oauth_server', $label, 'fail', \__( 'The authorization server metadata is inconsistent with this site\'s URLs.', 'wp-auto-republish' ) );
		}

		return self::check( 'oauth_server', $label, 'pass', \sprintf( /* translators: %s: URL. */ \__( 'Served and consistent at %s.', 'wp-auto-republish' ), $url ) );
	}

	/**
	 * Loopback POST of a JSON-RPC initialize.
	 *
	 * @param string $url     URL.
	 * @param array  $headers Extra headers.
	 *
	 * @return array|\WP_Error
	 */
	private static function post( $url, array $headers ) {
		return \wp_remote_post(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'sslverify'   => \apply_filters( 'https_local_ssl_verify', false ),
				'headers'     => \array_merge(
					array(
						'Content-Type' => 'application/json',
						'Accept'       => 'application/json, text/event-stream',
					),
					$headers
				),
				'body'        => \wp_json_encode(
					array(
						'jsonrpc' => '2.0',
						'id'      => 1,
						'method'  => 'initialize',
						'params'  => array(
							'protocolVersion' => Server::PROTOCOL_VERSIONS[0],
							'capabilities'    => new \stdClass(),
							'clientInfo'      => array(
								'name'    => 'revivepress-self-test',
								'version' => '1',
							),
						),
					)
				),
			)
		);
	}

	/**
	 * Loopback GET returning decoded JSON (null on any failure).
	 *
	 * @param string $url URL.
	 *
	 * @return array|null
	 */
	private static function get_json( $url ) {
		$response = \wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'sslverify'   => \apply_filters( 'https_local_ssl_verify', false ),
				'headers'     => array( 'Accept' => 'application/json' ),
			)
		);

		if ( \is_wp_error( $response ) || 200 !== (int) \wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$doc = \json_decode( (string) \wp_remote_retrieve_body( $response ), true );

		return \is_array( $doc ) ? $doc : null;
	}

	/**
	 * One check row.
	 *
	 * @param string $id      ID.
	 * @param string $label   Label.
	 * @param string $status  pass|warn|fail.
	 * @param string $message Message.
	 *
	 * @return array
	 */
	private static function check( $id, $label, $status, $message ) {
		return array(
			'id'      => $id,
			'label'   => $label,
			'status'  => $status,
			'message' => $message,
		);
	}
}
