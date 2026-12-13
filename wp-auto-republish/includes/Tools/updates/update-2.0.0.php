<?php
/**
 * 2.0.0 — Global → Rule unification.
 *
 * Seeds ONE enabled rule from the legacy Global Republish settings and
 * retires the global selection cycle. Idempotent (flagged), resumable
 * (seed carries a dedicated legacy marker) and interruption-safe (transient
 * lock). Free sites keep republishing: the seeded rule preserves their
 * existing global configuration. Also runs on every boot via
 * Engine\GlobalToRule::maybe_unify(), so sites that skip admin_init still
 * migrate on their next page view.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Tools\Updates
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

defined( 'ABSPATH' ) || exit;

/**
 * v2.0.0 migration: create the durable tables and seed the Global rule.
 *
 * Matches the function + guard convention of the other update routines.
 * Each call is guarded with class_exists() so a partially available build
 * (or an autoloader that predates a class) degrades to "skip" instead of a
 * fatal — the tables are also self-healed on `init` by Coordinator::boot(),
 * so skipping here is always safe.
 *
 * @return void
 */
function revivepress_2_0_0_migration() {
	// Plugin updates replace files without firing the activation hook, so the
	// 2.0.0 tables may not exist yet. Install them before the unification
	// tries to seed a rule into rvp_rules (which would otherwise fail).
	if ( class_exists( \RevivePress\Engine\ScheduleStore::class ) ) {
		\RevivePress\Engine\ScheduleStore::install();
	}

	if ( class_exists( \RevivePress\Core\Rules\RuleStore::class ) ) {
		\RevivePress\Core\Rules\RuleStore::install();
	}

	if ( class_exists( \RevivePress\Engine\GlobalToRule::class ) ) {
		\RevivePress\Engine\GlobalToRule::maybe_unify();
	}
}
revivepress_2_0_0_migration();
