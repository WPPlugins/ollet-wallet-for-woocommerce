<?php
/**
 * Extension contract.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Extension;

use OlletWalletForWooCommerce\Container;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by add-ons (such as Ollet Pro) to plug into Ollet.
 *
 * Register an instance on the `ollet_register_extensions` action:
 *
 *     add_action( 'ollet_register_extensions', function ( $registry ) {
 *         $registry->add( new My_Extension() );
 *     } );
 *
 * Extensions must move money only through LedgerService and HoldService, and must
 * never write to Ollet's tables directly.
 *
 * @since 1.0.0
 */
interface ExtensionInterface {

	/**
	 * Unique extension id, e.g. "ollet-pro".
	 *
	 * @since 1.0.0
	 */
	public function id(): string;

	/**
	 * Minimum Ollet extension API version (OLLET_API_VERSION) this extension needs, e.g. "1.0.0".
	 *
	 * @since 1.0.0
	 */
	public function required_api_version(): string;

	/**
	 * Registers the extension's services. Runs on `plugins_loaded`; do not translate strings here.
	 *
	 * @since 1.0.0
	 * @param Container $container Ollet service container.
	 */
	public function register( Container $container ): void;

	/**
	 * Boots the extension (add hooks). Runs on `init`.
	 *
	 * @since 1.0.0
	 */
	public function boot(): void;
}
