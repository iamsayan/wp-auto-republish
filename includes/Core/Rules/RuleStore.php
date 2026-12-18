<?php

/**
 * Republish rules — dedicated table storage.
 *
 * Replaces the legacy `republish_rule` CPT + ~35 postmeta fields with one
 * row per rule: configuration as canonical JSON, runtime bookkeeping as
 * columns. Rule *scheduling* state (next run, action) lives in the shared
 * rvp_schedules table like every other schedulable object.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Core\Rules
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Core\Rules;

use RevivePress\Engine\Clock;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\TableSelfHeal;
use RevivePress\Core\Premium\SocialSelection;
use RevivePress\Helpers\Hooker;
use RevivePress\AI\Abilities\Helpers;
defined( 'ABSPATH' ) || exit;
/**
 * Rule store: CRUD, config sanitization and legacy migration for the
 * rvp_rules table.
 */
final class RuleStore {
    use Hooker;
    use TableSelfHeal;
    /**
     * Most posts a rule may pick per run (0 still means "every eligible post").
     *
     * @since 2.1.0
     */
    const MAX_POSTS_PER_RUN = 50;

    /**
     * Unprefixed table name.
     */
    const TABLE = 'rvp_rules';

    /**
     * Autoloaded "table verified" marker read by maybe_upgrade().
     */
    const SCHEMA_OPTION = 'rvp_rules_schema';

    /**
     * Marker value. Earlier versions stored '2' with autoload off and never
     * read it; 3 is the first value maybe_upgrade() trusts (writing it also
     * turns autoload on, so reading it costs no query).
     */
    const SCHEMA = 3;

    /**
     * legacy_id marker of the rule auto-seeded from the legacy Global
     * Republish settings during the Global → Rule unification.
     *
     * Must fit the BIGINT UNSIGNED legacy_id column: wpdb runs MySQL in
     * non-strict mode, so a negative marker was silently stored as 0 and the
     * interrupted-seed resume lookup could never find the seeded rule.
     */
    const SEED_LEGACY_ID = PHP_INT_MAX;

    /**
     * Cache for table existence within the current request.
     *
     * Keyed by table name so switch_to_blog() loops get a per-site answer.
     *
     * @var bool[]
     */
    private static $table_ok = array();

    /**
     * How many rules the current license allows.
     *
     * Freemius stays the single licensing authority: 0 means unlimited
     * (premium), 1 means the free tier. Every rule-creation path in the
     * plugin funnels through can_create_rules(), so this is the only place
     * the free/premium boundary is decided.
     *
     * @return int 0 = unlimited, otherwise the maximum rule count.
     */
    public static function rule_limit() {
        return 1;
        // Free: exactly one rule.
    }

