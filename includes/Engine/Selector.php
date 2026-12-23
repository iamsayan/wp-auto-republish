<?php

/**
 * Post selection / eligibility for the v2 engine.
 *
 * Replaces the legacy fetch-everything → store-in-option → re-query pipeline
 * with bounded queries: eligibility, ordering and the result limit are all
 * applied in SQL. The queued/running state exclusion doubles as a natural
 * cursor for "all posts" mode.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Engine;

defined( 'ABSPATH' ) || exit;
/**
 * Selector class.
 */
final class Selector {
    /**
     * Post meta: the modified date (GMT) a republish left on the post.
     *
     * @since 2.1.1
     */
    const UNCHANGED_META = '_rvp_republished_modified';

    /**
     * Option prefix (+ rule ID) of the posts a rotating rule picked this cycle.
     *
     * @since 2.1.2
     */
    const CYCLE_OPTION = 'rvp_rule_cycle_';

    use \RevivePress\Helpers\Hooker;
    use \RevivePress\Helpers\SettingsData;
    use \RevivePress\Helpers\HelperFunctions;
    /**
     * Select eligible posts for a republish rule.
     *
     * Previews (the AI abilities' "would pick" lists) and real rule runs share
     * this path; only a real run passes `live => true` in `$context`, so
     * listeners that cost something (premium AI evergreen selection) can stay
     * out of previews.
     *
     * @param int   $rule_id Rule ID.
     * @param int   $limit   Maximum posts to return.
     * @param int   $now_utc Current UTC epoch (age windows).
     * @param array $context Optional. `live` (bool): this is a real rule run
     *                       that will schedule the returned posts.
     *
     * @return int[] Ordered post IDs.
     */
    public function select_for_rule(
        $rule_id,
        $limit,
        $now_utc,
        array $context = array()
    ) {
        $limit = max( 1, (int) $limit );
        $rule_id = (int) $rule_id;
        $context = array_merge( array(
            'live' => false,
        ), $context );
        // Resolved once and shared with the args builder: the filter callback
        // costs two rule-table queries.
        $config = ( $rule_id ? $this->rule_config( $rule_id ) : null );
        if ( null === $config ) {
            return array();
        }
        $args = $this->build_rule_args(
            $rule_id,
            $config,
            $now_utc,
            $limit,
            empty( $context['ignore_cycle'] )
        );
        if ( empty( $args ) ) {
            return array();
        }
        /**
         * Filters the query arguments of a rule selection, after
         * `revivepress/query_args_rule` and `revivepress/query_args`, with the
         * rule config and selection context those filters do not get.
         *
         * Raise `posts_per_page` above `$limit` to over-fetch candidates, so
         * a `revivepress/rule_selected_posts` listener that drops some can
         * still fill the run. It is never lowered below `$limit`.
         *
         * @since 2.1.0
         *
         * @param array $args    WP_Query arguments.
         * @param int   $rule_id Rule ID.
         * @param array $config  Rule selection config.
         * @param int   $limit   Posts the run will use.
         * @param array $context Selection context (`live`).
         */
        $args = $this->do_filter(
            'rule_selection_query_args',
            $args,
            $rule_id,
            $config,
            $limit,
            $context
        );
        $fetch = max( $limit, ( isset( $args['posts_per_page'] ) ? (int) $args['posts_per_page'] : $limit ) );
        $args['posts_per_page'] = $fetch;
        // Pending Rewrite & Republish copies are never picked themselves,
        // and are left out in the query so they don't take up the limit.
        $this->exclude_ids( $args, self::pending_copies() );
        $include = ( !empty( $config['include_ids'] ) ? wp_parse_id_list( $config['include_ids'] ) : array() );
        $pool = $this->get_posts( $args );
        if ( empty( $include ) ) {
            $ids = array_slice( $pool, 0, $fetch );
        } else {
            // Force-included posts compete with the pool under the same
            // ordering. They bypass the taxonomy/age filters, but never the
            // hard exclusions: per-post opt-out, pending rewrites, posts
            // already queued/running (re-picking would clobber their pending
            // schedule), explicit exclude IDs and the rule's own statuses.
            $final = array(
                'post_type'      => (array) $args['post_type'],
                'post_status'    => $args['post_status'],
                'post__in'       => self::without( wp_parse_id_list( array_merge( $pool, $include ) ), ( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array() ) ),
                'meta_query'     => $this->exclusion_meta_query(),
                'posts_per_page' => $fetch,
                'orderby'        => ( isset( $args['orderby'] ) ? $args['orderby'] : 'date' ),
                'order'          => ( isset( $args['order'] ) ? $args['order'] : 'ASC' ),
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'has_password'   => false,
            );
            $final = $this->do_filter( 'post_query_args', $final );
            $ids = $this->get_posts( $final );
        }
        /**
         * Filters the ordered candidates of a rule selection before they are
         * cut to `$limit`. Return a subset (keeping the order) to skip posts;
         * the first `$limit` IDs returned are used.
         *
         * Check `$context['live']` before doing anything costly: previews
         * run this too.
         *
         * @since 2.1.0
         *
         * @param int[] $ids     Ordered candidate post IDs (up to the fetch limit).
         * @param int   $rule_id Rule ID.
         * @param array $config  Rule selection config.
         * @param int   $limit   Posts the run will use.
         * @param array $context Selection context (`live`).
         */
        $ids = wp_parse_id_list( $ids );
        $candidates = !empty( $ids );
        $ids = $this->do_filter(
            'rule_selected_posts',
            $ids,
            $rule_id,
            $config,
            $limit,
            $context
        );
        $ids = array_slice( wp_parse_id_list( $ids ), 0, $limit );
        // Final list. Translations are not added here: Core\TranslationSync
        // re-dates them together with the post that is picked.
        $ids = wp_parse_id_list( $this->do_filter( 'filtered_post_ids', $ids ) );
        if ( self::rotates( $config ) ) {
            $cycle = self::cycle( $rule_id );
            // Every eligible post had its turn: start a new cycle. Only when
            // the query itself came back empty: a selection filter (AI
            // selection, Search targeting) that skipped every candidate is
            // not the end of a cycle. The stored cycle is only replaced once
            // the new one has a pick, and a preview never changes it.
            if ( !$candidates && !empty( $cycle ) && empty( $context['rotated'] ) ) {
                return $this->select_for_rule(
                    $rule_id,
                    $limit,
                    $now_utc,
                    array_merge( $context, array(
                        'rotated'      => true,
                        'ignore_cycle' => true,
                    ) )
                );
            }
            if ( $context['live'] && !empty( $ids ) ) {
                $cycle = ( empty( $context['rotated'] ) ? array_merge( $cycle, $ids ) : $ids );
                // Bounded: a very large rule starts over rather than growing
                // its exclusion list forever.
                \update_option( self::CYCLE_OPTION . $rule_id, ( count( $cycle ) > 5000 ? $ids : $cycle ), false );
            }
        }
        return $ids;
    }

