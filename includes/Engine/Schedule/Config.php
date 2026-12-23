<?php

/**
 * Normalized schedule configuration — one schema for every editor.
 *
 * The Classic metabox, the Gutenberg sidebar and the rule editor all
 * serialize into this shape, and the engine only ever reads this shape.
 * Wall dates are normalized to `Y-m-d`, times to `H:i:s`; UTC conversion
 * stays inside Engine\Clock.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine\Schedule
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Engine\Schedule;

use RevivePress\Engine\Clock;
defined( 'ABSPATH' ) || exit;
/**
 * Schedule config class.
 */
final class Config {
    /**
     * Post meta key holding a post's config as canonical JSON.
     */
    const META = 'wpar_schedule_config';

    /**
     * Default (disabled) config.
     *
     * @return array
     */
    public static function defaults() {
        return array(
            'mode'         => 'disable',
            'after'        => array(
                'number' => 1,
                'unit'   => 'days',
            ),
            'on_date'      => '',
            'at_time'      => '',
            'repeats'      => 'daily',
            'every'        => 1,
            'by'           => 'month',
            'weekdays'     => array(),
            'start_date'   => '',
            'window_start' => '',
            'window_end'   => '',
            'end'          => 'never',
            'end_after'    => 1,
            'end_on'       => '',
            'last_status'  => 'default',
            'dates'        => array(),
        );
    }

    /**
     * Load the stored config for a post (defaults when none saved).
     *
     * @param int $post_id Post ID.
     *
     * @return array
     */
    public static function get( $post_id ) {
        $raw = \get_post_meta( (int) $post_id, self::META, true );
        if ( is_string( $raw ) && '' !== $raw ) {
            $decoded = json_decode( $raw, true );
            if ( is_array( $decoded ) ) {
                return self::sanitize( $decoded );
            }
        }
        if ( is_array( $raw ) && !empty( $raw ) ) {
            return self::sanitize( $raw );
        }
        // Fall back to the legacy metas so pre-2.0 schedules keep working
        // before (or if) the config migration has not touched the post yet.
        $legacy = self::from_legacy_meta( (int) $post_id );
        if ( null !== $legacy ) {
            return $legacy;
        }
        return self::defaults();
    }

    /**
     * Persist a sanitized config for a post as canonical JSON.
     *
     * @param int   $post_id Post ID.
     * @param array $config  Config (raw or normalized — sanitized here).
     *
     * @return array The sanitized config that was stored.
     */
    public static function store( $post_id, array $config ) {
        $config = self::sanitize( $config );
        \update_post_meta( (int) $post_id, self::META, wp_json_encode( $config ) );
        return $config;
    }

