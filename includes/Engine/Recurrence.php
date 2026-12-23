<?php
/**
 * Pure recurrence calculator.
 *
 * Consumes normalized configs (Engine\Schedule\Config) and a "from" UTC
 * epoch; returns the next occurrence as a UTC epoch — or null when the
 * schedule has finished. Performs no I/O and is deterministic, which makes
 * it unit-testable. This class is the only date/time calculator in the
 * plugin; all editors and the engine derive run times through it.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

use RevivePress\Engine\Schedule\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Recurrence class.
 */
final class Recurrence {

	/**
	 * First run epoch of an enabled config.
	 *
	 * @since 2.1.2 Added the `$occurrences` parameter.
	 *
	 * @param array $config      Normalized config.
	 * @param int   $from_utc    "Current time" as a UTC epoch.
	 * @param int   $occurrences Executed occurrence count so far; a series
	 *                           that has reached "End after N runs" gets no
	 *                           first run.
	 *
	 * @return int|null Null when the config cannot produce a run time.
	 */
	public static function first( array $config, $from_utc, $occurrences = 0 ) {
		$from_utc = (int) $from_utc;
		$mode     = isset( $config['mode'] ) ? $config['mode'] : 'disable';

		if ( Config::is_recurring( $config ) && ! self::recurrence_open( $config, $occurrences ) ) {
			return null;
		}

		switch ( $mode ) {
			case 'after':
				return self::shift_wall( $from_utc, self::interval_spec( $config ) );

			case 'date':
				$date = isset( $config['on_date'] ) ? (string) $config['on_date'] : '';
				if ( '' === $date ) {
					return null;
				}

				return Clock::local_to_utc( $date . ' ' . self::normalize_time( isset( $config['at_time'] ) ? $config['at_time'] : '' ) );

			case 'recurring':
				$base = self::recurring_base( $config );
				if ( null === $base ) {
					return null;
				}

				$first = self::advance_repeat( $config, $base, $from_utc );

				return self::past_end_on( $config, $first ) ? null : $first;

			case 'custom':
				$first = self::next_from_list( isset( $config['dates'] ) ? (array) $config['dates'] : array(), $from_utc );

				return ( null === $first || self::past_end_on( $config, $first ) ) ? null : $first;
		}

		return null;
	}

	/**
	 * Next occurrence strictly after $from_utc, honoring end conditions.
	 *
	 * @param array $config      Normalized config.
	 * @param int   $from_utc    "Current time" as a UTC epoch.
	 * @param int   $occurrences Executed occurrence count so far.
	 *
	 * @return int|null Null when the recurrence has finished.
	 */
	public static function next( array $config, $from_utc, $occurrences = 0 ) {
		$from_utc = (int) $from_utc;
		$mode     = isset( $config['mode'] ) ? $config['mode'] : 'disable';

		if ( ! Config::is_recurring( $config ) ) {
			return null; // One-shot modes never produce a next occurrence.
		}

		// End conditions ("after N runs", "on a date") apply to a custom
		// date list as well; they used to be ignored for it.
		if ( ! self::recurrence_open( $config, $occurrences ) ) {
			return null;
		}

		if ( 'custom' === $mode ) {
			$candidate = self::next_from_list( isset( $config['dates'] ) ? (array) $config['dates'] : array(), $from_utc );

			return ( null === $candidate || self::past_end_on( $config, $candidate ) ) ? null : $candidate;
		}

		$base = self::recurring_base( $config );
		if ( null === $base ) {
			return null;
		}

		$candidate = self::advance_repeat( $config, $base, $from_utc );
		if ( null === $candidate ) {
			return null;
		}

		// A finished end-on date stops the series even when the computed
		// candidate lands beyond it.
		if ( self::past_end_on( $config, $candidate ) ) {
			return null;
		}

		// Never hand back a time at or behind the cursor: the caller would
		// re-run immediately (or loop) on the same occurrence.
		return ( $candidate > $from_utc ) ? $candidate : $from_utc + MINUTE_IN_SECONDS;
	}