    /**
     * Why a rule selection came back empty: the rule's filters are relaxed
     * one at a time to find the first one that leaves no post.
     *
     * - `no_posts`: the rule's post types and statuses have no posts.
     * - `age`: no post is in the rule's age window.
     * - `filters`: the categories, tags, authors or featured-image filter
     *   leave no post.
     * - `queued`: every matching post is already waiting to be republished.
     * - `excluded`: every matching post is excluded (per post, by ID, sticky,
     *   unchanged since its last republish, failed or pending a rewrite).
     * - `selection`: posts matched, but a selection listener (Search Console
     *   targeting, AI evergreen selection) skipped them all.
     *
     * A handful of one-row queries; call it only after an empty run.
     *
     * @since 2.1.3
     *
     * @param int $rule_id Rule ID.
     * @param int $now_utc Current UTC epoch.
     *
     * @return string Reason key, or '' for a rule that does not exist.
     */
    public function explain_empty( $rule_id, $now_utc ) {
        $rule_id = (int) $rule_id;
        $config = ( $rule_id ? $this->rule_config( $rule_id ) : null );
        if ( null === $config ) {
            return '';
        }
        $full = $this->build_rule_args(
            $rule_id,
            $config,
            $now_utc,
            1,
            false
        );
        if ( empty( $full ) || empty( $full['post_type'] ) ) {
            return 'no_posts';
        }
        $base = array(
            'post_type'    => $full['post_type'],
            'post_status'  => $full['post_status'],
            'has_password' => false,
        );
        if ( !$this->any_post( $base ) ) {
            return 'no_posts';
        }
        if ( !empty( $full['date_query'] ) && !$this->any_post( array_merge( $base, array(
            'date_query' => $full['date_query'],
        ) ) ) ) {
            return 'age';
        }
        // The rule's own filters, without the engine's exclusions.
        $filtered = $full;
        unset($filtered['post__not_in']);
        $filtered['meta_query'] = array();
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
        if ( isset( $config['thumbnail'] ) && 'enable' === $config['thumbnail'] ) {
            $filtered['meta_query'][] = array(
                'key'     => '_thumbnail_id',
                'compare' => 'EXISTS',
            );
        }
        if ( !$this->any_post( $filtered ) ) {
            return 'filters';
        }
        if ( !$this->any_post( $full ) ) {
            $waiting = $filtered;
            $waiting['meta_query'][] = array(
                'key'     => ScheduleStore::STATE_META,
                'value'   => array(ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING),
                'compare' => 'IN',
            );
            return ( $this->any_post( $waiting ) ? 'queued' : 'excluded' );
        }
        return 'selection';
    }

