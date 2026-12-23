<?php
/**
 * Uninstallation hook.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Base
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Base;

use RevivePress\Engine\Scheduler;


/**
 * Uninstall class.
 *
 * Also the single source of truth for the plugin's options, transients and
 * Action Scheduler hooks, which deactivation and the Tools > "Remove data"
 * action reuse.
 */
class Uninstall
{
	/**
	 * The plugin's tables, without the prefix. Named literally: some of the
	 * classes that own them are premium-only, and a premium -> free downgrade
	 * leaves their tables behind for the free build to clean up.
	 *
	 * @since 2.1.3
	 */
	const TABLES = array(
		'rvp_logs',
		'rvp_schedules',
		'rvp_rules',
		'revivepress_oauth',
		'rvp_stats',
		'rvp_stats_hours',
		'rvp_search',
	);

	/**
	 * Post types removed in 2.0. Their posts, metas and capabilities can
	 * still be present on upgraded sites.
	 */
	const LEGACY_POST_TYPES = array( 'republish_rule', 'republish_log' );

	/**
	 * Post meta key prefixes owned by the plugin. Each LIKE is anchored at
	 * the start of the key, so the hidden (underscore) variants must be
	 * listed in their own right.
	 */
	const POST_META_PREFIXES = array( 'wpar_', '_wpar_', 'rvp_', '_rvp_' );

	/**
	 * Prepared `meta_key LIKE … OR …` condition matching every plugin post meta.
	 *
	 * Shared by uninstall and the Tools "clear post metas" action so both
	 * always remove the same keys.
	 *
	 * @return string SQL condition, without the WHERE keyword.
	 */
	public static function post_meta_condition() {
		global $wpdb;

		$likes = array_map(
			function ( $prefix ) use ( $wpdb ) {
				return $wpdb->esc_like( $prefix ) . '%';
			},
			self::POST_META_PREFIXES
		);

		return $wpdb->prepare( implode( ' OR ', array_fill( 0, count( $likes ), 'meta_key LIKE %s' ) ), $likes ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders
	}

	/**
	 * Run plugin uninstallation process.
	 */
	public static function uninstall() {
		if ( ! is_multisite() ) {
			if ( self::maybe_remove_options() ) {
				self::remove_user_meta();
			}
			return;
		}

		// Every site, including archived/spammed/deleted-flagged ones: they
		// still hold the plugin's tables and options.
		$all_opted_in = true;
		$visited      = 0;
		self::for_each_site(
			function () use ( &$all_opted_in, &$visited ) {
				++$visited;
				if ( ! self::maybe_remove_options() ) {
					$all_opted_in = false;
				}
			}
		);

		// The usermeta table is shared by the whole network: remove the
		// plugin's user meta only when every site opted in to data removal,
		// so one site's choice never wipes another site's per-user state.
		if ( $all_opted_in && $visited > 0 ) {
			self::remove_user_meta();
		}
	}

	/**
	 * Run a callback once per site of the network, switched to that site.
	 *
	 * Every site is visited, including archived/spammed/deleted-flagged ones.
	 *
	 * @since 2.0.1
	 *
	 * @param callable $callback Called with no arguments while switched to each site.
	 */
	public static function for_each_site( $callback ) {
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog_id ) {
			switch_to_blog( $blog_id );
			call_user_func( $callback );
			restore_current_blog();
		}
	}

