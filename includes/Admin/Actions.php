<?php
/**
 * Admin actions.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Admin;

use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Install\Capabilities;
use OlletWalletForWooCommerce\Ledger\Entry;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Ledger\LedgerService;
use OlletWalletForWooCommerce\Ledger\PostingRequest;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Ledger\Reconciler;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\MoneyException;
use OlletWalletForWooCommerce\Orders\OrderPayments;
use OlletWalletForWooCommerce\Support\AuditLog;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\Support\Hookable;
use OlletWalletForWooCommerce\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Handles every state-changing admin request (admin-post.php).
 *
 * Each handler checks a capability and a nonce, validates its input on the server and
 * redirects back with a one-time notice.
 *
 * @since 1.0.0
 */
final class Actions implements Hookable {

	/**
	 * Ledger service.
	 *
	 * @var LedgerService
	 */
	private LedgerService $ledger;

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $accounts;

	/**
	 * Account repository.
	 *
	 * @var AccountRepository
	 */
	private AccountRepository $account_repo;

	/**
	 * Entry repository.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Reconciler.
	 *
	 * @var Reconciler
	 */
	private Reconciler $reconciler;

	/**
	 * Fund types.
	 *
	 * @var FundTypes
	 */
	private FundTypes $fund_types;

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
	 * Order payments.
	 *
	 * @var OrderPayments
	 */
	private OrderPayments $payments;

	/**
	 * Audit log.
	 *
	 * @var AuditLog
	 */
	private AuditLog $audit;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param LedgerService     $ledger       Ledger service.
	 * @param AccountService    $accounts     Account service.
	 * @param AccountRepository $account_repo Account repository.
	 * @param EntryRepository   $entries      Entry repository.
	 * @param Reconciler        $reconciler   Reconciler.
	 * @param FundTypes         $fund_types   Fund types.
	 * @param CurrencyRegistry  $currencies   Currency registry.
	 * @param Settings          $settings     Settings.
	 * @param OrderPayments     $payments     Order payments.
	 * @param AuditLog          $audit        Audit log.
	 */
	public function __construct( LedgerService $ledger, AccountService $accounts, AccountRepository $account_repo, EntryRepository $entries, Reconciler $reconciler, FundTypes $fund_types, CurrencyRegistry $currencies, Settings $settings, OrderPayments $payments, AuditLog $audit ) {
		$this->ledger       = $ledger;
		$this->accounts     = $accounts;
		$this->account_repo = $account_repo;
		$this->entries      = $entries;
		$this->reconciler   = $reconciler;
		$this->fund_types   = $fund_types;
		$this->currencies   = $currencies;
		$this->settings     = $settings;
		$this->payments     = $payments;
		$this->audit        = $audit;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		$handlers = array(
			'ollet_adjust'           => 'adjust',
			'ollet_reverse'          => 'reverse',
			'ollet_set_status'       => 'set_status',
			'ollet_reconcile'        => 'reconcile',
			'ollet_rebuild'          => 'rebuild',
			'ollet_save_settings'    => 'save_settings',
			'ollet_find_customer'    => 'find_customer',
			'ollet_return_to_wallet' => 'return_to_wallet',
		);
		foreach ( $handlers as $action => $method ) {
			add_action( 'admin_post_' . $action, array( $this, $method ) );
		}
		add_filter( 'set_screen_option_ollet_customers_per_page', array( $this, 'save_screen_option' ), 10, 3 );
	}

	/**
	 * Credit or debit from the customer screen.
	 *
	 * @since 1.0.0
	 */
	public function adjust(): void {
		$user_id = $this->guard( Capabilities::MANAGE_WALLETS, 'ollet_adjust_', 'user_id' );
		$back    = AdminPage::customer_url( $user_id );

		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			AdminPage::redirect_with_notice( AdminPage::url( 'customers' ), 'error', __( 'This customer does not exist.', 'ollet-wallet-for-woocommerce' ) );
		}

		$direction = $this->text_field( 'direction' );
		$fund_type = $this->text_field( 'fund_type' );
		$reason    = $this->text_field( 'reason' );
		$note      = $this->text_field( 'note' );
		$request   = $this->text_field( 'request_id' );

