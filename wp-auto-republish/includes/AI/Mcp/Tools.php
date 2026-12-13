<?php
/**
 * MCP tools, mapped one-to-one from RevivePress abilities.
 *
 * tool name = ability slug (no namespace), title = label, inputSchema =
 * ability input schema, outputSchema = ability output schema when it is an
 * object, annotations = the ability's read-only / destructive / idempotent
 * flags. Calls go through core `WP_Ability::execute()`, so the ability's
 * permission check, input validation and output validation always run.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Mcp
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Mcp;

use RevivePress\AI\Support;
use RevivePress\AI\Abilities\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Tool listing and execution.
 */
final class Tools {

	/**
	 * Abilities exposed as tools: core ability + our object, by slug.
	 *
	 * @return array<string, array{core:\WP_Ability, ability:\RevivePress\AI\Abilities\Ability|null}>
	 */
	public static function available() {
		$out       = array();
		$instances = Registry::instances();

		foreach ( Registry::core_abilities() as $name => $core ) {
			$slug         = \substr( $name, \strlen( Support::ABILITY_NAMESPACE ) + 1 );
			$out[ $slug ] = array(
				'core'    => $core,
				'ability' => isset( $instances[ $name ] ) ? $instances[ $name ] : null,
			);
		}

		return $out;
	}

	/**
	 * Whether an ability only reads.
	 *
	 * @param array $entry Entry from available().
	 *
	 * @return bool
	 */
	public static function is_readonly( array $entry ) {
		if ( $entry['ability'] ) {
			return (bool) $entry['ability']->is_readonly();
		}

		$annotations = (array) $entry['core']->get_meta_item( 'annotations', array() );

		return ! empty( $annotations['readonly'] );
	}

	/**
	 * tools/list result.
	 *
	 * @param bool $can_write Whether write tools are visible to this session.
	 *
	 * @return array[]
	 */
	public static function definitions( $can_write ) {
		$tools = array();

		foreach ( self::available() as $slug => $entry ) {
			$readonly = self::is_readonly( $entry );
			if ( ! $readonly && ! $can_write ) {
				continue;
			}

			$tools[] = self::definition( $slug, $entry, $readonly );
		}

		return $tools;
	}

	/**
	 * One tool definition.
	 *
	 * @param string $slug     Tool name.
	 * @param array  $entry    Entry from available().
	 * @param bool   $readonly Read-only flag.
	 *
	 * @return array
	 */
	private static function definition( $slug, array $entry, $readonly ) {
		/** @var \WP_Ability $core */
		$core    = $entry['core'];
		$ability = $entry['ability'];

		$annotations = (array) $core->get_meta_item( 'annotations', array() );
		$destructive = $ability ? (bool) $ability->is_destructive() : ! empty( $annotations['destructive'] );
		$idempotent  = $ability ? (bool) $ability->is_idempotent() : ! empty( $annotations['idempotent'] );

		$tool = array(
			'name'        => $slug,
			'title'       => $core->get_label(),
			'description' => $core->get_description(),
			'inputSchema' => self::input_schema( $core->get_input_schema() ),
			'annotations' => array(
				'title'           => $core->get_label(),
				'readOnlyHint'    => $readonly,
				'destructiveHint' => ! $readonly && $destructive,
				'idempotentHint'  => $idempotent,
				'openWorldHint'   => false,
			),
		);

		$output = $core->get_output_schema();
		if ( \is_array( $output ) && isset( $output['type'] ) && 'object' === $output['type'] ) {
			$tool['outputSchema'] = self::prepare_schema( $output );
		}

		return $tool;
	}

	/**
	 * Input schema as MCP requires it: always `type: object`.
	 *
	 * @param array $schema Ability input schema.
	 *
	 * @return array
	 */
	private static function input_schema( $schema ) {
		if ( ! \is_array( $schema ) || ! $schema || ! isset( $schema['type'] ) || 'object' !== $schema['type'] ) {
			return array(
				'type'       => 'object',
				'properties' => new \stdClass(),
			);
		}

		return self::prepare_schema( $schema );
	}

	/**
	 * Convert a WordPress schema for clients: core's preparation when
	 * available (7.1+), then make every `properties` map encode as a JSON
	 * object even when empty.
	 *
	 * @param array $schema Schema.
	 *
	 * @return array
	 */
	public static function prepare_schema( array $schema ) {
		if ( \function_exists( 'wp_prepare_json_schema_for_client' ) ) {
			$schema = \wp_prepare_json_schema_for_client( $schema );
		}

		return self::objectify( $schema );
	}

