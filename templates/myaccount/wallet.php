<?php
/**
 * My Account → Wallet.
 *
 * Override by copying it to yourtheme/woocommerce/ollet/myaccount/wallet.php.
 *
 * @package OlletWalletForWooCommerce\Templates
 * @version 1.0.0
 *
 * @var array                                       $summary     Balance summary (balance, held, available, funds, currency).
 * @var \OlletWalletForWooCommerce\Accounts\Account|null $account Account, or null before the first transaction.
 * @var int                                         $scale       Currency decimals.
 * @var array<string, string>                       $fund_labels Fund type labels.
 * @var \OlletWalletForWooCommerce\Ledger\Reasons   $reasons     Reason registry.
 * @var \OlletWalletForWooCommerce\Ledger\Entry[]   $entries     History page.
 * @var \OlletWalletForWooCommerce\Holds\Hold[]     $holds       Active holds.
 * @var string                                      $filter      Active history filter ('', 'credit', 'debit').
 * @var int                                         $before      Current cursor.
 * @var int                                         $next_cursor Cursor of the next page, 0 when none.
 * @var bool                                        $can_top_up  Whether the top-up form is available.
 * @var string                                      $topup_error Why top-ups are unavailable.
 * @var \OlletWalletForWooCommerce\Money\Money[]    $presets     Preset amounts.
 * @var array                                       $limits      Min and max top-up (Money).
 * @var string                                      $topup_url   Form action URL.
 */

use OlletWalletForWooCommerce\Frontend\MyAccount;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\TopUp\TopUpCart;

defined( 'ABSPATH' ) || exit;