		if ( ! in_array( $direction, array( Entry::CREDIT, Entry::DEBIT ), true ) || ! $this->fund_types->exists( $fund_type ) ) {
			AdminPage::redirect_with_notice( $back, 'error', __( 'Please choose a direction and a fund type.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( mb_strlen( $reason ) < 5 ) {
			AdminPage::redirect_with_notice( $back, 'error', __( 'Please give a reason of at least 5 characters. It is kept with the entry.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( ! wp_is_uuid( $request ) ) {
			AdminPage::redirect_with_notice( $back, 'error', __( 'The form has expired. Please try again.', 'ollet-wallet-for-woocommerce' ) );
		}

		$currency = $this->currencies->base();
		try {
			$money = Money::parse( $this->text_field( 'amount' ), $currency, (string) wc_get_price_decimal_separator() );
		} catch ( MoneyException $e ) {
			AdminPage::redirect_with_notice(
				$back,
				'error',
				/* translators: %d: number of decimals. */
				sprintf( __( 'Please enter a valid amount with at most %d decimals.', 'ollet-wallet-for-woocommerce' ), $currency->scale() )
			);
			return;
		}

		$threshold = $this->settings->amount( 'adjustment_confirm_threshold', $currency );
		if ( $threshold && $money->compare( $threshold ) >= 0 && 'yes' !== $this->text_field( 'confirm' ) ) {
			AdminPage::redirect_with_notice(
				$back,
				'warning',
				/* translators: %s: threshold amount. */
				sprintf( __( 'Adjustments of %s or more need the confirmation box to be ticked. Nothing was changed.', 'ollet-wallet-for-woocommerce' ), Format::plain( $threshold ) )
			);
		}

		$posting = Entry::CREDIT === $direction
			? PostingRequest::credit( $user_id, $money, $fund_type, Reasons::ADMIN_ADJUSTMENT )
			: PostingRequest::debit( $user_id, $money, Reasons::ADMIN_ADJUSTMENT )->fund_type( $fund_type );

		$posting
			->idempotency_key( 'admin:' . $request )
			->from_source( 'admin' )
			->actor( get_current_user_id() )
			->internal_note( $reason )
			->note( '' !== $note ? $note : null )
			->meta( 'notify', 'yes' === $this->text_field( 'notify' ) ? 'yes' : 'no' )
			->bypass_lock();

		$result = $this->ledger->post( $posting );
		if ( is_wp_error( $result ) ) {
			AdminPage::redirect_with_notice( $back, 'error', $result->get_error_message() );
		}
		if ( $result->is_duplicate() ) {
			AdminPage::redirect_with_notice( $back, 'info', __( 'This adjustment was already posted. Nothing was changed.', 'ollet-wallet-for-woocommerce' ) );
		}

		AdminPage::redirect_with_notice(
			$back,
			'success',
			Entry::CREDIT === $direction
				/* translators: %s: amount. */
				? sprintf( __( '%s added to the wallet.', 'ollet-wallet-for-woocommerce' ), Format::plain( $money ) )
				/* translators: %s: amount. */
				: sprintf( __( '%s removed from the wallet.', 'ollet-wallet-for-woocommerce' ), Format::plain( $money ) )
		);
	}

	/**
	 * Posts a reversal of an entry.
	 *
	 * @since 1.0.0
	 */
	public function reverse(): void {
		$entry_id = $this->guard( Capabilities::MANAGE_WALLETS, 'ollet_reverse_', 'entry_id' );

		$entry  = $this->entries->find( $entry_id );
		$back   = $entry ? AdminPage::customer_url( $entry->user_id ) : AdminPage::url( 'transactions' );
		$reason = $this->text_field( 'reason' );

		if ( null === $entry ) {
			AdminPage::redirect_with_notice( $back, 'error', __( 'Ledger entry not found.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( mb_strlen( $reason ) < 5 ) {
			AdminPage::redirect_with_notice( $back, 'error', __( 'Please give a reason of at least 5 characters.', 'ollet-wallet-for-woocommerce' ) );
		}

		$result = $this->ledger->reverse(
			$entry_id,
			array(
				'actor'         => get_current_user_id(),
				'internal_note' => $reason,
				/* translators: %d: entry id. */
				'note'          => sprintf( __( 'Correction of entry #%d', 'ollet-wallet-for-woocommerce' ), $entry_id ),
			)
		);
		if ( is_wp_error( $result ) ) {
			AdminPage::redirect_with_notice( $back, 'error', $result->get_error_message() );
		}
		AdminPage::redirect_with_notice(
			$back,
			$result->is_duplicate() ? 'info' : 'success',
			$result->is_duplicate()
				? __( 'This entry was already reversed.', 'ollet-wallet-for-woocommerce' )
				/* translators: 1: original entry id, 2: reversal entry id. */
				: sprintf( __( 'Entry #%1$d reversed by entry #%2$d.', 'ollet-wallet-for-woocommerce' ), $entry_id, $result->first()->id )
		);
	}

	/**
	 * Changes the status of a wallet.
	 *
	 * @since 1.0.0
	 */
	public function set_status(): void {
		$account_id = $this->guard( Capabilities::MANAGE_WALLETS, 'ollet_set_status_', 'account_id' );

		$account = $this->account_repo->find( $account_id );
		$back    = $account ? AdminPage::customer_url( $account->user_id ) : AdminPage::url( 'customers' );
		$reason  = $this->text_field( 'reason' );
		if ( mb_strlen( $reason ) < 5 ) {
			AdminPage::redirect_with_notice( $back, 'error', __( 'Please give a reason of at least 5 characters.', 'ollet-wallet-for-woocommerce' ) );
		}

		$result = $this->accounts->set_status( $account_id, $this->text_field( 'status' ), $reason );
		if ( is_wp_error( $result ) ) {
			AdminPage::redirect_with_notice( $back, 'error', $result->get_error_message() );
		}
		AdminPage::redirect_with_notice( $back, 'success', __( 'Wallet status updated.', 'ollet-wallet-for-woocommerce' ) );
	}

	/**
	 * Runs the ledger check.
	 *
	 * @since 1.0.0
	 */
	public function reconcile(): void {
		$this->guard( Capabilities::MANAGE_WALLETS, 'ollet_reconcile' );
		$report = $this->reconciler->run();
		self::store_report( $report->to_array() );

		AdminPage::redirect_with_notice(
			AdminPage::url( 'tools' ),
			$report->is_clean() ? 'success' : 'warning',
			$report->is_clean()
				? __( 'Ledger check complete: everything matches.', 'ollet-wallet-for-woocommerce' )
				/* translators: %d: number of issues. */
				: sprintf( _n( 'Ledger check complete: %d issue found.', 'Ledger check complete: %d issues found.', count( $report->issues() ), 'ollet-wallet-for-woocommerce' ), count( $report->issues() ) )
		);
	}

	/**
	 * Rebuilds the derived balance tables.
	 *
	 * @since 1.0.0
	 */
	public function rebuild(): void {
		$this->guard( Capabilities::MANAGE_WALLETS, 'ollet_rebuild' );
		if ( 'yes' !== $this->text_field( 'confirm' ) ) {
			AdminPage::redirect_with_notice( AdminPage::url( 'tools' ), 'error', __( 'Please confirm that you have a backup.', 'ollet-wallet-for-woocommerce' ) );
		}

		$fixed  = $this->reconciler->rebuild();
		$report = $this->reconciler->run();
		self::store_report( $report->to_array() );

		AdminPage::redirect_with_notice(
			AdminPage::url( 'tools' ),
			$report->is_clean() ? 'success' : 'warning',
			/* translators: %d: number of wallets. */
			sprintf( _n( 'Stored balances rebuilt for %d wallet.', 'Stored balances rebuilt for %d wallets.', $fixed, 'ollet-wallet-for-woocommerce' ), $fixed )
			. ' ' . ( $report->is_clean() ? __( 'Everything matches now.', 'ollet-wallet-for-woocommerce' ) : __( 'Some issues remain: they are in the ledger itself and need a manual review.', 'ollet-wallet-for-woocommerce' ) )
		);
	}

	/**
	 * Saves the settings.
	 *
	 * @since 1.0.0
	 */
	public function save_settings(): void {
		$this->guard( Capabilities::MANAGE_SETTINGS, 'ollet_save_settings' );

		$fields = array( 'topup_enabled', 'topup_min', 'topup_max', 'topup_presets', 'spend_order', 'hold_ttl_minutes', 'refund_on_cancel', 'adjustment_confirm_threshold', 'scheduled_reconciliation', 'delete_data_on_uninstall' );
		$input  = array();
		foreach ( $fields as $field ) {
			$input[ $field ] = $this->text_field( $field );
		}

		$before = $this->settings->all();
		$clean  = $this->settings->sanitize( $input, $this->currencies->base() );
		$this->settings->update( $clean['values'] );

		$changed = array();
		foreach ( $clean['values'] as $key => $value ) {
			if ( ( $before[ $key ] ?? null ) !== $value ) {
				$changed[ $key ] = $value;
			}
		}
		if ( array() !== $changed ) {
			$this->audit->record( 'settings_changed', 'settings', null, $changed );
		}

		if ( array() !== $clean['errors'] ) {
			AdminPage::redirect_with_notice( AdminPage::url( 'settings' ), 'warning', __( 'Settings saved, with corrections:', 'ollet-wallet-for-woocommerce' ) . ' ' . implode( ' ', $clean['errors'] ) );
		}
		AdminPage::redirect_with_notice( AdminPage::url( 'settings' ), 'success', __( 'Settings saved.', 'ollet-wallet-for-woocommerce' ) );
	}

	/**
	 * Opens a customer's wallet by email, username or id (also for customers without a wallet yet).
	 *
	 * @since 1.0.0
	 */
	public function find_customer(): void {
		$this->guard( Capabilities::VIEW_WALLETS, 'ollet_find_customer' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Capability and nonce verified by guard() above.
		$search = isset( $_GET['customer'] ) ? sanitize_text_field( wp_unslash( $_GET['customer'] ) ) : '';
		$user   = false;
		if ( ctype_digit( $search ) ) {
			$user = get_user_by( 'id', (int) $search );
		}
		if ( ! $user && is_email( $search ) ) {
			$user = get_user_by( 'email', $search );
		}
		if ( ! $user && '' !== $search ) {
			$user = get_user_by( 'login', $search );
		}
		if ( ! $user ) {
			AdminPage::redirect_with_notice( AdminPage::url( 'customers' ), 'error', __( 'No customer found with that email, username or ID.', 'ollet-wallet-for-woocommerce' ) );
		}
		wp_safe_redirect( AdminPage::customer_url( (int) $user->ID ) );
		exit;
	}

	/**
	 * Returns what is left of a wallet payment to the wallet (from the order screen).
	 *
	 * @since 1.0.0
	 */
	public function return_to_wallet(): void {
		$order_id = $this->guard( Capabilities::MANAGE_WALLETS, 'ollet_return_', 'order_id' );

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			AdminPage::redirect_with_notice( admin_url(), 'error', __( 'The order could not be found.', 'ollet-wallet-for-woocommerce' ) );
			return;
		}
		$back     = (string) $order->get_edit_order_url();
		$currency = $this->payments->currency_for( $order );
		$due      = array_sum( $this->payments->refundable_allocation( $order_id ) );
		if ( null === $currency || $due <= 0 ) {
			AdminPage::redirect_with_notice( $back, 'info', __( 'Nothing is left to return to the wallet for this order.', 'ollet-wallet-for-woocommerce' ) );
			return;
		}

		$money  = Money::of_minor( $due, $currency );
		$result = $this->payments->refund(
			$order,
			$money,
			'order_return:' . $order_id,
			/* translators: %s: order number. */
			sprintf( __( 'Wallet payment returned, order #%s', 'ollet-wallet-for-woocommerce' ), $order->get_order_number() ),
			array( 'trigger' => 'admin_return' )
		);
		if ( is_wp_error( $result ) ) {
			AdminPage::redirect_with_notice( $back, 'error', $result->get_error_message() );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: user name. */
				__( 'Ollet: %1$s returned to the customer\'s wallet by %2$s.', 'ollet-wallet-for-woocommerce' ),
				Format::plain( $money ),
				wp_get_current_user()->display_name
			)
		);
		/* translators: %s: amount. */
		AdminPage::redirect_with_notice( $back, 'success', sprintf( __( '%s returned to the customer\'s wallet.', 'ollet-wallet-for-woocommerce' ), Format::plain( $money ) ) );
	}

	/**
	 * Keeps the "wallets per page" screen option.
	 *
	 * @since 1.0.0
	 * @param mixed  $screen_option Value to save, or false.
	 * @param string $option        Option name.
	 * @param int    $value         Submitted value.
	 * @return int|false
	 */
	public function save_screen_option( $screen_option, $option, $value ) {
		return 'ollet_customers_per_page' === $option ? max( 5, min( 200, (int) $value ) ) : $screen_option;
	}

	/**
	 * Stores the latest reconciliation report for the screens.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $report Report array.
	 */
	public static function store_report( array $report ): void {
		$report['issues'] = array_slice( (array) $report['issues'], 0, 500 );
		update_option(
			'ollet_last_reconciliation',
			array(
				'time'   => time(),
				'report' => $report,
			),
			false
		);
	}

	/**
	 * Stops unless the user has the capability and the nonce is valid.
	 *
	 * The capability is checked before any request data is read. When `$id_field` is
	 * given, the nonce action is scoped to that object id (`$nonce . $id`), the same
	 * pattern WordPress core uses for per-object actions, and the verified id is returned.
	 *
	 * @param string $capability Capability.
	 * @param string $nonce      Nonce action, or action prefix when `$id_field` is given.
	 * @param string $id_field   Optional POST field holding the object id the nonce is bound to.
	 * @return int Verified object id, or 0 when no `$id_field` is given.
	 */
	private function guard( string $capability, string $nonce, string $id_field = '' ): int {
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ollet-wallet-for-woocommerce' ), 403 );
		}

		$id = 0;
		if ( '' !== $id_field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only used to build the nonce action, which is verified on the next line.
			$id     = isset( $_POST[ $id_field ] ) ? absint( $_POST[ $id_field ] ) : 0;
			$nonce .= $id;
		}
		check_admin_referer( $nonce, '_ollet_nonce' );

		return $id;
	}

	/**
	 * Sanitised text field from the POST body.
	 *
	 * @param string $name Field name.
	 */
	private function text_field( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every caller runs guard() (capability + nonce) first.
		return isset( $_POST[ $name ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) ) : '';
	}
}