	/**
	 * The next $count occurrences (UI preview).
	 *
	 * @param array $config   Normalized config.
	 * @param int   $from_utc "Current time" UTC epoch.
	 * @param int   $count    Number of occurrences to preview.
	 * @param int   $occurrences Runs the series already had. Since 2.1.3.
	 *
	 * @return int[] Sorted UTC epochs.
	 */
	public static function preview( array $config, $from_utc, $count = 3, $occurrences = 0 ) {
		$epochs = array();
		$cursor = (int) $from_utc;

		for ( $i = 0; $i < max( 1, (int) $count ); $i++ ) {
			$epoch = ( 0 === $i ) ? self::first( $config, $cursor, (int) $occurrences ) : self::next( $config, $cursor, (int) $occurrences + $i );
			if ( null === $epoch ) {
				break;
			}

			$epochs[] = $epoch;
			$cursor   = $epoch;
		}

		return $epochs;
	}

	/**
	 * Whether a recurring series can still produce occurrences.
	 *
	 * @param array $config      Normalized config.
	 * @param int   $occurrences Executed count.
	 *
	 * @return bool
	 */
	private static function recurrence_open( array $config, $occurrences ) {
		$end = isset( $config['end'] ) ? $config['end'] : 'never';

		if ( 'after' === $end ) {
			$end_after = isset( $config['end_after'] ) ? (int) $config['end_after'] : 0;

			return ! ( $end_after > 0 && (int) $occurrences >= $end_after );
		}

		// An end date only closes a series that has already run: a series
		// created after its own end date still gets its first occurrence
		// checked by past_end_on() instead.
		$end_on = self::end_on_utc( $config );

		return ! ( null !== $end_on && (int) $occurrences > 0 && Clock::now() > $end_on );
	}

	/**
	 * End-of-day epoch of an `end = on` config.
	 *
	 * @param array $config Normalized config.
	 *
	 * @return int|null Null when the series has no (parsable) end date.
	 */
	private static function end_on_utc( array $config ) {
		if ( 'on' !== ( isset( $config['end'] ) ? $config['end'] : 'never' ) ) {
			return null;
		}

		$end_on = (string) ( isset( $config['end_on'] ) ? $config['end_on'] : '' );
		if ( '' === $end_on ) {
			return null;
		}

		// The end date is inclusive: runs on that day are still allowed.
		return Clock::local_to_utc( $end_on . ' 23:59:59' );
	}

	/**
	 * Whether an epoch lies beyond the config's inclusive end date.
	 *
	 * @param array    $config Normalized config.
	 * @param int|null $epoch  Candidate epoch (null = no candidate).
	 *
	 * @return bool
	 */
	private static function past_end_on( array $config, $epoch ) {
		if ( null === $epoch ) {
			return false;
		}

		$end_on = self::end_on_utc( $config );

		return null !== $end_on && $epoch > $end_on;
	}

	/**
	 * Weekday allow-list of a config, as day keys (sun…sat).
	 *
	 * @param array $config Normalized config.
	 *
	 * @return string[]
	 */
	private static function weekdays( array $config ) {
		return isset( $config['weekdays'] ) ? array_values( array_map( 'strval', (array) $config['weekdays'] ) ) : array();
	}

	/**
	 * Raw daily window bounds of a config.
	 *
	 * @param array $config Normalized config.
	 *
	 * @return array{0: string, 1: string}|null [start, end] or null when no window is set.
	 */
	private static function window( array $config ) {
		$start = isset( $config['window_start'] ) ? trim( (string) $config['window_start'] ) : '';
		$end   = isset( $config['window_end'] ) ? trim( (string) $config['window_end'] ) : '';

		return ( '' !== $start && '' !== $end ) ? array( $start, $end ) : null;
	}

	/**
	 * A UTC epoch as a DateTime on the site's local wall clock.
	 *
	 * Calendar arithmetic (modify '+1 day') must happen on the local clock
	 * so the time of day survives DST transitions.
	 *
	 * @param int $epoch UTC epoch.
	 *
	 * @return \DateTime
	 */
	private static function local_datetime( $epoch ) {
		return new \DateTime( Clock::utc_to_local( $epoch ), wp_timezone() );
	}

	/**
	 * Base epoch of a recurring config (start date + time of day).
	 *
	 * @param array $config Normalized config.
	 *
	 * @return int|null
	 */
	private static function recurring_base( array $config ) {
		$date = isset( $config['start_date'] ) ? trim( (string) $config['start_date'] ) : '';
		if ( '' === $date ) {
			return null;
		}

		$parsed = Clock::local_to_utc( $date, 'Y-m-d' );
		if ( null === $parsed ) {
			return null;
		}

		$day = Clock::utc_to_local( $parsed, 'Y-m-d' );

		return Clock::local_to_utc( $day . ' ' . self::normalize_time( isset( $config['at_time'] ) ? $config['at_time'] : '' ) );
	}

