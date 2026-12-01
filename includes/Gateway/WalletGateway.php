<?php
/**
 * Wallet payment gateway.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Gateway;

use OlletWalletForWooCommerce\Accounts\Account;
use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Install\Installer;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\MoneyException;
use OlletWalletForWooCommerce\Orders\OrderPayments;
use OlletWalletForWooCommerce\Plugin;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\TopUp\TopUpCart;

defined( 'ABSPATH' ) || exit;

/**
 * Lets logged-in customers pay the full order total from their wallet balance.
 *
 * @since 1.0.0
 */
class WalletGateway extends \WC_Payment_Gateway {

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->id                 = OrderPayments::GATEWAY_ID;
		$this->has_fields         = true;
		$this->method_title       = __( 'Ollet Wallet', 'ollet-wallet-for-woocommerce' );
		$this->method_description = __( 'Customers pay with the balance of their store wallet. Only shown to logged-in customers whose available balance covers the order total.', 'ollet-wallet-for-woocommerce' );
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = (string) $this->get_option( 'title' );
		$this->description = (string) $this->get_option( 'description' );
		$this->enabled     = (string) $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Gateway settings fields.
	 *
	 * @since 1.0.0
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'ollet-wallet-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Allow customers to pay with their wallet', 'ollet-wallet-for-woocommerce' ),
				'default' => 'yes',
			),
			'title'       => array(
				'title'       => __( 'Title', 'ollet-wallet-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'The name customers see at checkout.', 'ollet-wallet-for-woocommerce' ),
				'default'     => __( 'Wallet', 'ollet-wallet-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Description', 'ollet-wallet-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Shown below the title at checkout, above the available balance.', 'ollet-wallet-for-woocommerce' ),
				'default'     => __( 'Pay instantly with your store wallet balance.', 'ollet-wallet-for-woocommerce' ),
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Whether the gateway can be offered right now.
	 *
	 * @since 1.0.0
	 */
	public function is_available() {
		$available = parent::is_available() && $this->unavailable_reason() === '';

		/**
		 * Filters whether the wallet gateway is offered at checkout.
		 *
		 * Returning true cannot make the wallet spend more than the available balance:
		 * the amount is checked again, under a row lock, when the order is paid.
		 *
		 * @since 1.0.0
		 * @param bool          $available Whether the gateway is available.
		 * @param \WC_Cart|null $cart      Cart, when there is one.
		 */
		return (bool) apply_filters( 'ollet_gateway_is_available', $available, function_exists( 'WC' ) ? WC()->cart : null );
	}

	/**
	 * Why the wallet cannot pay for the current cart or order ('' when it can).
	 *
	 * @since 1.0.0
	 */
	public function unavailable_reason(): string {
		if ( ! Installer::is_money_safe() ) {
			return 'unavailable';
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return 'guest';
		}
		$summary = $this->accounts()->summary( $user_id );
		$account = $summary['account'];
		if ( null === $account || Account::STATUS_ACTIVE !== $account->status ) {
			return null === $account ? 'empty' : 'locked';
		}

		$order_id = absint( get_query_var( 'order-pay' ) );
		$currency = $summary['currency'];
		if ( $order_id > 0 ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order || $order->get_currency() !== $currency->code() || (int) $order->get_customer_id() !== $user_id ) {
				return 'order';
			}
			$total = $order->get_total( 'edit' );
		} else {
			if ( ! WC()->cart ) {
				return 'cart';
			}
			if ( Plugin::instance()->get( TopUpCart::class )->cart_has_topup() ) {
				return 'topup';
			}
			if ( get_woocommerce_currency() !== $currency->code() ) {
				return 'currency';
			}
			$total = WC()->cart->get_total( 'edit' );
		}

		try {
			$needed = Money::from_wc_amount( $total, $currency );
		} catch ( MoneyException $e ) {
			return 'amount';
		}
		return $summary['available']->compare( $needed ) >= 0 ? '' : 'insufficient';
	}

	/**
	 * Checkout fields: description and the available balance.
	 *
	 * @since 1.0.0
	 */
	public function payment_fields() {
		if ( '' !== $this->description ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			$summary = $this->accounts()->summary( $user_id );
			echo '<p class="ollet-checkout-balance">';
			/* translators: %s: available wallet balance. */
			printf( esc_html__( 'Available balance: %s', 'ollet-wallet-for-woocommerce' ), wp_kses_post( Format::price( $summary['available'] ) ) );
			echo '</p>';
		}
	}

	/**
	 * Pays the order from the wallet.
	 *
	 * @since 1.0.0
	 * @param int $order_id Order id.
	 * @return array<string, string>
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return $this->fail( __( 'The order could not be found.', 'ollet-wallet-for-woocommerce' ) );
		}

		// The wallet owner must be the person checking out.
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || (int) $order->get_customer_id() !== $user_id ) {
			return $this->fail( __( 'Please log in to the account that placed this order to pay with its wallet.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( Plugin::instance()->get( \OlletWalletForWooCommerce\TopUp\TopUpFulfilment::class )->is_topup_order( $order ) ) {
			return $this->fail( __( 'A wallet top-up cannot be paid with the wallet itself.', 'ollet-wallet-for-woocommerce' ) );
		}

		$result = $this->payments()->pay( $order );
		if ( is_wp_error( $result ) ) {
			$message = 'ollet_insufficient_funds' === $result->get_error_code()
				? __( 'Your wallet balance is not enough to pay for this order. Please choose another payment method.', 'ollet-wallet-for-woocommerce' )
				: $result->get_error_message();
			$order->add_order_note(
				/* translators: %s: error code. */
				sprintf( __( 'Ollet: wallet payment failed (%s).', 'ollet-wallet-for-woocommerce' ), $result->get_error_code() )
			);
			return $this->fail( $message );
		}

		if ( ! $order->is_paid() ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: ledger transaction id. */
					__( 'Ollet: %1$s paid from the customer\'s wallet (transaction %2$s).', 'ollet-wallet-for-woocommerce' ),
					Format::plain( Money::of_minor( $result->total_minor(), $this->accounts()->summary( $user_id )['currency'] ) ),
					$result->txn_id()
				)
			);
			$order->payment_complete( $result->txn_id() );
		}

		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Refunds to the wallet. Called by WooCommerce after it created the refund object.
	 *
	 * @since 1.0.0
	 * @param int        $order_id Order id.
	 * @param float|null $amount   Amount.
	 * @param string     $reason   Reason.
	 * @return bool|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'ollet_order_missing', __( 'The order could not be found.', 'ollet-wallet-for-woocommerce' ) );
		}
		$currency = $this->payments()->currency_for( $order );
		if ( null === $currency || null === $amount ) {
			return new \WP_Error( 'ollet_invalid_amount', __( 'This refund cannot be returned to the wallet.', 'ollet-wallet-for-woocommerce' ) );
		}
		try {
			$money = Money::from_wc_amount( $amount, $currency );
		} catch ( MoneyException $e ) {
			return new \WP_Error( 'ollet_invalid_amount', __( 'The refund amount is not valid.', 'ollet-wallet-for-woocommerce' ) );
		}

		$refund_id = $this->current_refund_id( $order, $money );
		$key       = $refund_id > 0 ? 'refund:' . $refund_id : 'refund:' . $order->get_id() . ':' . wp_generate_uuid4();
		$note      = '' !== trim( (string) $reason )
			/* translators: 1: order number, 2: refund reason. */
			? sprintf( __( 'Refund for order #%1$s: %2$s', 'ollet-wallet-for-woocommerce' ), $order->get_order_number(), $reason )
			/* translators: %s: order number. */
			: sprintf( __( 'Refund for order #%s', 'ollet-wallet-for-woocommerce' ), $order->get_order_number() );

		$result = $this->payments()->refund( $order, $money, $key, $note, array( 'refund_id' => (string) $refund_id ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$order->add_order_note(
			/* translators: %s: amount. */
			sprintf( __( 'Ollet: %s refunded to the customer\'s wallet.', 'ollet-wallet-for-woocommerce' ), Format::plain( $money ) )
		);
		return true;
	}

	/**
	 * Finds the refund WooCommerce just created for this amount (newest first, not yet in the ledger).
	 *
	 * @param \WC_Order $order Order.
	 * @param Money     $money Amount.
	 */
	private function current_refund_id( \WC_Order $order, Money $money ): int {
		$refund_ids = wc_get_orders(
			array(
				'type'    => 'shop_order_refund',
				'parent'  => $order->get_id(),
				'limit'   => 10,
				'orderby' => 'ID',
				'order'   => 'DESC',
				'return'  => 'ids',
			)
		);
		$entries    = Plugin::instance()->get( EntryRepository::class );
		foreach ( (array) $refund_ids as $refund_id ) {
			$refund = wc_get_order( (int) $refund_id );
			if ( ! $refund instanceof \WC_Order_Refund ) {
				continue;
			}
			try {
				$matches = Money::from_wc_amount( $refund->get_amount(), $money->currency() )->equals( $money );
			} catch ( MoneyException $e ) {
				$matches = false;
			}
			if ( $matches && null === $entries->find_by_idempotency_key( 'refund:' . (int) $refund_id ) ) {
				return (int) $refund_id;
			}
		}
		return 0;
	}

	/**
	 * Adds a checkout error and returns the failure response.
	 *
	 * @param string $message Message.
	 * @return array<string, string>
	 */
	private function fail( string $message ): array {
		wc_add_notice( $message, 'error' );
		return array(
			'result'   => 'failure',
			'redirect' => '',
		);
	}

	/**
	 * Account service.
	 */
	private function accounts(): AccountService {
		return Plugin::instance()->get( AccountService::class );
	}

	/**
	 * Order payments service.
	 */
	private function payments(): OrderPayments {
		return Plugin::instance()->get( OrderPayments::class );
	}
}
