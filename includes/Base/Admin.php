<?php
/**
 * Admin customizations.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Base
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Base;

use RevivePress\Helpers\Hooker;
use RevivePress\Base\BaseController;
use RevivePress\Engine\Scheduler;
use RevivePress\Pages\Tasks\View as TasksView;

defined( 'ABSPATH' ) || exit;

/**
 * Admin class.
 */
class Admin extends BaseController
{
	use Hooker;

	/**
	 * Slug of the Scheduled Tasks screen.
	 *
	 * @since 2.1.3
	 */
	const TASKS_PAGE = 'revivepress-scheduled-tasks';

	/**
	 * Register hooks.
	 */
	public function register() {
		$this->action( "plugin_action_links_{$this->plugin}", 'settings_link', 10, 1 );
		$this->action( 'admin_menu', 'menu_items', 99 );
		$this->filter( 'submenu_file', 'tasks_menu_link', 99 );
		$this->action( 'plugin_row_meta', 'meta_links', 10, 2 );
		$this->action( 'admin_footer_text', 'admin_footer', 999 );
		$this->filter( 'action_scheduler_pastdue_actions_check_pre', 'as_exclude_pastdue_actions' );
	}

	/**
	 * Prepend a Settings link to the plugin's row on the Plugins screen.
	 *
	 * @param array $links Action links.
	 * @return array
	 */
	public function settings_link( $links ) {
		$settings = array(
			'<a href="' . admin_url( 'admin.php?page=revivepress-settings' ) . '">' . __( 'Settings', 'wp-auto-republish' ) . '</a>',
		);
		return array_merge( $settings, $links );
	}

	/**
	 * Add the RevivePress > Scheduled Tasks submenu (Action Scheduler's admin
	 * view with only our tasks) and, by default, hide Action Scheduler's own Tools menu item.
	 */
	public function menu_items() {
		$manage_options_cap = $this->do_filter( 'manage_options_capability', 'manage_options' );

		// Add custom Action Schedular page.
		if ( class_exists( 'ActionScheduler_AdminView' ) ) {
			$as = new TasksView();
			$hook_suffix = add_submenu_page(
				'revivepress',
				__( 'Scheduled Tasks', 'wp-auto-republish' ),
				__( 'Scheduled Tasks', 'wp-auto-republish' ),
				$manage_options_cap,
				self::TASKS_PAGE,
				array( $as, 'render_admin_ui' )
			);
			add_action( 'load-' . $hook_suffix , array( $as, 'process_admin_ui' ) );
		}

		// Filter to redefine that RevivePress > Scheduled Tasks menu item.
		if ( $this->do_filter( 'tasks_admin_hide_as_menu', true ) ) {
			remove_submenu_page( 'tools.php', 'action-scheduler' );
		}
	}

	/**
	 * Open the Scheduled Tasks menu item on the pending tasks. Unfiltered, the
	 * list starts with the oldest finished ones.
	 *
	 * Runs right before the menu is printed: WordPress has already used the
	 * plain page slug to find the screen and check access to it.
	 *
	 * @since 2.1.3
	 *
	 * @param string|null $submenu_file Submenu item to highlight.
	 * @return string|null
	 */
	public function tasks_menu_link( $submenu_file ) {
		global $submenu, $plugin_page;

		if ( empty( $submenu['revivepress'] ) || ! is_array( $submenu['revivepress'] ) ) {
			return $submenu_file;
		}

		foreach ( $submenu['revivepress'] as $key => $item ) {
			if ( isset( $item[2] ) && self::TASKS_PAGE === $item[2] ) {
				$link = 'admin.php?page=' . self::TASKS_PAGE . '&amp;status=pending';

				$submenu['revivepress'][ $key ][2] = $link; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

				return self::TASKS_PAGE === $plugin_page ? $link : $submenu_file;
			}
		}

		return $submenu_file;
	}

	/**
	 * Add a Documentation link to the plugin's row meta.
	 *
	 * @param array  $links Row meta links.
	 * @param string $file  Plugin basename of the row.
	 * @return array
	 */
	public function meta_links( $links, $file ) {
		if ( $this->plugin === $file ) { // only for this plugin
			$links[] = '<a href="' . esc_url( \RevivePress\Helpers\Docs::url( '', 'plugin_page' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Documentation', 'wp-auto-republish' ) . '</a>';
		}
		return $links;
	}

	/**
	 * Replace the admin footer text on the plugin's main screen.
	 *
	 * @param string $content Footer text.
	 * @return string
	 */
	public function admin_footer( $content ) {
		$current_screen = get_current_screen();
		if ( $current_screen && 'toplevel_page_revivepress' === $current_screen->id ) {
			$content = __( 'Thank you for using', 'wp-auto-republish' ) . ' <a href="' . esc_url( add_query_arg( \RevivePress\Helpers\Docs::utm( 'admin-footer' ), 'https://wprevivepress.com/' ) ) . '" target="_blank" style="font-weight: 500;">RevivePress</a>';
			$content .= ' &bull; <a href="https://wordpress.org/support/plugin/wp-auto-republish/reviews/?filter=5#new-post" target="_blank" style="font-weight: 500;">' . __( 'Rate it', 'wp-auto-republish' ) . '</a> (<span style="color:#ffa000;">★★★★★</span>) ' . esc_html__( 'on WordPress.org, if you like this plugin.', 'wp-auto-republish' );
			$content = '<span>' . $content . '</span>';
		}
		return $content;
	}

	/**
	 * Action Scheduler: exclude our actions from the past-due checker.
	 * Since this is a *_pre hook, it replaces the original checker.
	 *
	 * We first do the same check as what ActionScheduler_AdminView->check_pastdue_actions() does,
	 * but then we also count how many of those past-due actions are ours.
	 *
	 * Action Scheduler returns early (no notice) on ANY non-null value from
	 * this filter, so a bool cannot ask for the notice: when other plugins'
	 * past-due actions warrant it, return null to let the default check run
	 * and print it.
	 *
	 * @param null $null Null value.
	 * @return false|null False to suppress the notice, null to show it.
	 */
	public function as_exclude_pastdue_actions( $null ) {
		$query_args = array(
			'date'     => as_get_datetime_object( time() - DAY_IN_SECONDS ),
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		);

		$store               = \ActionScheduler_Store::instance();
		$num_pastdue_actions = (int) $store->query_actions( $query_args, 'count' );

		if ( 0 !== $num_pastdue_actions ) {
			$query_args['group']  = Scheduler::GROUP;
			$num_pastdue_actions -= (int) $store->query_actions( $query_args, 'count' );

			$num_pastdue_actions = max( 0, $num_pastdue_actions );
		}

		$threshold_seconds = (int) apply_filters( 'action_scheduler_pastdue_actions_seconds', DAY_IN_SECONDS );
		$threshhold_min    = (int) apply_filters( 'action_scheduler_pastdue_actions_min', 1 );

		$check = ( $num_pastdue_actions >= $threshhold_min );
		return apply_filters( 'action_scheduler_pastdue_actions_check', $check, $num_pastdue_actions, $threshold_seconds, $threshhold_min ) ? null : false;
	}
}