	/**
	 * Compute the candidate for a recurring config.
	 *
	 * @param array $config   Normalized config.
	 * @param int   $base     Base schedule epoch (UTC).
	 * @param int   $from_utc "Now".
	 *
	 * @return int|null
	 */
	private static function advance_repeat( array $config, $base, $from_utc ) {
		$repeats = isset( $config['repeats'] ) ? $config['repeats'] : 'daily';
		$every   = isset( $config['every'] ) ? max( 1, (int) $config['every'] ) : 1;

		$calendar_units = array(
			'yearly'  => 'years',
			'weekly'  => 'weeks',
			'daily'   => 'days',
			'monthly' => 'months',
		);

		// Anything else (hourly, minutes, unknown) is a sub-day repeat.
		if ( ! isset( $calendar_units[ $repeats ] ) ) {
			return self::next_in_window( $config, $base, $from_utc, $every, $repeats );
		}

		// The configured wall time, not the base's: a base on a spring-forward
		// day whose time falls in the skipped hour is normalized an hour later
		// (02:30 → 03:30), and stepping from it would keep every later run on
		// the shifted time.
		$wall_time = self::normalize_time( isset( $config['at_time'] ) ? $config['at_time'] : '' );

		$spec    = $every . ' ' . $calendar_units[ $repeats ];
		$by_week = ( 'monthly' === $repeats && 'week' === ( isset( $config['by'] ) ? $config['by'] : '' ) );

		/*
		 * The weekday filter and the daily window move a grid time later, so
		 * a grid time just behind $from can still fit to a run after it.
		 * Start a few grid steps back (a daily fit moves at most about a
		 * week; other repeats stay on the same day) and return the first
		 * fitted time after $from.
		 */
		$lookback = ( 'daily' === $repeats ) ? 8 * DAY_IN_SECONDS : DAY_IN_SECONDS;
		$cursor   = max( $base - 1, $from_utc - $lookback );
		$fitted   = null;

		for ( $guard = 0; $guard < 64; $guard++ ) {
			$grid = self::advance( $base, $cursor, $spec, $wall_time );

			if ( $by_week ) {
				$grid = self::resolve_nth_weekday( $base, $grid, $cursor, $every, $wall_time );
				if ( null === $grid ) {
					return null;
				}
			}

			$fitted = self::fit_recurring_candidate( $config, $repeats, $grid, $from_utc );
			if ( $fitted > $from_utc || $grid <= $cursor ) {
				break;
			}

			$cursor = $grid;
		}

		return $fitted;
	}

	/**
	 * Resolve a "monthly by nth weekday" candidate that lies after $from.
	 *
	 * advance() only guarantees the month *anniversary* is past $from. The
	 * nth weekday of that same month can still fall earlier — the 3rd
	 * Thursday is the 15th while the anniversary is the 17th — and the
	 * resolved date then lands behind the cursor. next() clamped that to
	 * "$from + 1 minute", so the series got stuck re-emitting the same day a
	 * minute later each time. Step whole months until the resolved weekday
	 * is actually in the future.
	 *
	 * @param int    $base      Base schedule epoch (UTC).
	 * @param int    $candidate Month-anniversary candidate from advance() (UTC).
	 * @param int    $from      "Now" epoch (UTC).
	 * @param int    $every     Month step.
	 * @param string $wall_time Configured local time of day (H:i:s); the
	 *                          base's own time when empty.
	 *
	 * @return int|null Null when the weekday literal cannot be parsed.
	 */
	private static function resolve_nth_weekday( $base, $candidate, $from, $every, $wall_time = '' ) {
		$time_of_day = ( '' !== $wall_time ) ? $wall_time : Clock::utc_to_local( $base, 'H:i:s' );

		// The previous period's anniversary is at or before $from, but its
		// nth weekday can still lie after it (anniversary the 1st, 1st
		// Thursday the 5th). Start one period back, never before the base
		// month.
		$back = self::local_datetime( $candidate );
		$back->modify( 'first day of -' . $every . ' month' );
		if ( $back->format( 'Y-m' ) >= Clock::utc_to_local( $base, 'Y-m' ) ) {
			$candidate = $back->getTimestamp();
		}

		for ( $guard = 0; $guard < 120; $guard++ ) {
			$midnight = self::nth_weekday_of_month( $base, $candidate );
			if ( null === $midnight ) {
				return null;
			}

			// Re-attach the configured time of day.
			$resolved = Clock::local_to_utc( Clock::utc_to_local( $midnight, 'Y-m-d' ) . ' ' . $time_of_day );
			if ( null !== $resolved && $resolved > $from ) {
				return $resolved;
			}

			$step = self::local_datetime( $candidate );
			$step->modify( 'first day of +' . $every . ' month' );
			$candidate = $step->getTimestamp();
		}

		// Guard exhausted: fall back to the last stepped month.
		return $candidate;
	}

