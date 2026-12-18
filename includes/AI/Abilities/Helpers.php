<?php

/**
 * Shared plumbing for the RevivePress abilities.
 *
 * Schema fragments, input → rule-config mapping and compact JSON payloads
 * used by more than one ability. Nothing here owns business logic: every
 * decision is delegated to the plugin's own classes (RuleStore, Config,
 * Selector, ScheduleRest, ScheduleStore, RulesPage), this class only
 * translates between them and the JSON shapes an AI client sees.
 *
 * Not an ability: the Registry only instantiates the classes it lists.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\AI\Abilities;

use RevivePress\AI\Support;
use RevivePress\Core\ScheduleRest;
use RevivePress\Core\Rules\RulesPage;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\Clock;
use RevivePress\Engine\Recurrence;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\ScheduleStore;
use RevivePress\Engine\Selector;
use RevivePress\Helpers\HelperFunctions;
defined( 'ABSPATH' ) || exit;
/**
 * Static helpers shared by the abilities.
 */
final class Helpers {
    use HelperFunctions;
    /**
     * Rule ID handed to the Selector for ad-hoc selections that do not
     * belong to a stored rule (FindStalePosts with plain filters).
     */
    const VIRTUAL_RULE_ID = -1;

    /**
     * Lazily built instance, used only to reach the plugin's helper traits.
     *
     * @var Helpers|null
     */
    private static $plugin = null;

    /**
     * Rule names already looked up in this request, keyed by rule ID.
     *
     * @var array<int, string|null>
     */
    private static $rule_names = array();

    /**
     * Instance carrying the plugin helper traits.
     *
     * @return Helpers
     */
    private static function plugin() {
        if ( null === self::$plugin ) {
            self::$plugin = new self();
        }
        return self::$plugin;
    }

    /* ------------------------------------------------------------------ *
     * Plugin settings and trait helpers
     * ------------------------------------------------------------------ */
    /**
     * One plugin setting (`wpar_plugin_settings`), same semantics as
     * SettingsData::get_data().
     *
     * @param string $key     Setting key.
     * @param mixed  $default Fallback for missing or empty values.
     *
     * @return mixed
     */
    public static function setting( $key, $default = false ) {
        return self::plugin()->get_data( $key, $default );
    }

    /**
     * Whether a checkbox setting is on, same semantics as
     * HelperFunctions::is_enabled().
     *
     * @param string $name   Setting key.
     * @param bool   $prefix Prepend the legacy `wpar_` prefix.
     *
     * @return bool
     */
    public static function setting_on( $name, $prefix = false ) {
        return self::plugin()->is_enabled( $name, $prefix );
    }

    /**
     * Original publish date stored before the first republish, as a UTC
     * epoch (0 when the post was never republished).
     *
     * @param int $post_id Post ID.
     *
     * @return int
     */
    public static function original_published( $post_id ) {
        $date = self::plugin()->get_valid_original_pub_date( (int) $post_id );
        if ( '' === $date ) {
            return 0;
        }
        $epoch = Clock::local_to_utc( $date );
        return ( null === $epoch ? 0 : (int) $epoch );
    }

    /**
     * Post types RevivePress can work with on this build (free: built-in
     * types, premium: every public type), as the admin screens offer them.
     *
     * @return string[]
     */
    public static function allowed_post_types() {
        $types = self::plugin()->get_post_types( true );
        return array_values( array_map( 'strval', (array) $types ) );
    }

    /* ------------------------------------------------------------------ *
     * Dates
     * ------------------------------------------------------------------ */
    /**
     * ISO 8601 (site timezone) for a UTC epoch or a UTC MySQL datetime;
     * null for empty input (0, '', the zero date).
     *
     * @since 2.1.1 Also takes a UTC `Y-m-d H:i:s` (was Ability::iso()).
     *
     * @param string|int|null $utc UTC epoch or UTC `Y-m-d H:i:s`.
     *
     * @return string|null
     */
    public static function iso( $utc ) {
        if ( empty( $utc ) || '0000-00-00 00:00:00' === $utc ) {
            return null;
        }
        $ts = ( \is_numeric( $utc ) ? (int) $utc : \strtotime( $utc . ' UTC' ) );
        return ( $ts ? \wp_date( DATE_ATOM, $ts ) : null );
    }

    /**
     * Parse an input date-time into a UTC epoch.
     *
     * Values with an offset (`Z`, `+05:30`) are absolute; values without one
     * are site-local wall time. A bare date means local midnight.
     *
     * @param string $value ISO 8601 date or date-time.
     *
     * @return int|null Null when unparseable.
     */
    public static function to_utc( $value ) {
        $value = \trim( (string) $value );
        if ( '' === $value ) {
            return null;
        }
        if ( \preg_match( '/(Z|[+-]\\d{2}:?\\d{2})$/i', $value ) ) {
            $epoch = \strtotime( $value );
            return ( false === $epoch ? null : (int) $epoch );
        }
        if ( !\preg_match( '/^(\\d{4}-\\d{2}-\\d{2})(?:[T ](\\d{2}:\\d{2})(:\\d{2})?(?:\\.\\d+)?)?$/', $value, $m ) ) {
            return null;
        }
        $time = '00:00:00';
        if ( !empty( $m[2] ) ) {
            $time = $m[2] . (( !empty( $m[3] ) ? $m[3] : ':00' ));
        }
        // Clock::local_to_utc() normalizes overflowing values ("2026-13-01"
        // becomes 2027-01-01) to survive DST gaps; reject them up front.
        list( $year, $month, $day ) = \array_map( 'intval', \explode( '-', $m[1] ) );
        list( $hour, $minute, $second ) = \array_map( 'intval', \explode( ':', $time ) );
        if ( !\checkdate( $month, $day, $year ) || $hour > 23 || $minute > 59 || $second > 59 ) {
            return null;
        }
        return Clock::local_to_utc( $m[1] . ' ' . $time );
    }

