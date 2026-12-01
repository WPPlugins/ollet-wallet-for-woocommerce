<?php
/**
 * Top-up fulfilment.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\TopUp;

use OlletWalletForWooCommerce\Accounts\Account;
use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Ledger\LedgerService;
use OlletWalletForWooCommerce\Ledger\PostingRequest;
use OlletWalletForWooCommerce\Ledger\PostingResult;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Money\Currency;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\MoneyException;
use OlletWalletForWooCommerce\Money\Parser;
use OlletWalletForWooCommerce\Support\AuditLog;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\Support\Hookable;
use OlletWalletForWooCommerce\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Credits paid top-ups and reverses refunded ones.
 *
 * Credit: only once the order is paid, once per line item (`topup:{order}:{item}`), as
 * customer funds. Pending, on-hold and failed payments never create credit.
 * Reversal: when a top-up order is refunded, the refunded part is debited from the
 * customer's funds as far as they are still available. The wallet never goes negative;
 * any shortfall is recorded on the order for the store owner. A refund is never blocked.
 *
 * @since 1.0.0
 */
final class TopUpFulfilment implements Hookable {

	const META_SHORTFALL = '_ollet_topup_shortfall';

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
	 * Account repository.
	 *
	 * @var AccountRepository
	 */
	private AccountRepository $accounts;

	/**
	 * Currency registry.
	 *
	 * @var CurrencyRegistry
	 */
	private CurrencyRegistry $currencies;

	/**
	 * Top-up product.
	 *
	 * @var TopUpProduct
	 */
	private TopUpProduct $product;

