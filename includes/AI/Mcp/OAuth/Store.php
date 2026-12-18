<?php
/**
 * Storage for the MCP OAuth server: registered clients, authorization codes,
 * access tokens and refresh tokens.
 *
 * Everything lives in one small table with one row per credential, so
 * concurrent requests (two clients refreshing at once, a code exchanged
 * twice) are decided by single-row atomic UPDATE/DELETE statements instead
 * of read-modify-write cycles on a shared option.
 *
 * Codes and tokens are never stored: only their SHA-256 hash. A database
 * dump therefore gives an attacker nothing they can present to the MCP
 * endpoint. Client IDs are public identifiers and are stored as is.
 *
 * Row kinds:
 *  - client        registered client (data = metadata, user_id/scope = latest grant)
 *  - code          authorization code, valid 60 seconds, single use
 *  - code_used     a consumed code, kept until expiry to detect replay
 *  - access        access token, valid 1 hour
 *  - refresh       refresh token, valid 30 days, rotated on every use
 *  - refresh_used  a rotated refresh token, kept until expiry to detect replay
 *
 * Every code and token carries a `grant_id`: the codes and tokens that
 * descend from one consent share it, so replaying a used code or refresh
 * token revokes the whole family (RFC 9700 §2.2.2 / §4.14).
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
 * Table-backed credential store.
 */
final class Store {

	use Hooker;

	/**
	 * Table name without the site prefix.
	 */
	const TABLE = 'revivepress_oauth';

	/**
	 * Schema version. Bump when the CREATE TABLE statement changes.
	 */
	const SCHEMA_VERSION = '1';

	/**
	 * Option holding the installed schema version.
	 */
	const SCHEMA_OPTION = 'rvp_oauth_schema';

	/**
	 * Lifetimes in seconds.
	 */
	const CODE_TTL    = 60;
	const ACCESS_TTL  = HOUR_IN_SECONDS;
	const REFRESH_TTL = 30 * DAY_IN_SECONDS;

	/**
	 * Registered clients never authorized by anyone are pruned after this.
	 */
	const UNUSED_CLIENT_TTL = DAY_IN_SECONDS;

	/**
	 * Scope names.
	 */
	const SCOPE_READ  = 'revivepress:read';
	const SCOPE_WRITE = 'revivepress:write';

	/**
	 * Token prefixes. Purely cosmetic (they make leaked tokens recognisable
	 * to secret scanners); the random part carries 256 bits of entropy.
	 */
	const ACCESS_PREFIX  = 'rvp_at_';
	const REFRESH_PREFIX = 'rvp_rt_';

	/**
	 * Fully qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create (or update) the table schema.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			kind VARCHAR(16) NOT NULL DEFAULT '',
			hash CHAR(64) NOT NULL DEFAULT '',
			client_id VARCHAR(64) NOT NULL DEFAULT '',
			grant_id VARCHAR(32) NOT NULL DEFAULT '',
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			scope VARCHAR(191) NOT NULL DEFAULT '',
			data LONGTEXT NULL,
			created_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			expires_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
			last_used BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY hash (hash),
			KEY kind_client (kind, client_id),
			KEY grant_id (grant_id),
			KEY user_id (user_id),
			KEY expires_at (expires_at)
		) {$charset};";

		\dbDelta( $sql );

		\update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, true );
	}

	/**
	 * Install or upgrade the table when the stored schema version differs.
	 *
	 * Self-heal for upgrades that never fire the activation hook (WP
	 * auto-updates, WP-CLI and FTP upgrades) and for sites of a network that
	 * were never activated individually. One autoloaded option read per call.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( self::SCHEMA_VERSION === (string) \get_option( self::SCHEMA_OPTION, '' ) ) {
			return;
		}

		self::install();
	}

	/* ------------------------------------------------------------------ *
	 * Random values and hashing
	 * ------------------------------------------------------------------ */