    /* ------------------------------------------------------------------ *
     * Schema fragments
     * ------------------------------------------------------------------ */
    /**
     * Object schema with `additionalProperties: false`. Objects with no
     * required property default to `{}` so the ability can be called with
     * no input at all.
     *
     * @param array    $properties Property schemas.
     * @param string[] $required   Required property names.
     *
     * @return array
     */
    public static function object_schema( array $properties, array $required = array() ) {
        $schema = array(
            'type'                 => 'object',
            'properties'           => ( empty( $properties ) ? new \stdClass() : $properties ),
            'additionalProperties' => false,
        );
        if ( empty( $required ) ) {
            $schema['default'] = array();
        } else {
            $schema['required'] = array_values( $required );
        }
        return $schema;
    }

    /**
     * `limit` property schema.
     *
     * @param int $default Default.
     * @param int $max     Maximum.
     *
     * @return array
     */
    public static function limit_schema( $default = 20, $max = 100 ) {
        return array(
            'type'        => 'integer',
            'minimum'     => 1,
            'maximum'     => (int) $max,
            'default'     => (int) $default,
            'description' => \sprintf( 'Maximum items to return (1-%d, default %d).', (int) $max, (int) $default ),
        );
    }

    /**
     * Date-time property schema. Seconds and the offset are optional (core's
     * `date-time` format would reject "2026-12-24T09:00").
     *
     * @param string $description Description.
     *
     * @return array
     */
    public static function datetime_schema( $description ) {
        return array(
            'type'        => 'string',
            'pattern'     => '^\\d{4}-\\d{2}-\\d{2}([T ]\\d{2}:\\d{2}(:\\d{2}(\\.\\d+)?)?)?(Z|[+-]\\d{2}:?\\d{2})?$',
            'description' => $description . ' Format YYYY-MM-DDTHH:MM[:SS][offset]; without an offset the time is site-local.',
        );
    }

    /**
     * Positive ID property schema.
     *
     * @param string $description Description.
     *
     * @return array
     */
    public static function id_schema( $description ) {
        return array(
            'type'        => 'integer',
            'minimum'     => 1,
            'description' => $description,
        );
    }

    /**
     * Schedule input schema (the normalized Config shape). Premium-only
     * modes and options are only advertised on the premium build; the free
     * build would pin them back to the free defaults anyway.
     *
     * @return array
     */
    public static function schedule_schema() {
        $premium = Support::is_premium();
        $date = '^\\d{4}-\\d{2}-\\d{2}$';
        $time = '^\\d{1,2}:\\d{2}(:\\d{2})?$';
        $modes = ( $premium ? array(
            'disable',
            'after',
            'date',
            'recurring',
            'custom'
        ) : array('disable', 'recurring') );
        $properties = array(
            'mode'         => array(
                'type'        => 'string',
                'enum'        => $modes,
                'description' => ( $premium ? 'disable = never runs; after = once, a fixed interval from now (after.number/after.unit); date = once on on_date at at_time; recurring = repeats every `every` `repeats` from start_date at at_time; custom = run at each entry of `dates`.' : 'disable = never runs; recurring = repeats every `every` `repeats` from start_date at at_time. One-time and custom-date schedules need the premium version.' ),
            ),
            'after'        => array(
                'type'                 => 'object',
                'description'          => 'Interval for mode "after".',
                'properties'           => array(
                    'number' => array(
                        'type'    => 'integer',
                        'minimum' => 1,
                        'maximum' => 365,
                    ),
                    'unit'   => array(
                        'type' => 'string',
                        'enum' => array(
                            'minutes',
                            'hours',
                            'days',
                            'weeks',
                            'months',
                            'years'
                        ),
                    ),
                ),
                'additionalProperties' => false,
            ),
            'on_date'      => array(
                'type'        => 'string',
                'pattern'     => $date,
                'description' => 'Site-local date (YYYY-MM-DD) for mode "date".',
            ),
            'at_time'      => array(
                'type'        => 'string',
                'pattern'     => $time,
                'description' => 'Site-local time of day (HH:MM, 24h) for modes "date" and "recurring". Empty = midnight.',
            ),
            'repeats'      => array(
                'type'        => 'string',
                'enum'        => array(
                    'minutes',
                    'hourly',
                    'daily',
                    'weekly',
                    'monthly',
                    'yearly'
                ),
                'description' => 'Recurring frequency unit.',
            ),
            'every'        => array(
                'type'        => 'integer',
                'minimum'     => 1,
                'maximum'     => 365,
                'description' => 'Recurring interval count, e.g. every 2 (days).',
            ),
            'by'           => array(
                'type'        => 'string',
                'enum'        => array('month', 'week'),
                'description' => 'Monthly repeats only: same day of the month (month) or same weekday of the week of the month (week).',
            ),
            'weekdays'     => array(
                'type'        => 'array',
                'items'       => array(
                    'type' => 'string',
                    'enum' => array(
                        'sun',
                        'mon',
                        'tue',
                        'wed',
                        'thu',
                        'fri',
                        'sat'
                    ),
                ),
                'uniqueItems' => true,
                'description' => 'Daily, hourly and minute repeats only: allowed weekdays (weekly/monthly/yearly repeats keep the start date\'s weekday). Empty = every day.',
            ),
            'start_date'   => array(
                'type'        => 'string',
                'pattern'     => $date,
                'description' => 'Site-local first day (YYYY-MM-DD) of a recurring schedule. Defaults to today when a recurring schedule has none.',
            ),
            'window_start' => array(
                'type'        => 'string',
                'pattern'     => $time,
                'description' => 'Recurring only: earliest site-local time of day a run may happen (HH:MM). Set together with window_end; earlier runs move to this time.',
            ),
            'window_end'   => array(
                'type'        => 'string',
                'pattern'     => $time,
                'description' => 'Recurring only: latest site-local time of day a run may happen (HH:MM). Overnight windows (22:00-04:00) are allowed.',
            ),
        );
        if ( $premium ) {
            $properties['end'] = array(
                'type'        => 'string',
                'enum'        => array('never', 'after', 'on'),
                'description' => 'Stop condition of a recurring or custom-dates schedule: never, after end_after runs, or on end_on.',
            );
            $properties['end_after'] = array(
                'type'        => 'integer',
                'minimum'     => 1,
                'maximum'     => 100000,
                'description' => 'Number of runs before a recurring schedule stops (end = after).',
            );
            $properties['end_on'] = array(
                'type'        => 'string',
                'pattern'     => $date,
                'description' => 'Site-local last day (YYYY-MM-DD) of a recurring schedule (end = on).',
            );
            $properties['last_status'] = array(
                'type'        => 'string',
                'maxLength'   => 20,
                'description' => 'Post status to apply after a one-time or finished schedule ("default" keeps the status).',
            );
            $properties['dates'] = array(
                'type'        => 'array',
                'items'       => array(
                    'type'    => 'string',
                    'pattern' => '^\\d{4}-\\d{2}-\\d{2}[T ]\\d{2}:\\d{2}(:\\d{2})?$',
                ),
                'maxItems'    => 500,
                'description' => 'Mode "custom": site-local date-times (YYYY-MM-DD HH:MM).',
            );
        }
        return array(
            'type'                 => 'object',
            'description'          => 'Schedule. All dates and times are site-local wall time. Only the keys you pass change; the rest keep their current value.',
            'properties'           => $properties,
            'additionalProperties' => false,
        );
    }

