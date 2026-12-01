<?php
/**
 * Order screen meta box.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Admin;

use OlletWalletForWooCommerce\Install\Capabilities;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Orders\OrderPayments;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\Support\Hookable;
use OlletWalletForWooCommerce\TopUp\TopUpFulfilment;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the wallet side of an order: payment, refunds, top-up credit and ledger entries.
 * Works with HPOS and with the legacy posts storage.
 *
 * @since 1.0.0
 */
final class OrderMetaBox implements Hookable {

	/**
	 * Entry repository.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Order payments.
	 *
	 * @var OrderPayments
	 */
	private OrderPayments $payments;

	/**
	 * Top-up fulfilment.
	 *
	 * @var TopUpFulfilment
	 */
	private TopUpFulfilment $topups;

	/**
	 * Currency registry.
	 *
	 * @var CurrencyRegistry
	 */
	private CurrencyRegistry $currencies;

	/**
	 * Reasons.
	 *
	 * @var Reasons
	 */
	private Reasons $reasons;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param EntryRepository  $entries    Entry repository.
	 * @param OrderPayments    $payments   Order payments.
	 * @param TopUpFulfilment  $topups     Top-up fulfilment.
	 * @param CurrencyRegistry $currencies Currency registry.
	 * @param Reasons          $reasons    Reasons.
	 */
	public function __construct( EntryRepository $entries, OrderPayments $payments, TopUpFulfilment $topups, CurrencyRegistry $currencies, Reasons $reasons ) {
		$this->entries    = $entries;
		$this->payments   = $payments;
		$this->topups     = $topups;
		$this->currencies = $currencies;
		$this->reasons    = $reasons;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ), 30, 2 );
	}

	/**
	 * Adds the meta box when the order has wallet activity.
	 *
	 * @since 1.0.0
	 * @param string           $post_type Post type or screen id.
	 * @param WP_Post|WC_Order $data_object   Post (legacy) or order (HPOS).
	 */
	public function add( $post_type, $data_object = null ): void {
		if ( ! current_user_can( Capabilities::VIEW_WALLETS ) ) {
			return;
		}
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		if ( ! in_array( $post_type, array( $screen, 'shop_order', 'woocommerce_page_wc-orders' ), true ) ) {
			return;
		}
		$order = $data_object instanceof \WC_Order ? $data_object : ( $data_object instanceof \WP_Post ? wc_get_order( $data_object->ID ) : false );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( OrderPayments::GATEWAY_ID !== $order->get_payment_method() && ! $this->topups->is_topup_order( $order ) && array() === $this->entries->find_by_source( 'order', $order->get_id() ) ) {
			return;
		}

		add_meta_box( 'ollet-order-wallet', __( 'Wallet', 'ollet-wallet-for-woocommerce' ), array( $this, 'render' ), $screen, 'side', 'default' );
	}

	/**
	 * Renders the meta box.
	 *
	 * @since 1.0.0
	 * @param WP_Post|WC_Order $data_object Post or order.
	 */
	public function render( $data_object ): void {
		$order = $data_object instanceof \WC_Order ? $data_object : wc_get_order( $data_object instanceof \WP_Post ? $data_object->ID : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$currency = $this->currencies->get( $order->get_currency() );
		$scale    = $currency->scale();
		$code     = $currency->code();
		$summary  = $this->payments->summary( $order->get_id() );
		$entries  = $this->entries->find_by_source( 'order', $order->get_id() );

		echo '<div class="ollet-order-box">';

		if ( $summary['paid'] > 0 ) {
			echo '<dl class="ollet-order-box__list">';
			echo '<dt>' . esc_html__( 'Paid from wallet', 'ollet-wallet-for-woocommerce' ) . '</dt><dd>' . wp_kses_post( Format::minor( $summary['paid'], $code, $scale ) ) . '</dd>';
			echo '<dt>' . esc_html__( 'Returned to wallet', 'ollet-wallet-for-woocommerce' ) . '</dt><dd>' . wp_kses_post( Format::minor( $summary['refunded'], $code, $scale ) ) . '</dd>';
			echo '</dl>';

			$closed = in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed' ), true );
			if ( $summary['refundable'] > 0 && $closed && current_user_can( Capabilities::MANAGE_WALLETS ) ) {
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-ollet-once>
					<input type="hidden" name="action" value="ollet_return_to_wallet" />
					<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>" />
					<?php wp_nonce_field( 'ollet_return_' . $order->get_id(), '_ollet_nonce' ); ?>
					<p class="description"><?php esc_html_e( 'This order is closed but part of the wallet payment was not returned.', 'ollet-wallet-for-woocommerce' ); ?></p>
					<button type="submit" class="button">
						<?php
						/* translators: %s: amount. */
						printf( esc_html__( 'Return %s to wallet', 'ollet-wallet-for-woocommerce' ), wp_kses_post( Format::minor( $summary['refundable'], $code, $scale ) ) );
						?>
					</button>
				</form>
				<?php
			} elseif ( $summary['refundable'] > 0 ) {
				echo '<p class="description">' . esc_html__( 'Use the WooCommerce "Refund" button and choose "Refund via Ollet Wallet" to return money to the wallet.', 'ollet-wallet-for-woocommerce' ) . '</p>';
			}
		}

		if ( $this->topups->is_topup_order( $order ) ) {
			$credited  = array_sum( $this->entries->net_by_source( 'order', $order->get_id(), Reasons::TOPUP ) );
			$reversed  = -array_sum( $this->entries->net_by_source( 'order', $order->get_id(), Reasons::TOPUP_REVERSAL ) );
			$shortfall = (int) $order->get_meta( TopUpFulfilment::META_SHORTFALL );
			echo '<dl class="ollet-order-box__list">';
			echo '<dt>' . esc_html__( 'Top-up credited', 'ollet-wallet-for-woocommerce' ) . '</dt><dd>' . wp_kses_post( Format::minor( $credited, $code, $scale ) ) . '</dd>';
			if ( $reversed > 0 ) {
				echo '<dt>' . esc_html__( 'Taken back after refund', 'ollet-wallet-for-woocommerce' ) . '</dt><dd>' . wp_kses_post( Format::minor( $reversed, $code, $scale ) ) . '</dd>';
			}
			if ( $shortfall > 0 ) {
				echo '<dt>' . esc_html__( 'Already spent (not recovered)', 'ollet-wallet-for-woocommerce' ) . '</dt><dd class="ollet-negative">' . wp_kses_post( Format::minor( $shortfall, $code, $scale ) ) . '</dd>';
			}
			echo '</dl>';
			if ( 0 === $credited && ! $order->is_paid() ) {
				echo '<p class="description">' . esc_html__( 'The funds are added to the wallet once the order is paid.', 'ollet-wallet-for-woocommerce' ) . '</p>';
			}
		}

		if ( array() !== $entries ) {
			echo '<h4>' . esc_html__( 'Ledger entries', 'ollet-wallet-for-woocommerce' ) . '</h4><ul class="ollet-order-box__entries">';
			foreach ( $entries as $entry ) {
				echo '<li><span>#' . esc_html( (string) $entry->id ) . ' ' . esc_html( $this->reasons->label( $entry->reason ) ) . '</span> ' . wp_kses_post( Format::entry_amount( $entry, $scale ) ) . '</li>';
			}
			echo '</ul>';
		}

		if ( $order->get_customer_id() > 0 ) {
			echo '<p><a href="' . esc_url( AdminPage::customer_url( (int) $order->get_customer_id() ) ) . '">' . esc_html__( 'View customer wallet', 'ollet-wallet-for-woocommerce' ) . ' &rarr;</a></p>';
		}
		echo '</div>';
	}
}
