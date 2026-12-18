<?php
/**
 * REST route behind the AI screen's switches.
 *
 *  GET  revivepress/v1/ai/settings  current AI settings
 *  POST revivepress/v1/ai/settings  partial update, returns the result
 *
 * Lives outside Admin\Page because REST requests are not `is_admin()`, and
 * the AI screen loads Admin\Page only in wp-admin.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Admin
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Admin;

use RevivePress\AI\Settings;
use RevivePress\AI\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Settings read/update route.
 */
final class SettingsRest {

	/**
	 * Loader hook.
	 *
	 * @return void
	 */
	public function register() {
		\add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Register the route.
	 *
	 * @return void
	 */
	public function routes() {
		$args = array();
		foreach ( Settings::defaults() as $key => $default ) {
			$args[ $key ] = array(
				'type'     => \is_array( $default ) ? 'array' : ( \is_bool( $default ) ? 'boolean' : ( \is_int( $default ) ? 'integer' : 'string' ) ),
				'required' => false,
			);
			if ( \is_array( $default ) ) {
				$args[ $key ]['items'] = array( 'type' => 'string' );
			}
			if ( 'monthly_token_cap' === $key ) {
				$args[ $key ]['minimum'] = 0;
				$args[ $key ]['maximum'] = 1000000000;
			} elseif ( \is_int( $default ) ) {
				$args[ $key ]['minimum'] = 1;
				$args[ $key ]['maximum'] = 1000;
			}
		}

		\register_rest_route(
			Support::REST_NAMESPACE,
			'/ai/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'read' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $args,
				),
			)
		);
	}

	/**
	 * Permission callback.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_manage() {
		if ( \current_user_can( Support::manage_capability() ) ) {
			return true;
		}

		return new \WP_Error( 'rest_forbidden', \__( 'Sorry, you are not allowed to change these settings.', 'wp-auto-republish' ), array( 'status' => \rest_authorization_required_code() ) );
	}

	/**
	 * GET.
	 *
	 * @return \WP_REST_Response
	 */
	public function read() {
		return \rest_ensure_response( Settings::all() );
	}

	/**
	 * POST: only the keys sent are changed.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		$changes = array();
		$params  = $request->get_params();

		foreach ( \array_keys( Settings::defaults() ) as $key ) {
			if ( \array_key_exists( $key, $params ) && null !== $params[ $key ] ) {
				$changes[ $key ] = $params[ $key ];
			}
		}

		if ( empty( $changes ) ) {
			return new \WP_Error( 'revivepress_ai_no_changes', \__( 'Nothing to save.', 'wp-auto-republish' ), array( 'status' => 400 ) );
		}

		$checked = $this->check_provider( $changes );
		if ( \is_wp_error( $checked ) ) {
			return $checked;
		}
		$changes = $checked;

		return \rest_ensure_response( Settings::update( $changes ) );
	}

	/**
	 * Validate a provider/model change against what is connected now.
	 *
	 * Only connected providers that can write text are accepted ('' means
	 * automatic). A new provider without a model resets the model, since the
	 * old one belongs to the previous provider. A model must be one of the
	 * chosen provider's text models.
	 *
	 * @param array $changes Requested changes.
	 *
	 * @return array|\WP_Error Changes to store.
	 */
	private function check_provider( array $changes ) {
		$has_provider = \array_key_exists( 'ai_provider', $changes );
		$has_model    = \array_key_exists( 'ai_model', $changes );

		if ( ! $has_provider && ! $has_model ) {
			return $changes;
		}

		$clean    = Settings::sanitize( \array_merge( Settings::all(), $changes ) );
		$provider = $clean['ai_provider'];
		$model    = $clean['ai_model'];

		if ( $has_provider && ! $has_model ) {
			$model               = '';
			$changes['ai_model'] = '';
		}

		if ( '' === $provider ) {
			$changes['ai_provider'] = '';
			$changes['ai_model']    = '';

			return $changes;
		}

		$providers = Support::text_providers( true );

		if ( ! isset( $providers[ $provider ] ) ) {
			return new \WP_Error( 'revivepress_ai_bad_provider', \__( 'That AI provider is not connected or cannot write text. Connect it under Settings → Connectors first.', 'wp-auto-republish' ), array( 'status' => 400 ) );
		}

		if ( '' !== $model && ! isset( $providers[ $provider ]['models'][ $model ] ) ) {
			return new \WP_Error( 'revivepress_ai_bad_model', \__( 'That model is not available from the selected provider.', 'wp-auto-republish' ), array( 'status' => 400 ) );
		}

		return $changes;
	}
}
