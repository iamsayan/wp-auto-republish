<?php

/**
 * Job runner: claim, execute, save state, trigger side effects.
 *
 * Core invariants —
 *   claim (atomic row transition) → execute strategy → save state → (only
 *   then) fire events.
 *
 * The row in Engine\ScheduleStore is the authority: duplicate Action
 * Scheduler deliveries, concurrent workers and crashes after AS lost an
 * action can never double-execute, because exactly one worker can flip the
 * row into `running` and every delivery re-checks it. A lease expires
 * stalled `running` rows so crashed workers cannot deadlock a schedule.
 *
 * All downstream side effects (logging summary, email, social, cache) are
 * listeners on the fired events; the expensive ones run as separate
 * Action Scheduler actions and therefore cannot fail the republish.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Engine;

use WP_Error;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\SettingsData;
use RevivePress\Helpers\Logger;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Core\Premium\Engine\StrategyClone;
defined( 'ABSPATH' ) || exit;
/**
 * Runner class.
 */
final class Runner {
    use Hooker;
    use SettingsData;
    use Logger;
    /**
     * Backoff retries of a failed occurrence before it is given up on.
     * Also read by the Reconciler's crash-loop guard.
     */
    const MAX_ATTEMPTS = 3;

    /**
     * Guards against recursive event dispatch (a listener triggering the
     * legacy event again inside the same dispatch).
     *
     * @var bool
     */
    private static $in_event = false;

    /**
     * Re-date strategy (every build).
     *
     * @var StrategyUpdate
     */
    private $update;

    /**
     * Clone strategy; null unless the premium licence is active.
     *
     * @var StrategyClone|null
     */
    private $clone_strategy;

    /**
     * Schedule manager.
     *
     * @var Manager
     */
    private $manager;

    /**
     * Constructor.
     */
    public function __construct() {
        $this->update = new StrategyUpdate();
        // Cloning is premium. The default is assigned first (never in an
        // `else`) because the premium block below is stripped from the free
        // build; class_exists() alone is not a licence check, so a leftover
        // premium directory — e.g. a Pro install downgraded to Free — must
        // not re-enable the clone strategy.
        $this->clone_strategy = null;
        $this->manager = new Manager();
    }

    /**
     * Register hooks.
     *
     * @return void
     */
    public function register() {
        $this->action(
            Scheduler::HOOK_RUN,
            'on_run_action',
            10,
            2
        );
    }

    /**
     * Action Scheduler callback.
     *
     * @param int    $post_id Post ID.
     * @param string $source  Scheduling source.
     *
     * @return void
     */
    public function on_run_action( $post_id, $source = 'global' ) {
        $this->run( (int) $post_id, (string) $source );
    }

    /**
     * Execute an armed job (AS delivery or reconciler catch-up).
     *
     * @param int    $post_id Post ID.
     * @param string $source  Scheduling source.
     *
     * @return void
     */
    public function run( $post_id, $source = '' ) {
        $post_id = (int) $post_id;
        // Atomic claim: queued/active → running. Concurrent workers and
        // duplicate AS deliveries lose here.
        $row = ScheduleStore::claim(
            'post',
            $post_id,
            Clock::now(),
            $this->lease_seconds()
        );
        if ( null === $row ) {
            return;
            // Duplicate delivery, stale action or already running.
        }
        $source = ( '' !== (string) $source ? (string) $source : (string) $row['source'] );
        // Any leftover pending twin (e.g. created during a crash window) is
        // now redundant — the claim already happened.
        $this->manager->scheduler->cancel_object( 'post', $post_id, $source );
        $result = $this->execute( $post_id, $source, $row );
        if ( is_wp_error( $result ) ) {
            $this->handle_failure(
                $post_id,
                $source,
                $row,
                $result
            );
            return;
        }
        $this->handle_success(
            $post_id,
            $source,
            $row,
            $result
        );
    }

    /**
     * Rule config behind a `rule:{id}` source.
     *
     * Read once per run and handed to the helpers below: RuleStore::config()
     * is an uncached table query, and a run needs it up to three times.
     *
     * @param string $source Schedule source (rule:{id}|single|manual|…).
     *
     * @return array|null Decoded rule config; null for non-rule sources.
     */
    private function rule_config_for( $source ) {
        $rule_id = ScheduleStore::rule_id_from_source( $source );
        return ( $rule_id ? RuleStore::config( $rule_id ) : null );
    }