    /**
     * Sanitize + normalize any user/REST/legacy input.
     *
     * @param array $config Raw config.
     *
     * @return array Normalized config.
     */
    public static function sanitize( array $config ) {
        $out = self::defaults();
        $out['mode'] = self::enum( ( isset( $config['mode'] ) ? $config['mode'] : null ), array(
            'disable',
            'after',
            'date',
            'recurring',
            'custom'
        ), 'disable' );
        // After interval.
        $out['after']['number'] = max( 1, min( 365, (int) (( isset( $config['after']['number'] ) ? $config['after']['number'] : 1 )) ) );
        $out['after']['unit'] = self::enum( ( isset( $config['after']['unit'] ) ? $config['after']['unit'] : null ), array(
            'minutes',
            'hours',
            'days',
            'weeks',
            'months',
            'years'
        ), 'days' );
        // Specific date and recurring start, either of which may arrive as a
        // datetime-local value. on_date is split first, so its time wins.
        self::split_datetime_local( $config, 'on_date' );
        self::split_datetime_local( $config, 'start_date' );
        $out['on_date'] = self::sanitize_date( ( isset( $config['on_date'] ) ? $config['on_date'] : '' ) );
        // Shared time of day.
        $out['at_time'] = self::sanitize_time( ( isset( $config['at_time'] ) ? $config['at_time'] : '' ) );
        // Recurring.
        $out['repeats'] = self::enum( ( isset( $config['repeats'] ) ? $config['repeats'] : null ), array(
            'minutes',
            'hourly',
            'daily',
            'weekly',
            'monthly',
            'yearly'
        ), 'daily' );
        // 365 (not the old 59) so long Global Republish cycles migrate
        // without silently shortening them; the editors' number inputs keep
        // their own tighter max attributes.
        $out['every'] = max( 1, min( 365, (int) (( isset( $config['every'] ) ? $config['every'] : 1 )) ) );
        $out['by'] = self::enum( ( isset( $config['by'] ) ? $config['by'] : null ), array('month', 'week'), 'month' );
        $out['start_date'] = self::sanitize_date( ( isset( $config['start_date'] ) ? $config['start_date'] : '' ) );
        // Weekday allow-list (Global Republish parity). Empty = every day.
        $weekdays = array(
            'sun',
            'mon',
            'tue',
            'wed',
            'thu',
            'fri',
            'sat'
        );
        $out['weekdays'] = array_values( array_intersect( array_map( 'sanitize_key', (array) (( isset( $config['weekdays'] ) ? $config['weekdays'] : array() )) ), $weekdays ) );
        $out['window_start'] = self::sanitize_time( ( isset( $config['window_start'] ) ? $config['window_start'] : '' ) );
        $out['window_end'] = self::sanitize_time( ( isset( $config['window_end'] ) ? $config['window_end'] : '' ) );
        // The control now posts `H:i`, which sanitize_time pads to :00. Pin the
        // end to :59 so the window still covers the whole minute that was
        // picked — without this, an end of 23:59 would silently drop the last
        // 59 seconds of the day that 23:59:59 used to include.
        if ( '' !== $out['window_end'] ) {
            $out['window_end'] = substr( $out['window_end'], 0, 5 ) . ':59';
        }
        // End conditions.
        $out['end'] = self::enum( ( isset( $config['end'] ) ? $config['end'] : null ), array('never', 'after', 'on'), 'never' );
        $out['end_after'] = max( 1, (int) (( isset( $config['end_after'] ) ? $config['end_after'] : 1 )) );
        $out['end_on'] = self::sanitize_date( ( isset( $config['end_on'] ) ? $config['end_on'] : '' ) );
        // Terminal status (validated against registered statuses).
        $status = ( isset( $config['last_status'] ) ? sanitize_key( $config['last_status'] ) : 'default' );
        if ( 'default' !== $status && !\get_post_status_object( $status ) ) {
            $status = 'default';
        }
        $out['last_status'] = $status;
        // Custom ordered datetime list: an array, or the legacy textarea form
        // (newline separated). sanitize_datetime() trims each entry.
        $raw_dates = array();
        if ( !empty( $config['dates'] ) && is_array( $config['dates'] ) ) {
            $raw_dates = $config['dates'];
        } elseif ( !empty( $config['dates'] ) && is_string( $config['dates'] ) ) {
            $raw_dates = preg_split( '/\\r\\n|\\r|\\n/', $config['dates'] );
        }
        $dates = array();
        foreach ( $raw_dates as $date ) {
            $parsed = self::sanitize_datetime( $date );
            if ( null !== $parsed ) {
                $dates[] = $parsed;
            }
        }
        $out['dates'] = array_values( array_unique( $dates ) );
        sort( $out['dates'] );
        /*
         * Premium-only schedule options.
         *
         * Free installs get the recurring schedule only, with no stop condition
         * and no terminal status. Pinned here because sanitize() is the single
         * gate every schedule write passes through (rule save, AJAX save, rule
         * import and the schedule REST endpoint), so the builder's disabled
         * inputs are presentation and this is the enforcement.
         *
         * 'disable' is deliberately preserved: it means "this schedule is off",
         * which is not a premium capability. Only the premium *modes* collapse
         * to recurring.
         *
         * Defaults are applied first — the premium block below is stripped from
         * the free build, so an `else` would be orphaned.
         */
        $gated = array(
            'mode'        => ( in_array( $out['mode'], array('after', 'date', 'custom'), true ) ? 'recurring' : $out['mode'] ),
            'end'         => 'never',
            'end_after'   => 1,
            'end_on'      => '',
            'last_status' => 'default',
            'dates'       => array(),
        );
        return array_merge( $out, $gated );
    }

