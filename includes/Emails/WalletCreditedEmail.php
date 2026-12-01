<?php
/**
 * "Funds added to your wallet" email.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Tells customers that money was added to their wallet (top-up, refund, store credit).
 *
 * @since 1.0.0
 */
class WalletCreditedEmail extends WalletEmail {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->id             = 'ollet_wallet_credited';
		$this->title          = __( 'Wallet credited', 'ollet-wallet-for-woocommerce' );
		$this->description    = __( 'Sent to customers when money is added to their wallet: a paid top-up, a refund to the wallet or store credit from your team.', 'ollet-wallet-for-woocommerce' );
		$this->template_html  = 'emails/customer-wallet-credited.php';
		$this->template_plain = 'emails/plain/customer-wallet-credited.php';

		parent::__construct();
	}

	/**
	 * {@inheritDoc}
	 */
	protected function trigger_action(): string {
		return Notifications::CREDITED_ACTION;
	}

	/**
	 * Default subject.
	 *
	 * @since 1.0.0
	 */
	public function get_default_subject() {
		return __( '{amount} was added to your {site_title} wallet', 'ollet-wallet-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @since 1.0.0
	 */
	public function get_default_heading() {
		return __( 'Your wallet has been credited', 'ollet-wallet-for-woocommerce' );
	}

	/**
	 * Default additional content.
	 *
	 * @since 1.0.0
	 */
	public function get_default_additional_content() {
		return __( 'You can use your wallet balance at checkout.', 'ollet-wallet-for-woocommerce' );
	}
}
