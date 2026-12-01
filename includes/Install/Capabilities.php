<?php
/**
 * Capabilities.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Installs and removes the Ollet capabilities.
 *
 * @since 1.0.0
 */
final class Capabilities {

	const VIEW_WALLETS    = 'ollet_view_wallets';
	const MANAGE_WALLETS  = 'ollet_manage_wallets';
	const MANAGE_SETTINGS = 'ollet_manage_settings';

	/**
	 * All capabilities.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function all(): array {
		return array( self::VIEW_WALLETS, self::MANAGE_WALLETS, self::MANAGE_SETTINGS );
	}

	/**
	 * Grants the capabilities to the default roles.
	 *
	 * @since 1.0.0
	 */
	public static function install(): void {
		/**
		 * Filters the roles that receive the Ollet capabilities on install.
		 *
		 * @since 1.0.0
		 * @param string[] $roles Role slugs.
		 */
		$roles = (array) apply_filters( 'ollet_capability_roles', array( 'administrator', 'shop_manager' ) );

		foreach ( $roles as $slug ) {
			$role = get_role( (string) $slug );
			if ( null === $role ) {
				continue;
			}
			foreach ( self::all() as $capability ) {
				$role->add_cap( $capability );
			}
		}
	}

	/**
	 * Removes the capabilities from every role.
	 *
	 * @since 1.0.0
	 */
	public static function remove(): void {
		foreach ( array_keys( wp_roles()->roles ) as $slug ) {
			$role = get_role( (string) $slug );
			if ( null === $role ) {
				continue;
			}
			foreach ( self::all() as $capability ) {
				$role->remove_cap( $capability );
			}
		}
	}
}