    /**
     * Rule selection/behaviour input properties (flat, shared by
     * CreateRule, UpdateRule and FindStalePosts).
     *
     * @param bool $selection_only Only the post-selection filters.
     *
     * @return array
     */
    public static function rule_properties( $selection_only = false ) {
        $premium = Support::is_premium();
        $properties = array(
            'post_types'        => array(
                'type'        => 'array',
                'items'       => array(
                    'type' => 'string',
                ),
                'minItems'    => 1,
                'uniqueItems' => true,
                'description' => 'Post types the rule picks from, e.g. ["post"]. Allowed: ' . \implode( ', ', self::allowed_post_types() ) . '.',
            ),
            'taxonomies'        => array(
                'type'        => 'array',
                'items'       => array(
                    'type'    => 'string',
                    'pattern' => '^[a-z0-9_\\-]+\\|\\d+$',
                ),
                'uniqueItems' => true,
                'description' => 'Term filter, each item "taxonomy|term_id", e.g. "category|12". Combined with taxonomies_filter.',
            ),
            'taxonomies_filter' => array(
                'type'        => 'string',
                'enum'        => array('include', 'exclude'),
                'description' => 'include = only posts in any listed term; exclude = skip posts in the listed terms.',
            ),
            'orderby'           => array(
                'type'        => 'string',
                'enum'        => array(
                    'date',
                    'ID',
                    'author',
                    'title',
                    'name',
                    'rand',
                    'comment_count',
                    'relevance',
                    'menu_order'
                ),
                'description' => 'Sort key used to pick posts.',
            ),
            'order'             => array(
                'type'        => 'string',
                'enum'        => array('old_first', 'new_first'),
                'description' => 'old_first = ascending (oldest first for date), new_first = descending.',
            ),
            'age_min'           => array(
                'type'        => 'string',
                'pattern'     => '^(\\d{1,4}[ymdwhiYMDWHI]?)?$',
                'description' => 'Only posts published at least this long ago. Number + unit: y, m (months), w, d, h, i (minutes); no unit = minutes. E.g. "6m", "30d". Empty = no minimum.',
            ),
            'age_max'           => array(
                'type'        => 'string',
                'pattern'     => '^(\\d{1,4}[ymdwhiYMDWHI]?)?$',
                'description' => 'Only posts published at most this long ago (same format as age_min). Empty = no maximum.',
            ),
            'include_ids'       => array(
                'type'        => 'array',
                'items'       => array(
                    'type'    => 'integer',
                    'minimum' => 1,
                ),
                'uniqueItems' => true,
                'description' => 'Post IDs always eligible (still respecting exclusions and statuses).',
            ),
            'exclude_ids'       => array(
                'type'        => 'array',
                'items'       => array(
                    'type'    => 'integer',
                    'minimum' => 1,
                ),
                'uniqueItems' => true,
                'description' => 'Post IDs never picked.',
            ),
        );
        if ( !$selection_only ) {
            $properties['randomness'] = array(
                'type'        => 'integer',
                'minimum'     => 0,
                'maximum'     => DAY_IN_SECONDS,
                'description' => 'Spread each run\'s posts randomly over up to this many seconds (0 = republish immediately).',
            );
            $properties['post_position'] = array(
                'type'        => 'string',
                'enum'        => array('one', 'two'),
                'description' => 'one = republished post becomes the newest post; two = placed just after the current newest post.',
            );
        }
        $properties['skip_unchanged'] = array(
            'type'        => 'boolean',
            'description' => 'Skip posts that were not edited since their last republish (rules with AI refresh on still pick them).',
        );
        if ( $premium ) {
            $properties['post_statuses'] = array(
                'type'        => 'array',
                'items'       => array(
                    'type' => 'string',
                    'enum' => array(
                        'publish',
                        'private',
                        'future',
                        'draft',
                        'pending'
                    ),
                ),
                'minItems'    => 1,
                'uniqueItems' => true,
                'description' => 'Post statuses the rule picks from (default ["publish"]).',
            );
            $properties['authors'] = array(
                'type'        => 'array',
                'items'       => array(
                    'type'    => 'integer',
                    'minimum' => 1,
                ),
                'uniqueItems' => true,
                'description' => 'Author user IDs, combined with authors_filter.',
            );
            $properties['authors_filter'] = array(
                'type' => 'string',
                'enum' => array('include', 'exclude'),
            );
            $properties['exclude_before'] = array(
                'type'        => 'string',
                'pattern'     => '^(\\d{4}-\\d{2}-\\d{2})?$',
                'description' => 'Skip posts published before this site-local date (YYYY-MM-DD). Empty = off.',
            );
            $properties['require_featured_image'] = array(
                'type'        => 'boolean',
                'description' => 'Only posts with a featured image.',
            );
            $properties['exclude_sticky'] = array(
                'type'        => 'boolean',
                'description' => 'Skip sticky posts.',
            );
            if ( !$selection_only ) {
                $properties['number_posts'] = array(
                    'type'        => 'integer',
                    'minimum'     => 0,
                    'maximum'     => RuleStore::MAX_POSTS_PER_RUN,
                    'description' => 'Posts republished per run (0 = every eligible post, bounded per run).',
                );
                $properties['daily_cap'] = array(
                    'type'        => 'integer',
                    'minimum'     => 0,
                    'maximum'     => 100000,
                    'description' => 'Maximum posts this rule republishes per site-local day (0 = no cap).',
                );
                $properties['republish_action'] = array(
                    'type'        => 'string',
                    'enum'        => array('repost', 'clone'),
                    'description' => 'repost = re-date the post; clone = publish a fresh copy.',
                );
                $properties['silent_publish'] = array(
                    'type'        => 'boolean',
                    'description' => 'Republish without firing the usual publish hooks (no pings/notifications).',
                );
                $properties['keep_guid'] = array(
                    'type'        => 'boolean',
                    'description' => 'Keep the post GUID unchanged (feed readers will not see it as new).',
                );
                $properties['social'] = self::social_schema();
                $properties['ai_refresh'] = array(
                    'type'                 => 'object',
                    'description'          => 'AI refresh applied to each post this rule republishes (uses the AI provider connected in Settings → Connectors; posts are republished unchanged if it is unavailable). Partial objects update only the given keys.',
                    'properties'           => array(
                        'level'       => array(
                            'type'        => 'string',
                            'enum'        => array(
                                'custom',
                                'light',
                                'standard',
                                'deep'
                            ),
                            'description' => 'Preset of the parts: light = note only; standard = title, note, excerpt, meta; deep = standard plus facts with web_check. A preset overrides the part switches; custom keeps them.',
                        ),
                        'title'       => array(
                            'type'        => 'boolean',
                            'description' => 'Give the post a fresh AI title.',
                        ),
                        'note'        => array(
                            'type'        => 'boolean',
                            'description' => 'Put an "Updated on …" note at the top of the post.',
                        ),
                        'excerpt'     => array(
                            'type'        => 'boolean',
                            'description' => 'Rewrite the excerpt.',
                        ),
                        'tone'        => array(
                            'type' => 'string',
                            'enum' => array(
                                'neutral',
                                'professional',
                                'friendly',
                                'bold'
                            ),
                        ),
                        'daily_limit' => array(
                            'type'        => 'integer',
                            'minimum'     => 1,
                            'maximum'     => 100,
                            'description' => 'Most posts refreshed per day by this rule.',
                        ),
                        'facts'       => array(
                            'type'        => 'boolean',
                            'description' => 'Rewrite sentences that look out of date (old years, "currently", prices, versions, statistics, superseded advice). Without review only confident rewrites that invent no facts are applied.',
                        ),
                        'web_check'   => array(
                            'type'        => 'boolean',
                            'description' => 'With facts: let the AI search the web for current values and use a new value only when a source confirms it. Needs a model with web search.',
                        ),
                        'meta'        => array(
                            'type'        => 'boolean',
                            'description' => 'Write a new meta description (max 155 characters) to the active SEO plugin (Yoast, Rank Math, SEOPress, All in One SEO); the excerpt when none is active.',
                        ),
                        'review'      => array(
                            'type'        => 'boolean',
                            'description' => 'Apply no AI changes on republish: keep them for approval in RevivePress → AI Tools → Review queue instead.',
                        ),
                        'title_test'  => array(
                            'type'        => 'boolean',
                            'description' => 'With title on and review off: A/B test the previous title against the AI title (they take turns weekly), then keep the one with the better Search Console click-through rate, or more on-site views without Search Console. Not enough data keeps the AI title.',
                        ),
                        'test_days'   => array(
                            'type'        => 'integer',
                            'enum'        => array(14, 21, 28),
                            'description' => 'Length of the title test in days.',
                        ),
                        'image'       => array(
                            'type'        => 'string',
                            'enum'        => array('off', 'generate', 'library'),
                            'description' => 'Fresh featured image on refresh (not part of level; ignored with review): generate = the AI provider draws one from the title and excerpt (needs a provider that can create images; counts as one more refresh against daily_limit); library = a matching, recently unused media library image, no AI cost. Undo restores the previous image.',
                        ),
                        'image_style' => array(
                            'type'        => 'string',
                            'enum'        => array('photo', 'illustration', 'flat'),
                            'description' => 'Style of a generated image.',
                        ),
                    ),
                    'additionalProperties' => false,
                );
                $properties['ai_select'] = array(
                    'type'                 => 'object',
                    'description'          => 'AI evergreen selection: before each run the AI provider (Settings → Connectors) scores candidates 0-10 for how accurate and useful they still are, and posts below min_score are not picked. Scores are cached per post until it is edited or for 90 days. If the AI is unavailable, posts are picked as usual. Previews (find-stale-posts, would-pick lists) do not apply it. Partial objects update only the given keys.',
                    'properties'           => array(
                        'enabled'     => array(
                            'type'        => 'boolean',
                            'description' => 'Pick evergreen posts only.',
                        ),
                        'min_score'   => array(
                            'type'        => 'integer',
                            'minimum'     => 1,
                            'maximum'     => 10,
                            'description' => 'Lowest evergreen score a post needs to be picked.',
                        ),
                        'low_action'  => array(
                            'type'        => 'string',
                            'enum'        => array('skip', 'exclude'),
                            'description' => 'skip = not picked while the score stands; exclude = also opt the post out of automatic republishing.',
                        ),
                        'daily_limit' => array(
                            'type'        => 'integer',
                            'minimum'     => 1,
                            'maximum'     => 100,
                            'description' => 'Most AI scoring requests per day by this rule (each scores up to 10 posts).',
                        ),
                    ),
                    'additionalProperties' => false,
                );
                $properties['search'] = array(
                    'type'                 => 'object',
                    'description'          => 'Search Console targeting (needs Search Console connected under RevivePress → Search & SEO): declining = posts losing traffic, whose clicks in the last 28 days dropped by at least `drop` % against the same 28 days a year earlier or the 28 days before (impressions for posts with few clicks; needs 8 weeks of data); striking = posts at an average position between min_position and max_position with at least min_impressions impressions in the last 28 days (just off page one); seasonal = posts with a yearly traffic peak whose season starts within lead_days days (needs a year of data). Candidates are ordered by that signal; the rule\'s other filters still apply. Partial objects update only the given keys.',
                    'properties'           => array(
                        'mode'             => array(
                            'type' => 'string',
                            'enum' => array(
                                'off',
                                'declining',
                                'striking',
                                'seasonal'
                            ),
                        ),
                        'drop'             => array(
                            'type'        => 'integer',
                            'minimum'     => 1,
                            'maximum'     => 100,
                            'description' => 'declining: minimum traffic drop in percent (default 30).',
                        ),
                        'lead_days'        => array(
                            'type'        => 'integer',
                            'minimum'     => 1,
                            'maximum'     => 90,
                            'description' => 'seasonal: days before the season starts to pick the post (default 21).',
                        ),
                        'min_position'     => array(
                            'type'        => 'number',
                            'minimum'     => 1,
                            'maximum'     => 100,
                            'description' => 'striking: best average position (default 8).',
                        ),
                        'max_position'     => array(
                            'type'        => 'number',
                            'minimum'     => 1,
                            'maximum'     => 100,
                            'description' => 'striking: worst average position (default 20).',
                        ),
                        'min_impressions'  => array(
                            'type'        => 'integer',
                            'minimum'     => 0,
                            'maximum'     => 1000000,
                            'description' => 'striking: minimum impressions in the last 28 days (default 50).',
                        ),
                        'fallback'         => array(
                            'type'        => 'boolean',
                            'description' => 'When search data is unavailable, pick posts with the rule\'s normal ordering instead of none (default true).',
                        ),
                        'protect_top'      => array(
                            'type'        => 'boolean',
                            'description' => 'Never pick posts whose average position over the last 28 days is protect_position or better (any mode, including off; default false).',
                        ),
                        'protect_position' => array(
                            'type'        => 'number',
                            'minimum'     => 1,
                            'maximum'     => 20,
                            'description' => 'protect_top: worst average position still protected (default 3).',
                        ),
                    ),
                    'additionalProperties' => false,
                );
                if ( RuleStore::woo_available() ) {
                    $properties['woo'] = array(
                        'type'                 => 'object',
                        'description'          => 'WooCommerce product filters, applied to products only (other post types of the rule are not affected). Partial objects update only the given keys.',
                        'properties'           => array(
                            'in_stock_only' => array(
                                'type'        => 'boolean',
                                'description' => 'Skip out-of-stock products.',
                            ),
                            'skip_hidden'   => array(
                                'type'        => 'boolean',
                                'description' => 'Skip products hidden from the shop or from search results (catalog visibility).',
                            ),
                            'on_sale_only'  => array(
                                'type'        => 'boolean',
                                'description' => 'Pick only products that are on sale now.',
                            ),
                            'min_rating'    => array(
                                'type'        => 'number',
                                'minimum'     => 0,
                                'maximum'     => 5,
                                'description' => 'Minimum average customer rating (0 = off).',
                            ),
                        ),
                        'additionalProperties' => false,
                    );
                }
            }
        }
        return $properties;
    }

