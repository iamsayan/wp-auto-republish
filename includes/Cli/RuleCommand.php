<?php
/**
 * WP-CLI: `wp revivepress rule`.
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
use RevivePress\Core\Rules\RuleEngine;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Core\Rules\RuleTransfer;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Engine\ScheduleStore;

defined( 'ABSPATH' ) || exit;

/**
 * Manages Republish Rules: list, inspect, preview, run, enable, disable, export and import.
 *
 * ## EXAMPLES
 *
 *     # List every rule with its next run.
 *     $ wp revivepress rule list
 *
 *     # Which posts would rule 3 pick right now?
 *     $ wp revivepress rule preview 3
 *
 *     # Run rule 3 now, without the confirmation prompt.
 *     $ wp revivepress rule run 3 --yes
 */
class RuleCommand extends Command {

	/**
	 * Default list fields.
	 *
	 * @var string[]
	 */
	const LIST_FIELDS = array( 'id', 'name', 'enabled', 'schedule', 'next_run', 'last_run', 'runs', 'post_types' );

	/**
	 * Lists Republish Rules.
	 *
	 * ## OPTIONS
	 *
	 * [--enabled]
	 * : Only list enabled rules.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields to show. Available: id, name, enabled, schedule, selection, next_run, last_run, runs, post_types.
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
	 *     $ wp revivepress rule list --format=json
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function list_( $args, $assoc_args ) {
		$items = array();

		foreach ( RuleStore::all( (bool) Utils\get_flag_value( $assoc_args, 'enabled', false ) ) as $rule ) {
			$items[] = self::rule_item( $rule );
		}

		self::output( $assoc_args, $items, self::LIST_FIELDS );
	}

	/**
	 * Shows one rule, including its full settings.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Rule ID.
	 *
	 * [--format=<format>]
	 * : Output format. `json` and `yaml` keep the settings as a nested object.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress rule get 3 --format=json
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function get( $args, $assoc_args ) {
		$rule   = self::rule_or_exit( $args[0] );
		$item   = self::rule_item( $rule );
		$row    = ScheduleStore::row( 'rule', (int) $rule['rule_id'] );
		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );

		$item['schedule_state'] = $row ? (string) $row['state'] : ScheduleStore::IDLE;
		$item['created']        = self::date( $rule['created_gmt'] );
		$item['updated']        = self::date( $rule['updated_gmt'] );
		$item['config']         = RuleStore::sanitize_config( RuleStore::decode_config( $rule ) );

		if ( 'table' !== $format ) {
			WP_CLI::print_value( $item, array( 'format' => $format ) );
			return;
		}

		$rows = array();
		foreach ( $item as $field => $value ) {
			$rows[] = array(
				'Field' => $field,
				'Value' => \is_array( $value ) ? \wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : (string) $value,
			);
		}

		Utils\format_items( 'table', $rows, array( 'Field', 'Value' ) );
	}

	/**
	 * Enables one or more rules and arms their schedule.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Rule IDs.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress rule enable 3
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function enable( $args, $assoc_args ) {
		$this->set_enabled( $args, true );
	}

	/**
	 * Pauses one or more rules and cancels their next run.
	 *
	 * Posts the rule already queued keep their pending republish.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Rule IDs.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress rule disable 3
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function disable( $args, $assoc_args ) {
		$this->set_enabled( $args, false );
	}

	/**
	 * Shows the posts a rule would pick if it ran now. Changes nothing.
	 *
	 * Works for paused rules too. The daily cap is applied only on a real run.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Rule ID.
	 *
	 * [--count=<number>]
	 * : How many posts to list. Defaults to the rule's posts per run (500 when it picks every eligible post). Maximum 500.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields. Available: ID, title, post_type, status, published, modified.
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
	 *     $ wp revivepress rule preview 3 --count=10
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function preview( $args, $assoc_args ) {
		$rule   = self::rule_or_exit( $args[0] );
		$config = RuleStore::sanitize_config( RuleStore::decode_config( $rule ) );

		if ( isset( $assoc_args['count'] ) ) {
			$count = \absint( $assoc_args['count'] );
			if ( ! $count ) {
				WP_CLI::error( '--count must be a positive number.' );
			}
		} else {
			$count = self::per_run( $config );
		}

		$items = self::preview_items( (int) $rule['rule_id'], $config, \min( 500, $count ) );

		if ( 'table' === Utils\get_flag_value( $assoc_args, 'format', 'table' ) ) {
			WP_CLI::log( \sprintf( 'Rule %d "%s" would pick %d post(s) now. Nothing was changed.', (int) $rule['rule_id'], $rule['name'], \count( $items ) ) );
		}

		self::output( $assoc_args, $items, array( 'ID', 'title', 'post_type', 'published', 'modified' ) );
	}

	/**
	 * Runs an enabled rule now instead of waiting for its next run.
	 *
	 * The rule picks its posts with the same limits as a scheduled run (posts per run, daily cap) and queues them for
	 * republishing at once, spread over the rule's randomness window if it has one. The background queue republishes
	 * them, usually within a minute. A recurring schedule keeps its next regular run. Counts as one run of the rule. Refused while another run of the rule is still in progress.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Rule ID.
	 *
	 * [--dry-run]
	 * : Only list the posts that would be picked.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * [--format=<format>]
	 * : Output format of the post list.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress rule run 3 --dry-run
	 *     $ wp revivepress rule run 3 --yes
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function run( $args, $assoc_args ) {
		$rule    = self::rule_or_exit( $args[0] );
		$rule_id = (int) $rule['rule_id'];
		$config  = RuleStore::sanitize_config( RuleStore::decode_config( $rule ) );

		if ( 1 !== (int) $rule['enabled'] ) {
			WP_CLI::error( \sprintf( 'Rule %d is paused. Enable it first: wp revivepress rule enable %d', $rule_id, $rule_id ) );
		}

		if ( empty( $config['post_types'] ) ) {
			WP_CLI::error( \sprintf( 'Rule %d has no post types selected, so it cannot pick any post.', $rule_id ) );
		}

		if ( Utils\get_flag_value( $assoc_args, 'dry-run', false ) ) {
			$items = self::preview_items( $rule_id, $config, self::per_run( $config ) );

			if ( 'table' === Utils\get_flag_value( $assoc_args, 'format', 'table' ) ) {
				WP_CLI::log( \sprintf( 'Dry run: rule %d would queue %d post(s). Nothing was changed. The daily cap, if any, applies only on a real run.', $rule_id, \count( $items ) ) );
			}

			self::output( $assoc_args, $items, array( 'ID', 'title', 'post_type', 'published' ) );
			return;
		}

		WP_CLI::confirm( \sprintf( 'Run rule %d "%s" now and queue its posts for republishing?', $rule_id, $rule['name'] ), $assoc_args );

		$result = RuleEngine::run_now( $rule_id );

		if ( ! $result['ran'] ) {
			$reason = isset( $result['reason'] ) ? $result['reason'] : '';

			if ( 'running' === $reason ) {
				WP_CLI::error( \sprintf( 'The rule did not run: another run of rule %d is in progress. Try again in a few minutes.', $rule_id ) );
			}

			WP_CLI::error( 'The rule did not run: its daily cap is reached or another run claimed it first.' );
		}

		$items = array();
		foreach ( $result['queued'] as $row ) {
			$post = \get_post( (int) $row['object_id'] );
			if ( $post ) {
				$items[] = array(
					'ID'     => (int) $post->ID,
					'title'  => self::title( $post ),
					'run_at' => self::date( $row['run_at_gmt'] ),
				);
			}
		}

		if ( empty( $items ) ) {
			WP_CLI::warning( 'The rule ran but found no eligible post (all are too new, excluded or already queued).' );
			return;
		}

		self::output( $assoc_args, $items, array( 'ID', 'title', 'run_at' ) );
		WP_CLI::success( \sprintf( 'Rule %d queued %d post(s) for republishing.', $rule_id, \count( $items ) ) );
	}

	/**
	 * Exports rules as RevivePress rule files (settings only, never accounts or credentials).
	 *
	 * One rule is printed to STDOUT unless --file or --dir is given. Several rules need --dir: one file per rule.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Rule IDs. Default: every rule.
	 *
	 * [--file=<path>]
	 * : Write the single exported rule to this file.
	 *
	 * [--dir=<dir>]
	 * : Write one file per rule into this existing folder.
	 *
	 * [--yes]
	 * : Overwrite existing files without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress rule export 3 > evergreen.json
	 *     $ wp revivepress rule export --dir=./rules
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function export( $args, $assoc_args ) {
		$ids = $args ? self::ids( $args ) : \array_map( 'intval', \array_column( RuleStore::all(), 'rule_id' ) );

		if ( empty( $ids ) ) {
			WP_CLI::error( 'There are no rules to export.' );
		}

		$file = isset( $assoc_args['file'] ) ? (string) $assoc_args['file'] : '';
		$dir  = isset( $assoc_args['dir'] ) ? \untrailingslashit( (string) $assoc_args['dir'] ) : '';

		if ( '' !== $file && '' !== $dir ) {
			WP_CLI::error( 'Use either --file or --dir, not both.' );
		}

		if ( \count( $ids ) > 1 && '' === $dir ) {
			WP_CLI::error( 'Exporting several rules needs --dir=<dir> (one file per rule).' );
		}

		if ( '' !== $dir && ! \is_dir( $dir ) ) {
			WP_CLI::error( \sprintf( 'Folder not found: %s', $dir ) );
		}

		$written = 0;

		foreach ( $ids as $rule_id ) {
			$rule    = self::rule_or_exit( $rule_id );
			$payload = RuleTransfer::export( $rule_id );
			$json    = \is_wp_error( $payload ) ? false : \wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

			if ( false === $json ) {
				WP_CLI::error( \is_wp_error( $payload ) ? self::message( $payload ) : \sprintf( 'Rule %d could not be exported.', $rule_id ) );
			}

			if ( '' === $file && '' === $dir ) {
				WP_CLI::line( $json );
				return;
			}

			$path = '' !== $file ? $file : $dir . '/' . \preg_replace( '/\.json$/', '-' . $rule_id . '.json', RuleTransfer::filename( $rule['name'] ) );

			if ( \file_exists( $path ) ) {
				WP_CLI::confirm( \sprintf( '%s exists. Overwrite it?', $path ), $assoc_args );
			}

			if ( false === \file_put_contents( $path, $json . "\n" ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				WP_CLI::error( \sprintf( 'Could not write %s.', $path ) );
			}

			WP_CLI::log( \sprintf( 'Rule %d exported to %s', $rule_id, $path ) );
			++$written;
		}

		WP_CLI::success( \sprintf( 'Exported %d rule(s).', $written ) );
	}

	/**
	 * Imports rules from RevivePress rule files.
	 *
	 * Each file creates a new, paused rule; nothing is overwritten. The file is checked with the same validation as
	 * the rule builder. Review the rule, then enable it with `wp revivepress rule enable <id>`.
	 *
	 * ## OPTIONS
	 *
	 * <file>...
	 * : Rule files exported by RevivePress. Use - to read one from STDIN.
	 *
	 * [--porcelain]
	 * : Output only the new rule IDs.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp revivepress rule import evergreen.json
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 *
	 * @return void
	 */
	public function import( $args, $assoc_args ) {
		$porcelain = (bool) Utils\get_flag_value( $assoc_args, 'porcelain', false );
		$failed    = 0;

		foreach ( $args as $file ) {
			$raw = self::read_file( (string) $file );

			if ( \is_wp_error( $raw ) ) {
				WP_CLI::warning( \sprintf( '%s: %s', $file, self::message( $raw ) ) );
				++$failed;
				continue;
			}

			$payload = RuleTransfer::parse( $raw );
			$rule_id = \is_wp_error( $payload ) ? $payload : RuleTransfer::import( $payload );

			if ( \is_wp_error( $rule_id ) ) {
				WP_CLI::warning( \sprintf( '%s: %s', $file, self::message( $rule_id ) ) );
				++$failed;
				continue;
			}

			if ( $porcelain ) {
				WP_CLI::line( (string) $rule_id );
			} else {
				WP_CLI::log( \sprintf( '%s: imported as rule %d (paused).', $file, $rule_id ) );
			}
		}

		Utils\report_batch_operation_results( 'rule', 'import', \count( $args ), \count( $args ) - $failed, $failed );
	}