    /**
     * Sanitize a value against an allow-list.
     *
     * Also used by RuleStore::sanitize_config().
     *
     * @since 2.1.1 Public.
     *
     * @param mixed    $value   Raw value (null = not supplied).
     * @param string[] $allowed Allowed keys.
     * @param string   $default Fallback (must be in $allowed).
     *
     * @return string
     */
    public static function enum( $value, array $allowed, $default ) {
        $value = ( null === $value ? $default : sanitize_key( $value ) );
        return ( in_array( $value, $allowed, true ) ? $value : $default );
    }

    /**
     * Split a datetime-local value ("Y-m-dTH:i") into its date and the
     * shared at_time, unless an explicit at_time was supplied.
     *
     * @param array  $config Raw config (modified by reference).
     * @param string $key    Date key (on_date|start_date).
     *
     * @return void
     */
    private static function split_datetime_local( array &$config, $key ) {
        if ( !isset( $config[$key] ) || !is_string( $config[$key] ) || false === strpos( $config[$key], 'T' ) ) {
            return;
        }
        $parts = explode( 'T', $config[$key], 2 );
        $config[$key] = $parts[0];
        if ( empty( $config['at_time'] ) && !empty( $parts[1] ) ) {
            $config['at_time'] = $parts[1];
        }
    }

    /**
     * Legacy (v1) schedule mode names mapped onto the normalized ones.
     *
     * @return array<string, string>
     */
    private static function legacy_modes() {
        return array(
            'days'    => 'after',
            'date'    => 'date',
            'repeat'  => 'recurring',
            'custom'  => 'custom',
            'disable' => 'disable',
        );
    }