	/**
	 * Audit log.
	 *
	 * @var AuditLog
	 */
	private AuditLog $audit;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param LedgerService     $ledger     Ledger service.
	 * @param EntryRepository   $entries    Entry repository.
	 * @param AccountRepository $accounts   Account repository.
	 * @param CurrencyRegistry  $currencies Currency registry.
	 * @param TopUpProduct      $product    Top-up product.
	 * @param AuditLog          $audit      Audit log.
	 * @param Logger            $logger     Logger.
	 */
	public function __construct( LedgerService $ledger, EntryRepository $entries, AccountRepository $accounts, CurrencyRegistry $currencies, TopUpProduct $product, AuditLog $audit, Logger $logger ) {
		$this->ledger     = $ledger;
		$this->entries    = $entries;
		$this->accounts   = $accounts;
		$this->currencies = $currencies;
		$this->product    = $product;
		$this->audit      = $audit;
		$this->logger     = $logger;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'woocommerce_payment_complete', array( $this, 'credit_order' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'credit_order' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'credit_order' ), 20 );
		add_action( 'woocommerce_order_refunded', array( $this, 'reverse_refund' ), 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'note_cancellation' ), 20 );
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'complete_topup_orders' ), 20, 3 );
	}

	/**
	 * Top-up line items of an order: item id => requested Money.
	 *
	 * @since 1.0.0
	 * @param \WC_Order $order Order.
	 * @return array<int, Money>
	 */
	public function topup_items( \WC_Order $order ): array {
		$items    = array();
		$currency = $this->currency_for( $order );
		if ( null === $currency ) {
			return $items;
		}
		foreach ( $order->get_items() as $item_id => $item ) {
			$amount = $item->get_meta( TopUpCart::ITEM_META );
			if ( '' === $amount || $item->get_meta( TopUpCart::ITEM_CUR ) !== $currency->code() ) {
				continue;
			}
			try {
				$items[ (int) $item_id ] = Money::of_minor( Parser::canonical( (string) $amount, $currency->scale() ), $currency );
			} catch ( MoneyException $e ) {
				continue;
			}
		}
		return $items;
	}

	/**
	 * Whether an order contains a wallet top-up.
	 *
	 * @since 1.0.0
	 * @param \WC_Order $order Order.
	 */
	public function is_topup_order( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( '' !== $item->get_meta( TopUpCart::ITEM_META ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Credits the top-ups of a paid order. Safe to call any number of times.
	 *
	 * @since 1.0.0
	 * @param int $order_id Order id.
	 */
	public function credit_order( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund || ! $this->is_topup_order( $order ) ) {
			return;
		}
		// Paid status alone is not enough: cash on delivery orders are "processing" before any money
		// arrives. WooCommerce only sets the paid date when the payment is actually confirmed.
		if ( ! $order->is_paid() || null === $order->get_date_paid() ) {
			return;
		}

		$user_id = (int) $order->get_customer_id();
		if ( $user_id <= 0 ) {
			$this->note_once( $order, 'guest', __( 'Ollet: this top-up was not credited because the order has no customer account. Please assign a customer and add the funds manually.', 'ollet-wallet-for-woocommerce' ) );
			return;
		}

		$items = $this->topup_items( $order );
		if ( array() === $items ) {
			$this->note_once(
				$order,
				'currency',
				sprintf(
					/* translators: 1: order currency, 2: wallet currency. */
					__( 'Ollet: this top-up was not credited because the order currency (%1$s) differs from the wallet currency (%2$s). Please add the funds manually.', 'ollet-wallet-for-woocommerce' ),
					$order->get_currency(),
					$this->currencies->base()->code()
				)
			);
			return;
		}

		foreach ( $items as $item_id => $requested ) {
			$item = $order->get_item( $item_id );
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}

			try {
				$paid = Money::from_wc_amount( $item->get_total(), $requested->currency() );
			} catch ( MoneyException $e ) {
				$this->logger->error( 'Top-up line total is not representable.', array( 'order_id' => $order->get_id() ) );
				continue;
			}

			// Credit what was actually charged for the line, never more than what was requested.
			$credit = $paid->min( $requested );
			if ( ! $credit->is_positive() ) {
				continue;
			}

			$result = $this->ledger->post(
				PostingRequest::credit( $user_id, $credit, FundTypes::CUSTOMER_FUNDS, Reasons::TOPUP )
					->idempotency_key( 'topup:' . $order->get_id() . ':' . $item_id )
					->from_source( 'order', $order->get_id() )
					/* translators: %s: order number. */
					->note( sprintf( __( 'Top-up, order #%s', 'ollet-wallet-for-woocommerce' ), $order->get_order_number() ) )
					->meta( 'order_item_id', (string) $item_id )
					->bypass_lock()
			);

			if ( is_wp_error( $result ) ) {
				$this->note_once(
					$order,
					'failed_' . $item_id,
					/* translators: %s: error message. */
					sprintf( __( 'Ollet: the top-up could not be credited: %s Please check the wallet and add the funds manually if needed.', 'ollet-wallet-for-woocommerce' ), $result->get_error_message() )
				);
				$this->logger->error( 'Top-up credit failed: ' . $result->get_error_code(), array( 'order_id' => $order->get_id() ) );
				continue;
			}
			if ( $result->is_duplicate() ) {
				continue;
			}

			$order->add_order_note(
				sprintf(
					/* translators: 1: amount, 2: ledger entry id. */
					__( 'Ollet: %1$s added to the customer\'s wallet (entry #%2$d).', 'ollet-wallet-for-woocommerce' ),
					Format::plain( $credit ),
					$result->first()->id
				)
			);
			if ( $credit->compare( $requested ) < 0 ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: requested amount, 2: credited amount. */
						__( 'Ollet: the customer requested %1$s but only %2$s was charged for the top-up, so %2$s was credited.', 'ollet-wallet-for-woocommerce' ),
						Format::plain( $requested ),
						Format::plain( $credit )
					)
				);
			}

			/**
			 * Fires after a paid top-up was credited to a wallet.
			 *
			 * @since 1.0.0
			 * @param \OlletWalletForWooCommerce\Ledger\Entry $entry The credit entry.
			 * @param \WC_Order                               $order The top-up order.
			 */
			do_action( 'ollet_topup_credited', $result->first(), $order );
		}
	}

	/**
	 * Reverses the refunded part of a top-up order.
	 *
	 * @since 1.0.0
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public function reverse_refund( $order_id, $refund_id ): void {
		$order  = wc_get_order( (int) $order_id );
		$refund = wc_get_order( (int) $refund_id );
		if ( ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund || ! $this->is_topup_order( $order ) ) {
			return;
		}
		$user_id  = (int) $order->get_customer_id();
		$currency = $this->currency_for( $order );
		if ( $user_id <= 0 || null === $currency ) {
			return;
		}

		$portion = $this->refunded_topup_portion( $order, $refund, $currency );
		if ( null === $portion || ! $portion->is_positive() ) {
			return;
		}

		$outcome = $this->ledger->with_account_lock(
			$user_id,
			function ( Account $account ) use ( $order, $refund, $portion, $currency, $user_id ) {
				$credited = array_sum( $this->entries->net_by_source( 'order', $order->get_id(), Reasons::TOPUP ) );
				$reversed = -array_sum( $this->entries->net_by_source( 'order', $order->get_id(), Reasons::TOPUP_REVERSAL ) );
				$due      = min( $portion->minor(), max( 0, $credited - $reversed ) );
				if ( $due <= 0 ) {
					return array( 0, 0 );
				}

				$funds = $this->accounts->fund_balances( $account->id );
				$take  = max( 0, min( $due, $funds[ FundTypes::CUSTOMER_FUNDS ] ?? 0, $account->available_minor() ) );

				if ( $take > 0 ) {
					$result = $this->ledger->post(
						PostingRequest::debit( $user_id, Money::of_minor( $take, $currency ), Reasons::TOPUP_REVERSAL )
							->fund_type( FundTypes::CUSTOMER_FUNDS )
							->idempotency_key( 'topup_reversal:' . $refund->get_id() )
							->from_source( 'order', $order->get_id() )
							/* translators: %s: order number. */
							->note( sprintf( __( 'Top-up refunded, order #%s', 'ollet-wallet-for-woocommerce' ), $order->get_order_number() ) )
							->meta( 'refund_id', (string) $refund->get_id() )
							->bypass_lock()
					);
					if ( $result instanceof PostingResult && $result->is_duplicate() ) {
						return array( 0, 0 );
					}
					if ( is_wp_error( $result ) ) {
						$take = 0;
					}
				}
				return array( $take, $due - $take );
			}
		);

		if ( is_wp_error( $outcome ) ) {
			$this->logger->error( 'Top-up reversal failed: ' . $outcome->get_error_code(), array( 'order_id' => $order->get_id() ) );
			$order->add_order_note( __( 'Ollet: the refunded top-up could not be removed from the wallet. Please review the customer\'s wallet.', 'ollet-wallet-for-woocommerce' ) );
			return;
		}

		list( $taken, $shortfall ) = $outcome;
		if ( $taken > 0 ) {
			$order->add_order_note(
				/* translators: %s: amount. */
				sprintf( __( 'Ollet: %s removed from the customer\'s wallet because the top-up was refunded.', 'ollet-wallet-for-woocommerce' ), Format::plain( Money::of_minor( $taken, $currency ) ) )
			);
		}
		if ( $shortfall > 0 ) {
			$total = (int) $order->get_meta( self::META_SHORTFALL ) + $shortfall;
			$order->update_meta_data( self::META_SHORTFALL, $total );
			$order->save();
			$order->add_order_note(
				sprintf(
					/* translators: %s: amount. */
					__( 'Ollet: %s of the refunded top-up had already been spent and could not be removed from the wallet. The wallet was not taken below zero; please review this refund.', 'ollet-wallet-for-woocommerce' ),
					Format::plain( Money::of_minor( $shortfall, $currency ) )
				)
			);
			$this->audit->record(
				'topup_reversal_shortfall',
				'order',
				$order->get_id(),
				array(
					'refund_id'       => $refund->get_id(),
					'shortfall_minor' => $shortfall,
				)
			);
		}
	}

	/**
	 * A cancelled order does not return money, so the credit is kept; the note says so.
	 *
	 * @since 1.0.0
	 * @param int $order_id Order id.
	 */
	public function note_cancellation( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->is_topup_order( $order ) ) {
			return;
		}
		if ( array_sum( $this->entries->net_by_source( 'order', $order->get_id(), Reasons::TOPUP ) ) > 0 ) {
			$order->add_order_note( __( 'Ollet: the order was cancelled after the top-up was credited. The wallet funds were kept because cancelling does not return the payment. Refund the order to remove them.', 'ollet-wallet-for-woocommerce' ) );
		}
	}

	/**
	 * Marks paid top-up-only orders as completed: there is nothing to ship.
	 *
	 * @since 1.0.0
	 * @param string    $status   Status after payment.
	 * @param int       $order_id Order id.
	 * @param \WC_Order $order    Order.
	 */
	public function complete_topup_orders( $status, $order_id, $order = null ) {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->is_topup_order( $order ) ) {
			return $status;
		}
		foreach ( $order->get_items() as $item ) {
			if ( '' === $item->get_meta( TopUpCart::ITEM_META ) ) {
				return $status;
			}
		}
		return 'completed';
	}

	/**
	 * Part of a refund that belongs to top-up line items.
	 *
	 * @param \WC_Order        $order    Order.
	 * @param \WC_Order_Refund $refund   Refund.
	 * @param Currency         $currency Wallet currency.
	 */
	private function refunded_topup_portion( \WC_Order $order, \WC_Order_Refund $refund, Currency $currency ): ?Money {
		try {
			$topup_ids = array_keys( $this->topup_items( $order ) );
			$by_item   = 0;
			$has_items = false;
			foreach ( $refund->get_items() as $refund_item ) {
				$has_items = true;
				$original  = (int) $refund_item->get_meta( '_refunded_item_id' );
				if ( in_array( $original, $topup_ids, true ) ) {
					$by_item += abs( Money::from_wc_amount( $refund_item->get_total(), $currency )->minor() );
				}
			}
			if ( $has_items ) {
				return Money::of_minor( $by_item, $currency );
			}

			// Amount-only refund: attribute it to the top-up lines first.
			$topup_total = 0;
			foreach ( $topup_ids as $item_id ) {
				$item         = $order->get_item( $item_id );
				$topup_total += $item ? Money::from_wc_amount( $item->get_total(), $currency )->minor() : 0;
			}
			$amount = Money::from_wc_amount( $refund->get_amount(), $currency )->minor();
			return Money::of_minor( min( $amount, $topup_total ), $currency );
		} catch ( MoneyException $e ) {
			$this->logger->error( 'Refund amount is not representable.', array( 'order_id' => $order->get_id() ) );
			return null;
		}
	}

	/**
	 * Wallet currency usable for an order, or null when the order is in another currency.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function currency_for( \WC_Order $order ): ?Currency {
		$base = $this->currencies->base();
		return $order->get_currency() === $base->code() ? $base : null;
	}

	/**
	 * Adds an order note only once per kind, so repeated status changes do not spam notes.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $kind  Note kind.
	 * @param string    $note  Note text.
	 */
	private function note_once( \WC_Order $order, string $kind, string $note ): void {
		$key = '_ollet_note_' . $kind;
		if ( $order->get_meta( $key ) ) {
			return;
		}
		$order->update_meta_data( $key, '1' );
		$order->save();
		$order->add_order_note( $note );
	}
}