    /**
     * Social selection schema (premium): provider => account IDs.
     *
     * @return array
     */
    private static function social_schema() {
        $providers = array();
        $list = array(
            'facebook',
            'twitter',
            'pinterest',
            'tumblr',
            'linkedin',
            'threads',
            'instagram',
            'mastodon',
            'bluesky',
            'telegram',
            'discord',
            'google_business'
        );
        if ( \class_exists( \RevivePress\Core\Premium\Social\Accounts::class ) ) {
            $list = \array_keys( \RevivePress\Core\Premium\Social\Accounts::providers() );
        }
        foreach ( $list as $provider ) {
            $providers[$provider] = array(
                'type'        => 'array',
                'items'       => array(
                    'type' => 'string',
                ),
                'uniqueItems' => true,
            );
        }
        return array(
            'type'                 => 'object',
            'description'          => 'Auto-share republished posts: provider => list of account IDs (see list-social-accounts). Replaces the whole selection; {} turns sharing off.',
            'properties'           => $providers,
            'additionalProperties' => false,
        );
    }

    /* ------------------------------------------------------------------ *
     * Input → rule config
     * ------------------------------------------------------------------ */
    /**
     * Sanitized config of a brand-new rule: posts, published status (the
     * builder's defaults; sanitize_config() alone would store no status).
     *
     * @return array
     */
    public static function default_config() {
        return RuleStore::sanitize_config( array(
            'post_types'    => array('post'),
            'post_statuses' => array('publish'),
        ) );
    }

