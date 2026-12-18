<?php
/**
 * Per-rule counters for the current site-local day.
 *
 * Backs the daily limits of the rule engine (picks), AI refresh and AI
 * evergreen selection. The key carries the local date, so the count starts
 * again at local midnight; the transient expiry only cleans up.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * DailyCounter class.
 */
final class DailyCounter {

	/**
	 * Today's count.
	 *
	 * @param string $prefix  Transient prefix.
	 * @param int    $rule_id Rule ID.
	 *
	 * @return int
	 */
	public static function get( $prefix, $rule_id ) {
		return (int) \get_transient( self::key( $prefix, $rule_id ) );
	}

	/**
	 * Add to today's count.
	 *
	 * @param string $prefix  Transient prefix.
	 * @param int    $rule_id Rule ID.
	 * @param int    $amount  Amount to add.
	 * @param int    $ttl     Transient lifetime in seconds.
	 *
	 * @return void
	 */
	public static function add( $prefix, $rule_id, $amount = 1, $ttl = DAY_IN_SECONDS ) {
		$key = self::key( $prefix, $rule_id );

		\set_transient( $key, (int) \get_transient( $key ) + (int) $amount, (int) $ttl );
	}

	/**
	 * Transient key for a rule's count today (site-local date).
	 *
	 * @param string $prefix  Transient prefix.
	 * @param int    $rule_id Rule ID.
	 *
	 * @return string
	 */
	private static function key( $prefix, $rule_id ) {
		return $prefix . (int) $rule_id . '_' . \wp_date( 'Ymd' );
	}
}
