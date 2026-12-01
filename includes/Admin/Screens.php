<?php
/**
 * Admin screens.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Admin;

use OlletWalletForWooCommerce\Accounts\Account;
use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Holds\HoldRepository;
use OlletWalletForWooCommerce\Install\Capabilities;
use OlletWalletForWooCommerce\Install\Installer;
use OlletWalletForWooCommerce\Install\Migrator;
use OlletWalletForWooCommerce\Ledger\Entry;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Orders\OrderPayments;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\Support\Settings;
use OlletWalletForWooCommerce\TopUp\TopUpProduct;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the tabs of the Wallets page. All state changes go through Actions (admin-post).
 *
 * @since 1.0.0
 */
final class Screens {

	const PER_PAGE_LEDGER = 25;

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $account_service;

	/**
	 * Account repository.
	 *
	 * @var AccountRepository
	 */
	private AccountRepository $accounts;

	/**
	 * Entry repository.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Hold repository.
	 *
	 * @var HoldRepository
	 */
	private HoldRepository $holds;

	/**
	 * Fund types.
	 *
	 * @var FundTypes
	 */
	private FundTypes $fund_types;

	/**
	 * Reasons.
	 *
	 * @var Reasons
	 */
	private Reasons $reasons;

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
	 * Top-up product.
	 *
	 * @var TopUpProduct
	 */
	private TopUpProduct $topup_product;

	/**
	 * Customers table, built on the load hook.
	 *
	 * @var CustomersTable|null
	 */
	private ?CustomersTable $table = null;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param AccountService    $account_service Account service.
	 * @param AccountRepository $accounts        Account repository.
	 * @param EntryRepository   $entries         Entry repository.
	 * @param HoldRepository    $holds           Hold repository.
	 * @param FundTypes         $fund_types      Fund types.
	 * @param Reasons           $reasons         Reasons.
	 * @param CurrencyRegistry  $currencies      Currency registry.
	 * @param Settings          $settings        Settings.
	 * @param TopUpProduct      $topup_product   Top-up product.
	 */
	public function __construct( AccountService $account_service, AccountRepository $accounts, EntryRepository $entries, HoldRepository $holds, FundTypes $fund_types, Reasons $reasons, CurrencyRegistry $currencies, Settings $settings, TopUpProduct $topup_product ) {
		$this->account_service = $account_service;
		$this->accounts        = $accounts;
		$this->entries         = $entries;
		$this->holds           = $holds;
		$this->fund_types      = $fund_types;
		$this->reasons         = $reasons;
		$this->currencies      = $currencies;
		$this->settings        = $settings;
		$this->topup_product   = $topup_product;
	}

	/**
	 * Runs before output: screen options for the customers list.
	 *
	 * @since 1.0.0
	 */
	public function load(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		if ( 'customers' === AdminPage::current_tab() && empty( $_GET['user_id'] ) ) {
			add_screen_option(
				'per_page',
				array(
					'label'   => __( 'Wallets per page', 'ollet-wallet-for-woocommerce' ),
					'default' => 20,
					'option'  => 'ollet_customers_per_page',
				)
			);
			$this->table = new CustomersTable( $this->accounts, $this->currencies );
		}
	}

	/**
	 * Renders a tab.
	 *
	 * @since 1.0.0
	 * @param string $tab Tab slug.
	 */
	public function render( string $tab ): void {
		switch ( $tab ) {
			case 'overview':
				$this->overview();
				break;
			case 'customers':
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
				$user_id = isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0;
				$user_id > 0 ? $this->customer( $user_id ) : $this->customers();
				break;
			case 'transactions':
				$this->transactions();
				break;
			case 'tools':
				$this->tools();
				break;
			case 'settings':
				$this->settings_form();
				break;
			default:
				/**
				 * Renders a tab added through the `ollet_admin_screens` filter.
				 *
				 * @since 1.0.0
				 */
				do_action( 'ollet_admin_screen_' . $tab );
		}
	}

	/**
	 * Status badge HTML.
	 *
	 * @since 1.0.0
	 * @param string $status Account status.
	 */
	public static function status_badge( string $status ): string {
		$labels = array(
			Account::STATUS_ACTIVE => __( 'Active', 'ollet-wallet-for-woocommerce' ),
			Account::STATUS_LOCKED => __( 'Locked', 'ollet-wallet-for-woocommerce' ),
			Account::STATUS_CLOSED => __( 'Closed', 'ollet-wallet-for-woocommerce' ),
		);
		return '<span class="ollet-status ollet-status--' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</span>';
	}

