<?php
/**
 * Deactivation.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Base
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Base;


use RevivePress\Helpers\Hooker;
/**
 * Deactivation class.
 */
class Deactivate
{

	use Hooker;
	/**
	 * Run plugin deactivation process, on every site for a network deactivation.
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( $network_wide = false ) {
		// A network deactivation fires this once, on the main site only; every
		// site keeps its own Action Scheduler queue and permalink structure.
		if ( $network_wide && is_multisite() ) {
			Uninstall::for_each_site(
				function () {
					self::deactivate_site();
				}
			);
			return;
		}

		self::deactivate_site();
	}

	/**
	 * Run the deactivation process for the current site: drop queued actions
	 * and state transients, reset notice options, restore core permalink tags
	 * and flush rewrite rules and the object cache.
	 *
	 * Settings, rules and schedules are kept for a later reactivation.
	 */
	private static function deactivate_site() {
		// Unschedule all Action Scheduler events registered by the plugin
		// (the list includes the log store's cleanup/migration events).
		if ( class_exists( '\ActionScheduler' ) && \ActionScheduler::is_initialized() ) {
			foreach ( Uninstall::get_action_hooks() as $hook ) {
				\as_unschedule_all_actions( $hook );
			}
		}

		// Clear state transients.
		foreach ( Uninstall::get_transients() as $transient ) {
			delete_transient( $transient );
		}

		// Reset the notice/timestamp options. A "never ask again" answer to
		// the rating notice is kept, so reactivating does not ask again.
		if ( 'never' !== get_option( RatingNotice::OPTION ) ) {
			delete_option( RatingNotice::OPTION );
		}
		foreach ( RatingNotice::LEGACY_OPTIONS as $option ) {
			delete_option( $option );
		}
		delete_option( 'revivepress_hide_permalink_notice' );
		delete_option( 'wpar_next_scheduled_timestamp' );

		// Swap the plugin's %rvp_*% (and legacy %wpar_*%) tags back to the core
		// date tags, which keep working without the plugin.
		$permalink_structure = get_option( 'permalink_structure' );
		$permalink_structure = str_replace( array( '%wpar_', '%rvp_' ), '%', $permalink_structure );
		update_option( 'permalink_structure', $permalink_structure );

		self::do_action( 'plugin_deactivate' );

		// Flush permalinks. The rewrite object is not re-initialised by
		// switch_to_blog(), so a switched site gets its rules rebuilt on its
		// next request instead.
		if ( is_multisite() && ms_is_switched() ) {
			delete_option( 'rewrite_rules' );
		} else {
			flush_rewrite_rules();
		}

		wp_cache_flush();
	}
}