<?php
/**
 * Helper functions.
 *
 * @since      1.1.8
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Ajax trait.
 *
 * Registers `wp_ajax_wpar_*` handlers and wraps the JSON response helpers so
 * every handler answers in the same `{ success, data: { message|error } }`
 * shape the admin scripts expect.
 */
trait Ajax {

	/**
	 * Hooks a method of this class on to a `wp_ajax_wpar_{$tag}` action.
	 *
	 * Only the logged-in (`wp_ajax_`) variant is registered: every handler is
	 * an admin tool.
	 *
	 * @param string $tag             Action suffix, without the `wpar_` prefix.
	 * @param string $function_to_add Name of the method on this class to call.
	 * @param int    $priority        Optional. Hook priority. Default 10.
	 */
	protected function ajax( $tag, $function_to_add, $priority = 10 ) {
		\add_action( 'wp_ajax_wpar_' . $tag, array( $this, $function_to_add ), $priority );
	}

	/**
	 * Verify the request nonce (sent as `security`), ending the request with
	 * a JSON error when it is missing or invalid.
	 *
	 * @param string $action Optional. The nonce action name. Default 'rvp_admin_nonce'.
	 */
	protected function verify_nonce( $action = 'rvp_admin_nonce' ) {
		if ( ! isset( $_REQUEST['security'] ) || ! \wp_verify_nonce( $_REQUEST['security'], $action ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$this->error( __( 'Error: Nonce verification failed!', 'wp-auto-republish' ) );
		}
	}

	/**
	 * Standard AJAX guard: verify the nonce, then the capability.
	 *
	 * Either failure ends the request with a JSON error; the capability
	 * failure uses the generic "Requested actions failed" message.
	 *
	 * @since 2.0.1
	 *
	 * @param string $capability Optional. Capability the current user needs. Default 'manage_options'.
	 * @param string $action     Optional. The nonce action name. Default 'rvp_admin_nonce'.
	 */
	protected function verify_request( $capability = 'manage_options', $action = 'rvp_admin_nonce' ) {
		$this->verify_nonce( $action );

		if ( ! current_user_can( $capability ) ) {
			$this->error();
		}
	}

	/**
	 * Send a JSON success response and end the request.
	 *
	 * @param mixed $data Optional. Response data; a non-array is wrapped as `message`.
	 */
	protected function success( $data = null ) {
		$this->send( $data );
	}

	/**
	 * Send a JSON error response and end the request.
	 *
	 * @param mixed $data Optional. Response data; a non-array is wrapped as `error`.
	 *                    Defaults to a generic failure message.
	 */
	protected function error( $data = null ) {
		if ( is_null( $data ) ) {
			$data = __( 'Error: Requested actions failed!', 'wp-auto-republish' );
		}
		$this->send( $data, false );
	}

	/**
	 * Send an AJAX response and end the request.
	 *
	 * @param array|string|null $data        Optional. Data to send.
	 * @param bool              $success     Optional. Whether this is a success response. Default true.
	 * @param int|null          $status_code Optional. HTTP status code. Default null (200).
	 */
	private function send( $data = null, $success = true, $status_code = null ) {
		if ( ! is_array( $data ) ) {
			$data = $success ? array( 'message' => $data ) : array( 'error' => $data );
		}

		if ( $success ) {
			\wp_send_json_success( $data, $status_code );
		} else {
			\wp_send_json_error( $data, $status_code );
		}
	}
}