	/**
	 * Enable or pause rules (same steps as the Rules list toggle).
	 *
	 * @param array $args    Rule IDs.
	 * @param bool  $enabled Target state.
	 *
	 * @return void
	 */
	private function set_enabled( array $args, $enabled ) {
		$ids     = self::ids( $args );
		$manager = new Manager();
		$failed  = 0;

		foreach ( $ids as $rule_id ) {
			$rule = RuleStore::get( $rule_id );

			if ( ! $rule ) {
				WP_CLI::warning( \sprintf( 'Rule %d not found.', $rule_id ) );
				++$failed;
				continue;
			}

			if ( ( 1 === (int) $rule['enabled'] ) === $enabled ) {
				WP_CLI::log( \sprintf( 'Rule %d is already %s.', $rule_id, $enabled ? 'enabled' : 'paused' ) );
				continue;
			}

			RuleStore::update( $rule_id, array( 'enabled' => $enabled ? 1 : 0 ) );

			if ( $enabled ) {
				$manager->enable( 'rule', $rule_id, null, 'rule' );
			} else {
				$manager->disable( 'rule', $rule_id );
			}

			WP_CLI::log( \sprintf( 'Rule %d %s.', $rule_id, $enabled ? 'enabled' : 'paused' ) );
		}

		Utils\report_batch_operation_results( 'rule', $enabled ? 'enable' : 'disable', \count( $ids ), \count( $ids ) - $failed, $failed );
	}

