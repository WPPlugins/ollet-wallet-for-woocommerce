<?php
/**
 * WooCommerce feature compatibility declarations.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Declares compatibility with HPOS and the Cart & Checkout blocks.
 *
 * @since 1.0.0
 */
final class Features {

	/**
	 * Runs on `before_woocommerce_init`.
	 *
	 * @since 1.0.0
	 */
	public static function declare_compatibility(): void {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', OLLET_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', OLLET_FILE, true );
	}
}
