<?php

/**
 * Legacy → durable-schedule migration.
 *
 * Stages (resumable via the rvp3_cursor option, chunked through Action
 * Scheduler, idempotent per object):
 *
 *   schedules — every object still carrying scheduling state in postmeta
 *               (v2 engine records, v1 pending metas) gets a row in
 *               rvp_schedules. In-flight AS actions keep working: the
 *               revivepress/run hook and its args are unchanged, so their
 *               action IDs are carried into the rows untouched.
 *   configs   — legacy `_wpar_repost_*` per-post schedule metas are
 *               normalized into the canonical `wpar_schedule_config` JSON.
 *   rules     — the legacy `republish_rule` CPT is flattened into
 *               the rvp_rules table (rules ship in the free build since
 *               the Global → Rule unification), rule schedules are
 *               re-armed as durable rows, and the legacy rule AS actions
 *               are cancelled only after the new row + action exist.
 *   ready     — flips the engine gate; the Coordinator + Reconciler take over.
 *
 * Interruption-safe: each stage scans by ID with a persisted cursor, so a
 * crashed batch simply continues. Already-migrated objects are skipped by
 * the unique row key / markers, making re-runs no-ops.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Engine;

use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Core\Rules\RuleStore;
defined( 'ABSPATH' ) || exit;
/**
 * Migration class.
 */
final class Migration {
    /**
     * Option set to 'ready' once every phase has completed.
     */
    const STATE_OPTION = 'rvp_schedules_state';

    /**
     * Option holding the resume cursor: { phase, last_id }.
     */
    const CURSOR_OPTION = 'rvp3_cursor';

    /**
     * Start the migration if it has not completed yet.
     *
     * @return void
     */
    public static function maybe_start() {
        if ( 'ready' === \get_option( self::STATE_OPTION ) ) {
            return;
        }
        if ( \get_transient( 'rvp3_migrating' ) ) {
            return;
        }
        \set_transient( 'rvp3_migrating', 1, 10 * MINUTE_IN_SECONDS );
        // The schedules table is in place: Coordinator::boot() ran
        // ScheduleStore::maybe_upgrade() right before calling this.
        \as_schedule_single_action(
            Clock::now() + 5,
            Scheduler::HOOK_MIGRATE,
            array('kick'),
            Scheduler::GROUP
        );
    }

    /**
     * Process one migration batch (also accepts the legacy v2 arg shape).
     *
     * @param array $args Batch args.
     *
     * @return void
     */
    public static function run_batch( $args = array() ) {
        $args = (array) $args;
        // Legacy v2 batches passed plain int[] post ID lists. Action Scheduler
        // invokes hooks with array_values( $args ), so the kick marker arrives
        // as the literal string 'kick' and must not be read as a post ID.
        if ( !empty( $args ) && !isset( $args['kick'] ) && !isset( $args['phase'] ) && wp_is_numeric_array( $args ) ) {
            foreach ( $args as $post_id ) {
                if ( is_numeric( $post_id ) && (int) $post_id ) {
                    self::migrate_schedule_state( 'post', (int) $post_id );
                }
            }
        }
        if ( 'ready' === \get_option( self::STATE_OPTION ) ) {
            return;
        }
        // No install() here: this runs from Action Scheduler, after
        // Coordinator::boot() (init) ran ScheduleStore::maybe_upgrade().
        $cursor = \get_option( self::CURSOR_OPTION, array() );
        $cursor = ( is_array( $cursor ) ? $cursor : array() );
        $phases = array('schedules', 'configs', 'rules');
        $start = array_search( ( isset( $cursor['phase'] ) ? $cursor['phase'] : 'schedules' ), $phases, true );
        if ( false === $start ) {
            $start = 0;
        }
        $manager = new Manager();
        foreach ( $phases as $index => $candidate ) {
            if ( $index < $start ) {
                continue;
                // Already completed.
            }
            $batch = self::collect( $candidate, $cursor );
            if ( empty( $batch ) ) {
                // Phase done: the next phase starts from the first ID.
                $cursor = array(
                    'phase'   => $candidate,
                    'last_id' => 0,
                );
                continue;
            }
            foreach ( $batch as $object_id ) {
                switch ( $candidate ) {
                    case 'schedules':
                        self::migrate_schedule_state( 'post', (int) $object_id );
                        break;
                    case 'configs':
                        self::migrate_post_config( (int) $object_id );
                        break;
                    case 'rules':
                        self::migrate_rule( $manager, (int) $object_id );
                        break;
                }
            }
            // Persist the cursor and continue in the next batch.
            $last = (int) end( $batch );
            $next = self::collect( $candidate, array(
                'phase'   => $candidate,
                'last_id' => $last,
            ), true );
            \update_option( self::CURSOR_OPTION, array(
                'phase'   => $candidate,
                'last_id' => $last,
            ), false );
            if ( $next ) {
                \as_schedule_single_action(
                    Clock::now() + 2,
                    Scheduler::HOOK_MIGRATE,
                    array('kick'),
                    Scheduler::GROUP
                );
                return;
            }
            $cursor = array(
                'phase'   => $candidate,
                'last_id' => 0,
            );
        }
        self::finish();
    }