	/**
	 * Clamp a recurring candidate to the weekday allow-list and the daily
	 * time window (Global Republish parity).
	 *
	 * The weekday list only filters `daily` repeats — weekly/monthly/yearly
	 * patterns already pin the run to a specific weekday. The window moves
	 * early candidates forward to the window start; past-end candidates go
	 * to the next day's window start (daily) or back to the same day's window
	 * end (weekly/monthly/yearly, which must keep their date). Overnight
	 * windows are supported.
	 *
	 * @param array  $config    Normalized config.
	 * @param string $repeats   Recurrence kind.
	 * @param int    $candidate Candidate epoch (UTC).
	 * @param int    $from      "Now" epoch (UTC).
	 *
	 * @return int Adjusted candidate epoch (UTC).
	 */
	private static function fit_recurring_candidate( array $config, $repeats, $candidate, $from ) {
		$weekdays   = self::weekdays( $config );
		$check_days = ( 'daily' === $repeats ) && ! empty( $weekdays );
		$window     = self::window( $config );

		if ( null !== $window ) {
			list( $raw_start, $raw_end ) = $window;

			$start = self::time_to_seconds( $raw_start );
			$end   = self::time_to_seconds( $raw_end );
		}

		for ( $iterations = 0; $iterations < 400; $iterations++ ) {
			// Weekday allow-list (day-cycle parity).
			if ( $check_days && ! self::weekday_allowed( $weekdays, $candidate ) ) {
				$local = self::local_datetime( $candidate );
				$local->modify( '+1 day' );
				$candidate = $local->getTimestamp();
				continue;
			}

			if ( null === $window ) {
				return $candidate;
			}

			$local = self::local_datetime( $candidate );
			$t     = self::time_to_seconds( $local->format( 'H:i:s' ) );

			$inside = ( $start <= $end )
				? ( $t >= $start && $t <= $end )
				: ( $t >= $start || $t <= $end ); // Overnight window (e.g. 22:00 → 04:00).

			if ( $inside ) {
				return $candidate;
			}

			// Past a same-day window's end: a daily run moves to tomorrow's
			// window start. Weekly/monthly/yearly runs are pinned to a date,
			// so they move back to today's window end (its minute; Config
			// stores the end as H:i:59) instead. An early-morning time, or
			// the end → start gap of an overnight window, only needs to move
			// to today's window start.
			if ( $start <= $end && $t >= $start ) {
				if ( 'daily' !== $repeats ) {
					$closing = self::window_bound( $local->format( 'Y-m-d' ), substr( self::normalize_time( $raw_end ), 0, 5 ) . ':00', true );

					return ( null !== $closing ) ? $closing : $candidate;
				}

				$local->modify( '+1 day' );
			}

			self::set_local_time( $local, $raw_start );
			$candidate = $local->getTimestamp();
		}

		return $candidate;
	}

	/**
	 * Whether a weekday allow-list admits the given epoch.
	 *
	 * @param array $weekdays Allowed day keys (sun…sat); empty = all days.
	 * @param int   $utc      Epoch to test.
	 *
	 * @return bool
	 */
	private static function weekday_allowed( array $weekdays, $utc ) {
		if ( empty( $weekdays ) ) {
			return true;
		}

		return in_array( lcfirst( Clock::utc_to_local( $utc, 'D' ) ), $weekdays, true );
	}