	/**
	 * Overview: liability, activity and health.
	 */
	private function overview(): void {
		$currency  = $this->currencies->base();
		$liability = $this->accounts->liability( $currency->code() );
		$since     = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$activity  = array();
		foreach ( $this->entries->totals_since( $since, $currency->code() ) as $row ) {
			$activity[ $row['reason'] ][ $row['direction'] ] = $row;
		}
		$last  = get_option( 'ollet_last_reconciliation' );
		$money = static function ( int $minor ) use ( $currency ): string {
			return Format::price( Money::of_minor( $minor, $currency ) );
		};
		$sum   = static function ( string $reason, string $direction ) use ( $activity ): int {
			return (int) ( $activity[ $reason ][ $direction ]['total'] ?? 0 );
		};
		$count = static function ( string $reason, string $direction ) use ( $activity ): int {
			return (int) ( $activity[ $reason ][ $direction ]['entries'] ?? 0 );
		};
		?>
		<div class="ollet-grid ollet-grid--kpis">
			<div class="ollet-kpi ollet-kpi--primary">
				<span class="ollet-kpi__label"><?php esc_html_e( 'Outstanding balance', 'ollet-wallet-for-woocommerce' ); ?></span>
				<span class="ollet-kpi__value"><?php echo wp_kses_post( $money( $liability['balance'] ) ); ?></span>
				<span class="ollet-kpi__hint"><?php esc_html_e( 'What your store owes customers in wallet funds.', 'ollet-wallet-for-woocommerce' ); ?></span>
			</div>
			<?php foreach ( $this->fund_types->all() as $slug => $label ) : ?>
				<div class="ollet-kpi">
					<span class="ollet-kpi__label"><?php echo esc_html( $label ); ?></span>
					<span class="ollet-kpi__value"><?php echo wp_kses_post( $money( $liability['funds'][ $slug ] ?? 0 ) ); ?></span>
					<span class="ollet-kpi__hint">
						<?php
						echo esc_html(
							FundTypes::CUSTOMER_FUNDS === $slug
								? __( 'Paid in by customers (top-ups).', 'ollet-wallet-for-woocommerce' )
								: ( FundTypes::STORE_CREDIT === $slug ? __( 'Granted by the store (refunds, goodwill).', 'ollet-wallet-for-woocommerce' ) : '' )
						);
						?>
					</span>
				</div>
			<?php endforeach; ?>
			<div class="ollet-kpi">
				<span class="ollet-kpi__label"><?php esc_html_e( 'Wallets', 'ollet-wallet-for-woocommerce' ); ?></span>
				<span class="ollet-kpi__value"><?php echo esc_html( number_format_i18n( $liability['wallets'] ) ); ?></span>
				<span class="ollet-kpi__hint">
					<?php
					/* translators: %s: number of wallets with a balance. */
					printf( esc_html__( '%s with a balance', 'ollet-wallet-for-woocommerce' ), esc_html( number_format_i18n( $liability['funded_wallets'] ) ) );
					?>
				</span>
			</div>
		</div>

		<div class="ollet-grid ollet-grid--two">
			<section class="ollet-panel">
				<h2><?php esc_html_e( 'Last 30 days', 'ollet-wallet-for-woocommerce' ); ?></h2>
				<table class="widefat striped ollet-summary-table">
					<tbody>
						<?php
						$rows = array(
							array( __( 'Top-ups', 'ollet-wallet-for-woocommerce' ), Reasons::TOPUP, Entry::CREDIT ),
							array( __( 'Spent on orders', 'ollet-wallet-for-woocommerce' ), Reasons::ORDER_PAYMENT, Entry::DEBIT ),
							array( __( 'Refunded to wallets', 'ollet-wallet-for-woocommerce' ), Reasons::ORDER_REFUND, Entry::CREDIT ),
							array( __( 'Credit added by your team', 'ollet-wallet-for-woocommerce' ), Reasons::ADMIN_ADJUSTMENT, Entry::CREDIT ),
							array( __( 'Removed by your team', 'ollet-wallet-for-woocommerce' ), Reasons::ADMIN_ADJUSTMENT, Entry::DEBIT ),
							array( __( 'Refunded top-ups taken back', 'ollet-wallet-for-woocommerce' ), Reasons::TOPUP_REVERSAL, Entry::DEBIT ),
						);
						foreach ( $rows as $row ) :
							?>
							<tr>
								<th scope="row"><?php echo esc_html( $row[0] ); ?></th>
								<td class="ollet-num"><?php echo esc_html( number_format_i18n( $count( $row[1], $row[2] ) ) ); ?></td>
								<td class="ollet-num"><?php echo wp_kses_post( $money( $sum( $row[1], $row[2] ) ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</section>

			<section class="ollet-panel">
				<h2><?php esc_html_e( 'Ledger health', 'ollet-wallet-for-woocommerce' ); ?></h2>
				<?php if ( is_array( $last ) && isset( $last['time'], $last['report'] ) ) : ?>
					<?php if ( ! empty( $last['report']['clean'] ) ) : ?>
						<p class="ollet-health ollet-health--ok"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e( 'All balances match the ledger.', 'ollet-wallet-for-woocommerce' ); ?></p>
					<?php else : ?>
						<p class="ollet-health ollet-health--bad"><span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<?php
							/* translators: %d: number of issues. */
							printf( esc_html( _n( '%d issue found in the last check.', '%d issues found in the last check.', count( (array) $last['report']['issues'] ), 'ollet-wallet-for-woocommerce' ) ), count( (array) $last['report']['issues'] ) );
							?>
						</p>
					<?php endif; ?>
					<p class="ollet-muted">
						<?php
						/* translators: %s: date and time. */
						printf( esc_html__( 'Last checked: %s', 'ollet-wallet-for-woocommerce' ), esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ) ) );
						?>
					</p>
				<?php else : ?>
					<p><?php esc_html_e( 'The ledger has not been checked yet.', 'ollet-wallet-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<?php if ( current_user_can( Capabilities::MANAGE_WALLETS ) ) : ?>
					<p><a class="button" href="<?php echo esc_url( AdminPage::url( 'tools' ) ); ?>"><?php esc_html_e( 'Check now', 'ollet-wallet-for-woocommerce' ); ?></a></p>
				<?php endif; ?>
				<p class="ollet-muted"><?php esc_html_e( 'Wallet balances are a liability: top-ups are usually not revenue until they are spent. Please ask your accountant how to report them.', 'ollet-wallet-for-woocommerce' ); ?></p>
			</section>
		</div>
		<?php
	}

	/**
	 * Customers list.
	 */
	private function customers(): void {
		if ( null === $this->table ) {
			$this->table = new CustomersTable( $this->accounts, $this->currencies );
		}
		$this->table->prepare_items();
		?>
		<div class="ollet-toolbar">
			<form method="get" class="ollet-find-customer" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ollet_find_customer" />
				<?php wp_nonce_field( 'ollet_find_customer', '_ollet_nonce', false ); ?>
				<label for="ollet-find-customer"><?php esc_html_e( 'Open any customer\'s wallet:', 'ollet-wallet-for-woocommerce' ); ?></label>
				<input type="search" id="ollet-find-customer" name="customer" placeholder="<?php esc_attr_e( 'Email, username or user ID', 'ollet-wallet-for-woocommerce' ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Open', 'ollet-wallet-for-woocommerce' ); ?></button>
			</form>
		</div>
		<?php $this->table->views(); ?>
		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( AdminPage::SLUG ); ?>" />
			<input type="hidden" name="tab" value="customers" />
			<?php
			$this->table->search_box( __( 'Search wallets', 'ollet-wallet-for-woocommerce' ), 'ollet-wallet' );
			$this->table->display();
			?>
		</form>
		<?php
	}

	/**
	 * One customer's wallet: balances, actions and ledger.
	 *
	 * @param int $user_id User id.
	 */
	private function customer( int $user_id ): void {
		$user    = get_user_by( 'id', $user_id );
		$summary = $this->account_service->summary( $user_id );
		$account = $summary['account'];

		if ( ! $user && null === $account ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'This customer does not exist.', 'ollet-wallet-for-woocommerce' ) . '</p></div>';
			return;
		}

		$scale = $summary['currency']->scale();
		$name  = $user ? ( $user->display_name ? $user->display_name : $user->user_login ) : sprintf(
			/* translators: %d: user id. */
			__( 'Deleted user #%d', 'ollet-wallet-for-woocommerce' ),
			$user_id
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Pagination cursor only.
		$before = isset( $_GET['before'] ) ? absint( $_GET['before'] ) : 0;
		$rows   = $account ? $this->entries->for_account( $account->id, self::PER_PAGE_LEDGER + 1, $before > 0 ? $before : null ) : array();
		$more   = count( $rows ) > self::PER_PAGE_LEDGER;
		$rows   = array_slice( $rows, 0, self::PER_PAGE_LEDGER );
		$manage = current_user_can( Capabilities::MANAGE_WALLETS );
		?>
		<p><a href="<?php echo esc_url( AdminPage::url( 'customers' ) ); ?>">&larr; <?php esc_html_e( 'All wallets', 'ollet-wallet-for-woocommerce' ); ?></a></p>

		<div class="ollet-customer-header">
			<?php echo get_avatar( $user_id, 56, '', '', array( 'class' => 'ollet-avatar' ) ); ?>
			<div>
				<h2 class="ollet-customer-header__name"><?php echo esc_html( $name ); ?> <?php echo $account ? wp_kses_post( self::status_badge( $account->status ) ) : ''; ?></h2>
				<p class="ollet-muted">
					<?php
					if ( $user ) {
						echo esc_html( $user->user_email );
						if ( current_user_can( 'edit_user', $user_id ) ) {
							echo ' &middot; <a href="' . esc_url( get_edit_user_link( $user_id ) ) . '">' . esc_html__( 'Profile', 'ollet-wallet-for-woocommerce' ) . '</a>';
						}
						echo ' &middot; <a href="' . esc_url( $this->orders_url( $user_id ) ) . '">' . esc_html__( 'Orders', 'ollet-wallet-for-woocommerce' ) . '</a>';
					} else {
						esc_html_e( 'The user account was deleted. Wallet records are kept as financial records.', 'ollet-wallet-for-woocommerce' );
					}
					?>
				</p>
			</div>
		</div>

		<div class="ollet-grid ollet-grid--kpis">
			<div class="ollet-kpi ollet-kpi--primary">
				<span class="ollet-kpi__label"><?php esc_html_e( 'Available', 'ollet-wallet-for-woocommerce' ); ?></span>
				<span class="ollet-kpi__value"><?php echo wp_kses_post( Format::price( $summary['available'] ) ); ?></span>
			</div>
			<div class="ollet-kpi">
				<span class="ollet-kpi__label"><?php esc_html_e( 'Balance', 'ollet-wallet-for-woocommerce' ); ?></span>
				<span class="ollet-kpi__value"><?php echo wp_kses_post( Format::price( $summary['balance'] ) ); ?></span>
			</div>
			<div class="ollet-kpi">
				<span class="ollet-kpi__label"><?php esc_html_e( 'Reserved', 'ollet-wallet-for-woocommerce' ); ?></span>
				<span class="ollet-kpi__value"><?php echo wp_kses_post( Format::price( $summary['held'] ) ); ?></span>
			</div>
			<?php foreach ( $summary['funds'] as $slug => $money ) : ?>
				<div class="ollet-kpi">
					<span class="ollet-kpi__label"><?php echo esc_html( $this->fund_types->label( $slug ) ); ?></span>
					<span class="ollet-kpi__value"><?php echo wp_kses_post( Format::price( $money ) ); ?></span>
				</div>
			<?php endforeach; ?>
		</div>

		<?php if ( $manage && $user ) : ?>
			<div class="ollet-grid ollet-grid--two">
				<?php $this->adjustment_form( $user_id, $summary, $account ); ?>
				<?php $this->status_form( $account ); ?>
			</div>
		<?php endif; ?>

		<?php
		$holds = $account ? $this->holds->active_for_account( $account->id ) : array();
		if ( array() !== $holds ) :
			?>
			<section class="ollet-panel">
				<h2><?php esc_html_e( 'Reserved funds', 'ollet-wallet-for-woocommerce' ); ?></h2>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Order', 'ollet-wallet-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Amount', 'ollet-wallet-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Expires', 'ollet-wallet-for-woocommerce' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $holds as $hold ) : ?>
						<tr>
							<td><?php echo $hold->order_id > 0 ? '<a href="' . esc_url( $this->order_url( $hold->order_id ) ) . '">#' . esc_html( Format::order_number( $hold->order_id ) ) . '</a>' : '&ndash;'; ?></td>
							<td><?php echo wp_kses_post( Format::minor( $hold->amount_minor, $hold->currency, $scale ) ); ?></td>
							<td><?php echo esc_html( Format::datetime( $hold->expires_at ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</section>
		<?php endif; ?>

		<section class="ollet-panel">
			<h2><?php esc_html_e( 'Ledger', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<p class="ollet-muted"><?php esc_html_e( 'Entries can never be edited or deleted. To correct one, reverse it: this adds an opposite entry and keeps both on record.', 'ollet-wallet-for-woocommerce' ); ?></p>
			<?php $this->ledger_table( $rows, false, $manage ); ?>
			<?php $this->ledger_pager( $before, $more ? (int) end( $rows )->id : 0, array( 'user_id' => $user_id ), 'customers' ); ?>
		</section>
		<?php
	}

	/**
	 * Credit/debit form.
	 *
	 * @param int          $user_id User id.
	 * @param array        $summary Balance summary.
	 * @param Account|null $account Account.
	 */
	private function adjustment_form( int $user_id, array $summary, ?Account $account ): void {
		$currency  = $summary['currency'];
		$threshold = $this->settings->amount( 'adjustment_confirm_threshold', $currency );
		$closed    = $account && Account::STATUS_CLOSED === $account->status;
		?>
		<section class="ollet-panel">
			<h2><?php esc_html_e( 'Adjust balance', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<?php if ( $closed ) : ?>
				<p><?php esc_html_e( 'This wallet is closed. Reopen it to make adjustments.', 'ollet-wallet-for-woocommerce' ); ?></p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ollet-form" data-ollet-once>
					<input type="hidden" name="action" value="ollet_adjust" />
					<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) $user_id ); ?>" />
					<input type="hidden" name="request_id" value="<?php echo esc_attr( wp_generate_uuid4() ); ?>" />
					<?php wp_nonce_field( 'ollet_adjust_' . $user_id, '_ollet_nonce' ); ?>

					<fieldset class="ollet-segmented">
						<legend class="screen-reader-text"><?php esc_html_e( 'Direction', 'ollet-wallet-for-woocommerce' ); ?></legend>
						<label><input type="radio" name="direction" value="credit" checked /> <?php esc_html_e( 'Add funds', 'ollet-wallet-for-woocommerce' ); ?></label>
						<label><input type="radio" name="direction" value="debit" /> <?php esc_html_e( 'Remove funds', 'ollet-wallet-for-woocommerce' ); ?></label>
					</fieldset>

					<div class="ollet-form__row ollet-form__row--split">
						<p>
							<label for="ollet-adjust-amount">
								<?php
								/* translators: %s: currency code. */
								printf( esc_html__( 'Amount in %s', 'ollet-wallet-for-woocommerce' ), esc_html( $currency->code() ) );
								?>
							</label>
							<input type="text" inputmode="decimal" id="ollet-adjust-amount" name="amount" class="regular-text" required autocomplete="off" data-ollet-threshold="<?php echo esc_attr( $threshold ? $threshold->to_decimal() : '' ); ?>" />
						</p>
						<p>
							<label for="ollet-adjust-fund"><?php esc_html_e( 'Fund type', 'ollet-wallet-for-woocommerce' ); ?></label>
							<select id="ollet-adjust-fund" name="fund_type">
								<?php foreach ( $this->fund_types->all() as $slug => $label ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( FundTypes::STORE_CREDIT, $slug ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</p>
					</div>
					<p class="description"><?php esc_html_e( 'Use "Store credit" for goodwill and compensation. Use "Customer funds" only for money the customer actually paid you, for example a top-up received outside the website.', 'ollet-wallet-for-woocommerce' ); ?></p>

					<p>
						<label for="ollet-adjust-reason"><?php esc_html_e( 'Internal reason (required)', 'ollet-wallet-for-woocommerce' ); ?></label>
						<input type="text" id="ollet-adjust-reason" name="reason" class="large-text" required minlength="5" maxlength="500" />
					</p>
					<p>
						<label for="ollet-adjust-note"><?php esc_html_e( 'Note for the customer (optional)', 'ollet-wallet-for-woocommerce' ); ?></label>
						<input type="text" id="ollet-adjust-note" name="note" class="large-text" maxlength="255" />
					</p>
					<p><label><input type="checkbox" name="notify" value="yes" checked /> <?php esc_html_e( 'Email the customer about this change', 'ollet-wallet-for-woocommerce' ); ?></label></p>
					<?php if ( $threshold ) : ?>
						<p class="ollet-confirm" data-ollet-confirm>
							<label><input type="checkbox" name="confirm" value="yes" />
								<?php
								/* translators: %s: threshold amount. */
								printf( esc_html__( 'I confirm this adjustment of %s or more.', 'ollet-wallet-for-woocommerce' ), wp_kses_post( Format::price( $threshold ) ) );
								?>
							</label>
						</p>
					<?php endif; ?>
					<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Post adjustment', 'ollet-wallet-for-woocommerce' ); ?></button></p>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Lock / unlock / close form.
	 *
	 * @param Account|null $account Account.
	 */
	private function status_form( ?Account $account ): void {
		?>
		<section class="ollet-panel">
			<h2><?php esc_html_e( 'Wallet status', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<?php if ( null === $account ) : ?>
				<p class="ollet-muted"><?php esc_html_e( 'This customer has no wallet yet. It is created with the first transaction.', 'ollet-wallet-for-woocommerce' ); ?></p>
			<?php else : ?>
				<ul class="ollet-status-help">
					<li><strong><?php esc_html_e( 'Active', 'ollet-wallet-for-woocommerce' ); ?></strong> &ndash; <?php esc_html_e( 'the customer can top up and pay.', 'ollet-wallet-for-woocommerce' ); ?></li>
					<li><strong><?php esc_html_e( 'Locked', 'ollet-wallet-for-woocommerce' ); ?></strong> &ndash; <?php esc_html_e( 'no payments or top-ups; refunds and your adjustments still work.', 'ollet-wallet-for-woocommerce' ); ?></li>
					<li><strong><?php esc_html_e( 'Closed', 'ollet-wallet-for-woocommerce' ); ?></strong> &ndash; <?php esc_html_e( 'no activity at all except reversals.', 'ollet-wallet-for-woocommerce' ); ?></li>
				</ul>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ollet-form" data-ollet-once>
					<input type="hidden" name="action" value="ollet_set_status" />
					<input type="hidden" name="account_id" value="<?php echo esc_attr( (string) $account->id ); ?>" />
					<?php wp_nonce_field( 'ollet_set_status_' . $account->id, '_ollet_nonce' ); ?>
					<p>
						<label for="ollet-status"><?php esc_html_e( 'New status', 'ollet-wallet-for-woocommerce' ); ?></label>
						<select id="ollet-status" name="status">
							<?php foreach ( Account::statuses() as $status ) : ?>
								<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $account->status, $status ); ?>><?php echo esc_html( wp_strip_all_tags( self::status_badge( $status ) ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p>
						<label for="ollet-status-reason"><?php esc_html_e( 'Reason (required)', 'ollet-wallet-for-woocommerce' ); ?></label>
						<input type="text" id="ollet-status-reason" name="reason" class="large-text" required minlength="5" maxlength="500" />
					</p>
					<p><button type="submit" class="button"><?php esc_html_e( 'Change status', 'ollet-wallet-for-woocommerce' ); ?></button></p>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Global ledger with filters.
	 */
	private function transactions(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$filters = array(
			'reason'    => isset( $_GET['reason'] ) ? sanitize_key( wp_unslash( $_GET['reason'] ) ) : '',
			'direction' => isset( $_GET['direction'] ) ? sanitize_key( wp_unslash( $_GET['direction'] ) ) : '',
			'fund_type' => isset( $_GET['fund_type'] ) ? sanitize_key( wp_unslash( $_GET['fund_type'] ) ) : '',
			'user_id'   => isset( $_GET['customer'] ) ? absint( $_GET['customer'] ) : 0,
		);
		$before  = isset( $_GET['before'] ) ? absint( $_GET['before'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $this->reasons->exists( $filters['reason'] ) ) {
			$filters['reason'] = '';
		}
		if ( ! in_array( $filters['direction'], array( Entry::CREDIT, Entry::DEBIT ), true ) ) {
			$filters['direction'] = '';
		}
		if ( ! $this->fund_types->exists( $filters['fund_type'] ) ) {
			$filters['fund_type'] = '';
		}

		$rows = $this->entries->search( $filters, self::PER_PAGE_LEDGER + 1, $before > 0 ? $before : null );
		$more = count( $rows ) > self::PER_PAGE_LEDGER;
		$rows = array_slice( $rows, 0, self::PER_PAGE_LEDGER );
		?>
		<form method="get" class="ollet-filters">
			<input type="hidden" name="page" value="<?php echo esc_attr( AdminPage::SLUG ); ?>" />
			<input type="hidden" name="tab" value="transactions" />
			<label class="screen-reader-text" for="ollet-filter-reason"><?php esc_html_e( 'Type', 'ollet-wallet-for-woocommerce' ); ?></label>
			<select name="reason" id="ollet-filter-reason">
				<option value=""><?php esc_html_e( 'All types', 'ollet-wallet-for-woocommerce' ); ?></option>
				<?php foreach ( $this->reasons->all() as $slug => $label ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $filters['reason'], $slug ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="ollet-filter-direction"><?php esc_html_e( 'Direction', 'ollet-wallet-for-woocommerce' ); ?></label>
			<select name="direction" id="ollet-filter-direction">
				<option value=""><?php esc_html_e( 'In and out', 'ollet-wallet-for-woocommerce' ); ?></option>
				<option value="credit" <?php selected( $filters['direction'], 'credit' ); ?>><?php esc_html_e( 'Money in', 'ollet-wallet-for-woocommerce' ); ?></option>
				<option value="debit" <?php selected( $filters['direction'], 'debit' ); ?>><?php esc_html_e( 'Money out', 'ollet-wallet-for-woocommerce' ); ?></option>
			</select>
			<label class="screen-reader-text" for="ollet-filter-fund"><?php esc_html_e( 'Fund type', 'ollet-wallet-for-woocommerce' ); ?></label>
			<select name="fund_type" id="ollet-filter-fund">
				<option value=""><?php esc_html_e( 'All fund types', 'ollet-wallet-for-woocommerce' ); ?></option>
				<?php foreach ( $this->fund_types->all() as $slug => $label ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $filters['fund_type'], $slug ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="ollet-filter-customer"><?php esc_html_e( 'Customer ID', 'ollet-wallet-for-woocommerce' ); ?></label>
			<input type="number" min="1" name="customer" id="ollet-filter-customer" placeholder="<?php esc_attr_e( 'Customer ID', 'ollet-wallet-for-woocommerce' ); ?>" value="<?php echo $filters['user_id'] ? esc_attr( (string) $filters['user_id'] ) : ''; ?>" />
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'ollet-wallet-for-woocommerce' ); ?></button>
		</form>
		<?php
		$this->ledger_table( $rows, true, current_user_can( Capabilities::MANAGE_WALLETS ) );
		$this->ledger_pager(
			$before,
			$more ? (int) end( $rows )->id : 0,
			array_filter(
				array(
					'reason'    => $filters['reason'],
					'direction' => $filters['direction'],
					'fund_type' => $filters['fund_type'],
					'customer'  => $filters['user_id'],
				)
			),
			'transactions'
		);
	}

	/**
	 * Ledger table.
	 *
	 * @param Entry[] $rows          Entries.
	 * @param bool    $show_customer Whether to show the customer column.
	 * @param bool    $can_reverse   Whether to show the reverse action.
	 */
	private function ledger_table( array $rows, bool $show_customer, bool $can_reverse ): void {
		if ( array() === $rows ) {
			echo '<p class="ollet-empty">' . esc_html__( 'No entries yet.', 'ollet-wallet-for-woocommerce' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped ollet-ledger">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Entry', 'ollet-wallet-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Date', 'ollet-wallet-for-woocommerce' ); ?></th>
					<?php if ( $show_customer ) : ?>
						<th scope="col"><?php esc_html_e( 'Customer', 'ollet-wallet-for-woocommerce' ); ?></th>
					<?php endif; ?>
					<th scope="col"><?php esc_html_e( 'Type', 'ollet-wallet-for-woocommerce' ); ?></th>
					<th scope="col" class="ollet-num"><?php esc_html_e( 'Amount', 'ollet-wallet-for-woocommerce' ); ?></th>
					<th scope="col" class="ollet-num"><?php esc_html_e( 'Balance after', 'ollet-wallet-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Source', 'ollet-wallet-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Notes', 'ollet-wallet-for-woocommerce' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php
			$users = array();
			foreach ( $rows as $entry ) :
				$scale = $this->currencies->get( $entry->currency )->scale();
				?>
				<tr>
					<td>#<?php echo esc_html( (string) $entry->id ); ?></td>
					<td><?php echo esc_html( Format::datetime( $entry->created_at ) ); ?></td>
					<?php if ( $show_customer ) : ?>
						<td>
							<?php
							if ( ! isset( $users[ $entry->user_id ] ) ) {
								$user                     = get_user_by( 'id', $entry->user_id );
								$users[ $entry->user_id ] = $user ? $user->display_name : '#' . $entry->user_id;
							}
							echo '<a href="' . esc_url( AdminPage::customer_url( $entry->user_id ) ) . '">' . esc_html( $users[ $entry->user_id ] ) . '</a>';
							?>
						</td>
					<?php endif; ?>
					<td>
						<?php echo esc_html( $this->reasons->label( $entry->reason ) ); ?>
						<br><span class="ollet-muted"><?php echo esc_html( $this->fund_types->label( $entry->fund_type ) ); ?></span>
						<?php if ( $entry->reverses_entry_id ) : ?>
							<br><span class="ollet-muted">
								<?php
								/* translators: %d: entry id. */
								printf( esc_html__( 'Reverses #%d', 'ollet-wallet-for-woocommerce' ), (int) $entry->reverses_entry_id );
								?>
							</span>
						<?php endif; ?>
					</td>
					<td class="ollet-num"><?php echo wp_kses_post( Format::entry_amount( $entry, $scale ) ); ?></td>
					<td class="ollet-num"><?php echo wp_kses_post( Format::minor( $entry->balance_after_minor, $entry->currency, $scale ) ); ?></td>
					<td>
						<?php
						if ( 'order' === $entry->source_type && $entry->source_id ) {
							echo '<a href="' . esc_url( $this->order_url( $entry->source_id ) ) . '">' . esc_html( Format::source( $entry ) ) . '</a>';
						} else {
							echo esc_html( Format::source( $entry ) );
						}
						if ( $entry->actor_user_id ) {
							$actor = get_user_by( 'id', $entry->actor_user_id );
							/* translators: %s: user display name. */
							echo '<br><span class="ollet-muted">' . esc_html( sprintf( __( 'by %s', 'ollet-wallet-for-woocommerce' ), $actor ? $actor->display_name : '#' . $entry->actor_user_id ) ) . '</span>';
						}
						?>
					</td>
					<td class="ollet-notes">
						<?php if ( $entry->note ) : ?>
							<span title="<?php esc_attr_e( 'Visible to the customer', 'ollet-wallet-for-woocommerce' ); ?>"><?php echo esc_html( $entry->note ); ?></span>
						<?php endif; ?>
						<?php if ( $entry->internal_note ) : ?>
							<span class="ollet-internal" title="<?php esc_attr_e( 'Internal, not visible to the customer', 'ollet-wallet-for-woocommerce' ); ?>"><?php echo esc_html( $entry->internal_note ); ?></span>
						<?php endif; ?>
						<?php if ( $can_reverse && null === $entry->reverses_entry_id ) : ?>
							<details class="ollet-reverse">
								<summary><?php esc_html_e( 'Reverse', 'ollet-wallet-for-woocommerce' ); ?></summary>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-ollet-once>
									<input type="hidden" name="action" value="ollet_reverse" />
									<input type="hidden" name="entry_id" value="<?php echo esc_attr( (string) $entry->id ); ?>" />
									<?php wp_nonce_field( 'ollet_reverse_' . $entry->id, '_ollet_nonce' ); ?>
									<label class="screen-reader-text" for="ollet-reverse-<?php echo esc_attr( (string) $entry->id ); ?>"><?php esc_html_e( 'Reason', 'ollet-wallet-for-woocommerce' ); ?></label>
									<input type="text" id="ollet-reverse-<?php echo esc_attr( (string) $entry->id ); ?>" name="reason" required minlength="5" placeholder="<?php esc_attr_e( 'Reason (required)', 'ollet-wallet-for-woocommerce' ); ?>" />
									<button type="submit" class="button button-small"><?php esc_html_e( 'Post reversal', 'ollet-wallet-for-woocommerce' ); ?></button>
								</form>
							</details>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Newest / older links for keyset pagination.
	 *
	 * @param int                       $before      Current cursor.
	 * @param int                       $next_cursor Next cursor (0 when no more).
	 * @param array<string, string|int> $args        Filter args to keep.
	 * @param string                    $tab         Tab.
	 */
	private function ledger_pager( int $before, int $next_cursor, array $args, string $tab ): void {
		if ( 0 === $before && 0 === $next_cursor ) {
			return;
		}
		echo '<div class="tablenav"><div class="tablenav-pages">';
		if ( $before > 0 ) {
			echo '<a class="button" href="' . esc_url( AdminPage::url( $tab, $args ) ) . '">' . esc_html__( 'Newest', 'ollet-wallet-for-woocommerce' ) . '</a> ';
		}
		if ( $next_cursor > 0 ) {
			echo '<a class="button" href="' . esc_url( AdminPage::url( $tab, array_merge( $args, array( 'before' => $next_cursor ) ) ) ) . '">' . esc_html__( 'Older entries', 'ollet-wallet-for-woocommerce' ) . ' &rarr;</a>';
		}
		echo '</div></div>';
	}

	/**
	 * Tools: reconciliation and diagnostics.
	 */
	private function tools(): void {
		$last  = get_option( 'ollet_last_reconciliation' );
		$state = get_option( Installer::STATE_OPTION );
		$base  = $this->currencies->base();
		?>
		<div class="ollet-grid ollet-grid--two">
			<section class="ollet-panel">
				<h2><?php esc_html_e( 'Check the ledger', 'ollet-wallet-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'Recalculates every wallet from its ledger entries and compares the result with the stored balances, reserved amounts, running balances and captured reservations.', 'ollet-wallet-for-woocommerce' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-ollet-once>
					<input type="hidden" name="action" value="ollet_reconcile" />
					<?php wp_nonce_field( 'ollet_reconcile', '_ollet_nonce' ); ?>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Run check', 'ollet-wallet-for-woocommerce' ); ?></button>
				</form>

				<?php if ( is_array( $last ) && isset( $last['report'] ) ) : ?>
					<h3>
						<?php
						/* translators: %s: date and time. */
						printf( esc_html__( 'Last result (%s)', 'ollet-wallet-for-woocommerce' ), esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['time'] ) ) );
						?>
					</h3>
					<?php if ( ! empty( $last['report']['clean'] ) ) : ?>
						<p class="ollet-health ollet-health--ok"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
							<?php
							/* translators: %s: number of ledger entries. */
							printf( esc_html__( 'Everything matches. %s ledger entries checked.', 'ollet-wallet-for-woocommerce' ), esc_html( number_format_i18n( (int) $last['report']['entries_checked'] ) ) );
							?>
						</p>
					<?php else : ?>
						<table class="widefat striped">
							<thead><tr><th><?php esc_html_e( 'Check', 'ollet-wallet-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Wallet', 'ollet-wallet-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Problem', 'ollet-wallet-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Expected', 'ollet-wallet-for-woocommerce' ); ?></th><th><?php esc_html_e( 'Stored', 'ollet-wallet-for-woocommerce' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( array_slice( (array) $last['report']['issues'], 0, 100 ) as $issue ) : ?>
								<?php $account = $issue['account_id'] ? $this->accounts->find( (int) $issue['account_id'] ) : null; ?>
								<tr>
									<td><code><?php echo esc_html( (string) $issue['check'] ); ?></code></td>
									<td><?php echo $account ? '<a href="' . esc_url( AdminPage::customer_url( $account->user_id ) ) . '">#' . esc_html( (string) $account->user_id ) . '</a>' : '&ndash;'; ?></td>
									<td><?php echo esc_html( (string) $issue['message'] ); ?></td>
									<td><?php echo null === $issue['expected'] ? '&ndash;' : esc_html( (string) $issue['expected'] ); ?></td>
									<td><?php echo null === $issue['actual'] ? '&ndash;' : esc_html( (string) $issue['actual'] ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
						<p class="description"><?php esc_html_e( 'Amounts are shown in the smallest currency unit (for example cents).', 'ollet-wallet-for-woocommerce' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
			</section>

			<section class="ollet-panel">
				<h2><?php esc_html_e( 'Rebuild stored balances', 'ollet-wallet-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'If the check reports differences in stored balances, rebuild them from the ledger. Ledger entries themselves are never changed. Use this only after a database restore or a manual database edit.', 'ollet-wallet-for-woocommerce' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-ollet-once>
					<input type="hidden" name="action" value="ollet_rebuild" />
					<?php wp_nonce_field( 'ollet_rebuild', '_ollet_nonce' ); ?>
					<p><label><input type="checkbox" name="confirm" value="yes" required /> <?php esc_html_e( 'I have a recent database backup and want to rebuild the stored balances.', 'ollet-wallet-for-woocommerce' ); ?></label></p>
					<button type="submit" class="button"><?php esc_html_e( 'Rebuild balances', 'ollet-wallet-for-woocommerce' ); ?></button>
				</form>

				<h2><?php esc_html_e( 'System', 'ollet-wallet-for-woocommerce' ); ?></h2>
				<table class="widefat striped">
					<tbody>
						<tr><th scope="row"><?php esc_html_e( 'Plugin version', 'ollet-wallet-for-woocommerce' ); ?></th><td><?php echo esc_html( OLLET_VERSION ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Database version', 'ollet-wallet-for-woocommerce' ); ?></th><td><?php echo esc_html( (string) get_option( Migrator::VERSION_OPTION, 0 ) ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Transactional tables (InnoDB)', 'ollet-wallet-for-woocommerce' ); ?></th><td><?php echo Installer::is_money_safe() ? esc_html__( 'Yes', 'ollet-wallet-for-woocommerce' ) : '<strong>' . esc_html__( 'No – wallet transactions are disabled', 'ollet-wallet-for-woocommerce' ) . '</strong>'; ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Wallet currency', 'ollet-wallet-for-woocommerce' ); ?></th><td>
							<?php
							/* translators: 1: currency code, 2: number of decimals. */
							printf( esc_html__( '%1$s, %2$d decimals', 'ollet-wallet-for-woocommerce' ), esc_html( $base->code() ), (int) $base->scale() );
							?>
						</td></tr>
						<tr><th scope="row"><?php esc_html_e( 'Top-up product', 'ollet-wallet-for-woocommerce' ); ?></th><td>
							<?php
							$product_id = $this->topup_product->id();
							echo $product_id > 0
								? '<a href="' . esc_url( (string) get_edit_post_link( $product_id ) ) . '">#' . esc_html( (string) $product_id ) . '</a>'
								: esc_html__( 'Created with the first top-up', 'ollet-wallet-for-woocommerce' );
							?>
						</td></tr>
						<?php if ( is_array( $state ) && ! empty( $state['non_innodb'] ) ) : ?>
							<tr><th scope="row"><?php esc_html_e( 'Tables to convert to InnoDB', 'ollet-wallet-for-woocommerce' ); ?></th><td><code><?php echo esc_html( implode( ', ', (array) $state['non_innodb'] ) ); ?></code></td></tr>
						<?php endif; ?>
					</tbody>
				</table>
			</section>
		</div>
		<?php
	}

	/**
	 * Settings form.
	 */
	private function settings_form(): void {
		$values   = $this->settings->all();
		$currency = $this->currencies->base();
		$order    = (array) $values['spend_order'];
		$gateway  = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . OrderPayments::GATEWAY_ID );
		$emails   = admin_url( 'admin.php?page=wc-settings&tab=email' );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ollet-settings">
			<input type="hidden" name="action" value="ollet_save_settings" />
			<?php wp_nonce_field( 'ollet_save_settings', '_ollet_nonce' ); ?>

			<h2><?php esc_html_e( 'Top-ups', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Customer top-ups', 'ollet-wallet-for-woocommerce' ); ?></th>
					<td><label><input type="checkbox" name="topup_enabled" value="yes" <?php checked( 'yes', $values['topup_enabled'] ); ?> /> <?php esc_html_e( 'Let customers add funds to their wallet from My Account', 'ollet-wallet-for-woocommerce' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="ollet-topup-min"><?php esc_html_e( 'Minimum top-up', 'ollet-wallet-for-woocommerce' ); ?></label></th>
					<td><input type="text" inputmode="decimal" id="ollet-topup-min" name="topup_min" value="<?php echo esc_attr( wc_format_localized_price( (string) $values['topup_min'] ) ); ?>" class="small-text" /> <?php echo esc_html( $currency->code() ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="ollet-topup-max"><?php esc_html_e( 'Maximum top-up', 'ollet-wallet-for-woocommerce' ); ?></label></th>
					<td><input type="text" inputmode="decimal" id="ollet-topup-max" name="topup_max" value="<?php echo esc_attr( wc_format_localized_price( (string) $values['topup_max'] ) ); ?>" class="small-text" /> <?php echo esc_html( $currency->code() ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="ollet-topup-presets"><?php esc_html_e( 'Suggested amounts', 'ollet-wallet-for-woocommerce' ); ?></label></th>
					<td>
						<input type="text" id="ollet-topup-presets" name="topup_presets" value="<?php echo esc_attr( (string) $values['topup_presets'] ); ?>" class="regular-text" />
						<p class="description"><?php esc_html_e( 'Comma separated, up to 8 amounts. Shown as one-click buttons on the wallet page.', 'ollet-wallet-for-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Spending and refunds', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ollet-spend-order"><?php esc_html_e( 'Spend first', 'ollet-wallet-for-woocommerce' ); ?></label></th>
					<td>
						<select id="ollet-spend-order" name="spend_order">
							<option value="<?php echo esc_attr( FundTypes::STORE_CREDIT ); ?>" <?php selected( FundTypes::STORE_CREDIT, $order[0] ?? '' ); ?>><?php esc_html_e( 'Store credit, then customer funds', 'ollet-wallet-for-woocommerce' ); ?></option>
							<option value="<?php echo esc_attr( FundTypes::CUSTOMER_FUNDS ); ?>" <?php selected( FundTypes::CUSTOMER_FUNDS, $order[0] ?? '' ); ?>><?php esc_html_e( 'Customer funds, then store credit', 'ollet-wallet-for-woocommerce' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Which part of the balance a payment uses first. Refunds always go back to the same fund types the payment used.', 'ollet-wallet-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Cancelled orders', 'ollet-wallet-for-woocommerce' ); ?></th>
					<td><label><input type="checkbox" name="refund_on_cancel" value="yes" <?php checked( 'yes', $values['refund_on_cancel'] ); ?> /> <?php esc_html_e( 'Return the wallet payment automatically when a wallet-paid order is cancelled', 'ollet-wallet-for-woocommerce' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="ollet-hold-ttl"><?php esc_html_e( 'Reservation lifetime', 'ollet-wallet-for-woocommerce' ); ?></label></th>
					<td>
						<input type="number" min="5" max="10080" id="ollet-hold-ttl" name="hold_ttl_minutes" value="<?php echo esc_attr( (string) $values['hold_ttl_minutes'] ); ?>" class="small-text" /> <?php esc_html_e( 'minutes', 'ollet-wallet-for-woocommerce' ); ?>
						<p class="description"><?php esc_html_e( 'Funds reserved for an unpaid order are released after this time.', 'ollet-wallet-for-woocommerce' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Safety', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ollet-threshold"><?php esc_html_e( 'Confirm large adjustments', 'ollet-wallet-for-woocommerce' ); ?></label></th>
					<td>
						<input type="text" inputmode="decimal" id="ollet-threshold" name="adjustment_confirm_threshold" value="<?php echo esc_attr( '' === $values['adjustment_confirm_threshold'] ? '' : wc_format_localized_price( (string) $values['adjustment_confirm_threshold'] ) ); ?>" class="small-text" /> <?php echo esc_html( $currency->code() ); ?>
						<p class="description"><?php esc_html_e( 'Manual adjustments of this amount or more need an extra confirmation. Leave empty to turn off.', 'ollet-wallet-for-woocommerce' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Weekly ledger check', 'ollet-wallet-for-woocommerce' ); ?></th>
					<td><label><input type="checkbox" name="scheduled_reconciliation" value="yes" <?php checked( 'yes', $values['scheduled_reconciliation'] ); ?> /> <?php esc_html_e( 'Check the ledger every week and email the site administrator if anything does not match', 'ollet-wallet-for-woocommerce' ); ?></label></td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Data', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'On uninstall', 'ollet-wallet-for-woocommerce' ); ?></th>
					<td>
						<label><input type="checkbox" name="delete_data_on_uninstall" value="yes" <?php checked( 'yes', $values['delete_data_on_uninstall'] ); ?> /> <?php esc_html_e( 'Delete all wallet data when the plugin is deleted', 'ollet-wallet-for-woocommerce' ); ?></label>
						<p class="description"><strong><?php esc_html_e( 'This permanently removes every balance and transaction record. Wallet balances are money you owe your customers; keep a backup and check your record-keeping obligations first.', 'ollet-wallet-for-woocommerce' ); ?></strong></p>
					</td>
				</tr>
			</table>

			<p class="description">
				<?php
				printf(
					/* translators: 1: link to payment settings, 2: link to email settings. */
					wp_kses_post( __( 'The wallet payment method is configured in <a href="%1$s">Payments</a>; customer emails in <a href="%2$s">Emails</a>.', 'ollet-wallet-for-woocommerce' ) ),
					esc_url( $gateway ),
					esc_url( $emails )
				);
				?>
			</p>
			<?php submit_button( __( 'Save settings', 'ollet-wallet-for-woocommerce' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Admin URL of an order (HPOS or legacy).
	 *
	 * @param int $order_id Order id.
	 */
	private function order_url( int $order_id ): string {
		$order = wc_get_order( $order_id );
		return $order ? (string) $order->get_edit_order_url() : admin_url( 'post.php?post=' . $order_id . '&action=edit' );
	}

	/**
	 * Admin URL of a customer's orders (HPOS or legacy).
	 *
	 * @param int $user_id User id.
	 */
	private function orders_url( int $user_id ): string {
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return $hpos
			? add_query_arg(
				array(
					'page'           => 'wc-orders',
					'_customer_user' => $user_id,
				),
				admin_url( 'admin.php' )
			)
			: add_query_arg(
				array(
					'post_type'      => 'shop_order',
					'_customer_user' => $user_id,
				),
				admin_url( 'edit.php' )
			);
	}
}
