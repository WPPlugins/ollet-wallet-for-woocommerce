<?php
/**
 * "Funds removed from your wallet" email.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Tells customers that money was taken from their wallet by the store (adjustment,
 * refunded top-up). Wallet payments for orders are covered by the order emails instead.
 *
 * @since 1.0.0
 */
class WalletDebitedEmail extends WalletEmail {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->id             = 'ollet_wallet_debited';
		$this->title          = __( 'Wallet debited', 'ollet-wallet-for-woocommerce' );
		$this->description    = __( 'Sent to customers when your team removes money from their wallet or a refunded top-up is taken back. Not sent for order payments, which are covered by the order emails.', 'ollet-wallet-for-woocommerce' );
		$this->template_html  = 'emails/customer-wallet-debited.php';
		$this->template_plain = 'emails/plain/customer-wallet-debited.php';

		parent::__construct();
	}

	/**
	 * {@inheritDoc}
	 */
	protected function trigger_action(): string {
		return Notifications::DEBITED_ACTION;
	}

	/**
	 * Default subject.
	 *
	 * @since 1.0.0
	 */
	public function get_default_subject() {
		return __( '{amount} was removed from your {site_title} wallet', 'ollet-wallet-for-woocommerce' );
	}

	/**
	 * Default heading.
	 *
	 * @since 1.0.0
	 */
	public function get_default_heading() {
		return __( 'Your wallet balance has changed', 'ollet-wallet-for-woocommerce' );
	}

	/**
	 * Default additional content.
	 *
	 * @since 1.0.0
	 */
	public function get_default_additional_content() {
		return __( 'If you have any questions about this change, please reply to this email.', 'ollet-wallet-for-woocommerce' );
	}
}
