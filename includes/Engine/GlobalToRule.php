<?php
/**
 * Global → Rule unification.
 *
 * Seeds ONE enabled rule from the legacy Global Republish settings so the
 * rule engine becomes the only production selection source. The seeder is
 * idempotent (flagged by option), resumable (the seeded rule carries the
 * SEED_LEGACY_ID marker) and interruption-safe (transient lock; a rerun
 * finds the half-finished seed and completes it instead of duplicating).
 *
 * Intentionally bypasses RuleStore::rule_limit(): a free site with a
 * pre-existing (lapsed premium) rule still receives its global seed so
 * republishing continues after the upgrade.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Helpers\HelperFunctions;
use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Global to rule migration class.
 */
final class GlobalToRule {

	use Hooker;

	use HelperFunctions;

	/**
	 * Option holding the seeded rule ID (> 0 = unification done).
	 * NOTHING_TO_SEED marks a brand-new install, which has no legacy
	 * settings to carry over and starts without a rule.
	 */
	const FLAG_OPTION = 'rvp_unified_rule_id';

	/**
	 * FLAG_OPTION value of a brand-new install (set by Base\Activate).
	 *
	 * @since 2.1.3
	 */
	const NOTHING_TO_SEED = -1;

	/**
	 * Lock row guarding against concurrent seeding runs (Engine\Lock; a
	 * transient check-then-set let two requests seed two rules).
	 */
	const LOCK_TRANSIENT = 'rvp_unify_lock';

	/**
	 * Retired v1 Action Scheduler hooks, cancelled after seeding.
	 *
	 * Engine\Migration has already converted every pending v1 job into a
	 * durable row (its "schedules" phase scans the same pending markers and
	 * re-arms them), and the v1 handlers no longer exist — so any action
	 * still queued for these hooks is a superseded no-op.
	 *
	 * @var string[]
	 */
	const STAGING_HOOKS = array(
		'wpar/global_republish_flat_posts',
		'wpar/global_republish_flat_posts_completed',
		'wpar/process_flat_batches',
		'wpar/global_republish_single_post',
		'wpar/process_republish_post',
	);

	/**
	 * Whether the unification has completed.
	 *
	 * @return bool
	 */
	public static function is_unified() {
		return 0 !== (int) \get_option( self::FLAG_OPTION );
	}

