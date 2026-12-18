<?php
/**
 * WP-CLI commands: shared helpers.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Cli
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Cli;

use WP_CLI;
use WP_CLI\Utils;
use WP_Error;
use WP_Post;
use RevivePress\Core\Rules\RuleStore;

defined( 'ABSPATH' ) || exit;

/**
 * Base class of the RevivePress commands.
 */
abstract class Command {

	/**
	 * A UTC epoch (or UTC `Y-m-d H:i:s`) as ISO 8601 in the site timezone;
	 * '' for none.
	 *
	 * @param int|string $utc Epoch or UTC MySQL datetime.
	 *
	 * @return string
	 */
	protected static function date( $utc ) {
		if ( empty( $utc ) || '0000-00-00 00:00:00' === $utc ) {
			return '';
		}

		$epoch = \is_numeric( $utc ) ? (int) $utc : (int) \strtotime( $utc . ' UTC' );

		return $epoch > 0 ? (string) \wp_date( DATE_ATOM, $epoch ) : '';
	}

	/**
	 * Plain-text title of a post.
	 *
	 * @param WP_Post $post Post.
	 *
	 * @return string
	 */
	protected static function title( WP_Post $post ) {
		return \html_entity_decode( \wp_strip_all_tags( \get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * One post as an output row.
	 *
	 * @param WP_Post $post Post.
	 *
	 * @return array
	 */
	protected static function post_row( WP_Post $post ) {
		return array(
			'ID'        => (int) $post->ID,
			'title'     => self::title( $post ),
			'post_type' => $post->post_type,
			'status'    => $post->post_status,
			'published' => self::date( $post->post_date_gmt ),
			'modified'  => self::date( $post->post_modified_gmt ),
		);
	}

	/**
	 * Print items in the requested format (`--format`, `--fields`).
	 *
	 * @param array    $assoc_args Associative args.
	 * @param array[]  $items      Rows.
	 * @param string[] $fields     Default fields.
	 *
	 * @return void
	 */
	protected static function output( array $assoc_args, array $items, array $fields ) {
		$format = Utils\get_flag_value( $assoc_args, 'format', 'table' );

		if ( ! empty( $assoc_args['fields'] ) ) {
			$fields = \array_filter( \array_map( 'trim', \explode( ',', (string) $assoc_args['fields'] ) ) );
		}

		if ( 'ids' === $format ) {
			$key = isset( $items[0]['ID'] ) ? 'ID' : ( isset( $items[0]['id'] ) ? 'id' : '' );
			WP_CLI::line( \implode( ' ', '' === $key ? array() : \array_column( $items, $key ) ) );
			return;
		}

		Utils\format_items( $format, $items, $fields );
	}

	/**
	 * A rule row, or stop with an error.
	 *
	 * @param mixed $rule_id Rule ID argument.
	 *
	 * @return array RuleStore row.
	 */
	protected static function rule_or_exit( $rule_id ) {
		$id   = \absint( $rule_id );
		$rule = $id ? RuleStore::get( $id ) : null;

		if ( ! $rule ) {
			WP_CLI::error( \sprintf( 'Rule %s not found. See `wp revivepress rule list`.', (string) $rule_id ) );
		}

		return $rule;
	}

	/**
	 * Positive integer IDs from positional args, or stop with an error.
	 *
	 * @param array $args Positional args.
	 *
	 * @return int[]
	 */
	protected static function ids( array $args ) {
		$ids = array();

		foreach ( $args as $arg ) {
			if ( ! \ctype_digit( (string) $arg ) || ! (int) $arg ) {
				WP_CLI::error( \sprintf( '"%s" is not a valid ID.', (string) $arg ) );
			}

			$ids[] = (int) $arg;
		}

		return \array_values( \array_unique( $ids ) );
	}

	/**
	 * A WP_Error's message as plain text.
	 *
	 * @param WP_Error $error Error.
	 *
	 * @return string
	 */
	protected static function message( WP_Error $error ) {
		return \html_entity_decode( \wp_strip_all_tags( $error->get_error_message() ), ENT_QUOTES, 'UTF-8' );
	}
}
