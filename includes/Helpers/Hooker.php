<?php
/**
 * The Hooker.
 *
 * @since      1.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Hooker trait: hook helpers bound to `$this`, and `revivepress/`-prefixed
 * action/filter dispatch.
 */
trait Hooker {

	/**
	 * Hooks a function on to a specific action
	 *
	 * @param string   $tag             The name of the action to which the $function_to_add is hooked.
	 * @param callable $function_to_add The name of the function you wish to be called.
	 * @param int      $priority        Optional. Used to specify the order in which the functions
	 *                                  associated with a particular action are executed. Default 10.
	 *                                  Lower numbers correspond with earlier execution,
	 *                                  and functions with the same priority are executed
	 *                                  in the order in which they were added to the action.
	 * @param int      $accepted_args   Optional. The number of arguments the function accepts. Default 1.
	 * @return true    Will always return true.
	 */
	protected function action( $tag, $function_to_add, $priority = 10, $accepted_args = 1 ) {
		return \add_action( $tag, array( $this, $function_to_add ), $priority, $accepted_args );
	}

	/**
	 * Hook a function or method to a specific filter action
	 *
	 * @param string   $tag             The name of the filter to hook the $function_to_add callback to.
	 * @param callable $function_to_add The callback to be run when the filter is applied.
	 * @param int      $priority        Optional. Used to specify the order in which the functions
	 *                                  associated with a particular action are executed. Default 10.
	 *                                  Lower numbers correspond with earlier execution,
	 *                                  and functions with the same priority are executed
	 *                                  in the order in which they were added to the action.
	 * @param int      $accepted_args   Optional. The number of arguments the function accepts. Default 1.
	 * @return true    Will always return true.
	 */
	protected function filter( $tag, $function_to_add, $priority = 10, $accepted_args = 1 ) {
		return \add_filter( $tag, array( $this, $function_to_add ), $priority, $accepted_args );
	}

	/**
	 * Removes a function from a specified action hook
	 *
	 * @param string   $tag                The action hook to which the function to be removed is hooked.
	 * @param callable $function_to_remove The name of the function which should be removed.
	 * @param int      $priority           Optional. The priority of the function. Default 10.
	 * @return bool Whether the function is removed.
	 */
	protected function remove_action( $tag, $function_to_remove, $priority = 10 ) {
		return \remove_action( $tag, array( $this, $function_to_remove ), $priority );
	}

	/**
	 * Removes a function from a specified filter hook
	 *
	 * @param string   $tag                The filter hook to which the function to be removed is hooked.
	 * @param callable $function_to_remove The name of the function which should be removed.
	 * @param int      $priority           Optional. The priority of the function. Default 10.
	 * @return bool    Whether the function existed before it was removed.
	 */
	protected function remove_filter( $tag, $function_to_remove, $priority = 10 ) {
		return \remove_filter( $tag, array( $this, $function_to_remove ), $priority );
	}

	/**
	 * Fire a `revivepress/{$tag}` action.
	 *
	 * Static, so static methods can use it too: `self::do_action( 'name', … )`.
	 * `$this->do_action()` keeps working.
	 *
	 * @param mixed ...$args The action name without the prefix, then the
	 *                       arguments passed to the callbacks.
	 */
	protected static function do_action( ...$args ) {
		if ( empty( $args[0] ) ) {
			return;
		}

		\do_action_ref_array( 'revivepress/' . $args[0], \array_slice( $args, 1 ) );
	}

	/**
	 * Apply a `revivepress/{$tag}` filter.
	 *
	 * Static, so static methods can use it too: `self::do_filter( 'name', … )`.
	 *
	 * @param mixed ...$args The filter name without the prefix, the value to
	 *                       filter, then any extra arguments.
	 * @return mixed The filtered value, or null when no name is given.
	 */
	public static function do_filter( ...$args ) {
		if ( empty( $args[0] ) ) {
			return;
		}

		return \apply_filters_ref_array( 'revivepress/' . $args[0], \array_slice( $args, 1 ) );
	}
}