    /**
     * Whether a query finds at least one post.
     *
     * @since 2.1.3
     *
     * @param array $args WP_Query arguments.
     *
     * @return bool
     */
    private function any_post( array $args ) {
        $args['posts_per_page'] = 1;
        $args['fields'] = 'ids';
        $args['no_found_rows'] = true;
        $args['orderby'] = 'none';
        return !empty( $this->get_posts( $args ) );
    }

    /**
     * Pending Rewrite & Republish copies: posts whose original still points
     * back to them. A leftover link meta on an ordinary post does not count.
     *
     * @since 2.1.2
     *
     * @return int[]
     */
    private static function pending_copies() {
        global $wpdb;
        return wp_parse_id_list( $wpdb->get_col( 
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT c.post_id FROM {$wpdb->postmeta} c INNER JOIN {$wpdb->postmeta} o ON o.post_id = c.meta_value AND o.meta_key = 'wpar_rewrite_post_id' AND o.meta_value = c.post_id WHERE c.meta_key = 'wpar_original_post_id' LIMIT 1000"
         ) );
    }

    /**
     * Whether a rule's runs need to take turns explicitly.
     *
     * Republishing "oldest first" moves the post to the newest date, so the
     * next run picks another one by itself. A Duplicate run leaves the post
     * as it is, and other orders (title, ID, menu order, comments, newest
     * first) still put the same post first after it was republished.
     *
     * @since 2.1.2
     *
     * @param array $config Rule config.
     *
     * @return bool
     */
    private static function rotates( array $config ) {
        $orderby = ( isset( $config['orderby'] ) && '' !== (string) $config['orderby'] ? (string) $config['orderby'] : 'date' );
        $order = ( isset( $config['order'] ) ? (string) $config['order'] : 'old_first' );
        $action = ( isset( $config['republish_action'] ) ? (string) $config['republish_action'] : 'repost' );
        return 'clone' === $action || 'date' !== $orderby || 'new_first' === $order;
    }

    /**
     * Posts a rule already picked in its current cycle.
     *
     * @since 2.1.2
     *
     * @param int $rule_id Rule ID.
     *
     * @return int[]
     */
    public static function cycle( $rule_id ) {
        return wp_parse_id_list( (array) \get_option( self::CYCLE_OPTION . (int) $rule_id, array() ) );
    }

    /**
     * Republish-rule query arguments.
     *
     * The rule config is resolved through a filter so the free engine stays
     * decoupled from premium storage. This is the single eligibility path
     * for rule-driven selection.
     *
     * @param int $rule_id Rule ID.
     * @param int $now_utc Current UTC epoch.
     * @param int $limit   Result limit.
     *
     * @return array Empty when the rule is invalid or has no post types.
     */
    public function args_for_rule( $rule_id, $now_utc, $limit ) {
        $rule_id = (int) $rule_id;
        if ( !$rule_id ) {
            return array();
        }
        $config = $this->rule_config( $rule_id );
        return ( null !== $config ? $this->build_rule_args(
            $rule_id,
            $config,
            $now_utc,
            $limit
        ) : array() );
    }

