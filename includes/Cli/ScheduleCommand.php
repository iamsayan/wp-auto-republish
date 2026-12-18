<?php
/**
 * WP-CLI: `wp revivepress schedule`.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Cli
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Cli;

use WP_CLI;
use WP_CLI\Utils;
use RevivePress\AI\Abilities\Helpers;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Engine\ScheduleStore;

defined( 'ABSPATH' ) || exit;

/**
 * Inspects the republish schedule (the engine's schedule rows).
 *
 * ## EXAMPLES
 *
 *     # Upcoming republishes and rule runs, soonest first.
 *     $ wp revivepress schedule list
 */
class ScheduleCommand extends Command {

	/**
	 * Every state a row can have.
	 *
	 * @var string[]
	 */
	const STATES = array(
		ScheduleStore::ACTIVE,
		ScheduleStore::QUEUED,
		ScheduleStore::RUNNING,
		ScheduleStore::IDLE,
		ScheduleStore::PAUSED,
		ScheduleStore::FAILED,
	);

	/**
	 * Lists scheduled republishes and rule runs, soonest first.
	 *
	 * Reads the schedule rows; changes nothing.
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : Posts, rules or both.
	 * ---
	 * default: all
	 * options:
	 *   - all
	 *   - post
	 *   - rule
	 * ---
	 *
	 * [--state=<states>]
	 * : Comma-separated states: active, queued, running, idle, paused, failed. Default: the pending ones (active, queued, running).
	 *
	 * [--rule=<id>]
	 * : Only posts queued by this rule (and the rule's own row).
	 *
	 * [--limit=<number>]
	 * : Most rows to show in all, soonest first (with --type=all, across rules and posts together).
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields. Available: type, id, title, state, run_at, source, attempt, runs, last_run.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress schedule list --type=post --rule=3
	 *     $ wp revivepress schedule list --state=failed --format=json
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function list_( $args, $assoc_args ) {
		$type   = Utils\get_flag_value( $assoc_args, 'type', 'all' );
		$limit  = \max( 1, \absint( Utils\get_flag_value( $assoc_args, 'limit', 100 ) ) );
		$rule   = isset( $assoc_args['rule'] ) ? \absint( $assoc_args['rule'] ) : 0;
		$states = array( ScheduleStore::ACTIVE, ScheduleStore::QUEUED, ScheduleStore::RUNNING );

		if ( ! \in_array( $type, array( 'all', 'post', 'rule' ), true ) ) {
			WP_CLI::error( '--type must be all, post or rule.' );
		}

		if ( isset( $assoc_args['rule'] ) && ! $rule ) {
			WP_CLI::error( '--rule must be a rule ID.' );
		}

		if ( isset( $assoc_args['state'] ) ) {
			$states  = \array_filter( \array_map( 'trim', \explode( ',', \strtolower( (string) $assoc_args['state'] ) ) ) );
			$unknown = \array_diff( $states, self::STATES );

			if ( empty( $states ) || $unknown ) {
				WP_CLI::error( \sprintf( 'Unknown state "%s". Use: %s.', \implode( ',', $unknown ), \implode( ', ', self::STATES ) ) );
			}
		}

		// The rule and source filters and the soonest-first order are applied
		// in SQL before the limit, so --limit never cuts off the rows asked for.
		$rows = array();
		foreach ( 'all' === $type ? array( 'rule', 'post' ) : array( $type ) as $object_type ) {
			if ( $rule && 'rule' === $object_type ) {
				$own = ScheduleStore::row( 'rule', $rule );
				if ( $own && \in_array( $own['state'], $states, true ) ) {
					$rows[] = $own;
				}
				continue;
			}

			$rows = \array_merge( $rows, ScheduleStore::list_rows( $object_type, $states, $limit, $rule ? 'rule:' . $rule : '' ) );
		}

		// Soonest first; rows without a run time last.
		\usort( $rows, function ( $a, $b ) {
			$x = (int) $a['run_at_gmt'] > 0 ? (int) $a['run_at_gmt'] : PHP_INT_MAX;
			$y = (int) $b['run_at_gmt'] > 0 ? (int) $b['run_at_gmt'] : PHP_INT_MAX;

			return $x === $y ? (int) $a['schedule_id'] - (int) $b['schedule_id'] : ( $x < $y ? -1 : 1 );
		} );

		// Each type was fetched up to --limit rows in the same order, so the
		// soonest --limit of the merged list are exact: --limit caps the
		// combined list, not each type.
		$rows = \array_slice( $rows, 0, $limit );

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = self::row_item( $row );
		}

		self::output( $assoc_args, $items, array( 'type', 'id', 'title', 'state', 'run_at', 'source', 'attempt' ) );
	}

	/**
	 * One schedule row as an output row.
	 *
	 * @param array $row ScheduleStore row.
	 *
	 * @return array
	 */
	private static function row_item( array $row ) {
		$id    = (int) $row['object_id'];
		$title = '';

		if ( 'post' === $row['object_type'] ) {
			$post  = \get_post( $id );
			$title = $post ? self::title( $post ) : '(deleted)';
		} else {
			$rule  = RuleStore::get( $id );
			$title = $rule ? (string) $rule['name'] : '(deleted)';
		}

		$source = Helpers::source_info( $row['source'] );
		$label  = $source['kind'];

		if ( 'rule' === $source['kind'] && ! empty( $source['rule_id'] ) ) {
			$label = \sprintf( 'rule %d', $source['rule_id'] ) . ( null !== $source['rule_name'] ? ' (' . $source['rule_name'] . ')' : '' );
		}

		return array(
			'type'     => (string) $row['object_type'],
			'id'       => $id,
			'title'    => $title,
			'state'    => (string) $row['state'],
			'run_at'   => self::date( $row['run_at_gmt'] ),
			'source'   => $label,
			'attempt'  => (int) $row['attempt'],
			'runs'     => (int) $row['occurrences'],
			'last_run' => self::date( $row['last_run_gmt'] ),
		);
	}
}
