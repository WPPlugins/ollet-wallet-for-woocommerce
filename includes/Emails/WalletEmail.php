<?php
/**
 * Base class of the wallet emails.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Emails;

use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Frontend\MyAccount;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Shared behaviour: loads one ledger transaction and emails its owner.
 *
 * Triggered with a transaction id (string), so WooCommerce can defer the email safely.
 *
 * @since 1.0.0
 */
abstract class WalletEmail extends \WC_Email {

	/**
	 * Amount of the transaction.
	 *
	 * @var Money|null
	 */
	protected ?Money $amount = null;

	/**
	 * Available balance after the transaction.
	 *
	 * @var Money|null
	 */
	protected ?Money $balance = null;

	/**
	 * Reason label.
	 *
	 * @var string
	 */
	protected string $reason_label = '';

	/**
	 * Customer-visible note.
	 *
	 * @var string
	 */
	protected string $note = '';

	/**
	 * Action that triggers this email (without the `_notification` suffix).
	 *
	 * @return string
	 */
	abstract protected function trigger_action(): string;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->customer_email = true;
		$this->template_base  = OLLET_PATH . 'templates/';
		$this->placeholders   = array_merge(
			array(
				'{amount}'  => '',
				'{balance}' => '',
			),
			$this->placeholders
		);

		add_action( $this->trigger_action() . '_notification', array( $this, 'trigger' ), 10, 1 );

		parent::__construct();
	}

	/**
	 * Sends the email for a ledger transaction.
	 *
	 * @since 1.0.0
	 * @param string $txn_id Ledger transaction id.
	 */
	public function trigger( $txn_id ) {
		$this->setup_locale();

		$entries = Plugin::instance()->get( EntryRepository::class )->find_by_txn( (string) $txn_id );
		if ( array() !== $entries ) {
			$first = $entries[0];
			$user  = get_user_by( 'id', $first->user_id );
			if ( $user instanceof \WP_User && is_email( $user->user_email ) ) {
				$currency = Plugin::instance()->get( CurrencyRegistry::class )->get( $first->currency );
				$total    = 0;
				foreach ( $entries as $entry ) {
					$total += $entry->amount_minor;
				}
				$this->object       = $user;
				$this->recipient    = $user->user_email;
				$this->amount       = Money::of_minor( $total, $currency );
				$this->balance      = Plugin::instance()->get( AccountService::class )->summary( $first->user_id, $currency )['available'];
				$this->reason_label = Plugin::instance()->get( Reasons::class )->label( $first->reason );
				$this->note         = (string) $first->note;

				$this->placeholders['{amount}']  = wp_strip_all_tags( html_entity_decode( (string) wc_price( $this->amount->to_decimal(), array( 'currency' => $currency->code() ) ), ENT_QUOTES ) );
				$this->placeholders['{balance}'] = wp_strip_all_tags( html_entity_decode( (string) wc_price( $this->balance->to_decimal(), array( 'currency' => $currency->code() ) ), ENT_QUOTES ) );

				if ( $this->is_enabled() && $this->get_recipient() ) {
					$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
				}
			}
		}

		$this->restore_locale();
	}

	/**
	 * Template variables shared by HTML and plain text.
	 *
	 * @param bool $plain Whether the plain text version is rendered.
	 * @return array<string, mixed>
	 */
	protected function template_args( bool $plain ): array {
		return array(
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'user'               => $this->object,
			'amount'             => $this->amount,
			'balance'            => $this->balance,
			'reason_label'       => $this->reason_label,
			'note'               => $this->note,
			'wallet_url'         => MyAccount::url(),
			'sent_to_admin'      => false,
			'plain_text'         => $plain,
			'email'              => $this,
		);
	}

	/**
	 * HTML content.
	 *
	 * @since 1.0.0
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain text content.
	 *
	 * @since 1.0.0
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}
}