	/**
	 * Recursively turn empty `properties` arrays into objects.
	 *
	 * @param array $schema Schema.
	 *
	 * @return array
	 */
	private static function objectify( array $schema ) {
		foreach ( $schema as $key => $value ) {
			if ( \in_array( $key, array( 'properties', 'patternProperties', 'definitions', '$defs' ), true ) ) {
				if ( ( \is_array( $value ) && ! $value ) ) {
					$schema[ $key ] = new \stdClass();
					continue;
				}

				if ( \is_array( $value ) ) {
					foreach ( $value as $prop => $sub ) {
						$value[ $prop ] = \is_array( $sub ) ? self::objectify( $sub ) : $sub;
					}
					$schema[ $key ] = $value;
				}
				continue;
			}

			if ( \is_array( $value ) && ! \wp_is_numeric_array( $value ) ) {
				$schema[ $key ] = self::objectify( $value );
			} elseif ( \is_array( $value ) && \in_array( $key, array( 'anyOf', 'oneOf', 'allOf' ), true ) ) {
				foreach ( $value as $i => $sub ) {
					$value[ $i ] = \is_array( $sub ) ? self::objectify( $sub ) : $sub;
				}
				$schema[ $key ] = $value;
			}
		}

		return $schema;
	}

	/**
	 * tools/call.
	 *
	 * @param string $name      Tool name.
	 * @param array  $arguments Arguments.
	 * @param bool   $can_write Whether this session may run write tools.
	 * @param string $why_not   Explanation shown when a write tool is refused.
	 *
	 * @return array|null CallToolResult, or null for an unknown tool.
	 */
	public static function call( $name, array $arguments, $can_write, $why_not = '' ) {
		$all = self::available();
		if ( ! isset( $all[ $name ] ) ) {
			return null;
		}

		$entry = $all[ $name ];

		if ( ! self::is_readonly( $entry ) && ! $can_write ) {
			return self::error_result( '' !== $why_not ? $why_not : \__( 'This tool changes the site, and this connection is read-only.', 'wp-auto-republish' ) );
		}

		/** @var \WP_Ability $core */
		$core  = $entry['core'];
		$input = $core->get_input_schema() ? $arguments : ( $arguments ? $arguments : null );

		try {
			$result = $core->execute( $input );
		} catch ( \Throwable $e ) {
			$result = new \WP_Error( 'revivepress_mcp_exception', $e->getMessage() );
		}

		if ( \is_wp_error( $result ) ) {
			return self::error_result( self::error_text( $result ) );
		}

		$structured = self::structured( $result );

		return array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => (string) \wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
				),
			),
			'structuredContent' => $structured,
			'isError'           => false,
		);
	}

	/**
	 * Wrap a result as a JSON object: associative arrays/objects as is,
	 * everything else under `result`.
	 *
	 * @param mixed $result Ability result.
	 *
	 * @return object|array
	 */
	private static function structured( $result ) {
		if ( \is_object( $result ) ) {
			return $result;
		}

		if ( \is_array( $result ) ) {
			if ( ! $result ) {
				return new \stdClass();
			}

			if ( ! \wp_is_numeric_array( $result ) ) {
				return $result;
			}
		}

		return array( 'result' => $result );
	}

	/**
	 * Tool error result (an MCP result, not a JSON-RPC error, so the model
	 * can read it and react).
	 *
	 * @param string $message Message.
	 *
	 * @return array
	 */
	public static function error_result( $message ) {
		return array(
			'content' => array(
				array(
					'type' => 'text',
					'text' => $message,
				),
			),
			'isError' => true,
		);
	}

	/**
	 * Readable text of a WP_Error (all messages, with the first code).
	 *
	 * @param \WP_Error $error Error.
	 *
	 * @return string
	 */
	private static function error_text( \WP_Error $error ) {
		$messages = \array_unique( \array_filter( $error->get_error_messages() ) );
		$text     = $messages ? \implode( ' ', $messages ) : \__( 'The tool failed.', 'wp-auto-republish' );

		return \sprintf( '%s (%s)', \wp_strip_all_tags( $text ), $error->get_error_code() );
	}
}