	/**
	 * Drop a database table if it exists.
	 *
	 * @param string $table Full (prefixed) table name.
	 */
	private static function drop_table( $table ) {
		global $wpdb;

		$wpdb->query( 'DROP TABLE IF EXISTS ' . $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Remove data only if the per-site uninstall opt-in is enabled. User meta
	 * is network-wide, so it is left to uninstall().
	 *
	 * @since 2.1.2 Returns whether the site opted in; no longer removes user meta.
	 *
	 * @return bool Whether this site opted in (and its data was removed).
	 */
	private static function maybe_remove_options() {
		$options = get_option( 'wpar_plugin_settings' );
		if ( ! isset( $options['wpar_remove_plugin_data'] ) || ! ( $options['wpar_remove_plugin_data'] == 1 ) ) {
			return false;
		}

		self::remove_options( false );

		return true;
	}

	/**
	 * List of every plugin option (single source of truth for lifecycle operations).
	 *
	 * @return array
	 */
	public static function get_options() {
		$options = array(
			'wpar_plugin_settings',
			'wpar_republish_log_history',
			'wpar_dashboard_widget_options',
			'wpar_last_global_cron_run',
			'wpar_global_republish_post_ids',
			'wpar_social_credentials',
			'wpar_next_scheduled_timestamp',
			'wpar_next_eligible_date',
			'wpar_plugin_dismiss_rating_notice',
			'wpar_plugin_no_thanks_rating_notice',
			'wpar_plugin_installed_time',
			'wpar_plugin_dismissed_time',
			'rvp_rating_notice',
			'revivepress_hide_permalink_notice',
			'rvp_social_accounts',
			'rvp_social_accounts_lock',
			'rvp_rewrite_merge_since',
			'rvp_social_health',
			'wpar_facebook_accounts_db',
			'wpar_twitter_accounts_db',
			'wpar_linkedin_accounts_db',
			'wpar_pinterest_accounts_db',
			'wpar_tumblr_accounts_db',
			// AI layer settings, and the usage journal (monthly totals and
			// recent requests).
			'revivepress_ai',
			'rvp_ai_usage',
			'rvp_ai_usage_log',
			// Insights (Results screen) settings.
			'rvp_insights',
			// Monthly client report settings and run state.
			'rvp_client_report',
			'rvp_client_report_state',
			// Search & SEO: Google client + tokens, IndexNow key, sync run
			// state and the pending IndexNow queue.
			'rvp_seo',
			'rvp_seo_sync_state',
			'rvp_seo_indexnow_queue',
			// Losing traffic / seasonal peaks computed from Search Console.
			'rvp_seo_signals',
			// Social re-share queue run state.
			'rvp_social_queue',
			// Newsletter digest: API keys (autoload off) and run state.
			'rvp_digest_keys',
			'rvp_digest_state',
		);

		return array_merge( $options, self::get_engine_options() );
	}

	/**
	 * Engine bookkeeping options: versions, migration and schema markers,
	 * cursors and locks. Part of get_options(), so uninstall removes them.
	 *
	 * They are not settings, so the Tools > "Remove data" reset keeps them:
	 * the rules/schedules tables survive a reset, and wiping these would
	 * re-run the 2.0 migration and the Global -> Rule seed.
	 *
	 * @since 2.0.1
	 *
	 * @return array
	 */
	public static function get_engine_options() {
		return array(
			'revivepress_version',
			'revivepress_db_version',
			'revivepress_install_date',
			'revivepress_state',
			'revivepress_cycle_lock',
			'revivepress_light_reconcile',
			'rvp_social_queue_lock', // Engine\Lock row of the social re-share queue.
			'rvp_unify_lock',
			'rvp_log_migrated',
			'rvp_log_hooks_retired',
			'rvp_logs_schema',
			'rvp_log_shares_normalized',
			'rvp_log_queue_normalized',
			// Tools\SettingsLayout: settings rewritten for 2.1.1 meanings.
			'rvp_settings_layout',
			'rvp_schedules_state',
			'rvp3_cursor',
			'rvp_schedules_schema',
			'rvp_rules_schema',
			'rvp_reconcile_cursor',
			'rvp_unified_rule_id',
			'rvp_rule_empty_runs',
			'rvp_task_group_merged',
			'wpar_caps_version',
			// Schema marker of the MCP OAuth table.
			'rvp_oauth_schema',
			// Schema marker of the Insights view counter table.
			'rvp_stats_schema',
			// Schema marker of the Insights hourly view counter table.
			'rvp_stats_hours_schema',
			// Schema marker of the Search Console data table.
			'rvp_seo_schema',
			// Content calendar: original slots of runs moved earlier.
			// (Link opportunity metas `_rvp_link_*` go with the `_rvp_`
			// post meta prefix.)
			'rvp_calendar_moves',
			// Engine\Lock row of the newsletter digest.
			'rvp_digest_lock',
			'rvp_lock_ai_usage', // Engine\Lock row of AI\Usage::add() (2.1.1).
		);
	}

	/**
	 * List of Action Scheduler hooks registered by the plugin.
	 *
	 * @return array
	 */
	public static function get_action_hooks() {
		return array(
			Scheduler::HOOK_TICK,
			Scheduler::HOOK_RUN,
			Scheduler::HOOK_RULE,
			Scheduler::HOOK_MIGRATE,
			'revivepress/process_email_notify',
			'revivepress/deschedule_posts_task',
			'revivepress/regenerate_schedule',
			'revivepress/social/share',
			'revivepress/social/maintenance',
			'revivepress/social/retry_mastodon',
			'revivepress/social/retry_bluesky',
			'revivepress/social/retry_telegram',
			'revivepress/social/retry_discord',
			'revivepress/social/retry_google_business',
			'revivepress/process_facebook_share',
			'revivepress/process_twitter_share',
			'revivepress/process_pinterest_share',
			'revivepress/process_tumblr_share',
			'revivepress/social/threads_publish',
			'revivepress/social/instagram_publish',
			'wpar/global_republish_flat_posts',
			'wpar/global_republish_flat_posts_completed',
			'wpar/global_republish_single_post',
			'wpar/process_flat_batches',
			'wpar/process_republish_post',
			'wpar/process_email_notify',
			'wpar/remove_log_history_task',
			'wpar/deschedule_posts_task',
			'wpar/regenerate_schedule',
			'wpar/regenerate_rule_schedule',
			'wpar/republish_rule_flat_posts',
			'wpar/republish_rule_flat_posts_completed',
			'wpar/process_rule_flat_batches',
			'wpar/run_single_republish',
			'wpar/run_republish_rule_event',
			'wpar/process_facebook_share',
			'wpar/process_twitter_share',
			'wpar/process_linkedin_share',
			'wpar/process_pinterest_share',
			'wpar/process_tumblr_share',
			'revivepress/logs/cleanup',
			'revivepress/logs/migrate_chunk',
			'revivepress/insights/cleanup',
			'revivepress/insights/weekly_report',
			'revivepress/insights/client_report',
			'revivepress/seo/sync',
			'revivepress/seo/sync_continue',
			'revivepress/seo/indexnow',
			'revivepress/social/queue',
			'revivepress/social/card',
			'revivepress/title_test',
			'revivepress/digest/send',
		);
	}

	/**
	 * List of state transients set by the plugin.
	 *
	 * @return array
	 */
	public static function get_transients() {
		return array(
			'rvp_instant_republish_done',
			'rvp_social_account_added',
			'rvp_performing_updates',
			'rvp_migrating',
			'rvp3_migrating',
			'rvp_unify_lock',
			'wpar_in_progress',
			// Renamed to carry the plugin prefix; the old name is kept here so
			// an upgrade-then-uninstall still clears it.
			'tumblr_temp_auth_token',
			'wpar_tumblr_temp_auth_token',
			'rvp_oauth_pending_facebook',
			'rvp_oauth_pending_twitter',
			'rvp_oauth_pending_pinterest',
			'rvp_oauth_pending_tumblr',
			'rvp_oauth_pending_linkedin',
			'rvp_oauth_pending_threads',
			'rvp_oauth_pending_instagram',
			'rvp_oauth_pending_google_business',
			'rvp_social_queue_lock',
			// "From the archive" block's cached post IDs.
			'rvp_archive_block',
			// Posts named on the ready-made rule cards.
			'rvp_template_picks',
			// Title tests: daily check for tests without a queued job (cleared
			// on deactivation so reactivation re-arms them at once).
			'rvp_title_test_check',
		);
	}

	/**
	 * Delete all state transients set by the plugin (only plugin-owned transients are touched).
	 */
	public static function remove_transients() {
		global $wpdb;

		foreach ( self::get_transients() as $transient ) {
			delete_transient( $transient );
		}

		// Daily counter transients (before 2.1.3) are date-keyed; remove them (and their timeouts) from the options table with a prefix-anchored match.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_wpar_daily_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_wpar_daily_' ) . '%'
			)
		);

		// Daily counters since 2.1.3 (Engine\DailyCounter, plain options).
		foreach ( \RevivePress\Engine\DailyCounter::PREFIXES as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		}

		// Rule rotation cycles (Engine\Selector, plain options).
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'rvp_rule_cycle_' ) . '%' ) );

		// AI layer: MCP rate-limit counters and markers (`rvp_mcp_*`), and
		// AI budgets, Assistant chats/pending actions and the provider
		// capability cache (`rvp_ai_*`).
		// Insights: aggregate cache, its generation counter and the beacon
		// rate-limit counters (`rvp_insights_*`).
		// Search & SEO: OAuth pending marker, URL-miss cache, IndexNow retry
		// counter (`rvp_seo_*`).
		// Content Health: overlap scan cache (`rvp_health_*`).
		// Plus the social card warm-up throttle (`rvp_card_warm_*`).
		foreach ( array( 'rvp_mcp_', 'rvp_ai_', 'rvp_insights_', 'rvp_seo_', 'rvp_health_', 'rvp_card_' ) as $prefix ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
					$wpdb->esc_like( '_transient_' . $prefix ) . '%',
					$wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%'
				)
			);
		}

		// Past Assistant chats: one option per user (`rvp_ai_chats_{user}`).
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'rvp_ai_chats_' ) . '%'
			)
		);
	}

	/**
	 * Delete the plugin's per-user state (`rvp_*` / `wpar_*` user meta, such
	 * as the social health notice dismissal). The usermeta table is
	 * network-wide on multisite.
	 *
	 * @since 2.1.2
	 */
	public static function remove_user_meta() {
		global $wpdb;

		$user_where = $wpdb->prepare(
			'WHERE meta_key LIKE %s OR meta_key LIKE %s',
			$wpdb->esc_like( 'rvp_' ) . '%',
			$wpdb->esc_like( 'wpar_' ) . '%'
		);
		$wpdb->query( "DELETE FROM {$wpdb->usermeta} {$user_where}" ); // phpcs:ignore
	}

	/**
	 * Remove all plugin data for the current site: options, transients, post
	 * and user metas, legacy posts, the plugin's tables and legacy caps.
	 *
	 * @since 2.1.2 Added the `$user_meta` parameter.
	 *
	 * @param bool $user_meta Optional. Also remove the plugin's user meta. The
	 *                        usermeta table is shared by every site of a
	 *                        network. Default true.
	 */
	public static function remove_options( $user_meta = true ) {
		global $wpdb;

		foreach ( self::get_options() as $option ) {
			delete_option( $option );
		}

		// Delete state transients set by the plugin (includes the Tumblr temp OAuth token).
		self::remove_transients();

		// Delete post meta (prefix anchored, so other plugins' metas stay untouched).
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE " . self::post_meta_condition() ); // phpcs:ignore

		if ( $user_meta ) {
			self::remove_user_meta();
		}

		// Delete the legacy post types. Not licence-gated: a free build (or a
		// premium one whose licence lapsed) inherits these rows from 1.x / Pro
		// and must still clean them up.
		foreach ( self::LEGACY_POST_TYPES as $post_type ) {
			$post_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", $post_type ) );
			if ( empty( $post_ids ) ) {
				continue;
			}

			$post_ids_placeholders = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ( $post_ids_placeholders )", $post_ids ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ( $post_ids_placeholders )", $post_ids ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE ID IN ( $post_ids_placeholders )", $post_ids ) );
			// phpcs:enable
		}

		// Drop the plugin's own tables.
		foreach ( self::TABLES as $table ) {
			self::drop_table( $wpdb->prefix . $table );
		}

		// Remove the generated social image cards (uploads/revivepress-cards).
		// Inlined: the card class is premium-only.
		self::remove_social_cards();

		// Remove the capabilities of the post types removed in 2.0.
		self::remove_legacy_caps();

		// Clear any cached data that has been removed.
		wp_cache_flush();
	}

	/**
	 * Delete the social image card folder and its files.
	 */
	private static function remove_social_cards() {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) ) {
			return;
		}

		$dir = untrailingslashit( (string) $uploads['basedir'] ) . '/revivepress-cards';
		if ( ! is_dir( $dir ) ) {
			return;
		}

		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}

		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Remove the capabilities of the post types removed in 2.0.
	 *
	 * Uninstall ships in the free build; the premium Core\Premium\Capabilities
	 * calls this too, on activation, deactivation and once after upgrading.
	 */
	public static function remove_legacy_caps() {
		$caps = array();

		foreach ( self::LEGACY_POST_TYPES as $singular ) {
			$plural = $singular . 's';
			$caps   = array_merge( $caps, array(
				"edit_$singular", "read_$singular", "delete_$singular",
				"edit_$plural", "edit_others_$plural", "publish_$plural",
				"read_private_$plural", "delete_$plural", "delete_private_$plural",
				"delete_published_$plural", "delete_others_$plural",
				"edit_private_$plural", "edit_published_$plural",
			) );
		}

		foreach ( wp_roles()->roles as $role_name => $role_info ) {
			$role = get_role( $role_name );
			if ( ! $role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}

	/**
	 * Let WordPress drop the plugin's tables with a deleted network site.
	 *
	 * @since 2.1.3
	 *
	 * @param string[] $tables Tables to drop.
	 *
	 * @return string[]
	 */
	public static function site_tables( $tables ) {
		global $wpdb;

		foreach ( self::TABLES as $table ) {
			$tables[] = $wpdb->prefix . $table;
		}

		return $tables;
	}
}