	/**
	 * Set the time-of-day of a local DateTime from an H:i(:s) string.
	 *
	 * @param \DateTime $local Local datetime (modified in place).
	 * @param string    $time  Raw time input.
	 *
	 * @return void
	 */
	private static function set_local_time( \DateTime $local, $time ) {
		$parts = array_map( 'intval', explode( ':', trim( (string) $time ) . ':0:0' ) );

		$local->setTime(
			isset( $parts[0] ) ? min( 23, $parts[0] ) : 0,
			isset( $parts[1] ) ? min( 59, $parts[1] ) : 0,
			isset( $parts[2] ) ? min( 59, $parts[2] ) : 0
		);
	}

	/**
	 * Convert an H:i(:s) string to seconds of day.
	 *
	 * @param string $time Normalized time input.
	 *
	 * @return int
	 */
	private static function time_to_seconds( $time ) {
		$parts = array_map( 'intval', explode( ':', trim( (string) $time ) ) );

		return ( isset( $parts[0] ) ? $parts[0] : 0 ) * 3600
			+ ( isset( $parts[1] ) ? $parts[1] : 0 ) * 60
			+ ( isset( $parts[2] ) ? $parts[2] : 0 );
	}

	/**
	 * Advance an epoch forward until it is strictly after $from.
	 *
	 * Day and longer steps use the site's wall clock so the local time of
	 * day survives DST transitions. Minute/hour steps count elapsed time.
	 *
	 * @param int    $base Base epoch (UTC).
	 * @param int    $from "Now" epoch (UTC).
	 * @param string $spec      Interval spec, e.g. "3 days" or "15 minutes".
	 * @param string $wall_time Optional local time of day (H:i:s) every
	 *                          calendar step lands on.
	 *
	 * @return int
	 */
	private static function advance( $base, $from, $spec, $wall_time = '' ) {
		$dt = new \DateTime( Clock::utc_to_local( $base ), wp_timezone() );

		if ( preg_match( '/^(\d+) (hours?|minutes?)$/', $spec, $m ) ) {
			if ( $base > $from ) {
				return $dt->getTimestamp();
			}

			/*
			 * Sub-day steps count elapsed seconds from the base. Wall-clock
			 * stepping skipped the repeated hour on a fall-back day (01:00
			 * EDT, then 02:00 EST) and needed a search loop around the
			 * spring-forward gap. Plain arithmetic is exact and always lands
			 * after $from.
			 */
			$step  = (int) $m[1] * ( ( 0 === strpos( $m[2], 'hour' ) ) ? HOUR_IN_SECONDS : MINUTE_IN_SECONDS );
			$step  = max( MINUTE_IN_SECONDS, $step );
			$steps = (int) floor( ( $from - $base ) / $step ) + 1;

			return $base + $steps * $step;
		}

		if ( preg_match( '/^(\d+) (days?|weeks?|months?|years?)$/', $spec, $m ) ) {
			/*
			 * Calendar steps are always computed from the base, never by
			 * repeatedly adding to the previous result. Accumulating drifts
			 * permanently: adding "1 month" to Jan 31 overflows to Mar 3 and
			 * every later step stays on the 3rd; a 02:30 daily run that hits
			 * the spring-forward gap becomes 03:30 and never returns. A base
			 * day that does not exist in the target month (31st, Feb 29) is
			 * clamped to that month's last day.
			 */
			if ( $dt->getTimestamp() > $from ) {
				return $dt->getTimestamp();
			}

			$unit    = rtrim( $m[2], 's' );
			$step    = max( 1, (int) $m[1] );
			$day     = (int) $dt->format( 'j' );
			$longest = array(
				'day'   => DAY_IN_SECONDS + HOUR_IN_SECONDS,
				'week'  => WEEK_IN_SECONDS + HOUR_IN_SECONDS,
				'month' => 31 * DAY_IN_SECONDS + HOUR_IN_SECONDS,
				'year'  => 366 * DAY_IN_SECONDS + HOUR_IN_SECONDS,
			);

			// Skip straight to just before $from (never past it: the
			// longest possible unit length is used) so a long-stale
			// schedule cannot spin the loop.
			$k = max( 1, (int) floor( ( $from - $dt->getTimestamp() ) / ( $step * $longest[ $unit ] ) ) );

			for ( $guard = 0; $guard < 5000; $guard++, $k++ ) {
				$candidate = clone $dt;
				$candidate->modify( '+' . ( $k * $step ) . ' ' . $unit . 's' );

				if ( in_array( $unit, array( 'month', 'year' ), true ) && (int) $candidate->format( 'j' ) !== $day ) {
					$candidate->modify( 'last day of previous month' );
				}

				if ( '' !== $wall_time ) {
					self::set_local_time( $candidate, $wall_time );
				}

				if ( $candidate->getTimestamp() > $from ) {
					return $candidate->getTimestamp();
				}
			}

			return $from + DAY_IN_SECONDS;
		}

		$interval   = \DateInterval::createFromDateString( $spec ); // $spec already includes the count, e.g. "2 weeks".
		$iterations = 0;
		while ( $dt->getTimestamp() <= $from && $iterations < 5000 ) {
			$dt->add( $interval );
			++$iterations;
		}

		if ( $dt->getTimestamp() <= $from ) {
			return $from + DAY_IN_SECONDS;
		}

		return $dt->getTimestamp();
	}

