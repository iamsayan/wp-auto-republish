<?php
/**
 * The Logger.
 *
 * @since      1.5.8
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Logger trait.
 *
 * A dispatcher, not a writer. It normalises the historical argument shapes and
 * fires `revivepress/log`; the store that subscribes to that action lives in
 * Core/Premium and ships only in the premium build, so in a free install the
 * event goes nowhere.
 *
 * This trait CANNOT move into a premium-only directory with the store: five
 * free-build classes consume it with `use Logger;` — Core\Rules\RuleEngine,
 * Engine\Runner, Engine\Reconciler, Engine\StrategyUpdate and
 * Engine\Schedule\Manager — and a missing trait is a fatal error at class
 * definition, not a soft failure. Keeping the dispatcher here and moving only
 * the writer gives the same entitlement boundary without that risk, and is why
 * nothing below touches the licence or the logging settings.
 */
trait Logger {

    // Pulled in here rather than assumed on the consuming class, so the
    // dispatch helper is guaranteed present wherever this trait lands. Every
    // current consumer also uses Hooker directly; PHP flattens the duplicate
    // path without a collision.
    use Hooker;

    /**
     * Log an event.
     *
     * Legacy entry point: kept signature-compatible with every existing call
     * site. Failures never propagate — logging must not break republishing,
     * cloning, scheduling, email or social sharing.
     *
     * @param int   $post_id Post ID
     * @param array $args    Log arguments
     */
    protected function log( $post_id, $args ) {
        try {
            $defaults = array(
                'action'    => 'republish',
                'status'    => true,
                'info'      => '',
                'timestamp' => current_time( 'mysql' ),
                'context'   => null,
                'rule_id'   => 0,
            );
            if ( is_array( $args ) ) {
                $args = wp_parse_args( $args, $defaults );
            } else {
                $defaults['action'] = (string) $args;
                $args               = $defaults;
            }

            $post = \get_post( $post_id );
            if ( ! $post ) {
                return;
            }

            $entry = array(
                // Resolved to a LogStore level constant by the subscriber; the
                // free build has no such class, so the raw flag travels here.
                'status'    => (bool) $args['status'],
                'event'     => $args['action'],
                'post_id'   => (int) $post_id,
                'post_type' => get_post_type( $post_id ),
                'message'   => (string) $args['info'],
                'context'   => is_array( $args['context'] ) ? $args['context'] : null,
                'user_id'   => \get_current_user_id(),
            );

            // The rule behind the event: an explicit id, else a `rule:{id}`
            // scheduling source. Without it the log's rule filter matched
            // nothing, because no writer ever set the column.
            $rule_id = (int) $args['rule_id'];
            if ( ! $rule_id && isset( $args['source'] ) && 0 === strpos( (string) $args['source'], 'rule:' ) ) {
                $rule_id = (int) substr( (string) $args['source'], 5 );
            }
            if ( $rule_id > 0 ) {
                $entry['rule_id'] = $rule_id;
            }

            if ( ! empty( $args['timestamp'] ) && is_numeric( $args['timestamp'] ) === false ) {
                $local                   = strtotime( (string) $args['timestamp'] );
                $entry['created_at']     = false !== $local ? $local : null;
                // DST-aware: the offset in force at that moment, not today's.
                $entry['created_at_gmt'] = false !== $local ? \RevivePress\Engine\Clock::local_to_utc( gmdate( 'Y-m-d H:i:s', $local ) ) : null;
            }

            $this->do_action( 'log', $entry );
        } catch ( \Throwable $e ) {
            return;
        }
    }
}