$ollet_currency = $summary['currency'];
$ollet_locked   = $account && 'active' !== $account->status;
?>
<div class="ollet-wallet">

	<section class="ollet-card ollet-balance" aria-labelledby="ollet-balance-title">
		<div class="ollet-balance__main">
			<h2 id="ollet-balance-title" class="ollet-balance__label"><?php esc_html_e( 'Available balance', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<p class="ollet-balance__amount"><?php echo wp_kses_post( Format::price( $summary['available'] ) ); ?></p>
			<?php if ( $summary['held']->is_positive() ) : ?>
				<p class="ollet-balance__held">
					<?php
					/* translators: %s: amount reserved for pending orders. */
					printf( esc_html__( '%s reserved for pending orders', 'ollet-wallet-for-woocommerce' ), wp_kses_post( Format::price( $summary['held'] ) ) );
					?>
				</p>
			<?php endif; ?>
			<?php if ( $ollet_locked ) : ?>
				<p class="ollet-badge ollet-badge--warning"><?php esc_html_e( 'Your wallet is locked. Please contact us for help.', 'ollet-wallet-for-woocommerce' ); ?></p>
			<?php endif; ?>
		</div>

		<dl class="ollet-balance__funds">
			<?php foreach ( $summary['funds'] as $ollet_fund => $ollet_money ) : ?>
				<div class="ollet-balance__fund">
					<dt><?php echo esc_html( $fund_labels[ $ollet_fund ] ?? $ollet_fund ); ?></dt>
					<dd><?php echo wp_kses_post( Format::price( $ollet_money ) ); ?></dd>
				</div>
			<?php endforeach; ?>
		</dl>
	</section>

	<section class="ollet-card ollet-topup" aria-labelledby="ollet-topup-title">
		<h2 id="ollet-topup-title" class="ollet-card__title"><?php esc_html_e( 'Add funds', 'ollet-wallet-for-woocommerce' ); ?></h2>

		<?php if ( $can_top_up ) : ?>
			<form method="post" action="<?php echo esc_url( $topup_url ); ?>" class="ollet-topup__form">
				<?php if ( array() !== $presets ) : ?>
					<div class="ollet-topup__presets" role="group" aria-label="<?php esc_attr_e( 'Suggested amounts', 'ollet-wallet-for-woocommerce' ); ?>">
						<?php foreach ( $presets as $ollet_preset ) : ?>
							<button type="button" class="ollet-chip" data-ollet-amount="<?php echo esc_attr( wc_format_localized_price( $ollet_preset->to_decimal() ) ); ?>">
								<?php echo wp_kses_post( Format::price( $ollet_preset ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<p class="form-row form-row-wide">
					<label for="ollet-topup-amount">
						<?php
						/* translators: %s: currency symbol. */
						printf( esc_html__( 'Amount (%s)', 'ollet-wallet-for-woocommerce' ), esc_html( html_entity_decode( get_woocommerce_currency_symbol( $ollet_currency->code() ), ENT_QUOTES ) ) );
						?>
						<span class="required" aria-hidden="true">*</span>
					</label>
					<input
						type="text"
						inputmode="decimal"
						autocomplete="off"
						class="input-text ollet-topup__input"
						name="<?php echo esc_attr( TopUpCart::FORM_FIELD ); ?>"
						id="ollet-topup-amount"
						required
						aria-describedby="ollet-topup-help"
					/>
					<span id="ollet-topup-help" class="ollet-help">
						<?php
						printf(
							/* translators: 1: minimum amount, 2: maximum amount. */
							esc_html__( 'Between %1$s and %2$s.', 'ollet-wallet-for-woocommerce' ),
							wp_kses_post( Format::price( $limits['min'] ) ),
							wp_kses_post( Format::price( $limits['max'] ) )
						);
						?>
					</span>
				</p>

				<?php wp_nonce_field( TopUpCart::NONCE, '_ollet_topup_nonce' ); ?>
				<button type="submit" class="button alt ollet-topup__submit<?php echo esc_attr( wc_wp_theme_get_element_class_name( 'button' ) ? ' ' . wc_wp_theme_get_element_class_name( 'button' ) : '' ); ?>">
					<?php esc_html_e( 'Continue to payment', 'ollet-wallet-for-woocommerce' ); ?>
				</button>
			</form>
		<?php else : ?>
			<p class="ollet-muted"><?php echo esc_html( $topup_error ); ?></p>
		<?php endif; ?>
	</section>

	<?php if ( array() !== $holds ) : ?>
		<section class="ollet-card" aria-labelledby="ollet-holds-title">
			<h2 id="ollet-holds-title" class="ollet-card__title"><?php esc_html_e( 'Reserved funds', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<ul class="ollet-list">
				<?php foreach ( $holds as $ollet_hold ) : ?>
					<li class="ollet-list__item">
						<span>
							<?php
							if ( $ollet_hold->order_id > 0 ) {
								/* translators: %s: order number. */
								printf( esc_html__( 'Order #%s', 'ollet-wallet-for-woocommerce' ), esc_html( Format::order_number( $ollet_hold->order_id ) ) );
							} else {
								esc_html_e( 'Pending payment', 'ollet-wallet-for-woocommerce' );
							}
							?>
						</span>
						<strong><?php echo wp_kses_post( Format::minor( $ollet_hold->amount_minor, $ollet_hold->currency, $scale ) ); ?></strong>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
	<?php endif; ?>

	<section class="ollet-card ollet-history" aria-labelledby="ollet-history-title">
		<div class="ollet-history__header">
			<h2 id="ollet-history-title" class="ollet-card__title"><?php esc_html_e( 'Transactions', 'ollet-wallet-for-woocommerce' ); ?></h2>
			<nav class="ollet-tabs" aria-label="<?php esc_attr_e( 'Filter transactions', 'ollet-wallet-for-woocommerce' ); ?>">
				<?php
				$ollet_filters = array(
					''       => __( 'All', 'ollet-wallet-for-woocommerce' ),
					'credit' => __( 'Money in', 'ollet-wallet-for-woocommerce' ),
					'debit'  => __( 'Money out', 'ollet-wallet-for-woocommerce' ),
				);
				foreach ( $ollet_filters as $ollet_key => $ollet_label ) :
					$ollet_url = '' === $ollet_key ? MyAccount::url() : MyAccount::url( array( 'type' => $ollet_key ) );
					?>
					<a class="ollet-tabs__tab<?php echo $filter === $ollet_key ? ' is-active' : ''; ?>" href="<?php echo esc_url( $ollet_url ); ?>"<?php echo $filter === $ollet_key ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $ollet_label ); ?></a>
				<?php endforeach; ?>
			</nav>
		</div>

		<?php if ( array() === $entries ) : ?>
			<p class="ollet-empty">
				<?php
				if ( $before > 0 ) {
					esc_html_e( 'No older transactions.', 'ollet-wallet-for-woocommerce' );
				} else {
					esc_html_e( 'No transactions yet. Funds you add, refunds and store credit will appear here.', 'ollet-wallet-for-woocommerce' );
				}
				?>
			</p>
		<?php else : ?>
			<table class="ollet-table shop_table shop_table_responsive">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Date', 'ollet-wallet-for-woocommerce' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Details', 'ollet-wallet-for-woocommerce' ); ?></th>
						<th scope="col" class="ollet-table__num"><?php esc_html_e( 'Amount', 'ollet-wallet-for-woocommerce' ); ?></th>
						<th scope="col" class="ollet-table__num"><?php esc_html_e( 'Balance', 'ollet-wallet-for-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $entries as $ollet_entry ) : ?>
						<tr>
							<td data-title="<?php esc_attr_e( 'Date', 'ollet-wallet-for-woocommerce' ); ?>">
								<time datetime="<?php echo esc_attr( substr( $ollet_entry->created_at, 0, 19 ) . 'Z' ); ?>"><?php echo esc_html( Format::datetime( $ollet_entry->created_at ) ); ?></time>
							</td>
							<td data-title="<?php esc_attr_e( 'Details', 'ollet-wallet-for-woocommerce' ); ?>">
								<span class="ollet-entry__reason"><?php echo esc_html( $reasons->label( $ollet_entry->reason ) ); ?></span>
								<?php if ( $ollet_entry->note ) : ?>
									<span class="ollet-entry__note"><?php echo esc_html( $ollet_entry->note ); ?></span>
								<?php endif; ?>
								<span class="ollet-entry__fund"><?php echo esc_html( $fund_labels[ $ollet_entry->fund_type ] ?? $ollet_entry->fund_type ); ?></span>
							</td>
							<td class="ollet-table__num" data-title="<?php esc_attr_e( 'Amount', 'ollet-wallet-for-woocommerce' ); ?>">
								<?php echo wp_kses_post( Format::entry_amount( $ollet_entry, $scale ) ); ?>
							</td>
							<td class="ollet-table__num" data-title="<?php esc_attr_e( 'Balance', 'ollet-wallet-for-woocommerce' ); ?>">
								<?php echo wp_kses_post( Format::minor( $ollet_entry->balance_after_minor, $ollet_entry->currency, $scale ) ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( $before > 0 || $next_cursor > 0 ) : ?>
			<nav class="ollet-pager woocommerce-pagination" aria-label="<?php esc_attr_e( 'Transaction pages', 'ollet-wallet-for-woocommerce' ); ?>">
				<?php if ( $before > 0 ) : ?>
					<a class="button" href="<?php echo esc_url( MyAccount::url( '' !== $filter ? array( 'type' => $filter ) : array() ) ); ?>"><?php esc_html_e( 'Newest', 'ollet-wallet-for-woocommerce' ); ?></a>
				<?php endif; ?>
				<?php if ( $next_cursor > 0 ) : ?>
					<a class="button" href="
					<?php
					echo esc_url(
						MyAccount::url(
							array_filter(
								array(
									'type'   => $filter,
									'before' => $next_cursor,
								)
							)
						)
					);
					?>
											"><?php esc_html_e( 'Older transactions', 'ollet-wallet-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</nav>
		<?php endif; ?>
	</section>
</div>