    /**
     * Selection config of a rule, via the `rule_selection_config` filter.
     *
     * @param int $rule_id Rule ID (non-zero).
     *
     * @return array|null Null when the rule is unknown, disabled or empty.
     */
    private function rule_config( $rule_id ) {
        $config = $this->do_filter( 'rule_selection_config', null, $rule_id );
        return ( is_array( $config ) && !empty( $config ) ? $config : null );
    }

    /**
     * Build the WP_Query arguments for a rule's selection config.
     *
     * @param int   $rule_id Rule ID.
     * @param array $config  Rule selection config.
     * @param int   $now_utc Current UTC epoch.
     * @param int   $limit   Result limit.
     * @param bool  $use_cycle Leave out the posts a rotating rule already
     *                         picked this cycle (since 2.1.2).
     *
     * @return array Empty when the rule has no post types.
     */
    private function build_rule_args(
        $rule_id,
        array $config,
        $now_utc,
        $limit,
        $use_cycle = true
    ) {
        $post_types = array_values( array_filter( array_map( 'sanitize_key', (array) (( isset( $config['post_types'] ) ? $config['post_types'] : array() )) ) ) );
        if ( empty( $post_types ) ) {
            return array();
        }
        $statuses = (array) (( isset( $config['post_statuses'] ) ? $config['post_statuses'] : array('publish') ));
        $order = ( isset( $config['order'] ) ? (string) $config['order'] : 'old_first' );
        $orderby = ( isset( $config['orderby'] ) ? (string) $config['orderby'] : 'date' );
        $args = array(
            'post_type'      => $post_types,
            'post_status'    => $statuses,
            'posts_per_page' => max( 1, (int) $limit ),
            'orderby'        => ( $orderby ? $orderby : 'date' ),
            'order'          => ( 'new_first' === $order ? 'DESC' : 'ASC' ),
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'has_password'   => false,
            'meta_query'     => $this->exclusion_meta_query(),
        );
        if ( isset( $config['thumbnail'] ) && 'enable' === $config['thumbnail'] ) {
            $args['meta_query'][] = array(
                'key'     => '_thumbnail_id',
                'compare' => 'EXISTS',
            );
        }
        $this->apply_age_window( $args, $config, $now_utc );
        $this->apply_taxonomies( $args, $config, $post_types );
        // Authors.
        $authors_filter = ( isset( $config['authors_filter'] ) ? (string) $config['authors_filter'] : 'include' );
        $authors = (array) (( isset( $config['authors'] ) ? $config['authors'] : array() ));
        if ( 'none' !== $authors_filter && !empty( $authors ) ) {
            $key = ( 'include' === $authors_filter ? 'author__in' : 'author__not_in' );
            $args[$key] = wp_parse_id_list( $authors );
        }
        // Sticky posts.
        if ( isset( $config['sticky'] ) && 'enable' === $config['sticky'] ) {
            $this->exclude_ids( $args, get_option( 'sticky_posts' ) );
        }
        // Posts not edited since their last republish. A rule that refreshes
        // posts with AI changes them itself, so it keeps picking them.
        if ( isset( $config['unchanged'] ) && 'enable' === $config['unchanged'] && !self::rule_refreshes( $config ) ) {
            $this->exclude_ids( $args, self::unchanged_ids( $post_types ) );
        }
        // Force-excluded post IDs from the rule config (Global parity,
        // legacy setting wpar_override_category_tag).
        if ( !empty( $config['exclude_ids'] ) ) {
            $this->exclude_ids( $args, $config['exclude_ids'] );
        }
        // Rules whose run does not move a post out of first place take turns.
        if ( $use_cycle && self::rotates( $config ) ) {
            $this->exclude_ids( $args, self::cycle( $rule_id ) );
        }
        $args = $this->do_filter( 'query_args_rule', $args, $rule_id );
        // Generic escape hatch: rule-driven selection also passes through
        // revivepress/query_args (same signature as the global cycle).
        return $this->do_filter( 'query_args', $args, $post_types );
    }

