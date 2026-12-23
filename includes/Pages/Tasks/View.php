<?php
/**
 * RevivePress > Scheduled Tasks: Action Scheduler's screen with only
 * RevivePress' tasks.
 *
 * @since      2.1.3
 * @package    RevivePress
 * @subpackage RevivePress\Pages
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Pages\Tasks;

defined( 'ABSPATH' ) || exit;

/**
 * View class.
 */
class View extends \ActionScheduler_AdminView {

	/**
	 * Get the list table and process any requested actions.
	 *
	 * @return \ActionScheduler_ListTable
	 */
	protected function get_list_table() {
		// On a new site, Action Scheduler uses its hybrid store until its own
		// migration has finished; it saves new actions in the same tables.
		// Another data store may not work like these: show all tasks.
		if ( ! in_array( get_class( \ActionScheduler::store() ), array( 'ActionScheduler_DBStore', 'ActionScheduler_HybridStore' ), true ) ) {
			return parent::get_list_table();
		}

		if ( null === $this->list_table ) {
			$this->list_table = new \ActionScheduler_ListTable( new Store(), \ActionScheduler::logger(), \ActionScheduler::runner() );
			$this->list_table->process_actions();
		}

		return $this->list_table;
	}
}