    /**
     * Build the strategy context for a run.
     *
     * @param int        $run_at_utc  Scheduled (or "now") UTC epoch.
     * @param array|null $rule_config Rule config (null = not rule-driven).
     * @param string     $source      Scheduling source (`rule:<id>`, …).
     *
     * @return array Strategy context (see Strategy::execute()).
     */
    private function strategy_context( $run_at_utc, $rule_config, $source = '' ) {
        return array(
            'run_at_utc' => (int) $run_at_utc,
            'position'   => $this->position_for( $rule_config ),
            'statuses'   => $this->statuses_for( $rule_config ),
            'rule'       => ( \is_array( $rule_config ) ? $rule_config : null ),
            'rule_id'    => ScheduleStore::rule_id_from_source( $source ),
        );
    }

    /**
     * Where the republished post should land relative to the newest post.
     *
     * Rule-driven runs read the per-rule `post_position` config; every other
     * source falls back to the legacy global setting (kept for the drain
     * shim and for sites migrated before this became a rule option).
     *
     * @param array|null $rule_config Rule config (null = not rule-driven).
     *
     * @return string one|two
     */
    private function position_for( $rule_config ) {
        if ( null !== $rule_config ) {
            $position = ( isset( $rule_config['post_position'] ) ? (string) $rule_config['post_position'] : 'one' );
        } else {
            $position = $this->get_data( 'wpar_republish_post_position', 'one' );
        }
        return ( in_array( $position, array('one', 'two'), true ) ? $position : 'one' );
    }

    /**
     * Post statuses a run may execute against.
     *
     * The Selector picks posts using the rule's own `post_statuses`, so the
     * execution-time re-check has to use the same list — otherwise a rule
     * configured for e.g. `private` or `future` selects posts and then
     * rejects every one of them as ineligible. Non-rule sources keep falling
     * back to the strategy's own default.
     *
     * @param array|null $rule_config Rule config (null = not rule-driven).
     *
     * @return array Empty when the source carries no status list.
     */
    private function statuses_for( $rule_config ) {
        if ( empty( $rule_config['post_statuses'] ) || !is_array( $rule_config['post_statuses'] ) ) {
            return array();
        }
        return array_values( array_filter( array_map( 'sanitize_key', $rule_config['post_statuses'] ) ) );
    }

    /**
     * Synchronous manual execution (admin one-click, REST).
     *
     * @param int    $post_id Post ID.
     * @param string $kind    Optional forced kind: repost|clone.
     *
     * @return int|\WP_Error
     */
    public function run_now( $post_id, $kind = null ) {
        $post_id = (int) $post_id;
        $row = ScheduleStore::get( $post_id );
        $pending = $row && in_array( $row['state'], array(ScheduleStore::ACTIVE, ScheduleStore::QUEUED), true );
        // Only a pending run that this manual run replaces lends its source
        // (and so its rule config). An idle or cancelled row is history: a
        // manual republish after a cancelled per-post schedule is "manual",
        // not "single", and must not count as a scheduled republish.
        $source = ( $pending && !empty( $row['source'] ) ? (string) $row['source'] : 'manual' );
        // A manually executed post must not be re-run by its pending action.
        if ( $pending ) {
            $this->manager->disable( 'post', $post_id );
        }
        $rule_config = $this->rule_config_for( $source );
        if ( null === $kind ) {
            $kind = $this->resolve_kind( $post_id, $rule_config );
        } elseif ( 'clone' === $kind && !$this->clone_strategy ) {
            $kind = 'repost';
        }
        $result = $this->dispatch( $kind, $post_id, $this->strategy_context( Clock::now(), $rule_config, $source ) );
        if ( is_wp_error( $result ) ) {
            $this->log_failure( $post_id, $result->get_error_message(), $source );
            if ( $pending ) {
                // Put back the pending run this attempt replaced, or a failed
                // manual run would silently end the post's schedule.
                $restored = ScheduleStore::update( 'post', $post_id, array(
                    'state'      => ScheduleStore::ACTIVE,
                    'run_at_gmt' => max( (int) $row['run_at_gmt'], Clock::now() + MINUTE_IN_SECONDS ),
                    'action_id'  => 0,
                    'mode'       => (string) $row['mode'],
                    'source'     => (string) $row['source'],
                ) );
                if ( $restored ) {
                    $this->manager->ensure_action( $restored, false );
                }
            }
            return $result;
        }
        $this->handle_success(
            $post_id,
            $source,
            ( $row ? $row : array() ),
            $result
        );
        return $result;
    }