    /**
     * Validate post types against what this build can republish.
     *
     * @param array $input Ability input.
     *
     * @return true|\WP_Error
     */
    public static function check_post_types( array $input ) {
        if ( !isset( $input['post_types'] ) ) {
            return true;
        }
        $allowed = self::allowed_post_types();
        $unknown = \array_diff( (array) $input['post_types'], $allowed );
        if ( !empty( $unknown ) ) {
            return new \WP_Error('revivepress_invalid_post_type', \sprintf( 
                /* translators: 1: rejected post types, 2: allowed post types. */
                \__( 'Unsupported post type(s): %1$s. Allowed: %2$s.', 'wp-auto-republish' ),
                \implode( ', ', $unknown ),
                \implode( ', ', $allowed )
             ), array(
                'status' => 400,
            ));
        }
        return true;
    }

    /**
     * Overlay ability input onto a rule config and sanitize it through
     * RuleStore::sanitize_config(), the single gate every rule write uses.
     *
     * @param array $input Ability input (flat rule properties + schedule).
     * @param array $base  Current (or default) config.
     *
     * @return array Sanitized config.
     */
    public static function config_from_input( array $input, array $base ) {
        $config = $base;
        $direct = array(
            'post_types',
            'post_statuses',
            'taxonomies',
            'taxonomies_filter',
            'authors',
            'authors_filter',
            'orderby',
            'order',
            'randomness',
            'age_min',
            'age_max',
            'number_posts',
            'daily_cap',
            'republish_action',
            'post_position',
            'silent_publish',
            'keep_guid',
            'include_ids',
            'exclude_ids',
            'social'
        );
        foreach ( $direct as $key ) {
            if ( \array_key_exists( $key, $input ) ) {
                $config[$key] = $input[$key];
            }
        }
        if ( isset( $input['ai_refresh'] ) && \is_array( $input['ai_refresh'] ) ) {
            $current = ( isset( $config['ai_refresh'] ) && \is_array( $config['ai_refresh'] ) ? $config['ai_refresh'] : array() );
            $changes = $input['ai_refresh'];
            // Setting a part by hand leaves the level preset, as in the builder.
            if ( !isset( $changes['level'] ) && \array_intersect_key( $changes, \array_flip( array(
                'title',
                'note',
                'excerpt',
                'meta',
                'facts',
                'web_check'
            ) ) ) ) {
                $changes['level'] = 'custom';
            }
            $config['ai_refresh'] = \array_merge( $current, $changes );
        }
        if ( isset( $input['ai_select'] ) && \is_array( $input['ai_select'] ) ) {
            $current = ( isset( $config['ai_select'] ) && \is_array( $config['ai_select'] ) ? $config['ai_select'] : array() );
            $config['ai_select'] = \array_merge( $current, $input['ai_select'] );
        }
        if ( isset( $input['search'] ) && \is_array( $input['search'] ) ) {
            $current = ( isset( $config['search'] ) && \is_array( $config['search'] ) ? $config['search'] : array() );
            $config['search'] = \array_merge( $current, $input['search'] );
        }
        if ( isset( $input['woo'] ) && \is_array( $input['woo'] ) ) {
            $current = ( isset( $config['woo'] ) && \is_array( $config['woo'] ) ? $config['woo'] : array() );
            $config['woo'] = \array_merge( $current, $input['woo'] );
        }
        if ( \array_key_exists( 'require_featured_image', $input ) ) {
            $config['thumbnail'] = ( $input['require_featured_image'] ? 'enable' : 'disable' );
        }
        if ( \array_key_exists( 'skip_unchanged', $input ) ) {
            $config['unchanged'] = ( $input['skip_unchanged'] ? 'enable' : 'disable' );
        }
        if ( \array_key_exists( 'exclude_sticky', $input ) ) {
            $config['sticky'] = ( $input['exclude_sticky'] ? 'enable' : 'disable' );
        }
        if ( \array_key_exists( 'exclude_before', $input ) ) {
            $date = Config::sanitize_date( (string) $input['exclude_before'] );
            $config['exclude_before'] = ( '' === $date ? '' : \gmdate( 'd/m/Y', (int) \strtotime( $date . ' 00:00:00 UTC' ) ) );
        }
        $schedule = ( isset( $base['schedule'] ) && \is_array( $base['schedule'] ) ? $base['schedule'] : Config::defaults() );
        if ( isset( $input['schedule'] ) && \is_array( $input['schedule'] ) ) {
            $schedule = self::schedule_from_input( $input['schedule'], $schedule );
        }
        $config['schedule'] = $schedule;
        return RuleStore::sanitize_config( $config );
    }