    /**
     * Map an editor request onto the normalized schema.
     *
     * Accepts both the normalized names (Gutenberg sidebar/REST) and the
     * legacy Classic-metabox names (wpar_repost_*), so both editors share
     * this single validation path.
     *
     * @param array $raw Raw request array (already unslashed).
     *
     * @return array Normalized config.
     */
    public static function from_request( array $raw ) {
        // The metabox posts its fields nested under wpar_schedule; merge
        // them over the top level so every editor shares one mapping.
        if ( isset( $raw['wpar_schedule'] ) && is_array( $raw['wpar_schedule'] ) ) {
            $raw = array_merge( $raw, $raw['wpar_schedule'] );
        }
        if ( isset( $raw['schedule_mode'] ) ) {
            $mode = $raw['schedule_mode'];
        } elseif ( isset( $raw['mode'] ) ) {
            $mode = $raw['mode'];
        } elseif ( isset( $raw['wpar_repost_option'] ) ) {
            $mode = $raw['wpar_repost_option'];
        } else {
            $mode = ( isset( $raw['option'] ) ? $raw['option'] : 'disable' );
        }
        // The rule builder consolidates one-shot schedules behind a "kind"
        // selector: once → mode is after|date; recurring/custom → mode is
        // the kind itself.
        $kind = ( isset( $raw['kind'] ) && is_scalar( $raw['kind'] ) ? sanitize_key( (string) $raw['kind'] ) : '' );
        if ( in_array( $kind, array('recurring', 'custom'), true ) ) {
            $mode = $kind;
        } elseif ( 'once' === $kind ) {
            $mode = ( isset( $raw['mode'] ) ? $raw['mode'] : 'after' );
        } elseif ( in_array( $kind, array('off', 'disable'), true ) ) {
            $mode = 'disable';
        }
        $config = array(
            'mode' => $mode,
        );
        // Map legacy mode names onto the normalized ones.
        $map = self::legacy_modes();
        if ( isset( $map[$config['mode']] ) ) {
            $config['mode'] = $map[$config['mode']];
        }
        if ( isset( $raw['after_number'] ) || isset( $raw['after_unit'] ) || isset( $raw['after_time'] ) || isset( $raw['wpar_repost_after_number'] ) ) {
            $raw_number = ( isset( $raw['after_number'] ) ? $raw['after_number'] : (( isset( $raw['wpar_repost_after_number'] ) ? $raw['wpar_repost_after_number'] : 1 )) );
            $raw_unit = ( isset( $raw['after_unit'] ) ? $raw['after_unit'] : (( isset( $raw['after_time'] ) ? $raw['after_time'] : (( isset( $raw['wpar_repost_after_time'] ) ? $raw['wpar_repost_after_time'] : 'days' )) )) );
            $config['after'] = array(
                'number' => $raw_number,
                'unit'   => $raw_unit,
            );
        }
        // "On date" and "Starts on" share one stored time of day and both
        // datetime inputs always submit. The time is read from on_date first,
        // so a stale one-time date would override a recurring start time.
        // Keep only the date part of the field the chosen mode does not use.
        $unused = ( 'date' === $config['mode'] ? 'start_date' : 'on_date' );
        if ( isset( $raw[$unused] ) && is_string( $raw[$unused] ) ) {
            $raw[$unused] = explode( 'T', $raw[$unused], 2 )[0];
        }
        // Key pairs: normalized name => legacy names (checked in order).
        $pairs = array(
            'on_date'      => array('on_date', 'wpar_repost_on_date'),
            'at_time'      => array('at_time', 'at_specific_time', 'wpar_repost_at_specific_time'),
            'repeats'      => array('repeats', 'wpar_repost_repeats'),
            'every'        => array('every', 'wpar_repost_every'),
            'by'           => array('by', 'wpar_repost_by'),
            'end'          => array('end', 'wpar_repost_end'),
            'end_after'    => array('end_after', 'wpar_repost_end_after'),
            'end_on'       => array('end_on', 'wpar_repost_end_on'),
            'last_status'  => array(
                'last_status',
                'last_republish_status',
                'wpar_repost_last_republish_status',
                'wpar_repost_republish_status'
            ),
            'window_start' => array('window_start', 'start_time', 'wpar_repost_start_time'),
            'window_end'   => array('window_end', 'end_time', 'wpar_repost_end_time'),
        );
        foreach ( $pairs as $config_key => $raw_keys ) {
            foreach ( $raw_keys as $raw_key ) {
                if ( isset( $raw[$raw_key] ) ) {
                    $config[$config_key] = $raw[$raw_key];
                    break;
                }
            }
        }
        if ( isset( $raw['start_date'] ) ) {
            $config['start_date'] = $raw['start_date'];
        } elseif ( isset( $raw['schedule'] ) ) {
            // Legacy metabox posts the start date as m/d/Y in `schedule`.
            $config['start_date'] = $raw['schedule'];
        } elseif ( isset( $raw['wpar_repost_schedule'] ) ) {
            $config['start_date'] = $raw['wpar_repost_schedule'];
        }
        if ( isset( $raw['weekdays'] ) ) {
            // Weekday allow-list (checkbox chips: sun…sat).
            $config['weekdays'] = $raw['weekdays'];
        }
        if ( isset( $raw['dates'] ) ) {
            $config['dates'] = $raw['dates'];
        } elseif ( isset( $raw['custom_list'] ) ) {
            $config['dates'] = $raw['custom_list'];
        } elseif ( isset( $raw['custom_date_time'] ) ) {
            // Legacy metabox textarea.
            $config['dates'] = $raw['custom_date_time'];
        } elseif ( isset( $raw['wpar_custom_date_time'] ) ) {
            $config['dates'] = $raw['wpar_custom_date_time'];
        }
        return self::sanitize( $config );
    }

