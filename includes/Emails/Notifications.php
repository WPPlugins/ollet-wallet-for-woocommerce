<?php
/**
 * Email registration and triggers.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Emails;

use OlletWalletForWooCommerce\Ledger\PostingRequest;
use OlletWalletForWooCommerce\Ledger\PostingResult;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Support\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the wallet emails and decides, per committed posting, whether to send one.
 *
 * A posting can force the decision with the request meta "notify" = "yes" or "no".
 * Otherwise: top-ups, refunds and cashback email the customer; refunded top-ups taken
 * back email the customer; order payments never do (the order emails cover them).
 *
 * @since 1.0.0
 */
final class Notifications implements Hookable {

	const CREDITED_ACTION = 'ollet_wallet_credited';
	const DEBITED_ACTION  = 'ollet_wallet_debited';

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'woocommerce_email_classes', array( $this, 'email_classes' ) );
		add_filter( 'woocommerce_email_actions', array( $this, 'email_actions' ) );
		add_action( 'ollet_ledger_transaction_posted', array( $this, 'on_posting' ), 10, 2 );
	}

	/**
	 * Adds the email classes.
	 *
	 * @since 1.0.0
	 * @param array<string, \WC_Email> $emails Email objects.
	 * @return array<string, \WC_Email>
	 */
	public function email_classes( $emails ) {
		$emails['Ollet_Wallet_Credited'] = new WalletCreditedEmail();
		$emails['Ollet_Wallet_Debited']  = new WalletDebitedEmail();

		/**
		 * Filters the Ollet email classes.
		 *
		 * @since 1.0.0
		 * @param array<string, \WC_Email> $emails All WooCommerce email objects.
		 */
		return apply_filters( 'ollet_email_classes', $emails );
	}

	/**
	 * Lets WooCommerce load the mailer (and optionally defer sending) for our actions.
	 *
	 * @since 1.0.0
	 * @param string[] $actions Actions.
	 * @return string[]
	 */
	public function email_actions( $actions ) {
		$actions[] = self::CREDITED_ACTION;
		$actions[] = self::DEBITED_ACTION;
		return $actions;
	}

	/**
	 * Decides whether a committed posting emails the customer.
	 *
	 * @since 1.0.0
	 * @param PostingResult  $result  Posted entries.
	 * @param PostingRequest $request Request.
	 */
	public function on_posting( $result, $request ): void {
		if ( ! $result instanceof PostingResult || ! $request instanceof PostingRequest ) {
			return;
		}

		$forced = $request->meta['notify'] ?? '';
		if ( 'no' === $forced ) {
			return;
		}

		if ( $request->is_credit() ) {
			$default = in_array( $request->reason, array( Reasons::TOPUP, Reasons::ORDER_REFUND, Reasons::CASHBACK ), true );
			if ( 'yes' === $forced || $default ) {
				do_action( 'ollet_wallet_credited', $result->txn_id() );
			}
			return;
		}

		$default = Reasons::TOPUP_REVERSAL === $request->reason;
		if ( 'yes' === $forced || $default ) {
			do_action( 'ollet_wallet_debited', $result->txn_id() );
		}
	}
}
