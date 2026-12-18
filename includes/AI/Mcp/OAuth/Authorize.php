<?php
/**
 * OAuth authorization endpoint and consent screen.
 *
 * Lives on the front end (`/?revivepress_oauth=authorize`) rather than in
 * REST so the normal wp-login cookie flow can sign the user in first.
 *
 * Order of checks follows RFC 6749 §4.1.2.1: while the client or its
 * redirect URI are unknown, errors are shown on the page (never redirected).
 * Other errors in the request, found before the user has signed in and
 * approved, are also shown on the page, with a "Return to the app" link
 * carrying `?error=…` (never an automatic redirect: dynamic registration is
 * open, so that would be an open redirect). Errors after consent go back to
 * the client as `?error=…`.
 *
 * The consent screen is a small standalone page: it cannot be framed
 * (X-Frame-Options DENY, CSP frame-ancestors 'none'), is not indexed, is
 * never cached, and its approve/deny form is nonce-protected and re-validates
 * every parameter on submit.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Mcp\OAuth
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Mcp\OAuth;

use RevivePress\AI\Support;
use RevivePress\AI\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Handles one authorization request.
 */
final class Authorize {

	/**
	 * OAuth parameters carried from the GET request to the consent POST.
	 */
	const PARAMS = array( 'response_type', 'client_id', 'redirect_uri', 'state', 'scope', 'code_challenge', 'code_challenge_method', 'resource' );

