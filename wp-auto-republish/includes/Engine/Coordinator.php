<?php

/**
 * Cycle owner for the engine.
 *
 * Republish Rules are the only selection source: rule rows re-arm themselves
 * after each tick and the recurring tick reconciles durable rows with Action
 * Scheduler. AS cancel/delete hooks only mark rows back to armed — they never
 * reschedule, which makes re-entrancy duplication impossible by ordering.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Engine;

use RevivePress\Engine\Schedule\Manager;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\HelperFunctions;
defined( 'ABSPATH' ) || exit;
/**
 * Coordinator class.
 */
final class Coordinator {
    use Hooker;
    use HelperFunctions;
    /**
     * The registered instance (set by register()).
     *
     * @var Coordinator|null
     */
    private static $instance = null;

    /**
     * Schedule manager.
     *
     * @var Manager
     */
    private $manager;

    /**
     * Job runner (also the manual one-click entry point).
     *
     * @var Runner
     */
    private $runner;

    /**
     * Row/action consistency passes.
     *
     * @var Reconciler
     */
    private $reconciler;

    /**
     * Token of the cycle lock this request holds ('' when none).
     *
     * @var string
     */
    private $lock_token = '';

    /**
     * Access the registered instance (for manual one-click execution).
     *
     * @return Coordinator|null
     */
    public static function instance() {
        return self::$instance;
    }

    /**
     * Whether the durable engine owns the scheduling cycle.
     *
     * @return bool
     */
    public static function v2_enabled() {
        $state = \get_option( 'revivepress_state', array() );
        return is_array( $state ) && !empty( $state['engine'] ) && 'v2' === $state['engine'];
    }

    /**
     * Register hooks and wire the engine.
     *
     * @return void
     */
    public function register() {
        self::$instance = $this;
        $this->manager = new Manager();
        $this->runner = new Runner();
        $this->reconciler = new Reconciler();
        $this->runner->register();
        $this->action( 'init', 'boot', 20 );
        $this->action( Scheduler::HOOK_TICK, 'tick' );
        $this->action(
            Scheduler::HOOK_RULE,
            'on_rule_tick',
            10,
            1
        );
        // Schedule request hooks fired by the editor save flows.
        $this->action(
            'revivepress/single_post_updated',
            'on_single_requested',
            10,
            3
        );
        // AS lifecycle: a cancelled/deleted action only disarms the row's
        // action pointer — the durable schedule itself survives and the
        // reconciler recreates the notification.
        $this->action(
            'action_scheduler_canceled_action',
            'on_as_removed',
            10,
            1
        );
        $this->action(
            'action_scheduler_deleted_action',
            'on_as_removed',
            10,
            1
        );
        \add_action(
            Scheduler::HOOK_MIGRATE,
            array('RevivePress\\Engine\\Migration', 'run_batch'),
            10,
            1
        );
    }

    /**
     * Late init on 'init'.
     *
     * @return void
     */
    public function boot() {
        // Self-heal the durable tables first. Upgrades that never fire the
        // activation hook (WP auto-updates, WP-CLI, FTP) leave the schema
        // behind; without this the rule store silently fails every write,
        // the Global → Rule seed can never persist, and the due-row
        // pre-check below would query a missing table.
        ScheduleStore::maybe_upgrade();
        RuleStore::maybe_upgrade();
        // The "is the tick queued?" check is an Action Scheduler query: keep
        // it off front-end and REST requests. Admin screens, WP-Cron (where
        // Action Scheduler's queue runner itself runs) and WP-CLI are enough
        // to restore a lost tick before anything could execute it.
        if ( \is_admin() || \wp_doing_cron() || \defined( 'WP_CLI' ) && WP_CLI ) {
            $this->schedule_tick();
        }
        if ( self::v2_enabled() ) {
            // Recover schedules after deactivation/reactivation or crashes.
            // Request context: light pass gated by a cheap indexed pre-check
            // so ordinary page loads do zero extra work when nothing is due.
            $now = Clock::now();
            if ( ScheduleStore::needs_recovery( $now ) ) {
                $this->reconciler->run( true );
            }
        }
        Migration::maybe_start();
        // Global → Rule unification: seed one rule from the legacy Global
        // settings (idempotent + resumable) and retire the global cycle.
        GlobalToRule::maybe_unify();
    }

    /**
     * Access the runner (manual execution entry point).
     *
     * @return Runner
     */
    public function runner() {
        return $this->runner;
    }

