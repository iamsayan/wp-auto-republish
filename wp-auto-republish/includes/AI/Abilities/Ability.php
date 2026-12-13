<?php
/**
 * Base class for every RevivePress ability.
 *
 * An ability is one self-describing unit of work (name, schemas, safety
 * annotations, permission check, execute). The same object serves three
 * clients without any glue of their own:
 *
 *  - the core Abilities REST API (`/wp-abilities/v1`),
 *  - the RevivePress MCP endpoint and the official MCP adapter plugin,
 *  - the in-dashboard Assistant, through `using_abilities()` on the core AI
 *    client.
 *
 * Subclasses only describe themselves and implement `run()`; registration,
 * permission plumbing and input normalisation live here.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\AI\Support;
use RevivePress\AI\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Describes and runs one ability.
 */
abstract class Ability {

	/**
	 * Ability slug without the namespace, e.g. `list-rules`. Lowercase
	 * letters, digits and dashes only.
	 *
	 * @return string
	 */
	abstract public function slug();

	/**
	 * Short human label.
	 *
	 * @return string
	 */
	abstract public function label();

	/**
	 * What the ability does and when an AI should use it. Written for the
	 * model: say what it returns and any precondition.
	 *
	 * @return string
	 */
	abstract public function description();

	/**
	 * Do the work.
	 *
	 * @param array $input Validated input (always an array).
	 *
	 * @return array|\WP_Error JSON-serialisable result.
	 */
	abstract protected function run( array $input );

	/**
	 * JSON Schema of the input. Default: an object with no properties.
	 *
	 * @return array
	 */
	public function input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => new \stdClass(),
			'additionalProperties' => false,
			// Lets callers omit the input entirely (core validates null
			// against the schema otherwise and rejects it).
			'default'              => array(),
		);
	}

	/**
	 * JSON Schema of a successful result. Default: any object.
	 *
	 * @return array
	 */
	public function output_schema() {
		return array( 'type' => 'object' );
	}

	/**
	 * Whether the ability only reads. Write abilities override this.
	 *
	 * @return bool
	 */
	public function is_readonly() {
		return true;
	}

	/**
	 * Whether the ability can remove or overwrite something a person cares
	 * about (deleting a rule, republishing a post now).
	 *
	 * @return bool
	 */
	public function is_destructive() {
		return false;
	}

	/**
	 * Whether repeating the same call has no further effect.
	 *
	 * @return bool
	 */
	public function is_idempotent() {
		return $this->is_readonly();
	}

	/**
	 * Whether the ability needs the premium build. Premium abilities are
	 * not registered at all on the free build.
	 *
	 * @return bool
	 */
	public function is_premium() {
		return false;
	}

	/**
	 * Whether the ability needs a connected AI provider (Settings →
	 * Connectors). Such abilities are left out entirely while no provider can
	 * generate text, so AI apps and the Assistant never see a tool that can
	 * only fail.
	 *
	 * @return bool
	 */
	public function requires_text_generation() {
		return false;
	}

	/**
	 * Capability every call needs, whatever the input.
	 *
	 * @return string
	 */
	public function capability() {
		return Support::manage_capability();
	}

	/**
	 * Input-dependent permission check, run after `capability()`. Override to
	 * add e.g. `edit_post` on the post the input names.
	 *
	 * @param array $input Input.
	 *
	 * @return bool|\WP_Error
	 */
	protected function authorize( array $input ) {
		return true;
	}

	/**
	 * Full ability name, `revivepress/<slug>`.
	 *
	 * @return string
	 */
	final public function name() {
		return Support::ABILITY_NAMESPACE . '/' . $this->slug();
	}

	/**
	 * Permission callback handed to core.
	 *
	 * @param mixed $input Raw input.
	 *
	 * @return bool|\WP_Error
	 */
	final public function check_permission( $input = null ) {
		if ( ! \current_user_can( $this->capability() ) ) {
			return new \WP_Error( 'revivepress_ai_forbidden', \__( 'You are not allowed to do this.', 'wp-auto-republish' ), array( 'status' => 403 ) );
		}

		return $this->authorize( self::to_array( $input ) );
	}

	/**
	 * Execute callback handed to core.
	 *
	 * @param mixed $input Raw input.
	 *
	 * @return array|\WP_Error
	 */
	final public function execute( $input = null ) {
		try {
			return $this->run( self::to_array( $input ) );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'revivepress_ai_failed', $e->getMessage(), array( 'status' => 500 ) );
		}
	}

	/**
	 * Register with core. Call only during `wp_abilities_api_init`.
	 *
	 * @param string $category Category slug.
	 *
	 * @return void
	 */
	final public function register( $category ) {
		\wp_register_ability(
			$this->name(),
			array(
				'label'               => $this->label(),
				'description'         => $this->description(),
				'category'            => $category,
				'input_schema'        => $this->input_schema(),
				'output_schema'       => $this->output_schema(),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => $this->is_readonly(),
						'destructive' => $this->is_destructive(),
						'idempotent'  => $this->is_idempotent(),
					),
					// Reachable through the core Abilities REST API by users
					// who pass the permission check, like any wp-admin action.
					'show_in_rest' => true,
					// Picked up by the official MCP adapter plugin only once
					// the owner turns MCP on, same switch as our own endpoint.
					'mcp'          => array( 'public' => (bool) Settings::get( 'mcp_enabled' ) ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Helpers for subclasses
	 * ------------------------------------------------------------------ */

	/**
	 * Normalise raw input (null, object, array) to an array.
	 *
	 * @param mixed $input Raw input.
	 *
	 * @return array
	 */
	protected static function to_array( $input ) {
		if ( \is_array( $input ) ) {
			return $input;
		}

		if ( \is_object( $input ) ) {
			return (array) \json_decode( (string) \wp_json_encode( $input ), true );
		}

		return array();
	}

	/**
	 * Build a 4xx error.
	 *
	 * @param string $code    Error code suffix.
	 * @param string $message Message for the caller (the AI or the user).
	 * @param int    $status  HTTP status.
	 *
	 * @return \WP_Error
	 */
	protected static function error( $code, $message, $status = 400 ) {
		return new \WP_Error( 'revivepress_' . $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Format a UTC MySQL datetime (or timestamp) as ISO 8601 in the site
	 * timezone; empty input gives null.
	 *
	 * @param string|int|null $utc UTC `Y-m-d H:i:s` or Unix timestamp.
	 *
	 * @return string|null
	 */
	protected static function iso( $utc ) {
		if ( empty( $utc ) || '0000-00-00 00:00:00' === $utc ) {
			return null;
		}

		$ts = \is_numeric( $utc ) ? (int) $utc : \strtotime( $utc . ' UTC' );

		return $ts ? \wp_date( DATE_ATOM, $ts ) : null;
	}

	/**
	 * Compact post summary shared by every post-returning ability.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return array
	 */
	protected static function post_summary( \WP_Post $post ) {
		return array(
			'id'          => (int) $post->ID,
			'title'       => \html_entity_decode( \get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'type'        => $post->post_type,
			'status'      => $post->post_status,
			'published'   => self::iso( $post->post_date_gmt ),
			'modified'    => self::iso( $post->post_modified_gmt ),
			'url'         => \get_permalink( $post ),
			'edit_url'    => \get_edit_post_link( $post->ID, 'raw' ),
		);
	}
}
