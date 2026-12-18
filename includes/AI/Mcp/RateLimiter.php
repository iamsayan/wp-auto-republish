<?php
/**
 * Fixed-window rate limits for the MCP endpoint and the OAuth server.
 *
 * Buckets (all filterable):
 *  - auth:     failed credential attempts per IP — 10 per 15 minutes, then
 *              further failed attempts from that IP get 429 until the
 *              window ends. A valid credential is never refused (2.1.2), so
 *              users sharing an egress IP are not locked out. Requests
 *              without credentials (the normal 401 discovery step) are not
 *              counted.
 *  - call:     tools/call per user — 120 per 10 minutes.
 *  - register: dynamic client registrations per IP — 20 per hour.
 *
 * Counters are transients named `rvp_mcp_rl_<bucket>_<md5>`, so the IP
 * itself is never stored. A fixed window is deliberately simple: the goal is
 * to stop brute force and runaway agents, not to meter traffic exactly.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Mcp
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Mcp;


use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;

/**
 * Transient-backed counters.
 */
final class RateLimiter {

	use Hooker;

	/**
	 * Transient prefix shared by every counter.
	 */
	const PREFIX = 'rvp_mcp_rl_';

	/**
	 * Default limits: bucket => array( max hits, window seconds ).
	 *
	 * @return array
	 */
	private static function defaults() {
		return array(
			'auth'     => array( 10, 15 * MINUTE_IN_SECONDS ),
			'call'     => array( 120, 10 * MINUTE_IN_SECONDS ),
			'register' => array( 20, HOUR_IN_SECONDS ),
		);
	}

	/**
	 * Limit of one bucket.
	 *
	 * @param string $bucket Bucket name.
	 *
	 * @return array{0:int,1:int} Max hits, window seconds.
	 */
	public static function limit( $bucket ) {
		$defaults = self::defaults();
		$default  = isset( $defaults[ $bucket ] ) ? $defaults[ $bucket ] : array( 60, MINUTE_IN_SECONDS );

		/**
		 * Filters an MCP rate limit.
		 *
		 * @since 2.1.0
		 *
		 * @param array  $limit  array( max hits, window in seconds ).
		 * @param string $bucket 'auth' (failed auth per IP), 'call' (tools/call
		 *                       per user) or 'register' (client registrations per IP).
		 */
		$limit = (array) self::do_filter( 'mcp/rate_limit', $default, $bucket );

		return array(
			\max( 1, (int) ( isset( $limit[0] ) ? $limit[0] : $default[0] ) ),
			\max( 1, (int) ( isset( $limit[1] ) ? $limit[1] : $default[1] ) ),
		);
	}

	/**
	 * Client IP address. REMOTE_ADDR by default; sites behind a trusted
	 * proxy can map the forwarded address through the filter.
	 *
	 * @return string
	 */
	public static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? \sanitize_text_field( \wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filters the client IP used for MCP/OAuth rate limiting. Only read a
		 * forwarded header here when the proxy is trusted to set it.
		 *
		 * @since 2.1.0
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		return (string) self::do_filter( 'mcp/client_ip', $ip );
	}

	/**
	 * Seconds left until `$bucket`/`$key` accepts hits again; 0 when it does
	 * now. Does not count a hit.
	 *
	 * @param string $bucket Bucket.
	 * @param string $key    Key (IP, user ID).
	 *
	 * @return int
	 */
	public static function blocked_for( $bucket, $key ) {
		list( $max, $window ) = self::limit( $bucket );
		$state                = self::read( $bucket, $key, $window );

		return $state['count'] >= $max ? \max( 1, $state['start'] + $window - \time() ) : 0;
	}

	/**
	 * Count one hit.
	 *
	 * @param string $bucket Bucket.
	 * @param string $key    Key.
	 *
	 * @return void
	 */
	public static function hit( $bucket, $key ) {
		list( , $window ) = self::limit( $bucket );
		$state            = self::read( $bucket, $key, $window );

		$state['count']++;
		\set_transient( self::name( $bucket, $key ), $state, \max( 1, $state['start'] + $window - \time() ) );
	}

	/**
	 * Count a hit unless the bucket is full.
	 *
	 * @param string $bucket Bucket.
	 * @param string $key    Key.
	 *
	 * @return int 0 when allowed (and counted), else seconds to wait.
	 */
	public static function attempt( $bucket, $key ) {
		$wait = self::blocked_for( $bucket, $key );
		if ( $wait ) {
			return $wait;
		}

		self::hit( $bucket, $key );

		return 0;
	}

	/**
	 * Reset a counter.
	 *
	 * @param string $bucket Bucket.
	 * @param string $key    Key.
	 *
	 * @return void
	 */
	public static function reset( $bucket, $key ) {
		\delete_transient( self::name( $bucket, $key ) );
	}

	/**
	 * Current window state.
	 *
	 * @param string $bucket Bucket.
	 * @param string $key    Key.
	 * @param int    $window Window length.
	 *
	 * @return array{count:int,start:int}
	 */
	private static function read( $bucket, $key, $window ) {
		$state = \get_transient( self::name( $bucket, $key ) );
		$now   = \time();

		if ( ! \is_array( $state ) || ! isset( $state['count'], $state['start'] ) || (int) $state['start'] + $window <= $now ) {
			return array(
				'count' => 0,
				'start' => $now,
			);
		}

		return array(
			'count' => (int) $state['count'],
			'start' => (int) $state['start'],
		);
	}

	/**
	 * Transient name.
	 *
	 * @param string $bucket Bucket.
	 * @param string $key    Key.
	 *
	 * @return string
	 */
	private static function name( $bucket, $key ) {
		return self::PREFIX . \sanitize_key( $bucket ) . '_' . \md5( (string) $key );
	}
}