	/**
	 * Handle the request and send a response (page or redirect). The caller
	 * exits afterwards.
	 *
	 * @return void
	 */
	public function handle() {
		\nocache_headers();

		if ( ! Settings::get( 'mcp_enabled' ) ) {
			$this->page_error( \__( 'MCP is turned off', 'wp-auto-republish' ), \__( 'The site owner has not turned on the RevivePress MCP server, so AI apps cannot connect to this site.', 'wp-auto-republish' ), 403 );
			return;
		}

		Store::maybe_install();

		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === \strtoupper( \sanitize_text_field( \wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
		$p       = $this->params( $is_post );

		// 1. Client and redirect URI: errors stay on this page.
		$client = '' !== $p['client_id'] ? Store::get_client( $p['client_id'] ) : null;
		if ( ! $client ) {
			$this->page_error( \__( 'Unknown app', 'wp-auto-republish' ), \__( 'This connection request names an app that is not registered on this site. Start the connection again from your AI app.', 'wp-auto-republish' ), 400 );
			return;
		}

		if ( '' === $p['redirect_uri'] || ! Clients::redirect_matches( $client, $p['redirect_uri'] ) ) {
			$this->page_error( \__( 'Invalid redirect', 'wp-auto-republish' ), \__( 'The app asked to send you back to an address it did not register. For your safety the request was stopped.', 'wp-auto-republish' ), 400 );
			return;
		}

		// 2. Everything else. These checks run before the user has signed in
		// and approved, and anyone can register a client with dynamic
		// registration, so an automatic redirect here would be an open
		// redirect on this site's domain. Show the error on this page with a
		// link back to the app instead (2.1.2).
		if ( 'code' !== $p['response_type'] ) {
			$this->request_error( $p, 'unsupported_response_type', 'Only response_type=code is supported.' );
			return;
		}

		if ( 'S256' !== $p['code_challenge_method'] || ! \preg_match( '/^[A-Za-z0-9_-]{43}$/', $p['code_challenge'] ) ) {
			$this->request_error( $p, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.' );
			return;
		}

		if ( '' !== $p['resource'] && ! Metadata::same_resource( $p['resource'], Metadata::resource() ) ) {
			$this->request_error( $p, 'invalid_target', 'resource must be ' . Metadata::resource() );
			return;
		}

		$requested = \preg_split( '/\s+/', \trim( $p['scope'] ) );
		$requested = \array_filter( (array) $requested );
		$unknown   = \array_diff( $requested, array( Store::SCOPE_READ, Store::SCOPE_WRITE ) );
		if ( $unknown ) {
			$this->request_error( $p, 'invalid_scope', 'Supported scopes: ' . Store::SCOPE_READ . ' ' . Store::SCOPE_WRITE );
			return;
		}

		// 3. Sign in (wp-login comes back here with every parameter intact).
		if ( ! \is_user_logged_in() ) {
			\auth_redirect();
			return;
		}

		$user = \wp_get_current_user();
		if ( ! \current_user_can( Support::manage_capability() ) ) {
			$this->page_error(
				\__( 'Not allowed', 'wp-auto-republish' ),
				\sprintf(
					/* translators: %s: user login. */
					\__( 'The account %s cannot manage RevivePress, so it cannot connect an AI app. Sign in as a site administrator instead.', 'wp-auto-republish' ),
					$user->user_login
				),
				403,
				$this->error_url( $p, 'access_denied', 'The user cannot manage RevivePress.' )
			);
			return;
		}

		// Write is offered only when the owner allows write tools and the
		// app did not limit itself to read.
		$write_offered = Settings::get( 'mcp_allow_write' ) && ( ! $requested || \in_array( Store::SCOPE_WRITE, $requested, true ) );

		if ( ! $is_post ) {
			$this->page_consent( $client, $p, $user, $write_offered );
			return;
		}

		// 4. Consent submitted.
		$nonce = isset( $_POST['_wpnonce'] ) ? \sanitize_text_field( \wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! \wp_verify_nonce( $nonce, self::nonce_action( $p ) ) ) {
			$this->page_error( \__( 'Link expired', 'wp-auto-republish' ), \__( 'This approval page expired. Start the connection again from your AI app.', 'wp-auto-republish' ), 403 );
			return;
		}

		$decision = isset( $_POST['decision'] ) ? \sanitize_key( \wp_unslash( $_POST['decision'] ) ) : '';
		if ( 'approve' !== $decision ) {
			$this->redirect_error( $p, 'access_denied', 'The user denied access.' );
			return;
		}

		$scope = Store::SCOPE_READ;
		if ( $write_offered && ! empty( $_POST['allow_write'] ) ) {
			$scope .= ' ' . Store::SCOPE_WRITE;
		}

		$code = Store::create_code( $client['client_id'], (int) $user->ID, $scope, $p['redirect_uri'], $p['code_challenge'], Metadata::resource() );
		if ( ! $code ) {
			$this->redirect_error( $p, 'server_error', 'The authorization could not be stored.' );
			return;
		}

		$this->redirect(
			self::append_query(
				$p['redirect_uri'],
				array(
					'code'  => $code,
					'state' => $p['state'],
					'iss'   => Metadata::issuer(),
				)
			)
		);
	}

	/**
	 * Read the OAuth parameters from the query (GET) or the form (POST).
	 *
	 * @param bool $is_post Whether this is the consent POST.
	 *
	 * @return array<string,string>
	 */
	private function params( $is_post ) {
		// phpcs:disable WordPress.Security.NonceVerification -- The POST nonce is verified in handle() before acting.
		$source = $is_post ? $_POST : $_GET;
		$out    = array();

		foreach ( self::PARAMS as $key ) {
			$value       = isset( $source[ $key ] ) && \is_string( $source[ $key ] ) ? \wp_unslash( $source[ $key ] ) : '';
			$out[ $key ] = \substr( \trim( $value ), 0, 2000 );
		}
		// phpcs:enable

		return $out;
	}

	/**
	 * Nonce action bound to the user's session, the client and the redirect.
	 *
	 * @param array $p Params.
	 *
	 * @return string
	 */
	private static function nonce_action( array $p ) {
		return 'revivepress_oauth_consent|' . $p['client_id'] . '|' . \md5( $p['redirect_uri'] . '|' . $p['code_challenge'] );
	}

	/**
	 * Append query parameters to a URI (values encoded; empty ones skipped).
	 *
	 * @param string $uri    Base URI (may already carry a query).
	 * @param array  $params Parameters.
	 *
	 * @return string
	 */
	private static function append_query( $uri, array $params ) {
		$params = \array_filter(
			$params,
			function ( $v ) {
				return '' !== (string) $v;
			}
		);

		if ( ! $params ) {
			return $uri;
		}

		return $uri . ( false === \strpos( $uri, '?' ) ? '?' : '&' ) . \http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Error redirect URL for the client.
	 *
	 * @param array  $p           Params (redirect_uri and state are used).
	 * @param string $error       OAuth error code.
	 * @param string $description Description.
	 *
	 * @return string
	 */
	private function error_url( array $p, $error, $description ) {
		return self::append_query(
			$p['redirect_uri'],
			array(
				'error'             => $error,
				'error_description' => $description,
				'state'             => $p['state'],
				'iss'               => Metadata::issuer(),
			)
		);
	}

	/**
	 * Error in the connection request itself, found before the user signed
	 * in and approved: shown on this page with a "Return to the app" link
	 * (the OAuth error for the client) instead of redirecting automatically.
	 *
	 * @since 2.1.2
	 *
	 * @param array  $p           Params.
	 * @param string $error       OAuth error code.
	 * @param string $description Description (English, for the client).
	 *
	 * @return void
	 */
	private function request_error( array $p, $error, $description ) {
		$this->page_error(
			\__( 'Invalid connection request', 'wp-auto-republish' ),
			\sprintf(
				/* translators: %s: technical reason sent by the server, in English. */
				\__( 'The AI app sent a connection request this site cannot accept (%s). Start the connection again from your AI app, or contact its developer if this keeps happening.', 'wp-auto-republish' ),
				$description
			),
			400,
			$this->error_url( $p, $error, $description )
		);
	}

	/**
	 * Redirect to the client with an error.
	 *
	 * @param array  $p           Params.
	 * @param string $error       OAuth error code.
	 * @param string $description Description.
	 *
	 * @return void
	 */
	private function redirect_error( array $p, $error, $description ) {
		$this->redirect( $this->error_url( $p, $error, $description ) );
	}

	/**
	 * Redirect to a validated client redirect URI.
	 *
	 * The URI was matched against the client's registration, which only
	 * accepts https, loopback http and app schemes, so the unsafe redirect
	 * is intended. Sent by hand so custom app schemes are not rewritten.
	 *
	 * @param string $url Target.
	 *
	 * @return void
	 */
	private function redirect( $url ) {
		if ( \preg_match( '/[\r\n]/', $url ) ) {
			$this->page_error( \__( 'Invalid redirect', 'wp-auto-republish' ), \__( 'The redirect address is not valid.', 'wp-auto-republish' ), 400 );
			return;
		}

		\status_header( 302 );
		\header( 'Location: ' . $url );
		\header( 'Referrer-Policy: no-referrer' );
	}

	/**
	 * Headers shared by every page of the flow.
	 *
	 * @param int $status HTTP status.
	 *
	 * @return void
	 */
	private function page_headers( $status ) {
		\status_header( $status );
		\header( 'Content-Type: text/html; charset=utf-8' );
		\header( 'X-Frame-Options: DENY' );
		\header( "Content-Security-Policy: frame-ancestors 'none'; default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'" );
		\header( 'X-Robots-Tag: noindex, nofollow' );
		\header( 'Referrer-Policy: no-referrer' );
		\header( 'X-Content-Type-Options: nosniff' );
	}

	/**
	 * Error page.
	 *
	 * @param string $title    Heading.
	 * @param string $message  Text.
	 * @param int    $status   HTTP status.
	 * @param string $back_url Optional link back to the app.
	 *
	 * @return void
	 */
	private function page_error( $title, $message, $status, $back_url = '' ) {
		$this->page_headers( $status );

		$body = '<h1>' . \esc_html( $title ) . '</h1><p>' . \esc_html( $message ) . '</p>';
		if ( '' !== $back_url ) {
			$body .= '<p class="actions"><a class="button" href="' . \esc_url( $back_url, array( \strtolower( (string) \wp_parse_url( $back_url, PHP_URL_SCHEME ) ) ) ) . '">' . \esc_html__( 'Return to the app', 'wp-auto-republish' ) . '</a></p>';
		}

		$this->render( $title, $body );
	}

	/**
	 * Consent page.
	 *
	 * @param array    $client        Client row.
	 * @param array    $p             Params.
	 * @param \WP_User $user          Signed-in user.
	 * @param bool     $write_offered Whether to offer the write checkbox.
	 *
	 * @return void
	 */
	private function page_consent( array $client, array $p, \WP_User $user, $write_offered ) {
		$this->page_headers( 200 );

		$name      = isset( $client['data']['client_name'] ) ? (string) $client['data']['client_name'] : 'MCP client';
		$site      = \wp_specialchars_decode( \get_bloginfo( 'name' ), ENT_QUOTES );
		$target    = Store::redirect_label( $p['redirect_uri'] );
		$is_app    = ! \preg_match( '#^https?://#i', $p['redirect_uri'] );
		$action    = Metadata::authorize_url();
		$logout    = \wp_logout_url( \add_query_arg( \array_map( 'rawurlencode', \array_filter( $p ) ), Metadata::authorize_url() ) );
		$client_ui = isset( $client['data']['client_uri'] ) ? (string) $client['data']['client_uri'] : '';

		\ob_start();
		?>
		<h1>
			<?php
			/* translators: 1: app name, 2: site name. */
			echo \esc_html( \sprintf( \__( 'Connect %1$s to %2$s', 'wp-auto-republish' ), $name, $site ) );
			?>
		</h1>
		<p class="muted">
			<?php
			/* translators: 1: user display name, 2: user login. */
			echo \esc_html( \sprintf( \__( 'Signed in as %1$s (%2$s).', 'wp-auto-republish' ), $user->display_name, $user->user_login ) );
			?>
			<a href="<?php echo \esc_url( $logout ); ?>"><?php \esc_html_e( 'Not you?', 'wp-auto-republish' ); ?></a>
		</p>

		<div class="target">
			<div class="label"><?php echo $is_app ? \esc_html__( 'After you approve, access is handed to the app that opens', 'wp-auto-republish' ) : \esc_html__( 'After you approve, access is sent to', 'wp-auto-republish' ); ?></div>
			<div class="host"><?php echo \esc_html( $target ); ?></div>
			<div class="uri"><?php echo \esc_html( $p['redirect_uri'] ); ?></div>
			<?php if ( '' !== $client_ui ) : ?>
				<div class="uri">
					<?php
					/* translators: %s: URL the app reports as its home page. */
					echo \esc_html( \sprintf( \__( 'App says its home page is %s (not verified).', 'wp-auto-republish' ), $client_ui ) );
					?>
				</div>
			<?php endif; ?>
		</div>

		<p class="warn"><?php \esc_html_e( 'Only approve if you just started this connection yourself, in an app you trust. The app will act as you on this site.', 'wp-auto-republish' ); ?></p>

		<form method="post" action="<?php echo \esc_url( $action ); ?>">
			<?php foreach ( self::PARAMS as $key ) : ?>
				<input type="hidden" name="<?php echo \esc_attr( $key ); ?>" value="<?php echo \esc_attr( $p[ $key ] ); ?>">
			<?php endforeach; ?>
			<input type="hidden" name="_wpnonce" value="<?php echo \esc_attr( \wp_create_nonce( self::nonce_action( $p ) ) ); ?>">

			<h2><?php \esc_html_e( 'Access', 'wp-auto-republish' ); ?></h2>
			<ul class="access">
				<li><strong><?php \esc_html_e( 'Read', 'wp-auto-republish' ); ?></strong> — <?php \esc_html_e( 'see republish rules, schedules, history, stale posts and diagnostics.', 'wp-auto-republish' ); ?></li>
			</ul>

			<?php if ( $write_offered ) : ?>
				<label class="write">
					<input type="checkbox" name="allow_write" value="1">
					<span>
						<strong><?php \esc_html_e( 'Also allow changes', 'wp-auto-republish' ); ?></strong><br>
						<?php \esc_html_e( 'Create, edit and delete rules, schedule or cancel republishing, and republish posts now. Leave unticked for read-only access.', 'wp-auto-republish' ); ?>
					</span>
				</label>
			<?php elseif ( ! Settings::get( 'mcp_allow_write' ) ) : ?>
				<p class="muted"><?php \esc_html_e( 'Changes are turned off for AI apps in RevivePress → AI Tools, so this connection is read-only.', 'wp-auto-republish' ); ?></p>
			<?php endif; ?>

			<p class="actions">
				<button type="submit" name="decision" value="approve" class="button primary"><?php \esc_html_e( 'Approve', 'wp-auto-republish' ); ?></button>
				<button type="submit" name="decision" value="deny" class="button"><?php \esc_html_e( 'Deny', 'wp-auto-republish' ); ?></button>
			</p>
		</form>
		<p class="muted small"><?php \esc_html_e( 'You can disconnect this app at any time in RevivePress → AI Tools.', 'wp-auto-republish' ); ?></p>
		<?php
		$this->render( \__( 'Connect an AI app', 'wp-auto-republish' ), (string) \ob_get_clean() );
	}

	/**
	 * Print the standalone HTML document.
	 *
	 * @param string $title Title.
	 * @param string $body  Escaped body HTML.
	 *
	 * @return void
	 */
	private function render( $title, $body ) {
		?>
<!DOCTYPE html>
<html <?php \language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?php echo \esc_html( $title . ' · RevivePress' ); ?></title>
<style>
	*{box-sizing:border-box}
	body{margin:0;background:#f0f0f1;color:#1d2327;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,"Helvetica Neue",sans-serif}
	main{max-width:480px;margin:48px auto;padding:28px 32px;background:#fff;border:1px solid #dcdcde;border-radius:8px}
	.brand{font-size:13px;font-weight:600;letter-spacing:.02em;color:#50575e;margin-bottom:12px}
	h1{font-size:21px;line-height:1.3;margin:0 0 8px}
	h2{font-size:14px;margin:20px 0 6px}
	p{margin:0 0 12px}
	a{color:#2271b1}
	.muted{color:#50575e}
	.small{font-size:13px;margin-top:16px}
	.target{margin:16px 0;padding:14px 16px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px}
	.target .label{font-size:13px;color:#50575e}
	.target .host{font-size:19px;font-weight:600;word-break:break-all}
	.target .uri{font-size:12px;color:#646970;word-break:break-all;margin-top:4px}
	.warn{padding:10px 12px;background:#fcf9e8;border-left:4px solid #dba617;font-size:14px}
	.access{margin:0 0 12px;padding-left:18px}
	.write{display:flex;gap:10px;align-items:flex-start;padding:12px;border:1px solid #dcdcde;border-radius:6px;cursor:pointer}
	.write input{margin-top:4px}
	.actions{display:flex;gap:10px;margin-top:20px}
	.button{display:inline-block;padding:9px 18px;border:1px solid #2271b1;border-radius:4px;background:#fff;color:#2271b1;font:inherit;font-weight:600;text-decoration:none;cursor:pointer}
	.button.primary{background:#2271b1;color:#fff}
	.button:focus{outline:2px solid #72aee6;outline-offset:2px}
</style>
</head>
<body>
<main>
	<div class="brand">RevivePress · <?php echo \esc_html( \wp_specialchars_decode( \get_bloginfo( 'name' ), ENT_QUOTES ) ); ?></div>
	<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above. ?>
</main>
</body>
</html>
		<?php
	}
}
