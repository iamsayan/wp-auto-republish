<?php
/**
 * WP-CLI: `wp revivepress` (Content Health, undo, reconcile).
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Cli
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Cli;

use WP_CLI;
use WP_CLI\Utils;
use RevivePress\Core\Restore;
use RevivePress\Engine\Coordinator;
use RevivePress\Pages\ContentHealth;
use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Manages RevivePress: Republish Rules, the republish schedule, Content Health and undo.
 *
 * ## EXAMPLES
 *
 *     # Content Health counts.
 *     $ wp revivepress health
 *
 *     # Undo the last republish of post 123.
 *     $ wp revivepress undo 123
 *
 *     # Upcoming republishes.
 *     $ wp revivepress schedule list
 */
class RootCommand extends Command {

	use Hooker;

	/**
	 * Accepted --stale-after values => days.
	 *
	 * @var array
	 */
	const AGES = array(
		'3m'  => 90,
		'90'  => 90,
		'6m'  => 180,
		'180' => 180,
		'12m' => 365,
		'1y'  => 365,
		'365' => 365,
	);

	/**
	 * Shows Content Health: how much published content has not been updated in a while.
	 *
	 * Counts posts per age band (Aging, Stale, Very stale) like the Content Health screen, plus posts with a republish
	 * that can be undone and posts excluded from republishing. Posts excluded from republishing are not counted as stale.
	 *
	 * ## OPTIONS
	 *
	 * [--stale-after=<age>]
	 * : "Not updated for" age: 3m (90 days), 6m (180 days) or 1y (365 days). Default: the screen's default, 6 months.
	 *
	 * [--post-type=<post-type>]
	 * : Only this post type. Default: every post type RevivePress handles.
	 *
	 * [--list]
	 * : List the stale posts, oldest update first, instead of the counts.
	 *
	 * [--band=<band>]
	 * : With --list: only this band.
	 * ---
	 * options:
	 *   - aging
	 *   - stale
	 *   - old
	 * ---
	 *
	 * [--limit=<number>]
	 * : With --list: maximum posts.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--fields=<fields>]
	 * : With --list: comma-separated fields. Available: ID, title, post_type, band, published, modified.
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
	 *   - ids
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress health
	 *     $ wp revivepress health --stale-after=1y --format=json
	 *     $ wp revivepress health --list --band=old --limit=50
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function health( $args, $assoc_args ) {
		$age = 180;

		if ( isset( $assoc_args['stale-after'] ) ) {
			$key = \strtolower( (string) $assoc_args['stale-after'] );

			if ( ! isset( self::AGES[ $key ] ) ) {
				WP_CLI::error( '--stale-after must be 3m, 6m or 1y (or 90, 180, 365 days).' );
			}

			$age = self::AGES[ $key ];
		} else {
			// Same default as the screen (filter `revivepress/health/default_age`).
			$age = (int) $this->do_filter( 'health/default_age', 180 );
			$age = \in_array( $age, ContentHealth::AGES, true ) ? $age : 180;
		}

		$type   = isset( $assoc_args['post-type'] ) ? \sanitize_key( (string) $assoc_args['post-type'] ) : '';
		$health = ContentHealth::with_filters( array(
			'age'              => $age,
			'post_type_filter' => $type,
			'band'             => isset( $assoc_args['band'] ) ? \sanitize_key( (string) $assoc_args['band'] ) : '',
		) );
		$types  = $health->get_post_types( true );

		if ( '' !== $type && ! \in_array( $type, $types, true ) ) {
			WP_CLI::error( \sprintf( 'RevivePress does not handle the post type "%s". Use one of: %s.', $type, \implode( ', ', $types ) ) );
		}

		if ( Utils\get_flag_value( $assoc_args, 'list', false ) ) {
			$this->health_list( $health, $assoc_args );
		} else {
			$this->health_counts( $health, $assoc_args, $age );
		}
	}

	/**
	 * Undoes the last republish of one or more posts.
	 *
	 * Puts the publish date back to what it was before the last republish, as long as the post still has the date
	 * that republish gave it. Premium also undoes the AI refresh made during that republish. Only the last republish
	 * can be undone.
	 *
	 * ## OPTIONS
	 *
	 * <post-id>...
	 * : Post IDs.
	 *
	 * [--dry-run]
	 * : Show what would be restored without changing anything.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress undo 123 --dry-run
	 *     $ wp revivepress undo 123 456 --yes
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function undo( $args, $assoc_args ) {
		$ids     = self::ids( $args );
		$dry_run = (bool) Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$ready   = array();
		$failed  = 0;

		foreach ( $ids as $post_id ) {
			$check = Restore::check( $post_id );

			if ( \is_wp_error( $check ) ) {
				WP_CLI::warning( \sprintf( 'Post %d: %s', $post_id, self::message( $check ) ) );
				++$failed;
				continue;
			}

			$post = \get_post( $post_id );
			WP_CLI::log( \sprintf( 'Post %d "%s":', $post_id, self::title( $post ) ) );

			foreach ( Restore::preview( $post_id ) as $line ) {
				WP_CLI::log( '  - ' . \html_entity_decode( \wp_strip_all_tags( (string) $line ), ENT_QUOTES, 'UTF-8' ) );
			}

			$ready[] = $post_id;
		}

		if ( $dry_run ) {
			if ( $failed ) {
				WP_CLI::error( \sprintf( 'Dry run: %d of %d post(s) cannot be undone. Nothing was changed.', $failed, \count( $ids ) ) );
			}

			WP_CLI::success( \sprintf( 'Dry run: %d post(s) can be undone. Nothing was changed.', \count( $ready ) ) );
			return;
		}

		if ( $ready ) {
			WP_CLI::confirm( \sprintf( 'Undo the last republish of %d post(s)?', \count( $ready ) ), $assoc_args );
		}

		$restore = new Restore();

		foreach ( $ready as $post_id ) {
			$result = $restore->restore( $post_id );

			if ( \is_wp_error( $result ) ) {
				WP_CLI::warning( \sprintf( 'Post %d: %s', $post_id, self::message( $result ) ) );
				++$failed;
				continue;
			}

			WP_CLI::log( \sprintf( 'Post %d: republish undone.', $post_id ) );
		}

		Utils\report_batch_operation_results( 'post', 'restore', \count( $ids ), \count( $ids ) - $failed, $failed );
	}

	/**
	 * Runs one reconciliation pass of the scheduling engine now.
	 *
	 * The same pass the background tick runs every few minutes: recovers runs that crashed, catches up overdue
	 * schedules, recreates lost background actions and prunes finished rows. Safe to run at any time.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress reconcile
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function reconcile( $args, $assoc_args ) {
		$coordinator = Coordinator::instance();

		if ( ! $coordinator instanceof Coordinator ) {
			WP_CLI::error( 'The RevivePress engine is not loaded.' );
		}

		if ( ! Coordinator::v2_enabled() ) {
			WP_CLI::error( 'The data migration from RevivePress 1.x is still running; it owns the engine until it finishes. Try again later.' );
		}

		if ( ! $coordinator->tick() ) {
			WP_CLI::error( 'Another engine cycle is running. Try again in a few minutes.' );
		}

		WP_CLI::success( 'Reconciliation pass finished.' );
	}

	/**
	 * Print the Content Health counts.
	 *
	 * @param ContentHealth $health     Content Health.
	 * @param array         $assoc_args Associative args.
	 * @param int           $age        "Not updated for" days.
	 *
	 * @return void
	 */
	private function health_counts( ContentHealth $health, array $assoc_args, $age ) {
		$bands  = $health->bands();
		$counts = $health->band_counts();
		$views  = array();

		foreach ( array( 'republished', 'excluded' ) as $view ) {
			$query          = new \WP_Query( \array_merge( $health->query_args( $view ), array( 'fields' => 'ids', 'posts_per_page' => 1, 'no_found_rows' => false ) ) );
			$views[ $view ] = (int) $query->found_posts;
		}

		$data = array(
			'stale_after_days' => (int) $age,
			'post_types'       => \implode( ',', $health->post_types() ),
			'published'        => $counts['all'],
			'aging'            => $counts['aging'],
			'stale'            => $counts['stale'],
			'very_stale'       => $counts['old'],
			'total_stale'      => $counts['aging'] + $counts['stale'] + $counts['old'],
			'newly_stale_7d'   => $health->newly_stale( 7 ),
			'undoable'         => $views['republished'],
			'excluded'         => $views['excluded'],
		);

		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( 'table' !== $format ) {
			if ( \in_array( $format, array( 'ids', 'count' ), true ) ) {
				WP_CLI::error( '--format=ids and --format=count need --list.' );
			}

			if ( 'csv' === $format ) {
				Utils\format_items( 'csv', array( $data ), \array_keys( $data ) );
				return;
			}

			WP_CLI::print_value( $data, array( 'format' => $format ) );
			return;
		}

		$labels = array(
			'aging'      => $bands['aging'],
			'stale'      => $bands['stale'],
			'very_stale' => $bands['old'],
		);

		$rows = array();
		foreach ( $labels as $key => $band ) {
			$rows[] = array(
				'Item'  => \sprintf( '%s (not updated for %s)', $band['label'], \html_entity_decode( $band['range'], ENT_QUOTES, 'UTF-8' ) ),
				'Posts' => $data[ $key ],
			);
		}

		$rows[] = array( 'Item' => 'Total stale', 'Posts' => $data['total_stale'] );
		$rows[] = array( 'Item' => 'Turned stale in the last 7 days', 'Posts' => $data['newly_stale_7d'] );
		$rows[] = array( 'Item' => 'Republished (can be undone)', 'Posts' => $data['undoable'] );
		$rows[] = array( 'Item' => 'Excluded from republishing', 'Posts' => $data['excluded'] );
		$rows[] = array( 'Item' => 'Published, not excluded', 'Posts' => $data['published'] );

		WP_CLI::log( \sprintf( 'Content Health for %s, not updated for %s or more:', $data['post_types'], $health->duration( $age ) ) );
		Utils\format_items( 'table', $rows, array( 'Item', 'Posts' ) );
	}

	/**
	 * Print the stale posts.
	 *
	 * @param ContentHealth $health     Content Health.
	 * @param array         $assoc_args Associative args.
	 *
	 * @return void
	 */
	private function health_list( ContentHealth $health, array $assoc_args ) {
		$limit = \max( 1, \absint( Utils\get_flag_value( $assoc_args, 'limit', 20 ) ) );
		$query = new \WP_Query( \array_merge( $health->query_args( 'stale' ), array( 'posts_per_page' => \min( 1000, $limit ), 'no_found_rows' => true ) ) );
		$bands = $health->bands();
		$items = array();

		foreach ( $query->posts as $post ) {
			$band = $health->band_of( (int) \strtotime( $post->post_modified_gmt . ' UTC' ) );
			$row  = self::post_row( $post );

			$row['band'] = isset( $bands[ $band ] ) ? $bands[ $band ]['label'] : '';
			$items[]     = $row;
		}

		self::output( $assoc_args, $items, array( 'ID', 'title', 'post_type', 'band', 'modified' ) );
	}
}