    /**
     * Merge a schedule input over a base schedule and normalize it through
     * Config::sanitize(). A recurring schedule without a start date starts
     * today (site-local), so "every day at 09:00" works as expected.
     *
     * @param array $input Schedule input.
     * @param array $base  Current schedule.
     *
     * @return array Normalized schedule.
     */
    public static function schedule_from_input( array $input, array $base ) {
        $schedule = \array_merge( Config::defaults(), $base );
        foreach ( $input as $key => $value ) {
            if ( 'after' === $key && \is_array( $value ) ) {
                $schedule['after'] = \array_merge( (array) $schedule['after'], $value );
                continue;
            }
            $schedule[$key] = $value;
        }
        if ( isset( $schedule['mode'] ) && 'recurring' === $schedule['mode'] && '' === (string) $schedule['start_date'] ) {
            $schedule['start_date'] = Clock::utc_to_local( Clock::now(), 'Y-m-d' );
        }
        return Config::sanitize( $schedule );
    }

    /* ------------------------------------------------------------------ *
     * Preview and selection
     * ------------------------------------------------------------------ */
    /**
     * Validate and preview a schedule without saving it, through the same
     * ScheduleRest::preview_schedule() the rule builder's live preview
     * calls. Run times are returned as ISO 8601.
     *
     * @param array $schedule Normalized schedule.
     * @param int   $count    Runs to preview.
     *
     * @return array{valid: bool, summary: string, warnings: string[], next_runs: string[]}
     */
    public static function preview_schedule( array $schedule, $count = 5 ) {
        $count = \max( 1, \min( 50, (int) $count ) );
        $request = new \WP_REST_Request('POST', '/' . ScheduleRest::REST_NAMESPACE . '/schedule/preview');
        $request->set_param( 'config', $schedule );
        // Validity, summary and warnings come from the builder preview; the
        // run times are computed here (as epochs, `$count` of them).
        $response = ( new ScheduleRest() )->preview_schedule( $request );
        $data = ( $response instanceof \WP_REST_Response ? (array) $response->get_data() : array() );
        $config = Config::sanitize( $schedule );
        $now = Clock::now();
        $epochs = ( Config::is_enabled( $config ) ? Recurrence::preview( $config, $now, $count ) : array() );
        $valid = !empty( $data['valid'] );
        $warnings = ( isset( $data['warnings'] ) ? \array_values( (array) $data['warnings'] ) : array() );
        // A one-time run in the past (the builder preview already warns that
        // it would run right away once saved) is not an upcoming run.
        if ( !Config::is_recurring( $config ) && !empty( $epochs ) && $epochs[0] <= $now ) {
            $valid = false;
            $epochs = array();
        }
        return array(
            'valid'     => $valid,
            'summary'   => ( isset( $data['summary'] ) ? (string) $data['summary'] : RulesPage::schedule_summary( $config ) ),
            'warnings'  => $warnings,
            'next_runs' => \array_values( \array_filter( \array_map( array(__CLASS__, 'iso'), $epochs ) ) ),
        );
    }

