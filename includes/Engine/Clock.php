<?php
/**
 * Time boundary for the RevivePress engine.
 *
 * The engine stores every schedule as a UTC epoch. Local wall-clock strings
 * exist only at the edges: wp_posts.post_date (WordPress requirement) and
 * display-only meta. This class is the only place that touches wp_timezone().
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Clock class.
 */
final class Clock {

	/**
	 * Current time as a UTC epoch.
	 *
	 * @return int
	 */
	public static function now() {
		return time();
	}

	/**
	 * Convert a site-local wall-clock string into a UTC epoch.
	 *
	 * @param string $wall   Wall-clock string in the site timezone.
	 * @param string $format PHP date format of the input string.
	 *
	 * @return int|null Null when the string cannot be parsed exactly.
	 */
	public static function local_to_utc( $wall, $format = 'Y-m-d H:i:s' ) {
		$dt = \DateTime::createFromFormat( $format, (string) $wall, wp_timezone() );
		if ( ! $dt instanceof \DateTime ) {
			return null;
		}

		// A date-only format means midnight of that day: createFromFormat()
		// otherwise fills the time-of-day from the current time.
		if ( ! preg_match( '/[HhGgisuv]/', $format ) ) {
			$dt->setTime( 0, 0, 0 );
		}

		// Reject partial parses (e.g. a bare date parsed against a full format),
		// but accept PHP's normalization of wall times that do not exist on a
		// DST transition day (e.g. 02:30 on a spring-forward date), otherwise
		// recurrences scheduled in that hour would silently die once a year.
		if ( $dt->format( $format ) !== (string) $wall ) {
			// Only a real calendar date and clock time qualify: impossible
			// values such as month 13 or 25:00 must not roll over into a
			// different date.
			if ( 'Y-m-d H:i:s' === $format
				&& preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', (string) $wall, $m )
				&& checkdate( (int) $m[2], (int) $m[3], (int) $m[1] )
				&& (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60
			) {
				return $dt->getTimestamp();
			}

			return null;
		}

		return $dt->getTimestamp();
	}

	/**
	 * Convert a UTC epoch into a site-local wall-clock string.
	 *
	 * @param int    $epoch  UTC epoch.
	 * @param string $format PHP date format.
	 *
	 * @return string
	 */
	public static function utc_to_local( $epoch, $format = 'Y-m-d H:i:s' ) {
		$dt = new \DateTime( '@' . (int) $epoch );
		$dt->setTimezone( wp_timezone() );

		return $dt->format( $format );
	}

	/**
	 * The site's "date @ time" display format.
	 *
	 * Format a UTC epoch with it through wp_date(), which translates month
	 * and weekday names; utc_to_local() is for machine formats only.
	 *
	 * @since 2.1.1
	 *
	 * @return string
	 */
	public static function display_format() {
		return \get_option( 'date_format' ) . ' @ ' . \get_option( 'time_format' );
	}
}