	/**
	 * URL-safe random string.
	 *
	 * @param int $bytes Bytes of entropy.
	 *
	 * @return string
	 */
	public static function random( $bytes = 32 ) {
		return \rtrim( \strtr( \base64_encode( \random_bytes( $bytes ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * SHA-256 of a secret, as stored in the `hash` column.
	 *
	 * @param string $secret Code or token.
	 *
	 * @return string 64 hex characters.
	 */
	public static function hash( $secret ) {
		return \hash( 'sha256', (string) $secret );
	}

	/**
	 * Normalise a scope string to the scopes we know, read always included.
	 *
	 * @param string $scope Space-separated scopes.
	 *
	 * @return string
	 */
	public static function normalize_scope( $scope ) {
		$parts = \preg_split( '/\s+/', \trim( (string) $scope ) );
		$out   = array( self::SCOPE_READ );

		if ( \in_array( self::SCOPE_WRITE, (array) $parts, true ) ) {
			$out[] = self::SCOPE_WRITE;
		}

		return \implode( ' ', $out );
	}

	/**
	 * Whether a scope string includes write access.
	 *
	 * @param string $scope Space-separated scopes.
	 *
	 * @return bool
	 */
	public static function scope_allows_write( $scope ) {
		return \in_array( self::SCOPE_WRITE, \preg_split( '/\s+/', \trim( (string) $scope ) ), true );
	}

	/* ------------------------------------------------------------------ *
	 * Clients
	 * ------------------------------------------------------------------ */

	/**
	 * Maximum number of stored clients (filterable).
	 *
	 * @return int
	 */
	public static function max_clients() {
		/**
		 * Filters how many registered OAuth clients RevivePress keeps.
		 *
		 * @since 2.1.0
		 *
		 * @param int $max Default 100.
		 */
		return \max( 1, (int) self::do_filter( 'mcp/oauth_max_clients', 100 ) );
	}

	/**
	 * Number of stored clients.
	 *
	 * @return int
	 */
	public static function count_clients() {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE kind = %s', 'client' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Store a new client.
	 *
	 * @param array $metadata Validated client metadata (client_name, redirect_uris, …).
	 *
	 * @return string|null New client ID, null on failure.
	 */
	public static function create_client( array $metadata ) {
		global $wpdb;

		$client_id = 'rvp_' . \bin2hex( \random_bytes( 12 ) );
		$now       = \time();

		$ok = $wpdb->insert(
			self::table(),
			array(
				'kind'       => 'client',
				'hash'       => self::hash( 'client:' . $client_id ),
				'client_id'  => $client_id,
				'data'       => \wp_json_encode( $metadata ),
				'created_at' => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d' )
		);

		return $ok ? $client_id : null;
	}

	/**
	 * One client.
	 *
	 * @param string $client_id Client ID.
	 *
	 * @return array|null Row with decoded `data`, or null.
	 */
	public static function get_client( $client_id ) {
		global $wpdb;

		$client_id = (string) $client_id;
		if ( '' === $client_id || \strlen( $client_id ) > 64 ) {
			return null;
		}

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE kind = %s AND client_id = %s LIMIT 1', 'client', $client_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Record the latest grant on the client row (shown in the admin list).
	 *
	 * @param string $client_id Client ID.
	 * @param int    $user_id   User who approved.
	 * @param string $scope     Granted scope.
	 *
	 * @return void
	 */
	private static function touch_client_grant( $client_id, $user_id, $scope ) {
		global $wpdb;

		$wpdb->update(
			self::table(),
			array(
				'user_id'   => (int) $user_id,
				'scope'     => $scope,
				'last_used' => \time(),
			),
			array(
				'kind'      => 'client',
				'client_id' => $client_id,
			),
			array( '%d', '%s', '%d' ),
			array( '%s', '%s' )
		);
	}

	/**
	 * Registered clients for the admin screen, most recently used first.
	 *
	 * @return array[] Each: client_id, name, redirect_host, scope ('read'|'write'),
	 *                 user_id, user_login, created (ISO), last_used (ISO|null).
	 */
	public static function list_clients() {
		global $wpdb;

		if ( ! self::table_ready() ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE kind = %s ORDER BY last_used DESC, created_at DESC LIMIT 500', 'client' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$row  = self::decode( $row );
			$data = $row['data'];
			$uris = isset( $data['redirect_uris'] ) ? (array) $data['redirect_uris'] : array();
			$user = $row['user_id'] ? \get_userdata( (int) $row['user_id'] ) : false;

			$out[] = array(
				'client_id'     => $row['client_id'],
				'name'          => isset( $data['client_name'] ) ? (string) $data['client_name'] : '',
				'redirect_host' => $uris ? self::redirect_label( (string) $uris[0] ) : '',
				'scope'         => self::scope_allows_write( $row['scope'] ) ? 'write' : 'read',
				'user_id'       => (int) $row['user_id'],
				'user_login'    => $user ? $user->user_login : '',
				'created'       => self::iso( $row['created_at'] ),
				'last_used'     => self::iso( $row['last_used'] ),
			);
		}

		return $out;
	}

	/**
	 * Delete a client and every code and token issued to it.
	 *
	 * @param string $client_id Client ID.
	 *
	 * @return bool Whether anything was deleted.
	 */
	public static function revoke_client( string $client_id ) {
		global $wpdb;

		if ( ! self::table_ready() ) {
			return false;
		}

		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE client_id = %s', $client_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return (bool) $deleted;
	}

	/**
	 * Delete every client, code and token.
	 *
	 * @return void
	 */
	public static function revoke_all(): void {
		global $wpdb;

		if ( ! self::table_ready() ) {
			return;
		}

		$wpdb->query( 'DELETE FROM ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Delete every credential issued to one user (e.g. on capability loss).
	 *
	 * @param int $user_id User ID.
	 *
	 * @return void
	 */
	public static function revoke_user( $user_id ) {
		global $wpdb;

		if ( ! self::table_ready() ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE user_id = %d AND kind <> 'client'", (int) $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/* ------------------------------------------------------------------ *
	 * Authorization codes
	 * ------------------------------------------------------------------ */

	/**
	 * Issue an authorization code.
	 *
	 * @param string $client_id      Client ID.
	 * @param int    $user_id        Approving user.
	 * @param string $scope          Granted scope.
	 * @param string $redirect_uri   Redirect URI the code is bound to.
	 * @param string $code_challenge PKCE S256 challenge.
	 * @param string $resource       Resource (RFC 8707) the grant is for.
	 *
	 * @return string|null The code (plain, shown once), null on failure.
	 */
	public static function create_code( $client_id, $user_id, $scope, $redirect_uri, $code_challenge, $resource ) {
		global $wpdb;

		$code = self::random( 32 );
		$now  = \time();

		$ok = $wpdb->insert(
			self::table(),
			array(
				'kind'       => 'code',
				'hash'       => self::hash( $code ),
				'client_id'  => $client_id,
				'grant_id'   => \bin2hex( \random_bytes( 16 ) ),
				'user_id'    => (int) $user_id,
				'scope'      => $scope,
				'data'       => \wp_json_encode(
					array(
						'redirect_uri'   => $redirect_uri,
						'code_challenge' => $code_challenge,
						'resource'       => $resource,
					)
				),
				'created_at' => $now,
				'expires_at' => $now + self::CODE_TTL,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d' )
		);

		self::maybe_prune();

		return $ok ? $code : null;
	}

	/**
	 * Consume an authorization code: exactly one caller can win.
	 *
	 * A code that was already used revokes every token issued from it
	 * (RFC 6749 §4.1.2) and returns null.
	 *
	 * @param string $code Code from the client.
	 *
	 * @return array|null The code row (decoded) on success.
	 */
	public static function consume_code( $code ) {
		global $wpdb;

		$hash = self::hash( $code );
		$row  = self::find( $hash );

		if ( ! $row ) {
			return null;
		}

		if ( 'code_used' === $row['kind'] ) {
			self::revoke_grant( $row['grant_id'] );
			return null;
		}

		if ( 'code' !== $row['kind'] ) {
			return null;
		}

		// Atomic claim: only the request whose UPDATE changes the row wins.
		$claimed = $wpdb->query(
			$wpdb->prepare( 'UPDATE ' . self::table() . " SET kind = 'code_used' WHERE hash = %s AND kind = 'code'", $hash ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		if ( 1 !== (int) $claimed || (int) $row['expires_at'] < \time() ) {
			return null;
		}

		return $row;
	}

	/* ------------------------------------------------------------------ *
	 * Tokens
	 * ------------------------------------------------------------------ */

	/**
	 * Issue an access + refresh token pair for a grant.
	 *
	 * @param string $client_id Client ID.
	 * @param int    $user_id   User.
	 * @param string $scope     Scope.
	 * @param string $grant_id  Grant family ID.
	 * @param string $resource  Resource the tokens are for.
	 *
	 * @return array|null Token response fields, null on failure.
	 */
	public static function issue_tokens( $client_id, $user_id, $scope, $grant_id, $resource ) {
		global $wpdb;

		$now     = \time();
		$access  = self::ACCESS_PREFIX . self::random( 32 );
		$refresh = self::REFRESH_PREFIX . self::random( 32 );
		$data    = \wp_json_encode( array( 'resource' => $resource ) );

		$rows = array(
			array( 'access', $access, $now + self::ACCESS_TTL ),
			array( 'refresh', $refresh, $now + self::REFRESH_TTL ),
		);

		foreach ( $rows as $row ) {
			$ok = $wpdb->insert(
				self::table(),
				array(
					'kind'       => $row[0],
					'hash'       => self::hash( $row[1] ),
					'client_id'  => $client_id,
					'grant_id'   => $grant_id,
					'user_id'    => (int) $user_id,
					'scope'      => $scope,
					'data'       => $data,
					'created_at' => $now,
					'expires_at' => $row[2],
				),
				array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d' )
			);

			if ( ! $ok ) {
				self::revoke_grant( $grant_id );
				return null;
			}
		}

		self::touch_client_grant( $client_id, $user_id, $scope );

		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope'         => $scope,
		);
	}

	/**
	 * Rotate a refresh token: exactly one caller can win.
	 *
	 * Replaying a refresh token that was already rotated revokes the whole
	 * grant family (the token leaked, or a client is misbehaving).
	 *
	 * @param string $token Refresh token from the client.
	 *
	 * @return array|null The (now used) refresh row on success.
	 */
	public static function consume_refresh( $token ) {
		global $wpdb;

		$hash = self::hash( $token );
		$row  = self::find( $hash );

		if ( ! $row ) {
			return null;
		}

		if ( 'refresh_used' === $row['kind'] ) {
			self::revoke_grant( $row['grant_id'] );
			return null;
		}

		if ( 'refresh' !== $row['kind'] || (int) $row['expires_at'] < \time() ) {
			return null;
		}

		$claimed = $wpdb->query(
			$wpdb->prepare( 'UPDATE ' . self::table() . " SET kind = 'refresh_used' WHERE hash = %s AND kind = 'refresh'", $hash ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);

		return 1 === (int) $claimed ? $row : null;
	}

	/**
	 * Look up a live access token.
	 *
	 * @param string $token Bearer token.
	 *
	 * @return array|null Decoded row, or null when unknown or expired.
	 */
	public static function find_access_token( $token ) {
		$token = (string) $token;

		if ( 0 !== \strpos( $token, self::ACCESS_PREFIX ) || \strlen( $token ) > 128 || ! self::table_ready() ) {
			return null;
		}

		$hash = self::hash( $token );
		$row  = self::find( $hash );

		if ( ! $row || 'access' !== $row['kind'] || ! \hash_equals( $row['hash'], $hash ) || (int) $row['expires_at'] < \time() ) {
			return null;
		}

		return $row;
	}

	/**
	 * Record that a client used its access token (throttled to one write a
	 * minute per client).
	 *
	 * @param string $client_id Client ID.
	 *
	 * @return void
	 */
	public static function mark_used( $client_id ) {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . " SET last_used = %d WHERE kind = 'client' AND client_id = %s AND last_used < %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				\time(),
				$client_id,
				\time() - MINUTE_IN_SECONDS
			)
		);
	}

	/**
	 * Revoke a token (RFC 7009). A refresh token takes its whole grant with
	 * it; an access token only itself. Unknown tokens are ignored.
	 *
	 * @param string $token     Token.
	 * @param string $client_id Client ID claimed by the caller ('' = any).
	 *
	 * @return void
	 */
	public static function revoke_token( $token, $client_id = '' ) {
		global $wpdb;

		if ( ! self::table_ready() ) {
			return;
		}

		$row = self::find( self::hash( $token ) );
		if ( ! $row || ! \in_array( $row['kind'], array( 'access', 'refresh', 'refresh_used' ), true ) ) {
			return;
		}

		// A client may only revoke its own tokens.
		if ( '' !== $client_id && ! \hash_equals( $row['client_id'], (string) $client_id ) ) {
			return;
		}

		if ( 'access' === $row['kind'] ) {
			$wpdb->delete( self::table(), array( 'id' => (int) $row['id'] ), array( '%d' ) );
			return;
		}

		self::revoke_grant( $row['grant_id'] );
	}

	/**
	 * Delete every code and token of one grant family.
	 *
	 * @param string $grant_id Grant ID.
	 *
	 * @return void
	 */
	public static function revoke_grant( $grant_id ) {
		global $wpdb;

		if ( '' === (string) $grant_id ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE grant_id = %s AND kind <> 'client'", $grant_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/* ------------------------------------------------------------------ *
	 * Housekeeping
	 * ------------------------------------------------------------------ */

	/**
	 * Prune expired rows and never-used clients, at most once every 10
	 * minutes per site. Cheap enough to call on every write.
	 *
	 * @return void
	 */
	public static function maybe_prune() {
		if ( \get_transient( 'rvp_mcp_pruned' ) ) {
			return;
		}

		\set_transient( 'rvp_mcp_pruned', 1, 10 * MINUTE_IN_SECONDS );
		self::prune();
	}

	/**
	 * Delete expired codes/tokens and clients nobody authorized within a day.
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;

		if ( ! self::table_ready() ) {
			return;
		}

		$now = \time();

		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE kind <> 'client' AND expires_at > 0 AND expires_at < %d LIMIT 1000", $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . self::table() . " WHERE kind = 'client' AND user_id = 0 AND last_used = 0 AND created_at < %d LIMIT 1000", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$now - self::UNUSED_CLIENT_TTL
			)
		);
	}

	/**
	 * Make room for a new client when the cap is reached: delete the oldest
	 * client nobody ever authorized (no approval, never used, and no code
	 * or token outstanding, so a sign-in in progress is not cut off).
	 * Clients that were authorized are never evicted.
	 *
	 * @since 2.1.2
	 *
	 * @return bool Whether a client was removed.
	 */
	public static function evict_unauthorized_client() {
		global $wpdb;

		if ( ! self::table_ready() ) {
			return false;
		}

		$client_id = (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT c.client_id FROM ' . self::table() . ' c WHERE c.kind = %s AND c.user_id = 0 AND c.last_used = 0 AND c.created_at < %d AND NOT EXISTS ( SELECT 1 FROM ' . self::table() . ' t WHERE t.client_id = c.client_id AND t.kind <> %s ) ORDER BY c.created_at ASC, c.id ASC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				'client',
				// Leave a recent registration alone: its user may be on the consent screen.
				\time() - 15 * MINUTE_IN_SECONDS,
				'client'
			)
		);

		if ( '' === $client_id ) {
			return false;
		}

		return self::revoke_client( $client_id );
	}

	/* ------------------------------------------------------------------ *
	 * Internals
	 * ------------------------------------------------------------------ */

	/**
	 * Whether the table exists (checked once per request per site).
	 *
	 * @return bool
	 */
	public static function table_ready() {
		static $ok = array();

		$table = self::table();
		if ( ! isset( $ok[ $table ] ) || ! $ok[ $table ] ) {
			global $wpdb;
			$ok[ $table ] = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table );
		}

		return $ok[ $table ];
	}

	/**
	 * One row by hash.
	 *
	 * @param string $hash SHA-256 hex.
	 *
	 * @return array|null
	 */
	private static function find( $hash ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE hash = %s LIMIT 1', $hash ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Decode `data` and cast numeric columns.
	 *
	 * @param array $row Raw row.
	 *
	 * @return array
	 */
	private static function decode( array $row ) {
		$data = \json_decode( (string) $row['data'], true );

		$row['data']       = \is_array( $data ) ? $data : array();
		$row['user_id']    = (int) $row['user_id'];
		$row['created_at'] = (int) $row['created_at'];
		$row['expires_at'] = (int) $row['expires_at'];
		$row['last_used']  = (int) $row['last_used'];

		return $row;
	}

	/**
	 * Short label of a redirect URI for people: the host for web URLs, the
	 * scheme for app (custom scheme) URLs.
	 *
	 * @param string $uri Redirect URI.
	 *
	 * @return string
	 */
	public static function redirect_label( $uri ) {
		$parts = \wp_parse_url( $uri );

		if ( ! empty( $parts['host'] ) && \in_array( \strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return \strtolower( $parts['host'] ) . ( isset( $parts['port'] ) && Clients::is_loopback_host( $parts['host'] ) ? ':' . $parts['port'] : '' );
		}

		return isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
	}

	/**
	 * Unix timestamp to ISO 8601 (UTC), 0 to null.
	 *
	 * @param int $ts Timestamp.
	 *
	 * @return string|null
	 */
	private static function iso( $ts ) {
		return $ts ? \gmdate( 'c', (int) $ts ) : null;
	}
}