    /**
     * Posts a selection config would pick right now, through the engine's
     * own Selector (same eligibility rules, exclusions and filters a rule
     * tick applies). Works for disabled rules and for ad-hoc configs too.
     *
     * @param array $config  Sanitized rule config.
     * @param int   $limit   Maximum posts.
     * @param int   $rule_id Rule ID, or 0 for an ad-hoc selection.
     *
     * @return int[] Ordered post IDs.
     */
    public static function select_posts( array $config, $limit, $rule_id = 0 ) {
        $rule_id = ( $rule_id ? (int) $rule_id : self::VIRTUAL_RULE_ID );
        // Supply the config before RuleEngine (priority 10), which would
        // return null for disabled or unknown rules.
        $supply = function ( $current, $id ) use($config, $rule_id) {
            return ( null === $current && (int) $id === $rule_id ? $config : $current );
        };
        \add_filter(
            'revivepress/rule_selection_config',
            $supply,
            1,
            2
        );
        try {
            $ids = ( new Selector() )->select_for_rule( $rule_id, \max( 1, (int) $limit ), Clock::now() );
        } finally {
            \remove_filter( 'revivepress/rule_selection_config', $supply, 1 );
        }
        return \array_map( 'intval', (array) $ids );
    }

    /* ------------------------------------------------------------------ *
     * Payloads
     * ------------------------------------------------------------------ */
    /**
     * Compact rule payload.
     *
     * @param array $rule     Rule row (RuleStore::get()).
     * @param bool  $detailed Include the full config.
     *
     * @return array
     */
    public static function rule_payload( array $rule, $detailed = false ) {
        $rule_id = (int) $rule['rule_id'];
        $config = RuleStore::decode_config( $rule );
        $schedule = RuleStore::schedule_from_config( $config );
        $row = ScheduleStore::row( 'rule', $rule_id );
        $armed = $row && \in_array( $row['state'], array(ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING), true ) && $row['run_at_gmt'] > 0;
        self::$rule_names[$rule_id] = (string) $rule['name'];
        $out = array(
            'id'                => $rule_id,
            'name'              => (string) $rule['name'],
            'enabled'           => 1 === (int) $rule['enabled'],
            'schedule_summary'  => RulesPage::schedule_summary( $schedule ),
            'selection_summary' => self::selection_summary( $config ),
            'next_run'          => ( $armed ? self::iso( $row['run_at_gmt'] ) : null ),
            'last_run'          => self::iso( $rule['last_run_gmt'] ),
            'runs'              => (int) $rule['occurrences'],
            'post_types'        => ( isset( $config['post_types'] ) ? \array_values( (array) $config['post_types'] ) : array() ),
            'edit_url'          => \admin_url( 'admin.php?page=revivepress&rule=' . $rule_id ),
        );
        if ( $detailed ) {
            $out['schedule_state'] = ( $row ? (string) $row['state'] : ScheduleStore::IDLE );
            $out['created'] = self::iso( $rule['created_gmt'] );
            $out['updated'] = self::iso( $rule['updated_gmt'] );
            $out['config'] = self::public_config( $config );
        }
        return $out;
    }

    /**
     * A stored rule config in the ability input shape (so it can be edited
     * and sent back to update-rule as is).
     *
     * @param array $config Stored config.
     *
     * @return array
     */
    public static function public_config( array $config ) {
        $config = RuleStore::sanitize_config( $config );
        $out = array(
            'post_types'        => $config['post_types'],
            'taxonomies'        => $config['taxonomies'],
            'taxonomies_filter' => $config['taxonomies_filter'],
            'orderby'           => $config['orderby'],
            'order'             => $config['order'],
            'age_min'           => $config['age_min'],
            'age_max'           => $config['age_max'],
            'include_ids'       => $config['include_ids'],
            'exclude_ids'       => $config['exclude_ids'],
            'randomness'        => (int) $config['randomness'],
            'post_position'     => $config['post_position'],
            'skip_unchanged'    => 'enable' === $config['unchanged'],
        );
        if ( Support::is_premium() ) {
            $exclude_before = '';
            if ( '' !== $config['exclude_before'] ) {
                $dt = \DateTime::createFromFormat( 'd/m/Y', $config['exclude_before'] );
                $exclude_before = ( $dt ? $dt->format( 'Y-m-d' ) : '' );
            }
            $out += array(
                'post_statuses'          => $config['post_statuses'],
                'authors'                => $config['authors'],
                'authors_filter'         => $config['authors_filter'],
                'exclude_before'         => $exclude_before,
                'require_featured_image' => 'enable' === $config['thumbnail'],
                'exclude_sticky'         => 'enable' === $config['sticky'],
                'number_posts'           => (int) $config['number_posts'],
                'daily_cap'              => (int) $config['daily_cap'],
                'republish_action'       => $config['republish_action'],
                'silent_publish'         => (bool) $config['silent_publish'],
                'keep_guid'              => (bool) $config['keep_guid'],
                'social'                 => ( empty( $config['social'] ) ? new \stdClass() : $config['social'] ),
                'ai_refresh'             => ( isset( $config['ai_refresh'] ) && \is_array( $config['ai_refresh'] ) ? $config['ai_refresh'] : RuleStore::ai_refresh_defaults() ),
                'ai_select'              => ( isset( $config['ai_select'] ) && \is_array( $config['ai_select'] ) ? $config['ai_select'] : RuleStore::ai_select_defaults() ),
                'search'                 => ( isset( $config['search'] ) && \is_array( $config['search'] ) ? $config['search'] : RuleStore::search_defaults() ),
            );
            if ( RuleStore::woo_available() ) {
                $out['woo'] = ( isset( $config['woo'] ) && \is_array( $config['woo'] ) ? $config['woo'] : RuleStore::woo_defaults() );
            }
        }
        $schema_keys = \array_keys( self::schedule_schema()['properties'] );
        $out['schedule'] = \array_intersect_key( $config['schedule'], \array_flip( $schema_keys ) );
        $terms = array();
        foreach ( (array) $config['taxonomies'] as $item ) {
            $label = self::term_label( $item );
            if ( '' !== $label ) {
                $terms[$item] = $label;
            }
        }
        $out['taxonomy_labels'] = ( empty( $terms ) ? new \stdClass() : $terms );
        return $out;
    }