    /**
     * Whether another rule may be created under the current license.
     *
     * @return bool
     */
    public static function can_create_rules() {
        $limit = self::rule_limit();
        return 0 === $limit || self::count() < $limit;
    }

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
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (\n\t\t\trule_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n\t\t\tname VARCHAR(191) NOT NULL DEFAULT '',\n\t\t\tenabled TINYINT UNSIGNED NOT NULL DEFAULT 1,\n\t\t\tconfig LONGTEXT NULL,\n\t\t\tlegacy_id BIGINT UNSIGNED NOT NULL DEFAULT 0,\n\t\t\toccurrences INT UNSIGNED NOT NULL DEFAULT 0,\n\t\t\tlast_run_gmt BIGINT UNSIGNED NOT NULL DEFAULT 0,\n\t\t\tcreated_gmt BIGINT UNSIGNED NOT NULL DEFAULT 0,\n\t\t\tupdated_gmt BIGINT UNSIGNED NOT NULL DEFAULT 0,\n\t\t\tPRIMARY KEY  (rule_id),\n\t\t\tKEY enabled (enabled),\n\t\t\tKEY legacy_id (legacy_id)\n\t\t) {$charset};";
        dbDelta( $sql );
        unset(self::$table_ok[self::table()]);
    }

    /**
     * Create a rule.
     *
     * @param string $name    Rule name.
     * @param array  $config  Rule config.
     * @param bool   $enabled Enabled flag.
     *
     * @return int Rule ID (0 on failure).
     */
    public static function create( $name, array $config, $enabled = true ) {
        global $wpdb;
        $now = Clock::now();
        $wpdb->query( $wpdb->prepare(
            'INSERT INTO ' . self::table() . ' (name, enabled, config, created_gmt, updated_gmt) VALUES (%s, %d, %s, %d, %d)',
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::sanitize_name( $name ),
            ( $enabled ? 1 : 0 ),
            wp_json_encode( self::sanitize_config( $config ) ),
            $now,
            $now
        ) );
        return (int) $wpdb->insert_id;
    }

    /**
     * Create a rule from a legacy CPT post (migration).
     *
     * @param int $post_id Legacy rule post ID.
     *
     * @return int New rule ID (0 on failure).
     */
    public static function create_from_legacy( $post_id ) {
        $post = \get_post( (int) $post_id );
        if ( !$post || 'republish_rule' !== $post->post_type ) {
            return 0;
        }
        $rule_id = self::create( $post->post_title, self::config_from_legacy_meta( $post_id ), 'publish' === $post->post_status );
        if ( !$rule_id ) {
            return 0;
        }
        self::update( $rule_id, array(
            'legacy_id' => (int) $post_id,
        ) );
        return $rule_id;
    }

    /**
     * Get a rule row.
     *
     * @param int $rule_id Rule ID.
     *
     * @return array|null
     */
    public static function get( $rule_id ) {
        global $wpdb;
        $row = $wpdb->get_row( 
            $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE rule_id = %d LIMIT 1', (int) $rule_id ),
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ARRAY_A
         );
        if ( !is_array( $row ) || empty( $row ) ) {
            return null;
        }
        return self::cast( $row );
    }

    /**
     * Find a rule by its legacy CPT post ID.
     *
     * @param int $legacy_id Legacy post ID.
     *
     * @return array|null
     */
    public static function find_by_legacy_id( $legacy_id ) {
        global $wpdb;
        $row = $wpdb->get_row( 
            $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE legacy_id = %d LIMIT 1', (int) $legacy_id ),
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ARRAY_A
         );
        if ( !is_array( $row ) || empty( $row ) ) {
            return null;
        }
        return self::cast( $row );
    }

    /**
     * Update rule columns.
     *
     * @param int   $rule_id Rule ID.
     * @param array $fields  name|enabled|config|legacy_id|occurrences|last_run_gmt.
     *
     * @return void
     */
    public static function update( $rule_id, array $fields ) {
        global $wpdb;
        $allowed = array(
            'name'         => '%s',
            'enabled'      => '%d',
            'config'       => '%s',
            'legacy_id'    => '%d',
            'occurrences'  => '%d',
            'last_run_gmt' => '%d',
        );
        $sets = array('updated_gmt = %d');
        $values = array(Clock::now());
        foreach ( $fields as $column => $value ) {
            if ( !isset( $allowed[$column] ) ) {
                continue;
            }
            $sets[] = "{$column} = {$allowed[$column]}";
            $values[] = ( '%s' === $allowed[$column] ? (string) $value : (int) $value );
        }
        $values[] = (int) $rule_id;
        $wpdb->query( $wpdb->prepare( 
            'UPDATE ' . self::table() . ' SET ' . implode( ', ', $sets ) . ' WHERE rule_id = %d',
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $values
         ) );
    }

    /**
     * Update the stored config of a rule.
     *
     * @param int   $rule_id Rule ID.
     * @param array $config  Raw config (sanitized here).
     *
     * @return array The sanitized config.
     */
    public static function save_config( $rule_id, array $config ) {
        $config = self::sanitize_config( $config );
        self::update( $rule_id, array(
            'config' => wp_json_encode( $config ),
        ) );
        return $config;
    }

    /**
     * Delete a rule.
     *
     * @param int $rule_id Rule ID.
     *
     * @return void
     */
    public static function delete( $rule_id ) {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE rule_id = %d', (int) $rule_id ) );
    }

    /**
     * All rules (bounded).
     *
     * @param bool $enabled_only Only enabled rules.
     * @param int  $limit        Maximum rows.
     *
     * @return array[]
     */
    public static function all( $enabled_only = false, $limit = 200 ) {
        global $wpdb;
        // `enabled = 1` is a literal, not user input: wrapping it in prepare()
        // without a placeholder triggers a _doing_it_wrong() notice.
        $sql = 'SELECT * FROM ' . self::table() . (( $enabled_only ? ' WHERE enabled = 1' : '' ));
        $rows = $wpdb->get_results( 
            $wpdb->prepare( $sql . ' ORDER BY rule_id ASC LIMIT %d', (int) $limit ),
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ARRAY_A
         );
        return ( is_array( $rows ) ? array_map( array(__CLASS__, 'cast'), $rows ) : array() );
    }

    /**
     * Enabled rule IDs.
     *
     * @param int $limit Maximum rows.
     *
     * @return int[]
     */
    public static function enabled_ids( $limit = 200 ) {
        return array_map( 'intval', array_column( self::all( true, $limit ), 'rule_id' ) );
    }

    /**
     * Full normalized rule config.
     *
     * @param int $rule_id Rule ID.
     *
     * @return array Empty array when the rule does not exist.
     */
    public static function config( $rule_id ) {
        $row = self::get( (int) $rule_id );
        return ( $row ? self::decode_config( $row ) : array() );
    }

    /**
     * Decode the config JSON of an already-loaded rule row.
     *
     * Lets callers that hold rows from all()/get() skip the extra query
     * config() would run.
     *
     * @param array $row Rule row.
     *
     * @return array Empty array when the row has no valid config.
     */
    public static function decode_config( array $row ) {
        if ( empty( $row['config'] ) ) {
            return array();
        }
        $decoded = json_decode( (string) $row['config'], true );
        return ( is_array( $decoded ) ? $decoded : array() );
    }

    /**
     * The schedule part of a rule config (normalized for Recurrence).
     *
     * @param int $rule_id Rule ID.
     *
     * @return array
     */
    public static function get_schedule_config( $rule_id ) {
        return self::schedule_from_config( self::config( (int) $rule_id ) );
    }

    /**
     * The normalized schedule part of an already-decoded rule config.
     *
     * @param array $config Decoded rule config.
     *
     * @return array
     */
    public static function schedule_from_config( array $config ) {
        if ( isset( $config['schedule'] ) && is_array( $config['schedule'] ) ) {
            return Config::sanitize( $config['schedule'] );
        }
        return Config::defaults();
    }

    /**
     * Whether a rule is enabled.
     *
     * @param int $rule_id Rule ID.
     *
     * @return bool
     */
    public static function is_enabled( $rule_id ) {
        $row = self::get( (int) $rule_id );
        return $row && 1 === (int) $row['enabled'];
    }

    /**
     * Record a rule execution.
     *
     * @param int $rule_id Rule ID.
     *
     * @return void
     */
    public static function mark_run( $rule_id ) {
        $row = self::get( (int) $rule_id );
        if ( !$row ) {
            return;
        }
        self::update( $rule_id, array(
            'occurrences'  => (int) $row['occurrences'] + 1,
            'last_run_gmt' => Clock::now(),
        ) );
    }

    /**
     * Rule count (UI).
     *
     * @return int
     */
    public static function count() {
        global $wpdb;
        return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /**
     * Most recent rule execution epoch (0 when no rule has run yet).
     *
     * Re-points "last run" admin surfaces at rule state after the Global →
     * Rule unification.
     *
     * @return int UTC epoch.
     */
    public static function last_run_gmt() {
        global $wpdb;
        return (int) $wpdb->get_var( 'SELECT MAX(last_run_gmt) FROM ' . self::table() );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    /**
     * Sanitize a rule name.
     *
     * @param string $name Raw name.
     *
     * @return string
     */
    public static function sanitize_name( $name ) {
        return mb_substr( sanitize_text_field( (string) $name ), 0, 190 );
    }

    /**
     * Taxonomies a rule may filter by on this build.
     *
     * Custom taxonomies are premium: the free build only filters by post
     * categories and tags.
     *
     * @since 2.1.2
     *
     * @return string[]|null Taxonomy names, or null for every taxonomy (premium).
     */
    public static function allowed_taxonomies() {
        $allowed = array('category', 'post_tag');
        return $allowed;
    }

    /**
     * Whether a stored "{taxonomy}|{term_id}" value may be used by a rule on
     * this build (see allowed_taxonomies()).
     *
     * @since 2.1.2
     *
     * @param mixed $value Taxonomy term value.
     *
     * @return bool
     */
    public static function is_allowed_term( $value ) {
        $value = (string) $value;
        if ( '' === $value ) {
            return false;
        }
        $allowed = self::allowed_taxonomies();
        if ( null === $allowed ) {
            return true;
        }
        // Same parsing as HelperFunctions::process_taxonomy(): a legacy
        // "{post_type}|{taxonomy}|{term_id}" value leads with the post type.
        $parts = explode( '|', $value );
        if ( \count( $parts ) > 2 ) {
            array_shift( $parts );
        }
        return \in_array( $parts[0], $allowed, true );
    }

    /**
     * Normalize the "exclude posts published before" date to `d/m/Y`.
     *
     * Accepts `d/m/Y` with or without leading zeros (`j/n/Y`) and `Y-m-d`
     * (date inputs, imports, AI drafts). Anything that is not a real
     * calendar date gives ''.
     *
     * @since 2.1.2
     *
     * @param mixed $value Raw date.
     *
     * @return string `d/m/Y` or ''.
     */
    private static function sanitize_exclude_before( $value ) {
        $value = ( is_scalar( $value ) ? trim( (string) $value ) : '' );
        if ( '' === $value ) {
            return '';
        }
        if ( preg_match( '#^(\\d{4})-(\\d{1,2})-(\\d{1,2})$#', $value, $m ) ) {
            list( , $year, $month, $day ) = $m;
        } elseif ( preg_match( '#^(\\d{1,2})/(\\d{1,2})/(\\d{4})$#', $value, $m ) ) {
            list( , $day, $month, $year ) = $m;
        } else {
            return '';
        }
        $day = (int) $day;
        $month = (int) $month;
        $year = (int) $year;
        if ( $year < 1 || !checkdate( $month, $day, $year ) ) {
            return '';
        }
        return sprintf(
            '%02d/%02d/%04d',
            $day,
            $month,
            $year
        );
    }

    /**
     * Sanitize the full rule config.
     *
     * @param array $config Raw config.
     *
     * @return array
     */
    public static function sanitize_config( array $config ) {
        // Scalar-only keys: a malformed import (e.g. "orderby": []) must not
        // reach the string casts below, which raise "Array to string" warnings.
        foreach ( array(
            'taxonomies_filter',
            'authors_filter',
            'orderby',
            'order',
            'republish_action',
            'post_position',
            'silent_publish',
            'keep_guid',
            'age_min',
            'age_max',
            'exclude_before',
            'thumbnail',
            'sticky',
            'unchanged'
        ) as $scalar_key ) {
            if ( isset( $config[$scalar_key] ) && !is_scalar( $config[$scalar_key] ) ) {
                unset($config[$scalar_key]);
            }
        }
        $out = array(
            'post_types'        => array(),
            'post_statuses'     => array('publish'),
            'taxonomies_filter' => 'include',
            'taxonomies'        => array(),
            'authors_filter'    => 'include',
            'authors'           => array(),
            'orderby'           => 'date',
            'order'             => 'old_first',
            'randomness'        => 0,
            'republish_action'  => 'repost',
            'post_position'     => 'one',
            'silent_publish'    => false,
            'keep_guid'         => false,
            'social'            => array(),
            'age_min'           => '',
            'age_max'           => '',
            'exclude_before'    => '',
            'thumbnail'         => 'disable',
            'sticky'            => 'disable',
            'unchanged'         => 'disable',
            'number_posts'      => 1,
            'daily_cap'         => 0,
            'include_ids'       => array(),
            'exclude_ids'       => array(),
            'ai_refresh'        => self::ai_refresh_defaults(),
            'ai_select'         => self::ai_select_defaults(),
            'search'            => self::search_defaults(),
            'woo'               => self::woo_defaults(),
            'schedule'          => Config::defaults(),
        );
        // Post types: the types this build works with (free: built-in, premium:
        // every listable public type), the same list the builder and the AI
        // abilities offer. Custom post types are premium.
        $available = Helpers::allowed_post_types();
        $out['post_types'] = array_values( array_intersect( array_map( 'sanitize_key', (array) (( isset( $config['post_types'] ) ? $config['post_types'] : array() )) ), $available ) );
        // Statuses: intersect with registered statuses.
        $statuses = array_merge( array_keys( \get_post_statuses() ), array('future', 'private') );
        $out['post_statuses'] = array_values( array_intersect( array_map( 'sanitize_key', (array) (( isset( $config['post_statuses'] ) ? $config['post_statuses'] : array() )) ), $statuses ) );
        // An empty list means "published only" everywhere downstream (query
        // and runner); store that explicitly so the rule reads the same in the
        // builder, exports and the AI abilities.
        if ( empty( $out['post_statuses'] ) ) {
            $out['post_statuses'] = array('publish');
        }
        $out['taxonomies_filter'] = Config::enum( $config['taxonomies_filter'] ?? null, array('include', 'exclude'), 'include' );
        $out['taxonomies'] = array_values( array_filter( array_map( 'sanitize_text_field', array_filter( (array) (( isset( $config['taxonomies'] ) ? $config['taxonomies'] : array() )), 'is_scalar' ) ), array(__CLASS__, 'is_allowed_term') ) );
        $out['authors_filter'] = Config::enum( $config['authors_filter'] ?? null, array('include', 'exclude'), 'include' );
        $out['authors'] = array_values( array_filter( array_map( 'absint', array_filter( (array) (( isset( $config['authors'] ) ? $config['authors'] : array() )), 'is_scalar' ) ) ) );
        // Case-insensitive match so the canonical 'ID' key survives
        // sanitize-style lowercasing (it used to silently reset to date).
        $orderby = trim( (string) (( isset( $config['orderby'] ) ? $config['orderby'] : 'date' )) );
        $allowed_orderby = array(
            'date',
            'ID',
            'author',
            'title',
            'name',
            'rand',
            'comment_count',
            'relevance',
            'menu_order'
        );
        $out['orderby'] = 'date';
        foreach ( $allowed_orderby as $candidate ) {
            if ( 0 === strcasecmp( $orderby, $candidate ) ) {
                $out['orderby'] = $candidate;
                break;
            }
        }
        $out['order'] = Config::enum( $config['order'] ?? null, array('old_first', 'new_first'), 'old_first' );
        $out['randomness'] = max( 0, min( DAY_IN_SECONDS, (int) (( isset( $config['randomness'] ) ? $config['randomness'] : 0 )) ) );
        $out['republish_action'] = Config::enum( $config['republish_action'] ?? null, array('repost', 'clone'), 'repost' );
        // Where the republished post lands relative to the newest post.
        $out['post_position'] = Config::enum( $config['post_position'] ?? null, array('one', 'two'), 'one' );
        // Per-rule publish-side behaviour (moved out of the global settings).
        // Posted as '1'/'0' radios, imported as booleans.
        $out['silent_publish'] = !empty( $config['silent_publish'] ) && '0' !== (string) $config['silent_publish'];
        $out['keep_guid'] = !empty( $config['keep_guid'] ) && '0' !== (string) $config['keep_guid'];
        // Social sharing: provider => account IDs, validated by
        // SocialSelection::sanitize() (slug and ID shape only).
        //
        // Auto-sharing is premium, so a free build stores no selection at all:
        // the block below is stripped from the free build, which means a
        // crafted rvp_rule[config][social][...] payload can never reach the
        // stored config. class_exists() stays as a guard for the premium build
        // only — on its own it is not a licence check.
        $social = array();
        $out['social'] = $social;
        $out['age_min'] = self::sanitize_age( ( isset( $config['age_min'] ) ? $config['age_min'] : '' ) );
        $out['age_max'] = self::sanitize_age( ( isset( $config['age_max'] ) ? $config['age_max'] : '' ) );
        $out['exclude_before'] = self::sanitize_exclude_before( ( isset( $config['exclude_before'] ) ? $config['exclude_before'] : '' ) );
        $out['thumbnail'] = ( 'enable' === (( isset( $config['thumbnail'] ) ? $config['thumbnail'] : '' )) ? 'enable' : 'disable' );
        $out['sticky'] = ( 'enable' === (( isset( $config['sticky'] ) ? $config['sticky'] : '' )) ? 'enable' : 'disable' );
        $out['unchanged'] = ( 'enable' === (( isset( $config['unchanged'] ) ? $config['unchanged'] : '' )) ? 'enable' : 'disable' );
        // 0 and the legacy -1 both mean "every eligible post".
        $number = (int) (( isset( $config['number_posts'] ) ? $config['number_posts'] : 1 ));
        // 0/-1 = every eligible post (legacy Global parity); otherwise the
        // rule builder's range. Imports and AI drafts used to keep any value.
        $out['number_posts'] = ( 0 === $number || -1 === $number ? 0 : max( 1, min( self::MAX_POSTS_PER_RUN, $number ) ) );
        // Global-parity capabilities (seeded from the legacy Global settings).
        // 0 = no per-day cap.
        $out['daily_cap'] = max( 0, min( 100000, (int) (( isset( $config['daily_cap'] ) ? $config['daily_cap'] : 0 )) ) );
        // Force include/exclude post IDs (accepts arrays or comma strings,
        // e.g. "12,45,102" straight from the builder form).
        $out['include_ids'] = self::id_list( ( isset( $config['include_ids'] ) ? $config['include_ids'] : array() ) );
        $out['exclude_ids'] = self::id_list( ( isset( $config['exclude_ids'] ) ? $config['exclude_ids'] : array() ) );
        if ( isset( $config['schedule'] ) && is_array( $config['schedule'] ) ) {
            $out['schedule'] = Config::sanitize( $config['schedule'] );
        }
        $out['ai_refresh'] = self::sanitize_ai_refresh( ( isset( $config['ai_refresh'] ) && is_array( $config['ai_refresh'] ) ? $config['ai_refresh'] : array() ) );
        $out['ai_select'] = self::sanitize_ai_select( ( isset( $config['ai_select'] ) && is_array( $config['ai_select'] ) ? $config['ai_select'] : array() ) );
        $out['search'] = self::sanitize_search( ( isset( $config['search'] ) && is_array( $config['search'] ) ? $config['search'] : array() ) );
        $out['woo'] = self::sanitize_woo( ( isset( $config['woo'] ) && is_array( $config['woo'] ) ? $config['woo'] : array() ) );
        /*
         * Premium-only rule options.
         *
         * Pinned to the free defaults here rather than in the builder, because
         * this is the single choke point every write funnels through — the form
         * save, the AJAX save and RuleTransfer::import(). Disabling the inputs
         * would only hide them; a crafted rvp_rule[config][...] payload cannot
         * get past this.
         *
         * The defaults are assigned first and the premium block re-instates the
         * sanitized values: the block is stripped from the free build, so an
         * `else` would be orphaned.
         */
        $gated = array(
            'post_statuses'    => array('publish'),
            'authors'          => array(),
            'authors_filter'   => 'include',
            'exclude_before'   => '',
            'thumbnail'        => 'disable',
            'sticky'           => 'disable',
            'number_posts'     => 1,
            'daily_cap'        => 0,
            'republish_action' => 'repost',
            'silent_publish'   => false,
            'keep_guid'        => false,
            'ai_refresh'       => self::ai_refresh_defaults(),
            'ai_select'        => self::ai_select_defaults(),
            'search'           => self::search_defaults(),
            'woo'              => self::woo_defaults(),
        );
        $out = array_merge( $out, $gated );
        return $out;
    }

    /**
     * Defaults of the premium "AI refresh" options: everything off.
     *
     * - title:   give the post a fresh AI title on republish.
     * - note:    put an "Updated on …" note at the top of the post.
     * - excerpt: rewrite the excerpt (used as meta description by many themes
     *            and SEO plugins).
     * - tone:    title tone, one of Writer::tones().
     * - daily_limit: most posts this rule refreshes per day (AI calls cost
     *            money and time); posts past it are still republished, just
     *            unchanged.
     * - facts:   AI Content Refresh Pro: rewrite sentences that look out of
     *            date (only confident rewrites, never "[check: …]" markers,
     *            when applied without review).
     * - meta:    write a new meta description to the active SEO plugin
     *            (Yoast, Rank Math, SEOPress, AIOSEO; else the excerpt).
     * - review:  apply nothing: store the AI changes for approval in
     *            RevivePress → AI Tools → Review queue.
     * - web_check: with facts, let the model search the web for current
     *            values and cite them (2.1.1).
     * - level:   custom, or a preset of the switches above: light, standard
     *            or deep (2.1.1). A preset wins over the switches on save.
     * - title_test: with a fresh title (and without review), A/B test the
     *            old title against the AI title, then keep the winner (2.1.1).
     * - test_days: length of that test: 14, 21 or 28 days (2.1.1).
     * - image:   fresh featured image on refresh (2.1.1): off, generate (AI
     *            image from the title and excerpt) or library (a matching,
     *            recently unused image from the media library, no AI cost).
     *            Not part of the refresh levels; skipped in review mode.
     * - image_style: style hint of a generated image: photo, illustration
     *            or flat (2.1.1).
     *
     * @return array
     */
    public static function ai_refresh_defaults() {
        return array(
            'level'       => 'custom',
            'title'       => false,
            'note'        => false,
            'excerpt'     => false,
            'tone'        => 'neutral',
            'daily_limit' => 5,
            'facts'       => false,
            'web_check'   => false,
            'meta'        => false,
            'review'      => false,
            'title_test'  => false,
            'test_days'   => 14,
            'image'       => 'off',
            'image_style' => 'photo',
        );
    }

    /**
     * What each refresh level turns on and off.
     *
     * @since 2.1.1
     *
     * @return array level => {part => bool}
     */
    public static function ai_refresh_levels() {
        return array(
            'light'    => array(
                'title'     => false,
                'note'      => true,
                'excerpt'   => false,
                'meta'      => false,
                'facts'     => false,
                'web_check' => false,
            ),
            'standard' => array(
                'title'     => true,
                'note'      => true,
                'excerpt'   => true,
                'meta'      => true,
                'facts'     => false,
                'web_check' => false,
            ),
            'deep'     => array(
                'title'     => true,
                'note'      => true,
                'excerpt'   => true,
                'meta'      => true,
                'facts'     => true,
                'web_check' => true,
            ),
        );
    }

    /**
     * Sanitize the "AI refresh" options.
     *
     * @param array $raw Raw options ('1'/'0' radios from the form, booleans
     *                   from imports and abilities).
     *
     * @return array
     */
    private static function sanitize_ai_refresh( array $raw ) {
        $out = self::ai_refresh_defaults();
        foreach ( array(
            'title',
            'note',
            'excerpt',
            'facts',
            'web_check',
            'meta',
            'review'
        ) as $key ) {
            $out[$key] = isset( $raw[$key] ) && is_scalar( $raw[$key] ) && !empty( $raw[$key] ) && '0' !== (string) $raw[$key];
        }
        // Web fact-check only acts with "Outdated facts" (AiRefresh checks
        // both); the choice is kept while facts is off, so switching facts
        // off and on again does not lose it.
        $levels = self::ai_refresh_levels();
        $level = ( isset( $raw['level'] ) && is_scalar( $raw['level'] ) ? sanitize_key( $raw['level'] ) : 'custom' );
        $out['level'] = ( isset( $levels[$level] ) ? $level : 'custom' );
        if ( isset( $levels[$out['level']] ) ) {
            $out = array_merge( $out, $levels[$out['level']] );
        }
        $tones = array(
            'neutral',
            'professional',
            'friendly',
            'bold'
        );
        $tone = ( isset( $raw['tone'] ) && is_scalar( $raw['tone'] ) ? sanitize_key( $raw['tone'] ) : 'neutral' );
        $out['tone'] = ( in_array( $tone, $tones, true ) ? $tone : 'neutral' );
        $out['daily_limit'] = max( 1, min( 100, (int) (( isset( $raw['daily_limit'] ) && is_scalar( $raw['daily_limit'] ) ? $raw['daily_limit'] : 5 )) ) );
        // Title A/B test: only acts with a fresh title applied right away
        // (TitleTest::queue checks review; it runs only when a title was
        // written). Kept while those are off, so the choice is not lost.
        $out['title_test'] = isset( $raw['title_test'] ) && is_scalar( $raw['title_test'] ) && !empty( $raw['title_test'] ) && '0' !== (string) $raw['title_test'];
        $days = ( isset( $raw['test_days'] ) && is_numeric( $raw['test_days'] ) ? (int) $raw['test_days'] : 14 );
        $out['test_days'] = (int) (round( max( 14, min( 28, $days ) ) / 7 ) * 7);
        // Fresh featured image (2.1.1).
        $image = ( isset( $raw['image'] ) && is_scalar( $raw['image'] ) ? sanitize_key( $raw['image'] ) : 'off' );
        $out['image'] = ( in_array( $image, array('off', 'generate', 'library'), true ) ? $image : 'off' );
        $style = ( isset( $raw['image_style'] ) && is_scalar( $raw['image_style'] ) ? sanitize_key( $raw['image_style'] ) : 'photo' );
        $out['image_style'] = ( in_array( $style, array('photo', 'illustration', 'flat'), true ) ? $style : 'photo' );
        return $out;
    }

    /**
     * Defaults of the premium "AI evergreen selection" options: off.
     *
     * - enabled:     ask the AI provider which candidates are still
     *                evergreen and skip the rest.
     * - min_score:   lowest evergreen score (0-10) a post needs to be picked.
     * - low_action:  what happens to a post below it. `skip` = not picked
     *                this run (it is scored again once edited or the cached
     *                score expires); `exclude` = also opted out of automatic
     *                republishing (undo in the post's RevivePress box).
     * - daily_limit: most AI scoring calls this rule makes per day (each call
     *                scores up to 10 posts). Past it, unscored posts are picked
     *                as usual.
     *
     * @return array
     */
    public static function ai_select_defaults() {
        return array(
            'enabled'     => false,
            'min_score'   => 6,
            'low_action'  => 'skip',
            'daily_limit' => 10,
        );
    }

    /**
     * Sanitize the "AI evergreen selection" options.
     *
     * @param array $raw Raw options ('1'/'0' radios from the form, booleans
     *                   from imports and abilities).
     *
     * @return array
     */
    public static function sanitize_ai_select( array $raw ) {
        $out = self::ai_select_defaults();
        $out['enabled'] = isset( $raw['enabled'] ) && is_scalar( $raw['enabled'] ) && !empty( $raw['enabled'] ) && '0' !== (string) $raw['enabled'];
        $out['min_score'] = max( 1, min( 10, (int) (( isset( $raw['min_score'] ) && is_scalar( $raw['min_score'] ) ? $raw['min_score'] : 6 )) ) );
        $out['low_action'] = ( isset( $raw['low_action'] ) && is_scalar( $raw['low_action'] ) && 'exclude' === (string) $raw['low_action'] ? 'exclude' : 'skip' );
        $out['daily_limit'] = max( 1, min( 100, (int) (( isset( $raw['daily_limit'] ) && is_scalar( $raw['daily_limit'] ) ? $raw['daily_limit'] : 10 )) ) );
        return $out;
    }

    /**
     * Defaults of the premium "Search Console targeting" options: off.
     *
     * - mode:         `off`, `declining` (losing traffic: clicks in the
     *                 last 28 days dropped by at least `drop` % against the
     *                 same 28 days a year earlier, or the 28 days before;
     *                 see Seo\Signals), `striking` (average position between
     *                 `min_position` and `max_position` with at least
     *                 `min_impressions`) or `seasonal` (posts with a yearly
     *                 peak whose season starts within `lead_days`; since
     *                 2.1.1).
     * - lead_days:    seasonal: days ahead of the season (1-90, default 21).
     * - fallback:     when search data is unavailable (not connected, no
     *                 data yet, sync failing), pick posts with the rule's
     *                 normal ordering instead of picking nothing.
     *
     * @return array
     */
    public static function search_defaults() {
        return array(
            'mode'             => 'off',
            'drop'             => 30,
            'min_position'     => 8.0,
            'max_position'     => 20.0,
            'min_impressions'  => 50,
            'fallback'         => true,
            'protect_top'      => false,
            'protect_position' => 3.0,
            'lead_days'        => 21,
        );
    }

    /**
     * Whether WooCommerce is active (the `woo` rule options apply).
     *
     * @return bool
     */
    public static function woo_available() {
        /**
         * Filters whether RevivePress treats WooCommerce as active.
         *
         * @since 2.1.0
         *
         * @param bool $active Whether WooCommerce is loaded.
         */
        return (bool) self::do_filter( 'woo/active', class_exists( 'WooCommerce' ) || function_exists( 'WC' ) );
    }

    /**
     * Defaults of the premium WooCommerce product filters: all off.
     *
     * Applied only to products (other post types of the rule are not
     * affected) and only while WooCommerce is active.
     *
     * - in_stock_only: skip out-of-stock products.
     * - skip_hidden:   skip products hidden from the shop or search results.
     * - on_sale_only:  pick products that are on sale right now.
     * - min_rating:    minimum average customer rating, 0-5 (0 = off).
     *
     * @return array
     */
    public static function woo_defaults() {
        return array(
            'in_stock_only' => false,
            'skip_hidden'   => false,
            'on_sale_only'  => false,
            'min_rating'    => 0,
        );
    }

    /**
     * Sanitize the WooCommerce product filters.
     *
     * @param array $raw Raw options.
     *
     * @return array
     */
    public static function sanitize_woo( array $raw ) {
        $out = self::woo_defaults();
        foreach ( array('in_stock_only', 'skip_hidden', 'on_sale_only') as $key ) {
            $out[$key] = isset( $raw[$key] ) && is_scalar( $raw[$key] ) && !empty( $raw[$key] ) && '0' !== (string) $raw[$key] && 'false' !== strtolower( (string) $raw[$key] );
        }
        $rating = ( isset( $raw['min_rating'] ) && is_scalar( $raw['min_rating'] ) && is_numeric( $raw['min_rating'] ) ? (float) $raw['min_rating'] : 0 );
        $out['min_rating'] = round( max( 0, min( 5, $rating ) ), 1 );
        $out['min_rating'] = ( 0.0 === (float) $out['min_rating'] ? 0 : $out['min_rating'] );
        return $out;
    }

    /**
     * Sanitize the "Search Console targeting" options.
     *
     * @param array $raw Raw options.
     *
     * @return array
     */
    public static function sanitize_search( array $raw ) {
        $out = self::search_defaults();
        $num = static function ( $key, $default ) use($raw) {
            return ( isset( $raw[$key] ) && is_scalar( $raw[$key] ) && is_numeric( $raw[$key] ) ? $raw[$key] : $default );
        };
        $mode = ( isset( $raw['mode'] ) && is_scalar( $raw['mode'] ) ? sanitize_key( $raw['mode'] ) : 'off' );
        $out['mode'] = ( in_array( $mode, array(
            'off',
            'declining',
            'striking',
            'seasonal'
        ), true ) ? $mode : 'off' );
        $out['drop'] = max( 1, min( 100, (int) $num( 'drop', 30 ) ) );
        $out['min_position'] = round( max( 1, min( 100, (float) $num( 'min_position', 8 ) ) ), 1 );
        $out['max_position'] = round( max( 1, min( 100, (float) $num( 'max_position', 20 ) ) ), 1 );
        $out['min_impressions'] = max( 0, min( 1000000, (int) $num( 'min_impressions', 50 ) ) );
        $out['lead_days'] = max( 1, min( 90, (int) $num( 'lead_days', 21 ) ) );
        if ( $out['min_position'] > $out['max_position'] ) {
            list( $out['min_position'], $out['max_position'] ) = array($out['max_position'], $out['min_position']);
        }
        $out['protect_top'] = isset( $raw['protect_top'] ) && is_scalar( $raw['protect_top'] ) && !empty( $raw['protect_top'] ) && '0' !== (string) $raw['protect_top'];
        $out['protect_position'] = round( max( 1, min( 20, (float) $num( 'protect_position', 3 ) ) ), 1 );
        $out['fallback'] = !isset( $raw['fallback'] ) || is_scalar( $raw['fallback'] ) && !empty( $raw['fallback'] ) && '0' !== (string) $raw['fallback'];
        return $out;
    }

    /**
     * Normalize a list of post IDs: array or comma string ("12,45,102"),
     * positive, unique, re-indexed.
     *
     * @param mixed $value Raw list.
     *
     * @return int[]
     */
    private static function id_list( $value ) {
        if ( is_string( $value ) ) {
            $value = \wp_parse_id_list( $value );
        }
        return array_values( array_unique( array_filter( array_map( 'absint', array_filter( (array) $value, 'is_scalar' ) ) ) ) );
    }

    /**
     * Sanitize an age shorthand string (e.g. "1y", "2m", "3w", "4d", "5h", "30").
     *
     * @param string $value Raw value.
     *
     * @return string
     */
    public static function sanitize_age( $value ) {
        $value = trim( sanitize_text_field( (string) $value ) );
        if ( '' === $value || !preg_match( '/^\\d{1,4}[ymdwhi]?$/i', $value ) ) {
            return '';
        }
        return strtolower( $value );
    }

    /**
     * Rebuild the rule config from legacy CPT metas.
     *
     * @param int $post_id Legacy rule post ID.
     *
     * @return array
     */
    public static function config_from_legacy_meta( $post_id ) {
        $post_id = (int) $post_id;
        // get_post_meta() takes ($post_id, $key, $single) — the third argument
        // is NOT a default. Passing one made every falsy-default read return
        // the *list* of values instead of the value, silently corrupting every
        // migrated rule (empty taxonomies/post types, randomness = 1, ages =
        // "Array"). Defaults are applied explicitly here instead.
        $single = static function ( $post_id, $key, $default = '' ) {
            $value = \get_post_meta( $post_id, $key, true );
            return ( '' === $value || null === $value || false === $value ? $default : $value );
        };
        $taxonomies = (array) $single( $post_id, '_wpar_repost_taxonomies', array() );
        $taxonomies = array_filter( array_map( 'sanitize_text_field', array_filter( $taxonomies, 'is_scalar' ) ) );
        $authors = (array) $single( $post_id, '_wpar_repost_authors', array() );
        $authors = array_values( array_filter( array_map( 'absint', array_filter( $authors, 'is_scalar' ) ) ) );
        $config = array(
            'post_types'        => (array) $single( $post_id, '_wpar_repost_post_types', array('post') ),
            'post_statuses'     => (array) $single( $post_id, '_wpar_repost_post_statuses', array('publish') ),
            'taxonomies_filter' => (string) $single( $post_id, '_wpar_repost_taxonomies_filter', 'include' ),
            'taxonomies'        => $taxonomies,
            'authors_filter'    => (string) $single( $post_id, '_wpar_repost_authors_filter', 'include' ),
            'authors'           => $authors,
            'orderby'           => (string) $single( $post_id, '_wpar_repost_post_orderby', 'date' ),
            'order'             => (string) $single( $post_id, '_wpar_repost_post_order', 'old_first' ),
            'randomness'        => (int) $single( $post_id, '_wpar_repost_post_randomness', 0 ),
            'republish_action'  => (string) $single( $post_id, '_wpar_repost_republish_action', 'repost' ),
            'age_min'           => (string) $single( $post_id, '_wpar_repost_eligibility_age', '' ),
            'age_max'           => (string) $single( $post_id, '_wpar_repost_eligibility_age_max', '' ),
            'exclude_before'    => (string) $single( $post_id, '_wpar_repost_eligibility_exclude_before', '' ),
            'thumbnail'         => (string) $single( $post_id, '_wpar_repost_check_thumbnail', 'disable' ),
            'sticky'            => (string) $single( $post_id, '_wpar_repost_sticky_ignore', 'disable' ),
            'number_posts'      => (int) $single( $post_id, '_wpar_repost_number_posts', 1 ),
            'schedule'          => Config::from_legacy_meta( $post_id ),
        );
        if ( !is_array( $config['schedule'] ) ) {
            $config['schedule'] = Config::defaults();
        }
        return self::sanitize_config( $config );
    }

    /**
     * Cast a raw DB row to typed values.
     *
     * @param array $row Raw row.
     *
     * @return array
     */
    private static function cast( array $row ) {
        foreach ( array(
            'rule_id',
            'enabled',
            'legacy_id',
            'occurrences',
            'last_run_gmt',
            'created_gmt',
            'updated_gmt'
        ) as $key ) {
            $row[$key] = (int) (( isset( $row[$key] ) ? $row[$key] : 0 ));
        }
        return $row;
    }

}