    /**
     * Resolve the republish kind for a post.
     *
     * Priority: per-post metabox action → rule config JSON (rvp_rules, the
     * source of truth) → repost. Free builds always repost.
     *
     * @param int        $post_id     Post ID.
     * @param array|null $rule_config Rule config (null = not rule-driven).
     *
     * @return string repost|clone
     */
    private function resolve_kind( $post_id, $rule_config ) {
        $kind = 'repost';
        $action = $this->get_meta( $post_id, '_wpar_repost_post_update_action' );
        if ( !empty( $action ) && 'default' !== $action ) {
            $kind = $action;
        } elseif ( !empty( $rule_config['republish_action'] ) ) {
            $kind = (string) $rule_config['republish_action'];
        }
        // Free builds always repost: clone is premium. The premium block below
        // is stripped from the free build, so the free value is assigned first
        // rather than in an `else` (an orphaned `else` would silently re-bind
        // to the preceding if/elseif chain).
        $resolved = $kind;
        $kind = 'repost';
        if ( 'clone' === $kind && !$this->clone_strategy ) {
            $kind = 'repost';
        }
        return ( 'clone' === $kind ? 'clone' : 'repost' );
    }

    /**
     * Execute a scheduled run (claimed row) through its strategy.
     *
     * @param int    $post_id Post ID.
     * @param string $source  Scheduling source.
     * @param array  $row     Schedule row at claim time.
     *
     * @return int|\WP_Error
     */
    private function execute( $post_id, $source, array $row ) {
        $rule_id = ScheduleStore::rule_id_from_source( $source );
        $rule = ( $rule_id ? RuleStore::get( $rule_id ) : null );
        // A post a rule picked runs only while that rule exists and is on:
        // deleting or turning off a rule also cancels the runs it already
        // queued (a random delay can hold them for hours).
        if ( $rule_id && (!$rule || 1 !== (int) $rule['enabled']) ) {
            return new WP_Error('revivepress_ineligible', \__( 'Skipped: the rule that picked this post was deleted or turned off.', 'wp-auto-republish' ));
        }
        $rule_config = ( $rule ? RuleStore::decode_config( $rule ) : null );
        // A post's own schedule runs only while per-post republishing is
        // available for it (feature on, post type allowed, premium active):
        // otherwise there is no screen left to change or cancel it.
        if ( in_array( (string) $source, array('single', 'legacy-single'), true ) && !$this->single_allowed( $post_id ) ) {
            // Premium files present but the licence inactive: paused until
            // it is active again. Otherwise (free, setting or post type off)
            // the schedule stops.
            $licensed = false;
            if ( !$licensed && class_exists( \RevivePress\Core\Premium\ScheduledEvent::class ) ) {
                return new WP_Error('revivepress_single_paused', \__( 'Skipped: per-post republishing needs an active licence.', 'wp-auto-republish' ));
            }
            return new WP_Error('revivepress_single_off', \__( 'Skipped: per-post republishing is turned off for this post.', 'wp-auto-republish' ));
        }
        $ctx = $this->strategy_context( $row['run_at_gmt'], $rule_config, $source );
        return $this->dispatch( $this->resolve_kind( $post_id, $rule_config ), $post_id, $ctx );
    }

    /**
     * Whether per-post schedules may run for a post: premium active, the
     * per-post schedule feature on and the post type allowed (the gates
     * Coordinator::on_single_requested() applies when arming).
     *
     * @since 2.1.2
     *
     * @param int $post_id Post ID.
     *
     * @return bool
     */
    private function single_allowed( $post_id ) {
        $allowed = false;
        return $allowed;
    }

    /**
     * Run a strategy, converting any throwable into a WP_Error so a broken
     * third-party hook inside wp_update_post() can never escape the runner
     * with the row stuck in `running`.
     *
     * @param string $kind    repost|clone (clone requires the premium strategy).
     * @param int    $post_id Post ID.
     * @param array  $ctx     Strategy context.
     *
     * @return int|\WP_Error
     */
    private function dispatch( $kind, $post_id, array $ctx ) {
        try {
            return ( 'clone' === $kind ? $this->clone_strategy->execute( $post_id, $ctx ) : $this->update->execute( $post_id, $ctx ) );
        } catch ( \Throwable $e ) {
            return new WP_Error('revivepress_exception', $e->getMessage());
        }
    }

