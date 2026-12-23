<?php
/**
 * Per-rule counters for the current site-local day.
 *
 * Backs the daily limits of the rule engine (picks), AI refresh and AI
 * evergreen selection. Stored as an option holding the local date and the
 * count, so it starts again at local midnight. Not a transient: with a
 * persistent object cache those exist only in the cache, and a flush (or an
 * eviction) in the middle of the day set every limit back to zero.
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
	 * Option name prefixes (followed by the rule ID).
	 *
	 * @since 2.1.3
	 */
	const PREFIXES = array( 'wpar_daily_rule_', 'rvp_ai_select_', 'rvp_ai_refresh_' );

	/**
	 * Today's count.
	 *
	 * @param string $prefix  Option prefix, one of PREFIXES.
	 * @param int    $rule_id Rule ID.
	 *
	 * @return int
	 */
	public static function get( $prefix, $rule_id ) {
		$stored = \get_option( $prefix . (int) $rule_id );

		return \is_array( $stored ) && isset( $stored['day'], $stored['count'] ) && self::today() === $stored['day'] ? (int) $stored['count'] : 0;
	}

	/**
	 * Add to today's count.
	 *
	 * @param string $prefix  Option prefix, one of PREFIXES.
	 * @param int    $rule_id Rule ID.
	 * @param int    $amount  Amount to add.
	 *
	 * @return void
	 */
	public static function add( $prefix, $rule_id, $amount = 1 ) {
		\update_option(
			$prefix . (int) $rule_id,
			array(
				'day'   => self::today(),
				'count' => self::get( $prefix, $rule_id ) + (int) $amount,
			),
			false
		);
	}

	/**
	 * Remove every counter of a deleted rule.
	 *
	 * @since 2.1.3
	 *
	 * @param int $rule_id Rule ID.
	 *
	 * @return void
	 */
	public static function forget( $rule_id ) {
		foreach ( self::PREFIXES as $prefix ) {
			\delete_option( $prefix . (int) $rule_id );
		}
	}

	/**
	 * Site-local date.
	 *
	 * @return string
	 */
	private static function today() {
		return \wp_date( 'Ymd' );
	}
}
