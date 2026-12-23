<?php
/**
 * Activation.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Base
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Base;

use RevivePress\Core\Rules\RuleStore;
use RevivePress\Helpers\Hooker;
use RevivePress\Tools\SettingsLayout;

/**
 * Activation class.
 */
class Activate
{

	use Hooker;
	/**
	 * Run plugin activation process: record the version, create the plugin's
	 * tables, open the engine gate on a fresh install and flush rewrites.
	 */
	public static function activate() {
		// Capture the pre-existing version BEFORE it may be written below. Any
		// site that already ran a released version has it set (1.x wrote it on
		// admin_init), so this is the reliable "is this an upgrade?" signal.
		//
		// Relying on `revivepress_state` alone was wrong: only the unreleased
		// 2.0 dev shim ever wrote that option, so a direct 1.x → 2.0 upgrade
		// (the normal wp-admin update path, which silently reactivates the
		// plugin) was misclassified as a fresh install. That set the engine
		// gate to "ready" and skipped Engine\Migration entirely, silently
		// dropping the legacy republish rules and per-post schedules.
		$installed_version = get_option( 'revivepress_version' );

		// Store the current version to identify fresh installs and skip migrations on first install.
		if ( ! $installed_version ) {
			update_option( 'revivepress_version', REVIVEPRESS_VERSION, false );
		}

		// Create the dedicated log table. Premium-only file, so guard on its
		// presence rather than on the licence.
		if ( class_exists( \RevivePress\Core\Premium\LogStore::class ) ) {
			\RevivePress\Core\Premium\LogStore::install();
		}

		// Create the durable schedule + rules tables. Fresh installs start
		// in the ready state; upgrades migrate through the engine migration.
		\RevivePress\Engine\ScheduleStore::install();

		RuleStore::install();

		// MCP OAuth storage (clients, hashed codes and tokens).
		if ( class_exists( \RevivePress\AI\Mcp\OAuth\Store::class ) ) {
			\RevivePress\AI\Mcp\OAuth\Store::install();
		}

		self::open_fresh_site( $installed_version );

		self::seed_logging_setting();

		self::do_action( 'plugin_activate' );

		flush_rewrite_rules();
	}

	/**
	 * Open the engine gate on a site with no data of an earlier version.
	 *
	 * Also called by Coordinator::boot(): the activation hook runs on one
	 * site only, so the other sites of a network (and sites added later)
	 * were taken for upgrades and got an enabled Global Republish rule that
	 * nobody had created.
	 *
	 * @since 2.1.3
	 *
	 * @param string|false $installed_version Stored version, read before it is written.
	 *
	 * @return bool Whether this is a fresh site and the gate was opened.
	 */
	public static function open_fresh_site( $installed_version ) {
		if ( get_option( 'rvp_schedules_state' ) ) {
			return false;
		}

		// A prior plugin version, a 2.0-dev site, or any saved settings are
		// all proof this is an upgrade with legacy data to carry over. Only
		// when none of them exist (a genuine first activation) is the
		// engine gate opened immediately and the migration skipped.
		if ( $installed_version || get_option( 'revivepress_state' ) || get_option( 'wpar_plugin_settings' ) ) {
			return false;
		}

		// Fresh install: nothing to migrate — the durable engine
		// owns the cycle immediately.
		update_option( 'rvp_schedules_state', 'ready', false );

		// No legacy Global settings either, so no Global Republish
		// rule is seeded: a new user turns on a ready-made rule
		// from the empty Rules screen instead (since 2.1.3).
		update_option( \RevivePress\Engine\GlobalToRule::FLAG_OPTION, \RevivePress\Engine\GlobalToRule::NOTHING_TO_SEED, true );
		update_option( 'revivepress_state', array(
			'engine'   => 'v2',
			'migrated' => time(),
			'v3'       => time(),
		), false );

		return true;
	}

	/**
	 * Seed the logging setting as enabled when it has never been saved.
	 *
	 * Switching logging off is saved as an explicit '0' (see
	 * ManagerCallbacks::sanitize_settings()), so only a missing key means
	 * "never saved"; an explicit opt-out is left alone. The free build strips
	 * the key on every save and has no log writer, so re-seeding it there is
	 * harmless.
	 * Shared by activation and Tools\Updates (upgrades skip activation).
	 * Written past the sanitize callback (SettingsLayout::write()): on
	 * upgrades this runs on admin_init, after register_setting(), where
	 * sanitize_settings() would strip the key again and drop any key it
	 * does not know.
	 *
	 * @since 2.0.1
	 */
	public static function seed_logging_setting() {
		$settings = get_option( 'wpar_plugin_settings' );
		$settings = is_array( $settings ) ? $settings : array();
		if ( ! isset( $settings['enable_logging'] ) ) {
			$settings['enable_logging'] = '1';
			SettingsLayout::write( $settings );
		}
	}
}