	/**
	 * One rule as a list row.
	 *
	 * @param array $rule RuleStore row.
	 *
	 * @return array
	 */
	private static function rule_item( array $rule ) {
		$payload = Helpers::rule_payload( $rule );
		$row     = ScheduleStore::row( 'rule', (int) $rule['rule_id'] );
		$armed   = $row && null !== $payload['next_run'];

		return array(
			'id'         => (int) $rule['rule_id'],
			'name'       => (string) $rule['name'],
			'enabled'    => $payload['enabled'] ? 'yes' : 'no',
			'schedule'   => \wp_strip_all_tags( (string) $payload['schedule_summary'] ),
			'selection'  => \wp_strip_all_tags( (string) $payload['selection_summary'] ),
			'next_run'   => $armed ? self::date( $row['run_at_gmt'] ) : '',
			'last_run'   => self::date( $rule['last_run_gmt'] ),
			'runs'       => (int) $payload['runs'],
			'post_types' => \implode( ',', (array) $payload['post_types'] ),
		);
	}

	/**
	 * Posts a real run of a config queues: the rule's number, or up to 500
	 * when it republishes every eligible post (RuleEngine::run_now()), so a
	 * dry run reports the same count as the run it stands in for.
	 *
	 * @param array $config Sanitized rule config.
	 *
	 * @return int
	 */
	private static function per_run( array $config ) {
		$number = (int) $config['number_posts'];

		return $number <= 0 ? 500 : \min( 500, $number );
	}