	/**
	 * Shift a UTC epoch by an 'after' interval.
	 *
	 * Minutes/hours are arithmetic; days and above step the local wall
	 * clock so DST keeps the wall time meaningful.
	 *
	 * @param int    $from_utc Base epoch (UTC).
	 * @param string $spec     e.g. "3 days", "45 minutes".
	 *
	 * @return int
	 */
	private static function shift_wall( $from_utc, $spec ) {
		if ( preg_match( '/^(\d+) (minutes?|hours?)$/', $spec, $m ) ) {
			$seconds = (int) $m[1] * ( 0 === strpos( $m[2], 'hour' ) ? HOUR_IN_SECONDS : MINUTE_IN_SECONDS );

			return $from_utc + $seconds;
		}

		$dt = new \DateTime( Clock::utc_to_local( $from_utc ), wp_timezone() );

		// Months/years clamp to the target month's last day, as advance()
		// does: Jan 31 + 1 month is Feb 28, not Mar 3.
		if ( preg_match( '/^(\d+) (months?|years?)$/', $spec, $m ) ) {
			$day = (int) $dt->format( 'j' );
			$dt->modify( '+' . (int) $m[1] . ' ' . rtrim( $m[2], 's' ) . 's' );

			if ( (int) $dt->format( 'j' ) !== $day ) {
				$dt->modify( 'last day of previous month' );
			}

			return $dt->getTimestamp();
		}

		try {
			$dt->add( \DateInterval::createFromDateString( $spec ) );
		} catch ( \Exception $e ) { // phpcs:ignore
			return $from_utc + DAY_IN_SECONDS;
		}

		return $dt->getTimestamp();
	}

	/**
	 * Interval spec string of an 'after' config.
	 *
	 * @param array $config Normalized config.
	 *
	 * @return string
	 */
	private static function interval_spec( array $config ) {
		$number = isset( $config['after']['number'] ) ? max( 1, (int) $config['after']['number'] ) : 1;
		$unit   = isset( $config['after']['unit'] ) ? $config['after']['unit'] : 'days';

		$units = array(
			'minutes' => 'minutes',
			'hours'   => 'hours',
			'days'    => 'days',
			'weeks'   => 'weeks',
			'months'  => 'months',
			'years'   => 'years',
		);

		return $number . ' ' . ( isset( $units[ $unit ] ) ? $units[ $unit ] : 'days' );
	}

