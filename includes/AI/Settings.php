<?php
/**
 * Stored switches for the AI layer.
 *
 * Everything lives in one small autoloaded option. Secrets never do: MCP
 * credentials are WordPress Application Passwords or hashed OAuth tokens in
 * their own table, and AI provider keys belong to core's Connectors screen.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI;

defined( 'ABSPATH' ) || exit;

/**
 * Read/write access to the `revivepress_ai` option.
 */
final class Settings {

	/**
	 * Option name.
	 */
	const OPTION = 'revivepress_ai';

	/**
	 * Defaults for every key. A key missing here cannot be stored.
	 *
	 * - mcp_enabled:       expose the MCP endpoint (off until the owner opts in).
	 * - mcp_allow_write:   let MCP clients run write tools at all. OAuth grants
	 *                      still need the "write" scope on top of this.
	 * - writer_enabled:    show the "Write with AI" helpers in the editor.
	 * - editor_post_types: post types that show the AI tools in the editor
	 *                      (the RevivePress AI box and the block editor panels).
	 * - editor_roles:      roles that see them ([] = every role that can edit
	 *                      the post).
	 * - assistant_enabled: show the in-dashboard RevivePress Assistant.
	 * - hourly_limit:      AI generations allowed per user per hour.
	 * - ai_provider:       connector ID RevivePress asks for every generation
	 *                      ('' = automatic: core picks the first connected
	 *                      provider that can do the job).
	 * - ai_model:          preferred model ID of that provider ('' = the
	 *                      provider's first suitable model). Core falls back
	 *                      to that model when the preferred one is gone.
	 * - ai_fallback:       when the provider fails with an account, quota or
	 *                      outage error, try the next connected provider.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'mcp_enabled'       => false,
			'mcp_allow_write'   => false,
			'writer_enabled'    => true,
			'editor_post_types' => array( 'post', 'page' ),
			'editor_roles'      => array(),
			'assistant_enabled' => true,
			'hourly_limit'      => 30,
			'ai_provider'       => '',
			'ai_model'          => '',
			'ai_fallback'       => true,
			'monthly_token_cap' => 0,
			'price_input'       => '',
			'price_output'      => '',
		);
	}

	/**
	 * All settings, merged over the defaults and type-cast.
	 *
	 * @return array
	 */
	public static function all() {
		$stored = \get_option( self::OPTION, array() );

		return self::sanitize( \is_array( $stored ) ? $stored : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 *
	 * @return mixed Null for an unknown key.
	 */
	public static function get( $key ) {
		$all = self::all();

		return \array_key_exists( $key, $all ) ? $all[ $key ] : null;
	}

	/**
	 * Merge and persist a partial update. Unknown keys are dropped.
	 *
	 * @param array $changes Key => value pairs.
	 *
	 * @return array The settings after the update.
	 */
	public static function update( array $changes ) {
		$next = self::sanitize( \array_merge( self::all(), $changes ) );
		\update_option( self::OPTION, $next, true );

		return $next;
	}

	/**
	 * Cast every known key to its default's type; drop the rest.
	 *
	 * @param array $values Raw values.
	 *
	 * @return array
	 */
	public static function sanitize( array $values ) {
		$clean = array();

		foreach ( self::defaults() as $key => $default ) {
			$value = \array_key_exists( $key, $values ) ? $values[ $key ] : $default;

			if ( \is_array( $default ) ) {
				$list          = \is_array( $value ) ? $value : ( '' === $value || null === $value ? array() : array( $value ) );
				$clean[ $key ] = \array_values( \array_unique( \array_filter( \array_map( 'sanitize_key', \array_filter( $list, 'is_scalar' ) ) ) ) );
			} elseif ( \is_bool( $default ) ) {
				$clean[ $key ] = \filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			} elseif ( 'monthly_token_cap' === $key ) {
				// 0 = no limit.
				$clean[ $key ] = \is_scalar( $value ) ? \max( 0, \min( 1000000000, (int) $value ) ) : 0;
			} elseif ( \in_array( $key, array( 'price_input', 'price_output' ), true ) ) {
				// Price per million tokens; '' = not entered.
				$raw           = \is_scalar( $value ) ? \str_replace( ',', '.', \trim( (string) $value ) ) : '';
				$clean[ $key ] = \is_numeric( $raw ) && (float) $raw >= 0 ? (string) \round( \min( 10000, (float) $raw ), 4 ) : '';
			} elseif ( \is_int( $default ) ) {
				$clean[ $key ] = \max( 1, \min( 1000, (int) $value ) );
			} elseif ( 'ai_provider' === $key ) {
				$clean[ $key ] = \is_scalar( $value ) ? \substr( \sanitize_key( (string) $value ), 0, 64 ) : '';
			} elseif ( 'ai_model' === $key ) {
				// Model IDs carry dots, slashes and colons (e.g. "models/gemini-2.5-pro").
				$clean[ $key ] = \is_scalar( $value ) ? \substr( (string) \preg_replace( '/[^A-Za-z0-9._:\/@-]/', '', (string) $value ), 0, 200 ) : '';
			} else {
				$clean[ $key ] = \sanitize_text_field( (string) $value );
			}
		}

		return $clean;
	}
}
