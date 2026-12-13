<?php
/**
 * Rule import / export.
 *
 * A rule is portable: its canonical config JSON plus its name and enabled
 * flag are everything needed to recreate it. Nothing else travels — no
 * credentials, no tokens, no runtime/schedule state, no plugin settings.
 *
 * Both directions funnel through RuleStore::sanitize_config(), so an imported
 * file can only ever produce a rule the builder itself could have produced.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Core\Rules
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Core\Rules;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Rule transfer: JSON export envelope, validated parsing and import.
 */
final class RuleTransfer {

	/**
	 * Envelope marker. A file without this is not ours.
	 */
	const FORMAT = 'revivepress-rule';

	/**
	 * Current envelope version. Bump when the payload shape changes and add a
	 * branch to migrate_payload() for the older shape.
	 */
	const VERSION = 1;

	/**
	 * Oldest envelope version this build can still read.
	 */
	const MIN_VERSION = 1;

	/**
	 * Largest import file accepted (a rule config is a few KB at most).
	 */
	const MAX_BYTES = 262144;

	/**
	 * Build the portable payload for one rule.
	 *
	 * @param int $rule_id Rule ID.
	 *
	 * @return array|WP_Error
	 */
	public static function export( $rule_id ) {
		$rule = RuleStore::get( (int) $rule_id );

		if ( ! $rule ) {
			return new WP_Error( 'revivepress_rule_missing', \__( 'That rule no longer exists.', 'wp-auto-republish' ) );
		}

		// Re-sanitizing on the way out guarantees the file carries the canonical
		// shape even if the stored JSON predates a config change.
		$config = RuleStore::sanitize_config( RuleStore::decode_config( $rule ) );

		return array(
			'format'     => self::FORMAT,
			'version'    => self::VERSION,
			'generator'  => array(
				'plugin' => 'RevivePress',
				'schema' => self::VERSION,
			),
			'exported_at' => \gmdate( 'c' ),
			'rule'       => array(
				'name'    => (string) $rule['name'],
				'enabled' => (bool) $rule['enabled'],
				'config'  => $config,
			),
		);
	}

	/**
	 * Filename for an exported rule.
	 *
	 * @param string $name Rule name.
	 *
	 * @return string
	 */
	public static function filename( $name ) {
		$slug = \sanitize_title( (string) $name );

		if ( '' === $slug ) {
			$slug = 'rule';
		}

		return 'revivepress-rule-' . $slug . '.json';
	}

	/**
	 * Parse and validate an uploaded payload without touching the database.
	 *
	 * @param string $raw Raw file contents.
	 *
	 * @return array|WP_Error Normalized array{name,enabled,config} on success.
	 */
	public static function parse( $raw ) {
		$raw = (string) $raw;

		if ( '' === \trim( $raw ) ) {
			return new WP_Error( 'revivepress_import_empty', \__( 'The file is empty.', 'wp-auto-republish' ) );
		}

		if ( \strlen( $raw ) > self::MAX_BYTES ) {
			return new WP_Error( 'revivepress_import_too_large', \__( 'That file is too large to be a rule export.', 'wp-auto-republish' ) );
		}

		$data = \json_decode( $raw, true );

		if ( ! \is_array( $data ) ) {
			return new WP_Error( 'revivepress_import_invalid_json', \__( 'That file is not valid JSON.', 'wp-auto-republish' ) );
		}

		if ( ! isset( $data['format'] ) || self::FORMAT !== $data['format'] ) {
			return new WP_Error( 'revivepress_import_wrong_format', \__( 'That file is not a RevivePress rule export.', 'wp-auto-republish' ) );
		}

		$version = isset( $data['version'] ) && \is_scalar( $data['version'] ) ? (int) $data['version'] : 0;

		if ( $version < self::MIN_VERSION ) {
			return new WP_Error( 'revivepress_import_old_version', \__( 'That rule file was made by a version of RevivePress that is too old to import.', 'wp-auto-republish' ) );
		}

		if ( $version > self::VERSION ) {
			return new WP_Error(
				'revivepress_import_new_version',
				\__( 'That rule file was made by a newer version of RevivePress. Update the plugin and try again.', 'wp-auto-republish' )
			);
		}

		$payload = self::migrate_payload( $data, $version );

		if ( ! \is_array( $payload ) || ! isset( $payload['rule'] ) || ! \is_array( $payload['rule'] ) ) {
			return new WP_Error( 'revivepress_import_no_rule', \__( 'That file does not contain a rule.', 'wp-auto-republish' ) );
		}

		$rule = $payload['rule'];

		$name = isset( $rule['name'] ) && \is_scalar( $rule['name'] ) ? RuleStore::sanitize_name( $rule['name'] ) : '';

		if ( '' === $name ) {
			$name = \__( 'Imported rule', 'wp-auto-republish' );
		}

		$config = ( isset( $rule['config'] ) && \is_array( $rule['config'] ) ) ? $rule['config'] : array();

		// The single trust boundary: whatever the file claims is put through the
		// exact validation the rule builder uses, so unknown keys are dropped and
		// every value is coerced into range.
		$config = RuleStore::sanitize_config( $config );

		return array(
			'name'    => $name,
			'enabled' => ! empty( $rule['enabled'] ),
			'config'  => $config,
		);
	}

	/**
	 * Bring an older envelope up to the current payload shape.
	 *
	 * @param array $data    Decoded envelope.
	 * @param int   $version Envelope version.
	 *
	 * @return array
	 */
	private static function migrate_payload( array $data, $version ) {
		// Only version 1 exists so far; future shapes branch here.
		return $data;
	}

	/**
	 * Create a new rule from a parsed payload.
	 *
	 * Always creates — an import can never target or overwrite an existing rule.
	 * Imported rules start disabled so nothing schedules before it is reviewed.
	 *
	 * @param array $payload Result of parse().
	 *
	 * @return int|WP_Error New rule ID.
	 */
	public static function import( array $payload ) {
		if ( ! RuleStore::can_create_rules() ) {
			return new WP_Error(
				'revivepress_import_limit',
				\__( 'The free version allows exactly one Republish Rule. Upgrade to Premium to import more.', 'wp-auto-republish' )
			);
		}

		$name    = self::unique_name( isset( $payload['name'] ) ? $payload['name'] : '' );
		$config  = ( isset( $payload['config'] ) && \is_array( $payload['config'] ) ) ? $payload['config'] : array();
		$rule_id = RuleStore::create( $name, $config, false );

		if ( ! $rule_id ) {
			return new WP_Error( 'revivepress_import_failed', \__( 'The rule could not be saved.', 'wp-auto-republish' ) );
		}

		return (int) $rule_id;
	}

	/**
	 * A rule name that is not already taken, e.g. "Evergreen (2)".
	 *
	 * @param string $name Desired name.
	 *
	 * @return string
	 */
	public static function unique_name( $name ) {
		$name = RuleStore::sanitize_name( $name );

		if ( '' === $name ) {
			$name = \__( 'Imported rule', 'wp-auto-republish' );
		}

		$taken = array_map( 'strval', array_column( RuleStore::all( false, 200 ), 'name' ) );

		if ( ! \in_array( $name, $taken, true ) ) {
			return $name;
		}

		for ( $suffix = 2; $suffix < 200; $suffix++ ) {
			$candidate = RuleStore::sanitize_name( $name . ' (' . $suffix . ')' );

			if ( ! \in_array( $candidate, $taken, true ) ) {
				return $candidate;
			}
		}

		return RuleStore::sanitize_name( $name . ' ' . \gmdate( 'YmdHis' ) );
	}
}