	/**
	 * Hourly/minute recurrences, honoring an optional daily time window.
	 *
	 * The window is anchored to the base day; when the stepped time falls
	 * outside the window the run moves to the window start of the following
	 * days until it lands in the future.
	 *
	 * @param array  $config  Normalized config.
	 * @param int    $base    Base schedule epoch (UTC).
	 * @param int    $from    "Now" epoch (UTC).
	 * @param int    $every   Step count.
	 * @param string $repeats 'hourly' or 'minutes'.
	 *
	 * @return int
	 */
	private static function next_in_window( array $config, $base, $from, $every, $repeats ) {
		$spec      = ( 'hourly' === $repeats ) ? $every . ' hours' : $every . ' minutes';
		$step      = max( MINUTE_IN_SECONDS, $every * ( ( 'hourly' === $repeats ) ? HOUR_IN_SECONDS : MINUTE_IN_SECONDS ) );
		$candidate = self::advance( $base, $from, $spec );
		$weekdays  = self::weekdays( $config );
		$window    = self::window( $config );

		if ( null === $window ) {
			// A blocked day moves to the first grid time of the next allowed
			// day, not to the same clock time on that day.
			for ( $guard = 0; $guard < 400 && ! self::weekday_allowed( $weekdays, $candidate ); $guard++ ) {
				$candidate = self::advance( $base, self::next_allowed_weekday( $weekdays, $candidate ) - 1, $spec );
			}

			return $candidate;
		}

		$start_time = self::normalize_time( $window[0] );
		$end_time   = self::normalize_time( $window[1] );

		// Overnight is decided by the configured times: on a spring-forward
		// day both bounds of a window inside the skipped hour pin to the
		// jump, which made ws > we and turned the window into the whole day.
		$overnight = self::time_to_seconds( $start_time ) > self::time_to_seconds( $end_time );

		// Start one grid step back: a grid time just before $from that lies
		// before the window is pulled to the window start, which can still
		// be after $from.
		$candidate = self::advance( $base, $from - $step, $spec );

		/*
		 * The window is a time-of-day range, so its bounds have to be resolved
		 * against the CANDIDATE's day. They used to be built from the base's
		 * day, which meant that as soon as the candidate moved past that day
		 * the "inside the window" test could never be true again: every result
		 * fell through to the day-stepping fallback and the series emitted one
		 * run per day (or per allowed weekday) instead of repeating across the
		 * window. An hourly/6 rule in a 09:00-17:00 window produced 09:00 only,
		 * never 15:00.
		 */
		for ( $guard = 0; $guard < 500; $guard++ ) {
			$day = Clock::utc_to_local( $candidate, 'Y-m-d' );
			$ws  = self::window_bound( $day, $start_time, false );
			$we  = self::window_bound( $day, $end_time, true );

			if ( null === $ws || null === $we ) {
				return $candidate;
			}

			// Overnight window (e.g. 22:00 -> 04:00) wraps past midnight. A
			// same-day window whose bounds collapsed (ws > we) has no inside.
			$inside = $overnight
				? ( $candidate >= $ws || $candidate <= $we )
				: ( $candidate >= $ws && $candidate <= $we );

			$allowed = self::weekday_allowed( $weekdays, $candidate );

			if ( $inside && $allowed ) {
				if ( $candidate > $from ) {
					return $candidate;
				}

				// At or behind the cursor: the next grid time after it.
				$candidate = self::advance( $base, $from, $spec );
				continue;
			}

			// Before today's window opens: pull forward to the opening time.
			// For an overnight window (start > end) the gap between end and
			// start is also "before today's opening", so the run belongs to
			// tonight's window rather than tomorrow's.
			if ( ! $inside && $candidate < $ws ) {
				$candidate = $ws;
				continue;
			}

			// Past the window or on a blocked weekday: try the next day. An
			// overnight window is still open from that day's midnight, so
			// resume on the grid there; otherwise jump to its opening time.
			$local = self::local_datetime( $candidate );
			$local->setTime( 12, 0, 0 );
			$local->modify( '+1 day' );

			if ( $overnight ) {
				$local->setTime( 0, 0, 0 );
				$candidate = self::advance( $base, $local->getTimestamp() - 1, $spec );
				continue;
			}

			self::set_local_time( $local, $window[0] );
			$candidate = $local->getTimestamp();
		}

		return $candidate;
	}

	/**
	 * Resolve a daily window bound (local time of day) on a given local day.
	 *
	 * A bound whose wall time does not exist that day (inside a spring-forward
	 * gap) is normalized by PHP to a LATER instant (01:30 → 02:30 in
	 * Europe/London), which stretched a window ending at 01:30 to 02:30 and
	 * let hourly runs fire outside it. A skipped bound is pinned to the
	 * moment the clocks jumped instead: the window opens at, or closes just
	 * before, the transition.
	 *
	 * @param string $day   Local date (Y-m-d).
	 * @param string $time  Normalized time (H:i:s).
	 * @param bool   $close Whether this is the closing bound.
	 *
	 * @return int|null UTC epoch; null when unparseable.
	 */
	private static function window_bound( $day, $time, $close ) {
		$epoch = Clock::local_to_utc( $day . ' ' . $time );
		if ( null === $epoch || self::time_to_seconds( Clock::utc_to_local( $epoch, 'H:i:s' ) ) === self::time_to_seconds( $time ) ) {
			return $epoch;
		}

		$jump = null;
		foreach ( (array) wp_timezone()->getTransitions( $epoch - DAY_IN_SECONDS, $epoch ) as $i => $transition ) {
			// Index 0 is the state at the range start, not a transition.
			if ( $i > 0 && (int) $transition['ts'] <= $epoch ) {
				$jump = (int) $transition['ts'];
			}
		}

		if ( null === $jump ) {
			return $epoch;
		}

		return $close ? $jump - 1 : $jump;
	}

