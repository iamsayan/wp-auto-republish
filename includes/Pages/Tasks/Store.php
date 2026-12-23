<?php
/**
 * Action Scheduler data store that only finds RevivePress' tasks.
 *
 * @since      2.1.3
 * @package    RevivePress
 * @subpackage RevivePress\Pages
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Pages\Tasks;

use RevivePress\Engine\Scheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Store class. Used by the Scheduled Tasks list only: the queue runner and
 * the `as_*` functions keep using Action Scheduler's own store.
 */
class Store extends \ActionScheduler_DBStore {

	/**
	 * Query for the action count or list of action IDs of RevivePress' group.
	 *
	 * @param array  $query      Query filtering options.
	 * @param string $query_type Whether to select or count the actions.
	 *
	 * @return string|array|null
	 */
	public function query_actions( $query = array(), $query_type = 'select' ) {
		$query['group'] = Scheduler::GROUP;

		return parent::query_actions( $query, $query_type );
	}

	/**
	 * Number of RevivePress' tasks by status, for the links above the list.
	 *
	 * @return array
	 */
	public function action_counts() {
		$counts = array();

		foreach ( array_keys( $this->get_status_labels() ) as $status ) {
			$count = (int) $this->query_actions( array( 'status' => $status ), 'count' );
			if ( $count > 0 ) {
				$counts[ $status ] = $count;
			}
		}

		return $counts;
	}
}
