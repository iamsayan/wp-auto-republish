<?php
/**
 * External Functions.
 *
 * @since      1.3.2
 * @package    RevivePress
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

if ( ! function_exists( 'revivepress_republish_post' ) ) {
	/**
	 * Call the republish function directly.
	 *
	 * Runs the post through the durable engine synchronously, which performs the
	 * republish and fires the usual `revivepress/republished` side effects
	 * (logging, email, social, cache).
	 *
	 * @since 1.3.2
	 *
	 * @param int   $post_id Post ID.
	 * @param array $args    {
	 *     Optional. Republish args.
	 *
	 *     @type string $method 'republish' (default) or 'clone' (premium only).
	 *     @type bool   $single Deprecated: the engine derives the publish time itself.
	 * }
	 * @return int|WP_Error|null Affected post ID, error, or null when unavailable.
	 */
	function revivepress_republish_post( $post_id, $args = array() ) {
		$post = get_post( absint( $post_id ) );

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$defaults = array(
			'method' => 'republish',
			'single' => false,
		);
		$args     = wp_parse_args( $args, $defaults );

		// Map the public `method` argument onto an engine strategy. Cloning
		// stays premium-only, exactly as before; the engine downgrades to a
		// repost by itself when the clone strategy is not available.
		$kind = ( 'clone' === $args['method'] ) ? 'clone' : 'repost';

		$coordinator = \RevivePress\Engine\Coordinator::instance();
		if ( ! $coordinator ) {
			return; // Called before the plugin booted.
		}

		return $coordinator->runner()->run_now( $post->ID, $kind );
	}
}