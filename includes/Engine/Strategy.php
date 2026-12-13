<?php
/**
 * Republish strategy contract.
 *
 * A strategy performs the actual post mutation (re-date, clone, or
 * rewrite-replace) and nothing else: no state, no events, no retries.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Strategy interface.
 */
interface Strategy {

	/**
	 * Execute the republish operation.
	 *
	 * @param int   $post_id Source post ID.
	 * @param array $ctx     Context: run_at_utc (int), scheduled (bool for
	 *                       clone), original_id (int for rewrite).
	 *
	 * @return int|\WP_Error Affected post ID on success, WP_Error on failure.
	 *                       The code 'revivepress_ineligible' marks a
	 *                       validation failure (no retry, released idle);
	 *                       every other code is treated as an execution
	 *                       failure (logged + backoff retry).
	 */
	public function execute( $post_id, array $ctx );
}