    /**
     * Add the eligibility age window (min age, max age, exclude-before date)
     * as a date_query.
     *
     * @param array $args    Query args (modified by reference).
     * @param array $config  Rule selection config.
     * @param int   $now_utc Current UTC epoch.
     *
     * @return void
     */
    private function apply_age_window( array &$args, array $config, $now_utc ) {
        $age = ( isset( $config['age_min'] ) ? (string) $config['age_min'] : '' );
        if ( '' !== $age ) {
            $seconds = (int) $this->str_to_second( $age );
            if ( $seconds > 0 ) {
                $before = Clock::utc_to_local( $now_utc - $seconds );
                $args['date_query'][0]['before'] = $this->do_filter( 'post_before_date_republish_rule', $before, $now_utc );
            }
        }
        $after_date = '';
        $age_max = ( isset( $config['age_max'] ) ? (string) $config['age_max'] : '' );
        if ( '' !== $age_max ) {
            $max_seconds = (int) $this->str_to_second( $age_max );
            if ( $max_seconds > 0 ) {
                $after_date = Clock::utc_to_local( $now_utc - $max_seconds );
            }
        }
        $exclude_before = ( isset( $config['exclude_before'] ) ? (string) $config['exclude_before'] : '' );
        if ( '' !== $exclude_before ) {
            $parsed = Clock::local_to_utc( $exclude_before, 'd/m/Y' );
            // Both bounds are "published after" limits: keep the stricter
            // (later) one instead of letting the date override the max age.
            if ( null !== $parsed && ('' === $after_date || $parsed > Clock::local_to_utc( $after_date )) ) {
                $after_date = Clock::utc_to_local( $parsed );
            }
        }
        if ( !empty( $after_date ) ) {
            $args['date_query'][0]['after'] = $this->do_filter( 'post_after_date_republish_rule', $after_date, $now_utc );
            $args['date_query'][0]['inclusive'] = true;
        }
    }

    /**
     * Add the rule's taxonomy include/exclude filter.
     *
     * Categories and tags use the dedicated WP_Query vars; any other
     * taxonomy goes into a tax_query. Terms of taxonomies none of the rule's
     * post types support are ignored.
     *
     * @param array    $args       Query args (modified by reference).
     * @param array    $config     Rule selection config.
     * @param string[] $post_types Rule post types.
     *
     * @return void
     */
    private function apply_taxonomies( array &$args, array $config, array $post_types ) {
        $taxonomies = (array) (( isset( $config['taxonomies'] ) ? $config['taxonomies'] : array() ));
        if ( empty( $taxonomies ) ) {
            return;
        }
        // Not a strict boolean: an unknown filter value keeps the legacy
        // behaviour (NOT-IN for category/tag, IN for other taxonomies).
        $filter = ( isset( $config['taxonomies_filter'] ) ? (string) $config['taxonomies_filter'] : 'include' );
        $include = 'include' === $filter;
        $exclude = 'exclude' === $filter;
        $cats = array();
        $tags = array();
        $terms = array();
        foreach ( $taxonomies as $taxonomy ) {
            $data = $this->process_taxonomy( $taxonomy );
            if ( !is_array( $data ) || count( $data ) < 2 ) {
                continue;
            }
            $tax_name = $data[0];
            $term_id = (int) $data[1];
            if ( !$this->taxonomy_supported( $tax_name, $post_types ) ) {
                continue;
            }
            if ( 'category' === $tax_name ) {
                $cats[] = $term_id;
            } elseif ( 'post_tag' === $tax_name ) {
                $tags[] = $term_id;
            } else {
                $terms[$tax_name][] = $term_id;
            }
        }
        if ( !empty( $cats ) ) {
            $args[( $include ? 'category__in' : 'category__not_in' )] = wp_parse_id_list( $cats );
        }
        if ( !empty( $tags ) ) {
            $args[( $include ? 'tag__in' : 'tag__not_in' )] = wp_parse_id_list( $tags );
        }
        if ( empty( $terms ) ) {
            return;
        }
        $tax_query = array();
        if ( count( $terms ) > 1 ) {
            // Include: in any of the terms. Exclude: in none of them —
            // OR-ing NOT IN clauses would let a post through as soon as it
            // is outside just one of the taxonomies.
            $tax_query['relation'] = ( $exclude ? 'AND' : 'OR' );
        }
        foreach ( $terms as $tax_name => $term_ids ) {
            $tax_query[] = array(
                'taxonomy' => $tax_name,
                'field'    => 'term_id',
                'terms'    => wp_parse_id_list( $term_ids ),
                'operator' => ( $exclude ? 'NOT IN' : 'IN' ),
            );
        }
        $args['tax_query'] = $tax_query;
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
    }