	/**
	 * Rows of the posts a rule would pick now (preview selection context:
	 * nothing costly runs and nothing is written).
	 *
	 * @param int   $rule_id Rule ID.
	 * @param array $config  Sanitized rule config.
	 * @param int   $limit   Posts.
	 *
	 * @return array[]
	 */
	private static function preview_items( $rule_id, array $config, $limit ) {
		$items = array();

		foreach ( Helpers::select_posts( $config, \max( 1, (int) $limit ), $rule_id ) as $post_id ) {
			$post = \get_post( $post_id );
			if ( $post ) {
				$items[] = self::post_row( $post );
			}
		}

		return $items;
	}

	/**
	 * Contents of a rule file ('-' = STDIN), refusing anything larger than
	 * a rule export can be.
	 *
	 * @param string $file Path or '-'.
	 *
	 * @return string|\WP_Error
	 */
	private static function read_file( $file ) {
		if ( '-' === $file ) {
			$raw = \stream_get_contents( STDIN, RuleTransfer::MAX_BYTES + 1 );

			return false === $raw ? new \WP_Error( 'revivepress_cli_read', 'Could not read STDIN.' ) : (string) $raw;
		}

		if ( ! \is_file( $file ) || ! \is_readable( $file ) ) {
			return new \WP_Error( 'revivepress_cli_read', 'File not found or not readable.' );
		}

		if ( \filesize( $file ) > RuleTransfer::MAX_BYTES ) {
			return new \WP_Error( 'revivepress_import_too_large', \__( 'That file is too large to be a rule export.', 'wp-auto-republish' ) );
		}

		return (string) \file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
}