    /**
     * Ensure the recurring tick exists.
     *
     * @return void
     */
    private function schedule_tick() {
        // There is no separate engine master switch: the plugin being active is
        // the switch, and each rule carries its own enabled flag. The legacy
        // `wpar_enable_plugin` option had no field on the 2.0 Settings screen,
        // so gating the tick on it only ever stopped the reconciler from being
        // (re)created.
        if ( $this->has_next_tick() ) {
            return;
        }
        $interval = max( 60, (int) $this->do_filter( 'tick_interval', 300 ) );
        \as_schedule_recurring_action(
            Clock::now() + $interval,
            $interval,
            Scheduler::HOOK_TICK,
            array(),
            Scheduler::GROUP,
            true
        );
    }

    /**
     * Whether the recurring tick action is already pending.
     *
     * @return bool
     */
    private function has_next_tick() {
        if ( function_exists( 'as_has_scheduled_action' ) ) {
            return \as_has_scheduled_action( Scheduler::HOOK_TICK, array(), Scheduler::GROUP );
        }
        return (bool) \as_next_scheduled_action( Scheduler::HOOK_TICK, array(), Scheduler::GROUP );
    }

    /**
     * The single recurring engine cycle.
     *
     * @return void
     */
    public function tick() {
        // The migration owns the cycle until it completes.
        if ( !self::v2_enabled() ) {
            return;
        }
        if ( !$this->lock() ) {
            return;
        }
        try {
            // Rules arm their own schedules; the tick only keeps rows and
            // Action Scheduler actions consistent.
            $this->reconciler->run();
        } finally {
            $this->unlock();
        }
    }

    /**
     * Handle a per-post single-schedule request fired by the editor save
     * flows. Scheduling is config-driven; the datetime argument is retained
     * for hook signature compatibility only.
     *
     * Single Republish is a premium feature: access is enforced server-side
     * so free builds never arm per-post schedules, regardless of the caller.
     *
     * @param int   $post_id    Post ID.
     * @param mixed $datetime   Unused (kept for legacy hook compatibility).
     * @param bool  $add_random Unused (kept for legacy hook compatibility).
     *
     * @return void
     */
    public function on_single_requested( $post_id, $datetime = null, $add_random = true ) {
        if ( !$this->is_enabled( 'enable_single_metabox' ) ) {
            return;
        }
    }

    /**
     * Run one republish rule.
     *
     * Dispatched through a filter so the engine layer stays decoupled from
     * rule storage; Core\Rules\RuleEngine is the built-in handler and ships
     * in every build. A tick nothing claims simply leaves the row for the
     * reconciler to pick up.
     *
     * @param int $rule_id Rule ID.
     *
     * @return void
     */
    public function on_rule_tick( $rule_id ) {
        $this->do_filter( 'run_rule', false, (int) $rule_id );
    }

    /**
     * AS cancel/delete hooks: release the action pointer. Never reschedules
     * from inside a hook — the reconciler recreates the notification.
     *
     * @param int $action_id Action ID.
     *
     * @return void
     */
    public function on_as_removed( $action_id ) {
        $action_id = (int) $action_id;
        if ( !$action_id ) {
            return;
        }
        $row = ScheduleStore::find_by_action( $action_id );
        if ( !$row ) {
            return;
        }
        if ( ScheduleStore::QUEUED === $row['state'] && (int) $row['action_id'] === $action_id ) {
            // The notification was cancelled/deleted out-of-band; the
            // durable schedule survives and gets re-armed on the next pass.
            ScheduleStore::update( $row['object_type'], (int) $row['object_id'], array(
                'state'     => ScheduleStore::ACTIVE,
                'action_id' => 0,
            ) );
        }
    }

    /**
     * Atomic cycle lock (see Engine\Lock: add_option() is not atomic).
     *
     * An expired lock (a tick that died without unlocking) is stolen after
     * 15 minutes so one crash cannot stop the cycle forever.
     *
     * @return bool True when this request now holds the lock.
     */
    private function lock() {
        $this->lock_token = Lock::acquire( 'revivepress_cycle_lock', 15 * MINUTE_IN_SECONDS );
        return '' !== $this->lock_token;
    }

    /**
     * Release the cycle lock (only if we still own it).
     *
     * @return void
     */
    private function unlock() {
        Lock::release( 'revivepress_cycle_lock', $this->lock_token );
        $this->lock_token = '';
    }

}