    /**
     * Write a failed-republish entry to the post log.
     *
     * @param int    $post_id Post ID.
     * @param string $message Human-readable reason.
     * @param string $source  Scheduling source (`rule:{id}` attributes the rule).
     *
     * @return void
     */
    private function log_failure( $post_id, $message, $source = '' ) {
        $this->log( $post_id, array(
            'action' => 'republish',
            'status' => false,
            'info'   => $message,
            'source' => (string) $source,
        ) );
    }

    /**
     * Success path: occurrence bookkeeping → state → recurrence → events.
     *
     * @param int    $post_id     Source post ID.
     * @param string $source      Scheduling source.
     * @param array  $row         Schedule row at claim time.
     * @param int    $affected_id Affected post ID (same or the new clone).
     *
     * @return void
     */
    private function handle_success(
        $post_id,
        $source,
        array $row,
        $affected_id
    ) {
        $now = Clock::now();
        $local = Clock::utc_to_local( $now );
        // The legacy per-post republish counter only tracks the post's own
        // single schedule, not rule or manual runs.
        if ( 'single' === $source || 'legacy-single' === $source ) {
            $count = (int) $this->get_meta( $post_id, 'wpar_post_republish_count' );
            $this->update_meta( $post_id, 'wpar_post_republish_count', $count + 1 );
        }
        // Core operation complete: persist bookkeeping BEFORE any side effect.
        // The source is recorded too: a manual run on an idle row left the
        // previous run's `rule:{id}` in place, so this run was attributed to
        // that rule.
        $occurrences = (( isset( $row['occurrences'] ) ? (int) $row['occurrences'] : 0 )) + 1;
        ScheduleStore::update( 'post', $post_id, array(
            'occurrences'  => $occurrences,
            'last_run_gmt' => $now,
            'source'       => (string) $source,
        ) );
        $kind = ( (int) $affected_id !== (int) $post_id ? 'clone' : 'republish' );
        // Recurring series re-arm + terminal status restore. Runs before the
        // events so integrations observe the final post status.
        // A manual run with nothing pending (run_now() gave it the "manual"
        // source) belongs to no schedule: a finished one-time or ended
        // series must not apply its end action (e.g. back to Draft) again.
        $config = ( 'manual' === $source ? null : $this->manager->resolve_run_config( 'post', $post_id, $source ) );
        if ( is_array( $config ) && Config::is_enabled( $config ) ) {
            if ( Config::is_recurring( $config ) ) {
                $this->manager->re_arm(
                    'post',
                    $post_id,
                    $config,
                    $occurrences,
                    $source
                );
            } else {
                // One-shot personal schedule: series over, restore status.
                $this->manager->disable( 'post', $post_id );
                $this->manager->restore_last_status( $post_id, $config );
            }
        } else {
            // Engine-internal one-shot (global cycle / rule tick): finalize
            // immediately instead of waiting for the lease to expire.
            ScheduleStore::update( 'post', $post_id, array(
                'state'      => ScheduleStore::IDLE,
                'run_at_gmt' => 0,
                'action_id'  => 0,
                'lease_gmt'  => 0,
            ) );
        }
        $this->fire_events(
            $post_id,
            $affected_id,
            $kind,
            $source,
            $local,
            (int) (( isset( $row['run_at_gmt'] ) ? $row['run_at_gmt'] : 0 ))
        );
    }