    /**
     * Rebuild the normalized config from the legacy `_wpar_repost_*` metas.
     *
     * Used by the migration and as a read fallback. Returns null when the
     * post never carried a legacy schedule.
     *
     * @param int $post_id Post or rule ID.
     *
     * @return array|null
     */
    public static function from_legacy_meta( $post_id ) {
        $post_id = (int) $post_id;
        $option = \get_post_meta( $post_id, '_wpar_repost_option', true );
        if ( '' === $option || null === $option ) {
            return null;
        }
        $modes = self::legacy_modes();
        $config = array(
            'mode'         => ( isset( $modes[$option] ) ? $modes[$option] : 'disable' ),
            'after'        => array(
                'number' => (int) \get_post_meta( $post_id, '_wpar_repost_after_number', true ),
                'unit'   => (string) \get_post_meta( $post_id, '_wpar_repost_after_time', true ),
            ),
            'on_date'      => (string) \get_post_meta( $post_id, '_wpar_repost_on_date', true ),
            'at_time'      => (string) \get_post_meta( $post_id, '_wpar_repost_at_specific_time', true ),
            'repeats'      => (string) \get_post_meta( $post_id, '_wpar_repost_repeats', true ),
            'every'        => (int) \get_post_meta( $post_id, '_wpar_repost_every', true ),
            'by'           => (string) \get_post_meta( $post_id, '_wpar_repost_by', true ),
            'start_date'   => (string) \get_post_meta( $post_id, '_wpar_repost_schedule', true ),
            'window_start' => (string) \get_post_meta( $post_id, '_wpar_repost_start_time', true ),
            'window_end'   => (string) \get_post_meta( $post_id, '_wpar_repost_end_time', true ),
            'end'          => (string) \get_post_meta( $post_id, '_wpar_repost_end', true ),
            'end_after'    => (int) \get_post_meta( $post_id, '_wpar_repost_end_after', true ),
            'end_on'       => (string) \get_post_meta( $post_id, '_wpar_repost_end_on', true ),
            'last_status'  => '',
            'dates'        => (string) \get_post_meta( $post_id, '_wpar_custom_date_time', true ),
        );
        // Legacy wrote one restore-status key per mode: the one-shot editor
        // used `_wpar_repost_republish_status`, the recurring editor used
        // `_wpar_repost_last_republish_status`. Prefer the mode-appropriate
        // key, falling back to the other so nothing is lost. A disabled
        // schedule never restores a status (legacy parity).
        $last_status = (string) \get_post_meta( $post_id, '_wpar_repost_last_republish_status', true );
        $once_status = (string) \get_post_meta( $post_id, '_wpar_repost_republish_status', true );
        $is_once_mode = in_array( $config['mode'], array('after', 'date'), true );
        if ( 'disable' === $config['mode'] ) {
            $config['last_status'] = 'default';
        } elseif ( $is_once_mode ) {
            $config['last_status'] = ( '' !== $once_status ? $once_status : $last_status );
        } else {
            $config['last_status'] = ( '' !== $last_status ? $last_status : $once_status );
        }
        if ( '' === $config['last_status'] ) {
            $config['last_status'] = 'default';
        }
        return self::sanitize( $config );
    }

    /**
     * Whether a config schedules anything.
     *
     * @param array $config Normalized config.
     *
     * @return bool
     */
    public static function is_enabled( array $config ) {
        return isset( $config['mode'] ) && in_array( $config['mode'], array(
            'after',
            'date',
            'recurring',
            'custom'
        ), true );
    }

    /**
     * Whether a saved schedule starts a new series, so "End after N runs"
     * and the "already ran" guard of a one-time date count from zero.
     * A one-time date is new only when its date or time changes.
     *
     * @since 2.1.2
     *
     * @param array $old Stored schedule.
     * @param array $new Saved schedule.
     *
     * @return bool
     */
    public static function starts_new_series( array $old, array $new ) {
        $old = self::sanitize( $old );
        $new = self::sanitize( $new );
        if ( 'date' === $new['mode'] && 'date' === $old['mode'] ) {
            return (string) $old['on_date'] !== (string) $new['on_date'] || self::to_hhmm( $old['at_time'] ) !== self::to_hhmm( $new['at_time'] );
        }
        return $old != $new;
        // phpcs:ignore Universal.Operators.StrictComparisons -- key order may differ.
    }

