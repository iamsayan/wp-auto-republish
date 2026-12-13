<?php
/**
 * Ability: connected social accounts (premium).
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Abilities
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Abilities;

use RevivePress\Core\Premium\Social\Accounts;

defined( 'ABSPATH' ) || exit;

/**
 * List social accounts.
 */
final class ListSocialAccounts extends Ability {

	/**
	 * Account fields that are safe to expose (never tokens or secrets).
	 *
	 * @var string[]
	 */
	private static $public_fields = array( 'name', 'user_name', 'type' );

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug() {
		return 'list-social-accounts';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return \__( 'List social accounts', 'wp-auto-republish' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return 'Lists the social networks RevivePress can auto-share republished posts to, and the accounts connected to each: account id, name, handle, kind (page/profile), '
			. 'and whether it can be used (usable = active and its connection is valid; health "expiring" means it must be reconnected soon). '
			. 'Per network: whether sharing is switched on and which post types it shares. Use the account ids in the `social` field of create-rule / update-rule. '
			. 'No credentials are returned. Connecting or reconnecting accounts is done by a person in RevivePress → Settings → Social.';
	}

	/**
	 * Premium only.
	 *
	 * @return bool
	 */
	public function is_premium() {
		return true;
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public function input_schema() {
		$providers = \class_exists( Accounts::class ) ? \array_keys( Accounts::providers() ) : array();

		return Helpers::object_schema(
			array(
				'provider'    => array(
					'type'        => 'string',
					'enum'        => $providers,
					'description' => 'Only this network.',
				),
				'usable_only' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => 'Only accounts that can share right now.',
				),
			)
		);
	}

	/**
	 * Run.
	 *
	 * @param array $input Input.
	 *
	 * @return array|\WP_Error
	 */
	protected function run( array $input ) {
		if ( ! \class_exists( Accounts::class ) ) {
			return self::error( 'social_unavailable', \__( 'Social sharing is not available on this site.', 'wp-auto-republish' ), 501 );
		}

		$usable_only = ! empty( $input['usable_only'] );
		$networks    = array();

		foreach ( Accounts::providers() as $provider => $label ) {
			if ( ! empty( $input['provider'] ) && $provider !== $input['provider'] ) {
				continue;
			}

			$accounts = array();
			foreach ( Accounts::all( $provider ) as $id => $account ) {
				if ( ! \is_array( $account ) ) {
					continue;
				}

				$valid  = ! empty( $account['valid'] );
				$usable = $valid && ! empty( $account['status'] );

				if ( $usable_only && ! $usable ) {
					continue;
				}

				$item = array( 'id' => (string) $id );
				foreach ( self::$public_fields as $field ) {
					if ( isset( $account[ $field ] ) && \is_scalar( $account[ $field ] ) && '' !== (string) $account[ $field ] ) {
						$item[ $field ] = (string) $account[ $field ];
					}
				}

				$item['active'] = ! empty( $account['status'] );
				$item['valid']  = $valid;
				$item['usable'] = $usable;
				$item['health'] = ! $valid ? 'expired' : ( isset( $account['health'] ) && 'expiring' === $account['health'] ? 'expiring' : 'ok' );

				$accounts[] = $item;
			}

			$post_types = Helpers::setting( $provider . '_post_types_display', array( 'post' ) );

			$networks[] = array(
				'provider'        => $provider,
				'label'           => $label,
				'sharing_enabled' => Accounts::is_enabled( $provider ),
				'post_types'      => \array_values( \array_map( 'strval', (array) $post_types ) ),
				'accounts'        => $accounts,
			);
		}

		return array( 'networks' => $networks );
	}
}