    /**
     * Failure path: ineligible releases idle; real failures retry with
     * backoff; exhausted retries terminate one-shots and advance recurring
     * series so they are never killed by a bad run.
     *
     * @param int      $post_id Post ID.
     * @param string   $source  Scheduling source.
     * @param array    $row     Schedule row at claim time.
     * @param WP_Error $error   Failure.
     *
     * @return void
     */
    private function handle_failure(
        $post_id,
        $source,
        array $row,
        WP_Error $error
    ) {
        $code = $error->get_error_code();
        $now = Clock::now();
        $config = $this->manager->resolve_run_config( 'post', $post_id, $source );
        $enabled = is_array( $config ) && Config::is_enabled( $config );
        $recurring = $enabled && Config::is_recurring( $config );
        if ( 'revivepress_missing_post' === $code && !\get_post( $post_id ) ) {
            // The post was deleted while scheduled. Writing the idle state
            // would recreate `wpar_schedule_state` postmeta for a post that
            // no longer exists, and prune() never sweeps idle rows.
            ScheduleStore::delete( 'post', $post_id );
            return;
        }
        // Licence inactive: skip quietly (no log on every occurrence); a
        // recurring series continues, so it picks up once it is active.
        if ( 'revivepress_single_paused' === $code ) {
            ScheduleStore::update( 'post', $post_id, array(
                'state'      => ScheduleStore::IDLE,
                'run_at_gmt' => 0,
                'action_id'  => 0,
            ) );
            if ( $recurring ) {
                $this->manager->re_arm(
                    'post',
                    $post_id,
                    $config,
                    (int) $row['occurrences'],
                    $source,
                    false
                );
            }
            return;
        }
        // Per-post schedules turned off (free version, setting or post
        // type): the run is skipped and the schedule stops, since there is
        // no screen left to change or cancel it. Ineligible posts skip this
        // run, and a recurring series continues.
        if ( 'revivepress_single_off' === $code ) {
            ScheduleStore::update( 'post', $post_id, array(
                'state'        => ScheduleStore::IDLE,
                'run_at_gmt'   => 0,
                'action_id'    => 0,
                'last_run_gmt' => $now,
            ) );
            $this->log_failure( $post_id, $error->get_error_message(), $source );
            return;
        }
        if ( in_array( $code, array('revivepress_ineligible', 'revivepress_missing_post'), true ) ) {
            ScheduleStore::update( 'post', $post_id, array(
                'state'        => ScheduleStore::IDLE,
                'run_at_gmt'   => 0,
                'action_id'    => 0,
                'last_run_gmt' => $now,
            ) );
            $this->log_failure( $post_id, $error->get_error_message(), $source );
            if ( $recurring ) {
                // Ineligible this time; the series itself continues (and ends
                // without its "when finished" status: nothing was republished).
                $this->manager->re_arm(
                    'post',
                    $post_id,
                    $config,
                    (int) $row['occurrences'],
                    $source,
                    false
                );
            }
            // No "when finished" status here: the post was not republished,
            // and applying it could publish a draft or pull a post out of
            // the Trash.
            return;
        }
        $attempt = (int) $row['attempt'] + 1;
        $this->log_failure( $post_id, sprintf( 
            /* translators: %s: error message. */
            \__( 'Error Occurred: %s', 'wp-auto-republish' ),
            $error->get_error_message()
         ), $source );
        if ( $attempt <= self::MAX_ATTEMPTS ) {
            $this->manager->retry(
                'post',
                $post_id,
                ( is_array( $config ) ? $config : Config::defaults() ),
                $attempt,
                $source
            );
            return;
        }
        if ( $recurring ) {
            // Never let a failed run kill a series: advance to the next
            // occurrence with a clean attempt counter.
            $this->manager->re_arm(
                'post',
                $post_id,
                $config,
                (int) $row['occurrences'],
                $source
            );
            return;
        }
        ScheduleStore::update( 'post', $post_id, array(
            'state'      => ScheduleStore::FAILED,
            'run_at_gmt' => 0,
            'action_id'  => 0,
            'attempt'    => $attempt,
        ) );
    }

    /**
     * Fire the side-effect events. Strictly last, strictly on success.
     *
     * @param int    $post_id     Source post ID.
     * @param int    $affected_id Affected post ID.
     * @param string $kind        republish|clone.
     * @param string $source      Scheduling source.
     * @param string $local_time  Local wall-clock time.
     * @param int    $run_at_utc  Original scheduled epoch.
     *
     * @return void
     */
    private function fire_events(
        $post_id,
        $affected_id,
        $kind,
        $source,
        $local_time,
        $run_at_utc
    ) {
        $payload = array(
            'post_id'              => (int) $post_id,
            'new_post_id'          => (int) $affected_id,
            'mode'                 => $kind,
            'source'               => $source,
            'run_at_utc'           => (int) $run_at_utc,
            'republished_at_local' => $local_time,
        );
        if ( self::$in_event ) {
            return;
            // Do not recurse when a listener republishes again.
        }
        self::$in_event = true;
        try {
            $this->do_action( 'republished', $payload );
        } finally {
            // A listener that throws must not latch the guard on and silence
            // every later republish in this same request.
            self::$in_event = false;
        }
    }

    /**
     * Running-state lease in seconds.
     *
     * @return int
     */
    private function lease_seconds() {
        return (int) $this->do_filter( 'run_lease_seconds', 15 * MINUTE_IN_SECONDS );
    }

}