    /**
     * Candidate IDs for a phase (bounded, ID-ordered, resumable).
     *
     * @param string $phase  Phase name.
     * @param array  $cursor Cursor.
     * @param bool   $peek   Only check for existence (1 ID).
     *
     * @return int[]
     */
    private static function collect( $phase, array $cursor, $peek = false ) {
        $last_id = ( isset( $cursor['last_id'] ) ? (int) $cursor['last_id'] : 0 );
        $number = ( $peek ? 1 : 50 );
        if ( 'rules' === $phase ) {
            global $wpdb;
            // Never gate on post_type_exists(): the `republish_rule` CPT is no
            // longer registered, but its rows still sit in wp_posts on sites
            // upgrading from v1 and must still be flattened into rvp_rules.
            // The query filters by post_type itself, so it stays bounded.
            $ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d",
                'republish_rule',
                (int) $last_id,
                (int) $number
            ) );
            return array_map( 'intval', ( is_array( $ids ) ? $ids : array() ) );
        }
        if ( 'configs' === $phase ) {
            return self::ids_with_meta( '_wpar_repost_option', $last_id, $number );
        }
        // 'schedules': v2 records + v1 pending state.
        return self::ids_with_meta( array(
            'wpar_schedule',
            'wpar_global_republish_status',
            'wpar_single_republish_status',
            'wpar_republish_as_action_id'
        ), $last_id, $number );
    }

    /**
     * Objects with any of the given meta keys, ID-ordered after a cursor.
     *
     * @param string|array $keys    Meta keys.
     * @param int          $last_id Cursor.
     * @param int          $number  Limit.
     *
     * @return int[]
     */
    private static function ids_with_meta( $keys, $last_id, $number ) {
        global $wpdb;
        $keys = (array) $keys;
        $ph = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
        $values = array_merge( $keys, array((int) $last_id, (int) $number) );
        $ids = $wpdb->get_col( $wpdb->prepare( 
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON ( m.post_id = p.ID )\n\t\t\t\t\tWHERE m.meta_key IN ( {$ph} ) AND p.ID > %d\n\t\t\t\t\tORDER BY p.ID ASC LIMIT %d",
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $values
         ) );
        return array_map( 'intval', ( is_array( $ids ) ? $ids : array() ) );
    }

    /**
     * Migrate one object's scheduling state into a durable row.
     *
     * @param string $object_type post|rule.
     * @param int    $object_id   Object ID.
     *
     * @return void
     */
    private static function migrate_schedule_state( $object_type, $object_id ) {
        $object_id = (int) $object_id;
        if ( !$object_id || ScheduleStore::row( $object_type, $object_id ) ) {
            return;
            // Already migrated.
        }
        $record = \get_post_meta( $object_id, 'wpar_schedule', true );
        if ( is_array( $record ) && !empty( $record ) ) {
            // v2 engine record → row. The AS action (hook + args unchanged)
            // keeps working, so the recorded action ID is carried over.
            $state = ( isset( $record['state'] ) ? (string) $record['state'] : 'idle' );
            if ( !in_array( $state, array(
                ScheduleStore::ACTIVE,
                ScheduleStore::QUEUED,
                ScheduleStore::RUNNING,
                ScheduleStore::IDLE,
                ScheduleStore::FAILED
            ), true ) ) {
                $state = ScheduleStore::IDLE;
            }
            $occurrences = ( 'single' === (( isset( $record['source'] ) ? $record['source'] : '' )) ? (int) \get_post_meta( $object_id, 'wpar_post_republish_count', true ) : 0 );
            ScheduleStore::upsert( $object_type, $object_id, array(
                'state'        => $state,
                'mode'         => 'once',
                'run_at_gmt'   => (int) (( isset( $record['run_at'] ) ? $record['run_at'] : 0 )),
                'action_id'    => (int) (( isset( $record['action_id'] ) ? $record['action_id'] : 0 )),
                'attempt'      => (int) (( isset( $record['attempt'] ) ? $record['attempt'] : 0 )),
                'source'       => (string) (( isset( $record['source'] ) ? $record['source'] : '' )),
                'occurrences'  => $occurrences,
                'last_run_gmt' => (int) (( isset( $record['last_run'] ) ? $record['last_run'] : 0 )),
                'lease_gmt'    => ( ScheduleStore::RUNNING === $state ? Clock::now() : 0 ),
            ) );
            // Row exists: the v2 meta record is superseded.
            \delete_post_meta( $object_id, 'wpar_schedule' );
            return;
        }
        // v1 pending state.
        $global_pending = \get_post_meta( $object_id, 'wpar_global_republish_status', true );
        $single_pending = \get_post_meta( $object_id, 'wpar_single_republish_status', true );
        if ( !$global_pending && !$single_pending && !\get_post_meta( $object_id, 'wpar_republish_as_action_id', true ) ) {
            return;
        }
        // First non-empty legacy run time, in v1 precedence order.
        $datetime = '';
        foreach ( array('_wpar_global_republish_datetime', '_wpar_filter_republish_datetime', '_wpar_repost_schedule_datetime') as $key ) {
            $datetime = \get_post_meta( $object_id, $key, true );
            if ( !empty( $datetime ) ) {
                break;
            }
        }
        $run_at = ( $datetime ? Clock::local_to_utc( (string) $datetime ) : null );
        if ( !$run_at || $run_at < Clock::now() ) {
            $run_at = Clock::now() + 60;
        }
        $source = ( $single_pending && !$global_pending ? 'single' : 'global' );
        $manager = new Manager();
        $manager->schedule_once(
            'post',
            $object_id,
            (int) $run_at,
            $source
        );
        // The legacy action is superseded by the fresh one.
        \as_unschedule_all_actions( 'wpar/global_republish_single_post', array($object_id) );
        \as_unschedule_all_actions( 'wpar/run_single_republish', array($object_id) );
        self::clean_legacy_pending( $object_id );
    }

    /**
     * Normalize a post's legacy schedule metas into the canonical config.
     *
     * The `_wpar_repost_*` configuration keys are kept in place (rollback
     * insurance + read fallback for sites that have not reached `ready`
     * yet); only the runtime/derived metas the durable engine supersedes
     * are removed.
     *
     * @param int $post_id Post ID.
     *
     * @return void
     */
    private static function migrate_post_config( $post_id ) {
        $post_id = (int) $post_id;
        if ( 'republish_rule' === \get_post_type( $post_id ) ) {
            // Rules migrate through the dedicated rules phase, which still
            // reads the legacy `_wpar_repost_*` metas; never touch them here.
            return;
        }
        if ( '' !== \get_post_meta( $post_id, Config::META, true ) ) {
            return;
            // Already normalized.
        }
        // Per-post schedules are premium. In the free build Config::sanitize()
        // collapses one-shot/custom modes into `recurring` and strips the end
        // condition + terminal status, so persisting it here would permanently
        // destroy the legacy schedule (the derived metas below are deleted
        // too). Leave the legacy metas in place instead: Config::get() reads
        // them as a fallback, so a later premium activation still finds them.
        // The free value is assigned first because the premium block is
        // stripped from the free build.
        $can_store = false;
        if ( !$can_store ) {
            return;
        }
        $config = Config::from_legacy_meta( $post_id );
        if ( null === $config || !Config::is_enabled( $config ) ) {
            return;
        }
        Config::store( $post_id, $config );
        // The v2 runtime state (rvp_schedules row + wpar_schedule_state)
        // supersedes these v1 runtime/derived metas. The canonical config
        // JSON now exists, so nothing reads them anymore.
        foreach ( array(
            '_wpar_repost_schedule',
            '_wpar_repost_schedule_custom',
            '_wpar_repost_schedule_datetime',
            '_wpar_filter_republish_datetime',
            'wpar_filter_republish_status',
            'wpar_single_republish_status',
            'wpar_post_is_saving',
            'wpar_republish_as_action_id'
        ) as $key ) {
            \delete_post_meta( $post_id, $key );
        }
    }

    /**
     * Migrate one republish_rule CPT post into the rules table.
     *
     * @param Manager $manager Manager.
     * @param int     $post_id Rule post ID.
     *
     * @return void
     */
    private static function migrate_rule( $manager, $post_id ) {
        $post_id = (int) $post_id;
        if ( RuleStore::find_by_legacy_id( $post_id ) ) {
            return;
            // Already migrated.
        }
        $rule_id = RuleStore::create_from_legacy( $post_id );
        if ( !$rule_id ) {
            return;
        }
        // Transfer the schedule: the legacy AS action's args point at the
        // CPT post ID, so it is cancelled after the fresh durable row exists.
        $was_scheduled = is_array( \get_post_meta( $post_id, 'wpar_schedule', true ) ) || \get_post_meta( $post_id, '_wpar_filter_republish_datetime', true );
        \as_unschedule_all_actions( Scheduler::HOOK_RULE, array($post_id), Scheduler::GROUP );
        \as_unschedule_all_actions( 'wpar/run_republish_rule_event', array($post_id) );
        \delete_post_meta( $post_id, 'wpar_schedule' );
        $config = RuleStore::get_schedule_config( $rule_id );
        if ( $was_scheduled && RuleStore::is_enabled( $rule_id ) && Config::is_enabled( $config ) ) {
            $manager->enable(
                'rule',
                $rule_id,
                $config,
                'rule'
            );
        }
    }

    /**
     * Delete the v1 pending-state metas for a post.
     *
     * @param int $post_id Post ID.
     *
     * @return void
     */
    private static function clean_legacy_pending( $post_id ) {
        foreach ( array(
            'wpar_global_republish_status',
            'wpar_single_republish_status',
            'wpar_filter_republish_status',
            '_wpar_global_republish_datetime',
            '_wpar_filter_republish_datetime',
            'wpar_republish_as_action_id'
        ) as $key ) {
            \delete_post_meta( (int) $post_id, $key );
        }
    }

    /**
     * Flip the engine gate: the durable engine takes over.
     *
     * @return void
     */
    private static function finish() {
        \update_option( self::STATE_OPTION, 'ready', false );
        $state = \get_option( 'revivepress_state', array() );
        $state = ( is_array( $state ) ? $state : array() );
        $state['engine'] = 'v2';
        \update_option( 'revivepress_state', $state, false );
        \delete_option( self::CURSOR_OPTION );
        \delete_transient( 'rvp3_migrating' );
        \delete_transient( 'rvp_migrating' );
        // Make sure the reconciler tick exists for the new engine.
        if ( !\as_has_scheduled_action( Scheduler::HOOK_TICK, array(), Scheduler::GROUP ) ) {
            \as_schedule_recurring_action(
                Clock::now() + 300,
                300,
                Scheduler::HOOK_TICK,
                array(),
                Scheduler::GROUP,
                true
            );
        }
    }

}