    /**
     * One-line human summary of what a rule picks.
     *
     * @param array $config  Rule config.
     * @param bool  $per_run Lead with the per-run post count (false for
     *                       ad-hoc selections, which have no runs).
     *
     * @return string
     */
    public static function selection_summary( array $config, $per_run = true ) {
        $config = RuleStore::sanitize_config( $config );
        $parts = array();
        $number = (int) $config['number_posts'];
        $combos = RulesPage::order_combo_labels();
        $combo = RulesPage::order_combo_key( $config['orderby'], $config['order'] );
        $order = ( isset( $combos[$combo] ) ? $combos[$combo] : RulesPage::orderby_label( $config['orderby'] ) . (( 'new_first' === $config['order'] ? ' (desc)' : ' (asc)' )) );
        if ( !$per_run ) {
            $parts[] = \ucfirst( \strtolower( $order ) );
        } elseif ( 0 === $number ) {
            $parts[] = \sprintf( 'Every eligible post per run, %s', \strtolower( $order ) );
        } else {
            $parts[] = \sprintf( '%d post(s) per run, %s', $number, \strtolower( $order ) );
        }
        $parts[] = ( empty( $config['post_types'] ) ? 'no post types selected (picks nothing)' : 'from ' . \implode( ', ', $config['post_types'] ) );
        if ( '' !== $config['age_min'] ) {
            $parts[] = 'published at least ' . $config['age_min'] . ' ago';
        }
        if ( '' !== $config['age_max'] ) {
            $parts[] = 'published at most ' . $config['age_max'] . ' ago';
        }
        if ( !empty( $config['taxonomies'] ) ) {
            $labels = \array_filter( \array_map( array(__CLASS__, 'term_label'), $config['taxonomies'] ) );
            $parts[] = (( 'exclude' === $config['taxonomies_filter'] ? 'excluding ' : 'in ' )) . \implode( ', ', $labels );
        }
        if ( (int) $config['daily_cap'] > 0 ) {
            $parts[] = 'max ' . (int) $config['daily_cap'] . ' per day';
        }
        if ( 'clone' === $config['republish_action'] ) {
            $parts[] = 'as a new copy';
        }
        $search = ( isset( $config['search'] ) && \is_array( $config['search'] ) ? $config['search'] : array() );
        if ( isset( $search['mode'] ) && 'declining' === $search['mode'] ) {
            $parts[] = \sprintf( 'targeting posts losing Search Console traffic (down %d%%+ in the last 28 days)', (int) $search['drop'] );
        } elseif ( isset( $search['mode'] ) && 'striking' === $search['mode'] ) {
            $parts[] = \sprintf(
                'targeting posts ranking at positions %s-%s with %d+ impressions',
                (float) $search['min_position'],
                (float) $search['max_position'],
                (int) $search['min_impressions']
            );
        } elseif ( isset( $search['mode'] ) && 'seasonal' === $search['mode'] ) {
            $parts[] = \sprintf( 'targeting seasonal posts %d days before their yearly peak', ( isset( $search['lead_days'] ) ? (int) $search['lead_days'] : 21 ) );
        }
        $woo = ( isset( $config['woo'] ) && \is_array( $config['woo'] ) ? $config['woo'] : array() );
        if ( !empty( $woo ) && RuleStore::woo_available() ) {
            $woo_parts = array();
            if ( !empty( $woo['in_stock_only'] ) ) {
                $woo_parts[] = 'in stock';
            }
            if ( !empty( $woo['skip_hidden'] ) ) {
                $woo_parts[] = 'visible in the shop';
            }
            if ( !empty( $woo['on_sale_only'] ) ) {
                $woo_parts[] = 'on sale';
            }
            if ( !empty( $woo['min_rating'] ) ) {
                $woo_parts[] = \sprintf( 'rated %s+', (float) $woo['min_rating'] );
            }
            if ( !empty( $woo_parts ) ) {
                $parts[] = 'products only when ' . \implode( ', ', $woo_parts );
            }
        }
        return \implode( '; ', $parts );
    }

    /**
     * Human label of a "taxonomy|term_id" item ('' when the term is gone).
     *
     * @param string $item Stored item.
     *
     * @return string
     */
    public static function term_label( $item ) {
        $data = self::plugin()->process_taxonomy( (string) $item );
        if ( !\is_array( $data ) || \count( $data ) < 2 ) {
            return '';
        }
        $term = \get_term( (int) $data[1], (string) $data[0] );
        if ( !$term instanceof \WP_Term ) {
            return '';
        }
        $taxonomy = \get_taxonomy( $term->taxonomy );
        return (( $taxonomy ? $taxonomy->labels->singular_name : $term->taxonomy )) . ': ' . \html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
    }

    /**
     * Who armed a schedule row.
     *
     * @param string $source Row source (rule:{id}|single|legacy-single|manual|…).
     *
     * @return array{kind: string, rule_id?: int, rule_name?: string|null}
     */
    public static function source_info( $source ) {
        $source = (string) $source;
        $rule_id = ScheduleStore::rule_id_from_source( $source );
        if ( $rule_id > 0 ) {
            if ( !\array_key_exists( $rule_id, self::$rule_names ) ) {
                $rule = RuleStore::get( $rule_id );
                self::$rule_names[$rule_id] = ( $rule ? (string) $rule['name'] : null );
            }
            return array(
                'kind'      => 'rule',
                'rule_id'   => $rule_id,
                'rule_name' => self::$rule_names[$rule_id],
            );
        }
        $kinds = array(
            'single'        => 'post_schedule',
            'legacy-single' => 'post_schedule',
            'manual'        => 'manual',
            'rule'          => 'rule',
        );
        return array(
            'kind' => ( isset( $kinds[$source] ) ? $kinds[$source] : (( '' === $source ? 'unknown' : $source )) ),
        );
    }

    /**
     * Schedule row as JSON (no internal action IDs).
     *
     * @param array $row ScheduleStore row.
     *
     * @return array
     */
    public static function schedule_row_payload( array $row ) {
        $pending = \in_array( $row['state'], array(ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING), true );
        return array(
            'state'    => (string) $row['state'],
            'pending'  => $pending,
            'run_at'   => ( $pending && $row['run_at_gmt'] > 0 ? self::iso( $row['run_at_gmt'] ) : null ),
            'source'   => self::source_info( $row['source'] ),
            'runs'     => (int) $row['occurrences'],
            'last_run' => self::iso( $row['last_run_gmt'] ),
            'attempt'  => (int) $row['attempt'],
        );
    }

}