    /**
     * Whether a mode produces occurrences indefinitely (needs re-arming).
     *
     * @param array $config Normalized config.
     *
     * @return bool
     */
    public static function is_recurring( array $config ) {
        return isset( $config['mode'] ) && in_array( $config['mode'], array('recurring', 'custom'), true );
    }

    /**
     * Normalize a wall date from any legacy/UI format into Y-m-d.
     *
     * Accepts `Y-m-d`, `m/d/Y` (legacy) and `d/m/Y` (datepicker display).
     *
     * @param string $value Raw date.
     *
     * @return string Normalized `Y-m-d` or empty string.
     */
    public static function sanitize_date( $value ) {
        if ( !is_scalar( $value ) ) {
            return '';
        }
        $value = trim( (string) $value );
        if ( '' === $value ) {
            return '';
        }
        foreach ( array('Y-m-d', 'm/d/Y', 'd/m/Y') as $format ) {
            $dt = \DateTime::createFromFormat( $format, $value, wp_timezone() );
            if ( $dt instanceof \DateTime && $dt->format( $format ) === $value ) {
                return $dt->format( 'Y-m-d' );
            }
        }
        return '';
    }

    /**
     * Normalize a time of day into H:i:s.
     *
     * @param string $value Raw time.
     *
     * @return string
     */
    public static function sanitize_time( $value ) {
        if ( !is_scalar( $value ) ) {
            return '';
        }
        $value = trim( (string) $value );
        if ( '' === $value || !preg_match( '/^\\d{1,2}:\\d{2}(:\\d{2})?$/', $value ) ) {
            return '';
        }
        $parts = array_map( 'intval', explode( ':', $value ) );
        $h = min( 23, $parts[0] );
        $i = min( 59, $parts[1] );
        $s = ( isset( $parts[2] ) ? min( 59, $parts[2] ) : 0 );
        return sprintf(
            '%02d:%02d:%02d',
            $h,
            $i,
            $s
        );
    }

    /**
     * Drop the seconds from a stored `H:i:s` time for display.
     *
     * `<input type="time">` renders a seconds field whenever its value carries
     * non-zero seconds, `step="60"` notwithstanding — which is why a window of
     * 05:00:00 → 23:59:59 showed "05:00 AM" next to "11:59:59 PM". The stored
     * value keeps its seconds; only what the control is handed is trimmed.
     *
     * @param string $value Stored time.
     *
     * @return string `H:i`, or '' when there is nothing to show.
     */
    public static function to_hhmm( $value ) {
        $value = self::sanitize_time( $value );
        return ( '' === $value ? '' : substr( $value, 0, 5 ) );
    }

    /**
     * Normalize a wall datetime into `Y-m-d H:i:s`.
     *
     * @param string $value Raw datetime.
     *
     * @return string|null Null when unparseable.
     */
    public static function sanitize_datetime( $value ) {
        if ( !is_scalar( $value ) ) {
            return null;
        }
        $value = trim( (string) $value );
        if ( '' === $value ) {
            return null;
        }
        // Accept the datetime-local `T` separator and a missing seconds part
        // ("2026-05-15 09:30"): the v1 list was parsed with strtotime(), so
        // such lines exist in migrated schedules and were silently dropped.
        // One-digit months, days and hours ("2026-5-15 9:30") are padded.
        if ( preg_match( '/^(\\d{4})-(\\d{1,2})-(\\d{1,2})[T ]+(\\d{1,2}):(\\d{2})(?::(\\d{2}))?$/', $value, $m ) ) {
            $value = sprintf(
                '%s-%02d-%02d %02d:%s:%s',
                $m[1],
                $m[2],
                $m[3],
                $m[4],
                $m[5],
                ( isset( $m[6] ) ? $m[6] : '00' )
            );
        }
        $epoch = Clock::local_to_utc( $value );
        if ( null === $epoch ) {
            return null;
        }
        return Clock::utc_to_local( $epoch, 'Y-m-d H:i:s' );
    }

}
