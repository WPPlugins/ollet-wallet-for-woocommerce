<?php
/**
 * Cart & Checkout blocks integration of the wallet gateway.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Gateway;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use OlletWalletForWooCommerce\Accounts\Account;
use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Orders\OrderPayments;
use OlletWalletForWooCommerce\Plugin;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\TopUp\TopUpProduct;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the wallet as a payment method of the Checkout block.
 *
 * The balance passed to the browser only decides whether the option is shown; the
 * payment itself is validated on the server, under a row lock.
 *
 * @since 1.0.0
 */
final class BlocksPaymentMethod extends AbstractPaymentMethodType {

	/**
	 * Payment method name (matches the gateway id).
	 *
	 * @var string
	 */
	protected $name = OrderPayments::GATEWAY_ID;

	/**
	 * Loads the gateway settings.
	 *
	 * @since 1.0.0
	 */
	public function initialize() {
		$settings       = get_option( 'woocommerce_' . OrderPayments::GATEWAY_ID . '_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	/**
	 * Whether the method is enabled.
	 *
	 * @since 1.0.0
	 */
	public function is_active() {
		return 'no' !== ( $this->settings['enabled'] ?? 'yes' );
	}

	/**
	 * Script handles for the checkout.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		$asset_file = OLLET_PATH . 'assets/js/blocks-payment.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array(
			'dependencies' => array( 'wp-element', 'wp-i18n', 'wp-html-entities' ),
			'version'      => OLLET_VERSION,
		);

		wp_register_script(
			'ollet-blocks-payment',
			OLLET_URL . 'assets/js/blocks-payment.js',
			array_merge( (array) $asset['dependencies'], array( 'wc-blocks-registry', 'wc-settings' ) ),
			(string) $asset['version'],
			true
		);
		wp_set_script_translations( 'ollet-blocks-payment', 'ollet-wallet-for-woocommerce', OLLET_PATH . 'languages' );

		return array( 'ollet-blocks-payment' );
	}

	/**
	 * Data for the script.
	 *
	 * @since 1.0.0
	 * @return array<string, mixed>
	 */
	public function get_payment_method_data() {
		$user_id   = get_current_user_id();
		$available = 0;
		$currency  = '';
		$usable    = false;
		$formatted = '';
		$scale     = 0;

		if ( $user_id > 0 ) {
			$summary   = Plugin::instance()->get( AccountService::class )->summary( $user_id );
			$account   = $summary['account'];
			$available = $summary['available']->minor();
			$currency  = $summary['currency']->code();
			$usable    = null !== $account && Account::STATUS_ACTIVE === $account->status;
			$formatted = Format::plain( $summary['available'] );
			$scale     = $summary['currency']->scale();
		}

		return array(
			'title'              => (string) ( $this->settings['title'] ?? __( 'Wallet', 'ollet-wallet-for-woocommerce' ) ),
			'description'        => (string) ( $this->settings['description'] ?? __( 'Pay instantly with your store wallet balance.', 'ollet-wallet-for-woocommerce' ) ),
			'usable'             => $usable,
			'availableMinor'     => (string) $available,
			'availableFormatted' => $formatted,
			'scale'              => $scale,
			'currency'           => $currency,
			'topupProductId'     => Plugin::instance()->get( TopUpProduct::class )->id(),
			'supports'           => array( 'products', 'refunds' ),
		);
	}
}
