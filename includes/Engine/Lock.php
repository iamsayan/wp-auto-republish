<?php
/**
 * Atomic, expiring mutex stored as a row in the options table.
 *
 * add_option() and set_transient() cannot be used as a mutex: add_option()
 * skips its existence check when the `notoptions` cache already says the
 * name is free and then writes with `INSERT … ON DUPLICATE KEY UPDATE`, so a
 * request that checked before a concurrent one wrote silently overwrites
 * that lock and both proceed. `INSERT IGNORE` on the unique option_name key
 * lets exactly one request win.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Lock class.
 */
final class Lock {

	/**
	 * Try to take a lock.
	 *
	 * An expired lock (its holder died without releasing it) is stolen.
	 *
	 * @param string $name Option name of the lock row.
	 * @param int    $ttl  Seconds before the lock may be stolen.
	 *
	 * @return string Token to pass to release(); '' when not acquired.
	 */
	public static function acquire( $name, $ttl ) {
		global $wpdb;

		$token = md5( uniqid( 'rvp', true ) . \wp_rand() );
		$value = \maybe_serialize( array(
			'token'   => $token,
			'expires' => Clock::now() + max( 1, (int) $ttl ),
		) );

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

			if ( 1 === (int) $wpdb->rows_affected ) {
				\wp_cache_delete( $name, 'options' );

				return $token;
			}

			$held = self::read( $name );
			if ( null === $held ) {
				continue; // Released between our insert and read: try again.
			}

			$data = \maybe_unserialize( $held );
			if ( is_array( $data ) && isset( $data['expires'] ) && (int) $data['expires'] > Clock::now() ) {
				return '';
			}

			// Expired: steal only that exact row (compare-and-delete), so two
			// stealers cannot both remove a lock the other just took.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		return '';
	}

	/**
	 * Release a lock, only if the token still owns it.
	 *
	 * @param string $name  Option name of the lock row.
	 * @param string $token Token returned by acquire().
	 *
	 * @return void
	 */
	public static function release( $name, $token ) {
		global $wpdb;

		if ( '' === (string) $token ) {
			return;
		}

		$held = self::read( $name );
		$data = null === $held ? null : \maybe_unserialize( $held );

		if ( is_array( $data ) && isset( $data['token'] ) && hash_equals( (string) $data['token'], (string) $token ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			\wp_cache_delete( $name, 'options' );
		}
	}

	/**
	 * Raw stored lock value, bypassing the options cache.
	 *
	 * @param string $name Option name.
	 *
	 * @return string|null
	 */
	private static function read( $name ) {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