	/**
	 * Seed (or resume) the Global Republish rule and retire the global cycle.
	 *
	 * Only runs once the durable engine owns the cycle (v2 gate): before
	 * that, the legacy global engine is still live and a seeded rule would
	 * sit idle next to it.
	 *
	 * @return int Seeded rule ID, 0 when nothing was done.
	 */
	public static function maybe_unify() {
		// Runs on every request (Coordinator::boot): the autoloaded flag
		// makes the done case a single cached option read.
		$unified_id = (int) \get_option( self::FLAG_OPTION );
		if ( $unified_id > 0 ) {
			return $unified_id;
		}

		// Brand-new install: nothing to carry over. The user starts from
		// the empty Rules screen and turns on a ready-made rule there.
		if ( self::NOTHING_TO_SEED === $unified_id ) {
			return 0;
		}

		if ( ! Coordinator::v2_enabled() ) {
			return 0; // Legacy engine still owns the cycle; unify after it flips.
		}

		$lock = Lock::acquire( self::LOCK_TRANSIENT, 10 * MINUTE_IN_SECONDS );
		if ( '' === $lock ) {
			return 0; // Another request is seeding right now.
		}

		try {
			// The winner of a race may already have finished: re-check the
			// flag in the table (this request's autoloaded copy is stale).
			global $wpdb;
			$done = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::FLAG_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $done > 0 ) {
				return $done;
			}
			if ( self::NOTHING_TO_SEED === $done ) {
				return 0;
			}

			// Resume: a previous run created the seed but died before the flag.
			$seeded  = RuleStore::find_by_legacy_id( RuleStore::SEED_LEGACY_ID );
			$rule_id = $seeded ? (int) $seeded['rule_id'] : 0;

			if ( ! $rule_id ) {
				$self    = new self();
				$rule_id = RuleStore::create(
					\__( 'Global Republish', 'wp-auto-republish' ),
					$self->build_config(),
					true
				);

				if ( ! $rule_id ) {
					return 0; // Storage failure; a rerun will retry.
				}

				RuleStore::update( $rule_id, array( 'legacy_id' => RuleStore::SEED_LEGACY_ID ) );
			}

			// Arm the durable schedule (idempotent: disarm-then-arm).
			$config   = RuleStore::config( $rule_id );
			$schedule = ( isset( $config['schedule'] ) && is_array( $config['schedule'] ) )
				? $config['schedule']
				: Config::defaults();

			$manager = new Manager();
			// Respect the rule's own switch: a re-run must not re-arm a rule the
			// user disabled.
			if ( RuleStore::is_enabled( $rule_id ) && Config::is_enabled( $schedule ) ) {
				$manager->enable( 'rule', $rule_id, $schedule, 'rule' );
			} else {
				$manager->disable( 'rule', $rule_id );
			}

			self::retire_global_state();

			\update_option( self::FLAG_OPTION, (int) $rule_id, true );

			/**
			 * Fires after the legacy Global Republish configuration has been
			 * seeded into a rule and the global cycle has been retired.
			 *
			 * @param int $rule_id Seeded rule ID.
			 */
			self::do_action( 'global_unified', (int) $rule_id );

			return (int) $rule_id;
		} finally {
			Lock::release( self::LOCK_TRANSIENT, $lock );
		}
	}

	/**
	 * Cancel the legacy staging pipeline and clear retired v1 runtime state.
	 *
	 * Runs exactly once, after the durable engine owns the cycle. Every key
	 * swept here is a v1 *runtime* marker with no remaining writer — the v1
	 * engine is gone, so any surviving row is stale and would otherwise make
	 * a post permanently ineligible or mis-route its republish action.
	 * Configuration keys (`_wpar_repost_*`) are deliberately untouched:
	 * Engine\Migration and Core\Rules\RuleStore still read them.
	 *
	 * @return void
	 */
	private static function retire_global_state() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			// Hook-only form: cancels every queued action for the hook
			// regardless of its arguments (the per-post jobs carry a post ID).
			foreach ( self::STAGING_HOOKS as $hook ) {
				\as_unschedule_all_actions( $hook );
			}
		}

		// Retired v1 runtime markers. The durable rvp_schedules row is the
		// only scheduling state the engine reads now.
		foreach ( array(
			'wpar_global_republish_status',
			'_wpar_global_republish_datetime',
			'wpar_single_republish_status',
			'wpar_republish_rule_action',
		) as $key ) {
			\delete_post_meta_by_key( $key );
		}

		// Staging option + cycle lock.
		\delete_option( 'wpar_global_republish_post_ids' );
		\delete_transient( 'wpar_in_progress' );
	}

	/**
	 * Map the legacy Global Republish settings onto a rule config.
	 *
	 * Pure mapping — sanitization happens in RuleStore::sanitize_config().
	 * Unmappable legacy values (placeholders, empty selects) fall back to
	 * the same runtime defaults the legacy engine used.
	 *
	 * @return array Raw rule config.
	 */
	private function build_config() {
		// --- Selection -------------------------------------------------.
		$post_types = array_values( array_filter( array_map( 'sanitize_key', (array) $this->get_data( 'wpar_post_types', array( 'post' ) ) ) ) );

		$statuses = array_values( array_filter( array_map( 'sanitize_key', (array) $this->get_data( 'post_statuses', array( 'publish' ) ) ) ) );

		list( $tax_filter, $taxonomies ) = self::filter_pair(
			(string) $this->get_data( 'wpar_exclude_by_type', 'none' ),
			(array) $this->get_data( 'wpar_post_taxonomy', array() )
		);

		list( $authors_filter, $authors ) = self::filter_pair(
			(string) $this->get_data( 'authors_filter', 'none' ),
			wp_parse_id_list( (array) $this->get_data( 'allowed_authors', array() ) )
		);

		// --- Order -----------------------------------------------------.
		$orderby = (string) $this->get_data( 'wpar_republish_orderby', 'date' );
		$order   = ( 'new_first' === $this->get_data( 'wpar_republish_method', 'old_first' ) ) ? 'new_first' : 'old_first';

		// --- Age -------------------------------------------------------.
		// Numeric days → "Nd" shorthand; premium custom string passes
		// through; 'none' and free-tier placeholders become empty.
		$age     = $this->get_data( 'wpar_republish_post_age', 120 );
		$age_min = '';
		if ( is_numeric( $age ) ) {
			$age_min = max( 0, (int) $age ) . 'd';
		} elseif ( 'custom' === $age ) {
			$age_min = trim( (string) $this->get_data( 'republish_post_custom_age', '1m' ) );
		}

		// --- Behaviour -------------------------------------------------.
		$number_posts = (int) $this->get_data( 'number_of_posts', -1 );

		// Randomness: `get_data()` answers with its default for an empty
		// stored value, so a deliberate 0 ("no jitter") would otherwise be
		// replaced by the fallback interval. The settings sanitizer stores
		// that choice as the string '0', which is non-empty, so the stored
		// value decides here — only a genuinely blank one falls back.
		$settings          = (array) \get_option( 'wpar_plugin_settings', array() );
		$stored_randomness = array_key_exists( 'wpar_random_republish_interval', $settings )
			? $settings['wpar_random_republish_interval']
			: '';

		$randomness = ( '' === $stored_randomness || null === $stored_randomness )
			? 3600
			: max( 0, (int) $stored_randomness );

		// --- Schedule --------------------------------------------------.
		$windowed     = ( 'yes' === $this->get_data( 'republish_time_specific', 'no' ) );
		$week_days    = array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' );
		$raw_weekdays = array_values( array_intersect(
			array_map( 'sanitize_key', (array) $this->get_data( 'wpar_days', $week_days ) ),
			$week_days
		) );

		return RuleStore::sanitize_config( array(
			'post_types'        => empty( $post_types ) ? array( 'post' ) : $post_types,
			'post_statuses'     => empty( $statuses ) ? array( 'publish' ) : $statuses,
			'taxonomies_filter' => $tax_filter,
			'taxonomies'        => array_values( array_filter( array_map( 'sanitize_text_field', $taxonomies ) ) ),
			'authors_filter'    => $authors_filter,
			'authors'           => $authors,
			'orderby'           => $orderby ? $orderby : 'date',
			'order'             => $order,
			'randomness'        => $randomness,
			'republish_action'  => ( 'clone' === $this->get_data( 'wpar_republish_action', 'repost' ) ) ? 'clone' : 'repost',
			'post_position'     => ( 'one' === $this->get_data( 'wpar_republish_post_position', 'one' ) ) ? 'one' : 'two',
			'silent_publish'    => 1 === (int) $this->get_data( 'wpar_enable_silent_republishing', 0 ),
			'keep_guid'         => 1 === (int) $this->get_data( 'disable_guid_reneration', 0 ),
			'age_min'           => $age_min,
			'age_max'           => '',
			'exclude_before'    => trim( (string) $this->get_data( 'republish_post_age_start', '' ) ),
			'thumbnail'         => $this->is_enabled( 'filter_thumbnail' ) ? 'enable' : 'disable',
			'sticky'            => $this->is_enabled( 'ignore_sticky_posts' ) ? 'enable' : 'disable',
			'number_posts'      => $number_posts,
			'daily_cap'         => (int) $this->get_data( 'number_of_posts_day', 0 ),
			'include_ids'       => array_values( wp_parse_id_list( $this->get_data( 'force_include', '' ) ) ),
			'exclude_ids'       => array_values( wp_parse_id_list( $this->get_data( 'wpar_override_category_tag', '' ) ) ),
			'schedule'          => array(
				'mode'         => 'recurring',
				'repeats'      => 'daily',
				'every'        => max( 1, (int) $this->get_data( 'republish_interval_days', 1 ) ),
				'weekdays'     => $raw_weekdays,
				'start_date'   => Clock::utc_to_local( Clock::now(), 'Y-m-d' ),
				'at_time'      => '',
				'window_start' => $windowed ? (string) $this->get_data( 'wpar_start_time', '' ) : '',
				'window_end'   => $windowed ? (string) $this->get_data( 'wpar_end_time', '' ) : '',
				'end'          => 'never',
				'last_status'  => 'default',
			),
		) );
	}

	/**
	 * Normalize a legacy include/exclude/none filter and its values.
	 *
	 * Legacy "none" (or any unknown value) means "no filter": it maps to an
	 * include filter with an empty list, which the Selector ignores.
	 *
	 * @param string $filter Legacy filter value.
	 * @param array  $values Selected values.
	 *
	 * @return array{0: string, 1: array} [filter, values]
	 */
	private static function filter_pair( $filter, array $values ) {
		if ( 'include' !== $filter && 'exclude' !== $filter ) {
			return array( 'include', array() );
		}

		return array( $filter, $values );
	}
}
