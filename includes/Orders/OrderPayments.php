<?php
/**
 * Wallet payments on orders.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Orders;

use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\LedgerService;
use OlletWalletForWooCommerce\Ledger\PostingRequest;
use OlletWalletForWooCommerce\Ledger\PostingResult;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Money\Currency;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Math;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\MoneyException;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\Support\Hookable;
use OlletWalletForWooCommerce\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Pays orders from the wallet and returns wallet money on refunds and cancellations.
 *
 * The ledger is the source of truth for what an order paid and got back: payments
 * are `order_payment` debits and refunds are `order_refund` credits, both linked to
 * the order. Refunds restore the fund types the payment used, proportionally for
 * partial refunds, and can never exceed what is left to refund.
 *
 * @since 1.0.0
 */
final class OrderPayments implements Hookable {

	const GATEWAY_ID = 'ollet_wallet';

	/**
	 * Ledger service.
	 *
	 * @var LedgerService
	 */
	private LedgerService $ledger;

	/**
	 * Entry repository.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Currency registry.
	 *
	 * @var CurrencyRegistry
	 */
	private CurrencyRegistry $currencies;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param LedgerService    $ledger     Ledger service.
	 * @param EntryRepository  $entries    Entry repository.
	 * @param CurrencyRegistry $currencies Currency registry.
	 * @param Settings         $settings   Settings.
	 */
	public function __construct( LedgerService $ledger, EntryRepository $entries, CurrencyRegistry $currencies, Settings $settings ) {
		$this->ledger     = $ledger;
		$this->entries    = $entries;
		$this->currencies = $currencies;
		$this->settings   = $settings;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'return_on_cancel' ), 20 );
	}

	/**
	 * Wallet currency for an order, or null when the order uses another currency.
	 *
	 * @since 1.0.0
	 * @param \WC_Order $order Order.
	 */
	public function currency_for( \WC_Order $order ): ?Currency {
		$base = $this->currencies->base();
		return $order->get_currency() === $base->code() ? $base : null;
	}

	/**
	 * Debits the full order total from the customer's wallet. Idempotent per order.
	 *
	 * @since 1.0.0
	 * @param \WC_Order $order Order.
	 * @return PostingResult|\WP_Error
	 */
	public function pay( \WC_Order $order ) {
		$user_id  = (int) $order->get_customer_id();
		$currency = $this->currency_for( $order );
		if ( $user_id <= 0 ) {
			return new \WP_Error( 'ollet_login_required', __( 'Please log in to pay with your wallet.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( null === $currency ) {
			return new \WP_Error( 'ollet_currency_mismatch', __( 'Your wallet cannot be used to pay in this currency.', 'ollet-wallet-for-woocommerce' ) );
		}
		try {
			$total = Money::from_wc_amount( $order->get_total( 'edit' ), $currency );
		} catch ( MoneyException $e ) {
			return new \WP_Error( 'ollet_invalid_amount', __( 'The order total could not be read.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( ! $total->is_positive() ) {
			return new \WP_Error( 'ollet_nothing_to_pay', __( 'There is nothing to pay for this order.', 'ollet-wallet-for-woocommerce' ) );
		}

		return $this->ledger->post(
			PostingRequest::debit( $user_id, $total, Reasons::ORDER_PAYMENT )
				->idempotency_key( 'order_payment:' . $order->get_id() )
				->from_source( 'order', $order->get_id() )
				/* translators: %s: order number. */
				->note( sprintf( __( 'Payment for order #%s', 'ollet-wallet-for-woocommerce' ), $order->get_order_number() ) )
				->actor( get_current_user_id() > 0 ? get_current_user_id() : null )
		);
	}

	/**
	 * What the wallet paid for an order, per fund type (positive minor units).
	 *
	 * @since 1.0.0
	 * @param int $order_id Order id.
	 * @return array<string, int>
	 */
	public function paid_allocation( int $order_id ): array {
		$paid = array();
		foreach ( $this->entries->net_by_source( 'order', $order_id, Reasons::ORDER_PAYMENT ) as $fund_type => $net ) {
			if ( $net < 0 ) {
				$paid[ $fund_type ] = -$net;
			}
		}
		return $paid;
	}

	/**
	 * What is left to return to the wallet for an order, per fund type.
	 *
	 * @since 1.0.0
	 * @param int $order_id Order id.
	 * @return array<string, int>
	 */
	public function refundable_allocation( int $order_id ): array {
		$refunded  = $this->entries->net_by_source( 'order', $order_id, Reasons::ORDER_REFUND );
		$remaining = array();
		foreach ( $this->paid_allocation( $order_id ) as $fund_type => $paid ) {
			$left = $paid - max( 0, $refunded[ $fund_type ] ?? 0 );
			if ( $left > 0 ) {
				$remaining[ $fund_type ] = $left;
			}
		}
		return $remaining;
	}

	/**
	 * Summary of an order's wallet activity, in minor units.
	 *
	 * @since 1.0.0
	 * @param int $order_id Order id.
	 * @return array{paid:int,refunded:int,refundable:int}
	 */
	public function summary( int $order_id ): array {
		$paid       = array_sum( $this->paid_allocation( $order_id ) );
		$refundable = array_sum( $this->refundable_allocation( $order_id ) );
		return array(
			'paid'       => $paid,
			'refunded'   => $paid - $refundable,
			'refundable' => $refundable,
		);
	}

	/**
	 * Returns money to the wallet for an order, restoring the original fund types.
	 *
	 * The cap is checked while holding the account lock, so concurrent refunds can never
	 * return more than the wallet paid.
	 *
	 * @since 1.0.0
	 * @param \WC_Order             $order Order.
	 * @param Money                 $amount Amount to return.
	 * @param string                $key    Idempotency key.
	 * @param string                $note   Customer-visible note.
	 * @param array<string, string> $meta Entry meta.
	 * @return PostingResult|\WP_Error
	 */
	public function refund( \WC_Order $order, Money $amount, string $key, string $note, array $meta = array() ) {
		$user_id = (int) $order->get_customer_id();
		if ( $user_id <= 0 || ! $amount->is_positive() ) {
			return new \WP_Error( 'ollet_invalid_amount', __( 'The refund amount must be greater than zero.', 'ollet-wallet-for-woocommerce' ) );
		}

		return $this->ledger->with_account_lock(
			$user_id,
			function () use ( $order, $amount, $key, $note, $meta, $user_id ) {
				$existing = $this->entries->find_by_idempotency_key( $key );
				if ( null !== $existing ) {
					return new PostingResult( $this->entries->find_by_txn( $existing->txn_id ), true );
				}

				$remaining = $this->refundable_allocation( $order->get_id() );
				$total     = array_sum( $remaining );
				if ( $amount->minor() > $total ) {
					return new \WP_Error(
						'ollet_refund_too_large',
						sprintf(
							/* translators: %s: amount that can still be refunded. */
							__( 'Only %s paid from the wallet can still be refunded to it.', 'ollet-wallet-for-woocommerce' ),
							Format::plain( Money::of_minor( $total, $amount->currency() ) )
						)
					);
				}

				$allocation = $amount->minor() === $total ? $remaining : array_filter( Math::allocate( $amount->minor(), $remaining ) );

				$request = PostingRequest::credit( $user_id, $amount, (string) array_key_first( $allocation ), Reasons::ORDER_REFUND )
					->allocation( $allocation )
					->idempotency_key( $key )
					->from_source( 'order', $order->get_id() )
					->note( $note )
					->actor( get_current_user_id() > 0 ? get_current_user_id() : null )
					->bypass_lock();
				foreach ( $meta as $meta_key => $value ) {
					$request->meta( $meta_key, $value );
				}

				return $this->ledger->post( $request );
			}
		);
	}

	/**
	 * Returns the unrefunded wallet payment when a wallet-paid order is cancelled.
	 *
	 * Refunds that were made outside the wallet ("refund manually") are subtracted, so
	 * the customer is never paid back twice.
	 *
	 * @since 1.0.0
	 * @param int $order_id Order id.
	 */
	public function return_on_cancel( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || self::GATEWAY_ID !== $order->get_payment_method() || ! $this->settings->enabled( 'refund_on_cancel' ) ) {
			return;
		}
		$currency = $this->currency_for( $order );
		if ( null === $currency ) {
			return;
		}

		$manual = 0;
		try {
			foreach ( $order->get_refunds() as $refund ) {
				if ( ! $refund->get_refunded_payment() ) {
					$manual += Money::from_wc_amount( $refund->get_amount(), $currency )->minor();
				}
			}
		} catch ( MoneyException $e ) {
			return;
		}

		$due = array_sum( $this->refundable_allocation( $order->get_id() ) ) - $manual;
		if ( $due <= 0 ) {
			return;
		}

		$result = $this->refund(
			$order,
			Money::of_minor( $due, $currency ),
			'order_cancel:' . $order->get_id(),
			/* translators: %s: order number. */
			sprintf( __( 'Order #%s cancelled', 'ollet-wallet-for-woocommerce' ), $order->get_order_number() ),
			array( 'trigger' => 'cancel' )
		);

		if ( is_wp_error( $result ) ) {
			/* translators: %s: error message. */
			$order->add_order_note( sprintf( __( 'Ollet: the wallet payment could not be returned automatically: %s', 'ollet-wallet-for-woocommerce' ), $result->get_error_message() ) );
			return;
		}
		if ( ! $result->is_duplicate() ) {
			/* translators: %s: amount. */
			$order->add_order_note( sprintf( __( 'Ollet: order cancelled, %s returned to the customer\'s wallet.', 'ollet-wallet-for-woocommerce' ), Format::plain( Money::of_minor( $due, $currency ) ) ) );
		}
	}
}