    /**
     * Whether any of the given post types uses a taxonomy.
     *
     * @param string   $taxonomy   Taxonomy name.
     * @param string[] $post_types Post types.
     *
     * @return bool
     */
    private function taxonomy_supported( $taxonomy, array $post_types ) {
        foreach ( $post_types as $post_type ) {
            if ( \is_object_in_taxonomy( $post_type, $taxonomy ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Exclusion meta query applied to every rule selection.
     *
     * Deliberately minimal: each clause costs a postmeta join, so only
     * exclusions the engine cannot express elsewhere live here. The v1
     * in-flight markers are gone — Engine\Migration drains them per post and
     * Engine\GlobalToRule sweeps the remainder by key.
     *
     * @return array
     */
    private function exclusion_meta_query() {
        return array(
            'relation' => 'AND',
            array(
                'key'     => '_wpar_exclude_auto_republish',
                'compare' => 'NOT EXISTS',
            ),
            array(
                'key'     => 'wpar_rewrite_post_id',
                'compare' => 'NOT EXISTS',
            ),
            array(
                'relation' => 'OR',
                array(
                    'key'     => ScheduleStore::STATE_META,
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => ScheduleStore::STATE_META,
                    'value'   => array(
                        ScheduleStore::ACTIVE,
                        ScheduleStore::QUEUED,
                        ScheduleStore::RUNNING,
                        ScheduleStore::FAILED
                    ),
                    'compare' => 'NOT IN',
                ),
            ),
        );
    }

    /**
     * Remember the modified date a republish left on the post.
     *
     * @since 2.1.1
     *
     * @param int $post_id Post ID.
     *
     * @return void
     */
    public static function mark_republished( $post_id ) {
        \clean_post_cache( (int) $post_id );
        $post = \get_post( (int) $post_id );
        if ( $post instanceof \WP_Post ) {
            \update_post_meta( $post->ID, self::UNCHANGED_META, $post->post_modified_gmt );
        }
    }

    /**
     * Republished posts nobody has edited since: their modified date is
     * still the one the republish left.
     *
     * @since 2.1.1
     *
     * @param string[] $post_types Post types of the rule.
     *
     * @return int[]
     */
    public static function unchanged_ids( array $post_types ) {
        global $wpdb;
        $post_types = array_values( array_filter( array_map( 'sanitize_key', $post_types ) ) );
        if ( empty( $post_types ) ) {
            return array();
        }
        $sql = 'SELECT pm.post_id FROM ' . $wpdb->postmeta . ' pm INNER JOIN ' . $wpdb->posts . ' p ON p.ID = pm.post_id' . ' WHERE pm.meta_key = %s AND pm.meta_value = p.post_modified_gmt' . ' AND p.post_type IN ( ' . implode( ', ', array_fill( 0, count( $post_types ), '%s' ) ) . ' )';
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array(self::UNCHANGED_META), $post_types ) ) ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
    }

    /**
     * Whether the rule changes the posts it republishes with an AI refresh.
     *
     * @param array $config Rule config.
     *
     * @return bool
     */
    private static function rule_refreshes( array $config ) {
        $refresh = ( isset( $config['ai_refresh'] ) && is_array( $config['ai_refresh'] ) ? $config['ai_refresh'] : array() );
        // In review mode the post is republished unchanged: the changes wait
        // for approval.
        if ( !empty( $refresh['review'] ) ) {
            return false;
        }
        return false;
    }

    /**
     * IDs minus excluded IDs, keeping the order. Never empty: an empty
     * post__in matches every post, so array( 0 ) stands for "none".
     *
     * @since 2.1.1
     *
     * @param int[] $ids     Candidate IDs.
     * @param int[] $exclude IDs to take out.
     *
     * @return int[]
     */
    private static function without( array $ids, array $exclude ) {
        $ids = array_values( array_diff( $ids, wp_parse_id_list( $exclude ) ) );
        return ( $ids ? $ids : array(0) );
    }

    /**
     * Merge IDs into the post__not_in exclusion list.
     *
     * @param array $args Query args (modified by reference).
     * @param mixed $ids  IDs to exclude.
     *
     * @return void
     */
    private function exclude_ids( array &$args, $ids ) {
        $ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
        if ( empty( $ids ) ) {
            return;
        }
        $existing = ( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array() );
        $args['post__not_in'] = array_values( array_unique( array_merge( $existing, $ids ) ) );
    }

}
