<?php
/**
 * Gateway registration.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Gateway;

use OlletWalletForWooCommerce\Support\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the wallet gateway with WooCommerce and with the Checkout block.
 *
 * @since 1.0.0
 */
final class GatewayModule implements Hookable {

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'register_blocks' ) );
	}

	/**
	 * Adds the gateway class.
	 *
	 * @since 1.0.0
	 * @param array<int, string|\WC_Payment_Gateway> $gateways Gateways.
	 * @return array<int, string|\WC_Payment_Gateway>
	 */
	public function add_gateway( $gateways ) {
		$gateways[] = WalletGateway::class;
		return $gateways;
	}

	/**
	 * Registers the Checkout block payment method.
	 *
	 * @since 1.0.0
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Registry.
	 */
	public function register_blocks( $registry ): void {
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			$registry->register( new BlocksPaymentMethod() );
		}
	}
}