	/**
	 * Local midnight of the first allowed weekday after a candidate's day.
	 *
	 * Gives up after 400 days.
	 *
	 * @since 2.1.2 Returns the next allowed day's midnight, not the
	 *              candidate's time of day on it.
	 *
	 * @param string[] $weekdays  Allowed day keys; empty = all days.
	 * @param int      $candidate Candidate epoch (UTC).
	 *
	 * @return int
	 */
	private static function next_allowed_weekday( array $weekdays, $candidate ) {
		// Step at noon so no DST change can move the date; set midnight last.
		$local = self::local_datetime( $candidate );
		$local->setTime( 12, 0, 0 );
		$local->modify( '+1 day' );

		for ( $iterations = 0; $iterations < 400 && ! self::weekday_allowed( $weekdays, $local->getTimestamp() ); $iterations++ ) {
			$local->modify( '+1 day' );
		}

		$local->setTime( 0, 0, 0 );

		return $local->getTimestamp();
	}

	/**
	 * Port of the legacy "nth <weekday> of <month>" monthly rule.
	 *
	 * Finds the ordinal position of the base date's weekday within its own
	 * month and applies the same ordinal to the stepped month. Returns the
	 * epoch at midnight local time.
	 *
	 * @param int $base    Base epoch (UTC).
	 * @param int $stepped Stepped epoch (UTC) whose month is targeted.
	 *
	 * @return int|null
	 */
	private static function nth_weekday_of_month( $base, $stepped ) {
		$origin = new \DateTime( Clock::utc_to_local( $base, 'Y-m-d' ), wp_timezone() );
		$target = new \DateTime( '@' . (int) $stepped );
		$target->setTimezone( wp_timezone() );

		$ord    = 0;
		$cursor = clone $origin;
		for ( $i = 0; $i < 6; $i++ ) {
			$cursor->modify( '-1 week' );
			if ( $cursor->format( 'n' ) !== $origin->format( 'n' ) ) {
				break;
			}
			++$ord;
		}

		// A 5th weekday is always the month's last one; "fifth <day> of" in a
		// month that has only four overflows into the following month.
		$ordinals = array( 'first', 'second', 'third', 'fourth', 'last' );
		$literal  = $ordinals[ min( $ord, 4 ) ] . ' ' . $origin->format( 'l' ) . ' of ' . $target->format( 'F Y' );

		try {
			$parsed = new \DateTime( $literal, wp_timezone() );
		} catch ( \Exception $e ) { // phpcs:ignore
			return null;
		}

		return $parsed->getTimestamp();
	}

	/**
	 * First future entry of an ordered custom datetime list.
	 *
	 * @param array $dates Local `Y-m-d H:i:s` strings (normalized by Config).
	 * @param int   $from  "Now" epoch (UTC).
	 *
	 * @return int|null
	 */
	private static function next_from_list( array $dates, $from ) {
		$epochs = array();
		foreach ( $dates as $date ) {
			$epoch = Clock::local_to_utc( (string) $date );
			if ( null !== $epoch ) {
				$epochs[] = $epoch;
			}
		}

		if ( empty( $epochs ) ) {
			return null;
		}

		sort( $epochs );

		foreach ( $epochs as $epoch ) {
			if ( $epoch > $from ) {
				return $epoch;
			}
		}

		return null; // List exhausted.
	}

	/**
	 * Normalize an H:i(:s) input string.
	 *
	 * @param string $time Raw time input.
	 *
	 * @return string
	 */
	private static function normalize_time( $time ) {
		$time = trim( (string) $time );
		if ( '' === $time || ! preg_match( '/^\d{1,2}:\d{2}(:\d{2})?$/', $time ) ) {
			return '00:00:00';
		}
		if ( substr_count( $time, ':' ) === 1 ) {
			$time .= ':00';
		}

		return $time;
	}
}
