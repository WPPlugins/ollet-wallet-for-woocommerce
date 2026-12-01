<?php
/**
 * Top-up cart handling.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\TopUp;

use OlletWalletForWooCommerce\Accounts\Account;
use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Frontend\MyAccount;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\MoneyException;
use OlletWalletForWooCommerce\Money\Parser;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\Support\Hookable;
use OlletWalletForWooCommerce\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Validates top-up requests and keeps top-up carts consistent.
 *
 * Rules: customers must be logged in; the amount is validated on the server and is the
 * only source of the price; a top-up is always alone in the cart; coupons cannot be used.
 *
 * @since 1.0.0
 */
final class TopUpCart implements Hookable {

	const CART_KEY   = 'ollet_topup';
	const ITEM_META  = '_ollet_topup_amount';
	const ITEM_CUR   = '_ollet_topup_currency';
	const FORM_FIELD = 'ollet_topup_amount';
	const NONCE      = 'ollet_topup';

	/**
	 * Top-up product.
	 *
	 * @var TopUpProduct
	 */
	private TopUpProduct $product;

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $accounts;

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
	 * Set while this class adds the top-up to the cart.
	 *
	 * @var bool
	 */
	private bool $adding = false;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param TopUpProduct     $product    Top-up product.
	 * @param AccountService   $accounts   Account service.
	 * @param CurrencyRegistry $currencies Currency registry.
	 * @param Settings         $settings   Settings.
	 */
	public function __construct( TopUpProduct $product, AccountService $accounts, CurrencyRegistry $currencies, Settings $settings ) {
		$this->product    = $product;
		$this->accounts   = $accounts;
		$this->currencies = $currencies;
		$this->settings   = $settings;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'wp_loaded', array( $this, 'handle_form' ), 20 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart' ), 10, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_prices' ), 5 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'item_data' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( $this, 'block_coupons' ), 10, 2 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'check_cart' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'store_line_item_meta' ), 10, 3 );
		add_filter( 'woocommerce_order_item_display_meta_key', array( $this, 'meta_label' ), 10, 2 );
		add_filter( 'woocommerce_order_item_display_meta_value', array( $this, 'meta_value' ), 10, 2 );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_gateways' ), 20 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hidden_item_meta' ) );
	}

	/**
	 * Limits for a customer: min and max top-up amount.
	 *
	 * @since 1.0.0
	 * @param int $user_id User id.
	 * @return array{min:Money,max:Money}
	 */
	public function limits( int $user_id ): array {
		$currency = $this->currencies->base();
		$limits   = array(
			'min' => $this->settings->amount( 'topup_min', $currency ) ?? Money::of_minor( 1, $currency ),
			'max' => $this->settings->amount( 'topup_max', $currency ) ?? Money::of_minor( PHP_INT_MAX, $currency ),
		);

		/**
		 * Filters the top-up limits of a customer.
		 *
		 * @since 1.0.0
		 * @param array{min:Money,max:Money} $limits  Limits in the store currency.
		 * @param int                        $user_id Customer id.
		 */
		$filtered = apply_filters( 'ollet_topup_limits', $limits, $user_id );
		if ( is_array( $filtered ) && ( $filtered['min'] ?? null ) instanceof Money && ( $filtered['max'] ?? null ) instanceof Money
			&& $filtered['min']->currency()->equals( $currency ) && $filtered['max']->currency()->equals( $currency ) ) {
			$limits = $filtered;
		}
		return $limits;
	}

	/**
	 * Whether a customer may top up now; a WP_Error explains why not.
	 *
	 * @since 1.0.0
	 * @param int $user_id User id.
	 * @return true|\WP_Error
	 */
	public function can_top_up( int $user_id ) {
		if ( ! $this->settings->enabled( 'topup_enabled' ) ) {
			return new \WP_Error( 'ollet_topup_disabled', __( 'Wallet top-ups are currently not available.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( $user_id <= 0 ) {
			return new \WP_Error( 'ollet_login_required', __( 'Please log in to add funds to your wallet.', 'ollet-wallet-for-woocommerce' ) );
		}
		$account = $this->accounts->get( $user_id );
		if ( $account && Account::STATUS_ACTIVE !== $account->status ) {
			return new \WP_Error( 'ollet_account_locked', __( 'Your wallet is locked. Please contact us for help.', 'ollet-wallet-for-woocommerce' ) );
		}
		return true;
	}

	/**
	 * Validates a requested top-up amount.
	 *
	 * @since 1.0.0
	 * @param string $raw     Raw input.
	 * @param int    $user_id Customer id.
	 * @return Money|\WP_Error
	 */
	public function validate_amount( string $raw, int $user_id ) {
		$currency = $this->currencies->base();
		try {
			$amount = Money::parse( $raw, $currency, (string) wc_get_price_decimal_separator() );
		} catch ( MoneyException $e ) {
			return new \WP_Error(
				'ollet_invalid_amount',
				/* translators: %d: number of decimals allowed. */
				sprintf( _n( 'Please enter a valid amount with at most %d decimal.', 'Please enter a valid amount with at most %d decimals.', $currency->scale(), 'ollet-wallet-for-woocommerce' ), $currency->scale() )
			);
		}

		$limits = $this->limits( $user_id );
		if ( $amount->compare( $limits['min'] ) < 0 || ! $amount->is_positive() ) {
			/* translators: %s: minimum amount. */
			return new \WP_Error( 'ollet_topup_too_small', sprintf( __( 'The minimum top-up is %s.', 'ollet-wallet-for-woocommerce' ), Format::plain( $limits['min'] ) ) );
		}
		if ( $amount->compare( $limits['max'] ) > 0 ) {
			/* translators: %s: maximum amount. */
			return new \WP_Error( 'ollet_topup_too_large', sprintf( __( 'The maximum top-up is %s.', 'ollet-wallet-for-woocommerce' ), Format::plain( $limits['max'] ) ) );
		}
		return $amount;
	}

	/**
	 * Adds a validated top-up to the cart, replacing any earlier top-up.
	 *
	 * @since 1.0.0
	 * @param int    $user_id Customer id.
	 * @param string $raw     Raw amount input.
	 * @return string|\WP_Error Cart item key.
	 */
	public function add_to_cart( int $user_id, string $raw ) {
		$allowed = $this->can_top_up( $user_id );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$amount = $this->validate_amount( $raw, $user_id );
		if ( is_wp_error( $amount ) ) {
			return $amount;
		}
		if ( ! WC()->cart ) {
			return new \WP_Error( 'ollet_no_cart', __( 'The cart is not available. Please try again.', 'ollet-wallet-for-woocommerce' ) );
		}

		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( isset( $item[ self::CART_KEY ] ) ) {
				WC()->cart->remove_cart_item( $key );
			} else {
				return new \WP_Error( 'ollet_cart_not_empty', __( 'Wallet top-ups are paid on their own. Please complete or empty your current cart first.', 'ollet-wallet-for-woocommerce' ) );
			}
		}

		$product_id = $this->product->get_or_create();
		if ( $product_id <= 0 ) {
			return new \WP_Error( 'ollet_no_product', __( 'Top-ups are being set up. Please try again in a moment.', 'ollet-wallet-for-woocommerce' ) );
		}

		$this->adding = true;
		try {
			$key = WC()->cart->add_to_cart(
				$product_id,
				1,
				0,
				array(),
				array(
					self::CART_KEY => array(
						'amount'   => $amount->to_decimal(),
						'currency' => $amount->currency()->code(),
					),
				)
			);
		} catch ( \Exception $e ) {
			$key = false;
		} finally {
			$this->adding = false;
		}

		if ( ! $key ) {
			return new \WP_Error( 'ollet_add_failed', __( 'The top-up could not be added to your cart.', 'ollet-wallet-for-woocommerce' ) );
		}
		return (string) $key;
	}

	/**
	 * Handles the top-up form posted from the My Account wallet page.
	 *
	 * @since 1.0.0
	 */
	public function handle_form(): void {
		if ( ! isset( $_POST[ self::FORM_FIELD ], $_POST['_ollet_topup_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_ollet_topup_nonce'] ) ), self::NONCE ) ) {
			wc_add_notice( __( 'Your session has expired. Please try again.', 'ollet-wallet-for-woocommerce' ), 'error' );
			return;
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'read' ) ) {
			wc_add_notice( __( 'Please log in to add funds to your wallet.', 'ollet-wallet-for-woocommerce' ), 'error' );
			return;
		}

		$result = $this->add_to_cart( get_current_user_id(), sanitize_text_field( wp_unslash( $_POST[ self::FORM_FIELD ] ) ) );
		if ( is_wp_error( $result ) ) {
			wc_add_notice( $result->get_error_message(), 'error' );
			wp_safe_redirect( MyAccount::url() );
			exit;
		}

		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Blocks adding the top-up product by URL, and blocks mixing products with a top-up.
	 *
	 * @since 1.0.0
	 * @param bool $passed     Validation result.
	 * @param int  $product_id Product id.
	 */
	public function validate_add_to_cart( $passed, $product_id ) {
		if ( $this->adding ) {
			return $passed;
		}
		if ( $this->product->is_topup( (int) $product_id ) ) {
			wc_add_notice( __( 'Please add funds from the wallet page in your account.', 'ollet-wallet-for-woocommerce' ), 'error' );
			return false;
		}
		if ( $this->cart_has_topup() ) {
			wc_add_notice( __( 'Your cart contains a wallet top-up, which is paid on its own. Please complete or remove it first.', 'ollet-wallet-for-woocommerce' ), 'error' );
			return false;
		}
		return $passed;
	}

	/**
	 * Sets the price of top-up items from their validated amount.
	 *
	 * @since 1.0.0
	 * @param \WC_Cart $cart Cart.
	 */
	public function apply_prices( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( ! isset( $item[ self::CART_KEY ] ) ) {
				continue;
			}
			$amount = $this->cart_item_amount( $item );
			if ( null === $amount || ! $this->product->is_topup( $item['data'] ) ) {
				$cart->remove_cart_item( $key );
				continue;
			}
			$item['data']->set_price( $amount->to_decimal() );
		}
	}

	/**
	 * Shows the amount that will be added to the wallet under the cart item.
	 *
	 * @since 1.0.0
	 * @param array<int, array<string, mixed>> $data Item data rows.
	 * @param array<string, mixed>             $item Cart item.
	 * @return array<int, array<string, mixed>>
	 */
	public function item_data( $data, $item ) {
		$amount = isset( $item[ self::CART_KEY ] ) ? $this->cart_item_amount( $item ) : null;
		if ( null !== $amount ) {
			$data[] = array(
				'key'     => __( 'Added to your wallet', 'ollet-wallet-for-woocommerce' ),
				'value'   => Format::plain( $amount ),
				'display' => Format::price( $amount ),
			);
		}
		return $data;
	}

	/**
	 * Coupons cannot be used on a top-up cart (they would mint wallet credit).
	 *
	 * @since 1.0.0
	 * @param bool       $valid  Validity.
	 * @param \WC_Coupon $coupon Coupon.
	 * @return bool
	 * @throws \Exception When the cart contains a top-up. WooCommerce turns it into a notice.
	 */
	public function block_coupons( $valid, $coupon ) {
		if ( $valid && $this->cart_has_topup() ) {
			throw new \Exception( esc_html__( 'Coupons cannot be used for wallet top-ups.', 'ollet-wallet-for-woocommerce' ) );
		}
		return $valid;
	}

	/**
	 * Final cart checks, run by the classic cart/checkout and by the Store API (blocks).
	 *
	 * @since 1.0.0
	 */
	public function check_cart(): void {
		if ( ! WC()->cart || ! $this->cart_has_topup() ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			wc_add_notice( __( 'Please log in to add funds to your wallet.', 'ollet-wallet-for-woocommerce' ), 'error' );
			return;
		}
		if ( count( WC()->cart->get_cart() ) > 1 ) {
			wc_add_notice( __( 'A wallet top-up must be paid on its own. Please remove the other products from your cart.', 'ollet-wallet-for-woocommerce' ), 'error' );
		}
		if ( array() !== WC()->cart->get_applied_coupons() ) {
			WC()->cart->remove_coupons();
			wc_add_notice( __( 'Coupons cannot be used for wallet top-ups and were removed.', 'ollet-wallet-for-woocommerce' ), 'notice' );
		}
	}

	/**
	 * Copies the top-up amount onto the order line item.
	 *
	 * @since 1.0.0
	 * @param \WC_Order_Item_Product $item          Order item.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array<string, mixed>   $values        Cart item.
	 */
	public function store_line_item_meta( $item, $cart_item_key, $values ): void {
		$amount = isset( $values[ self::CART_KEY ] ) ? $this->cart_item_amount( $values ) : null;
		if ( null === $amount ) {
			return;
		}
		$item->add_meta_data( self::ITEM_META, $amount->to_decimal(), true );
		$item->add_meta_data( self::ITEM_CUR, $amount->currency()->code(), true );
	}

	/**
	 * Label for the visible top-up line item meta.
	 *
	 * @since 1.0.0
	 * @param string        $display_key Display key.
	 * @param \WC_Meta_Data $meta        Meta.
	 */
	public function meta_label( $display_key, $meta ) {
		return ( $meta instanceof \WC_Meta_Data && self::ITEM_META === $meta->key ) ? __( 'Wallet top-up', 'ollet-wallet-for-woocommerce' ) : $display_key;
	}

	/**
	 * Formatted value for the top-up line item meta.
	 *
	 * @since 1.0.0
	 * @param string        $display_value Display value.
	 * @param \WC_Meta_Data $meta          Meta.
	 */
	public function meta_value( $display_value, $meta ) {
		if ( ! $meta instanceof \WC_Meta_Data || self::ITEM_META !== $meta->key ) {
			return $display_value;
		}
		try {
			return Format::price( Money::of_minor( Parser::canonical( (string) $meta->value, $this->currencies->base()->scale() ), $this->currencies->base() ) );
		} catch ( MoneyException $e ) {
			return $display_value;
		}
	}

	/**
	 * Hides the internal currency meta of top-up line items on the order screen.
	 *
	 * @since 1.0.0
	 * @param string[] $keys Hidden meta keys.
	 * @return string[]
	 */
	public function hidden_item_meta( $keys ) {
		$keys[] = self::ITEM_CUR;
		return $keys;
	}

	/**
	 * Payment methods that cannot pay for a top-up.
	 *
	 * @since 1.0.0
	 * @return string[] Gateway ids.
	 */
	public function excluded_gateways(): array {
		/**
		 * Filters the payment methods that are not offered for wallet top-ups.
		 *
		 * Exclude every method that marks an order as paid before the money is received
		 * (for example cash on delivery). The wallet itself can never pay a top-up.
		 *
		 * @since 1.0.0
		 * @param string[] $gateway_ids Gateway ids.
		 */
		$excluded   = (array) apply_filters( 'ollet_topup_excluded_gateways', array( 'cod' ) );
		$excluded[] = \OlletWalletForWooCommerce\Orders\OrderPayments::GATEWAY_ID;
		return array_values( array_unique( array_map( 'strval', $excluded ) ) );
	}

	/**
	 * Removes excluded payment methods when the cart (or the order being paid) is a top-up.
	 *
	 * @since 1.0.0
	 * @param array<string, \WC_Payment_Gateway> $gateways Available gateways.
	 * @return array<string, \WC_Payment_Gateway>
	 */
	public function filter_gateways( $gateways ) {
		if ( ! is_array( $gateways ) ) {
			return $gateways;
		}
		$topup    = $this->cart_has_topup();
		$order_id = function_exists( 'get_query_var' ) ? absint( get_query_var( 'order-pay' ) ) : 0;
		if ( ! $topup && $order_id > 0 ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				foreach ( $order->get_items() as $item ) {
					if ( '' !== $item->get_meta( self::ITEM_META ) ) {
						$topup = true;
						break;
					}
				}
			}
		}
		if ( $topup ) {
			foreach ( $this->excluded_gateways() as $gateway_id ) {
				unset( $gateways[ $gateway_id ] );
			}
		}
		return $gateways;
	}

	/**
	 * Whether the cart contains a top-up.
	 *
	 * @since 1.0.0
	 */
	public function cart_has_topup(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( isset( $item[ self::CART_KEY ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Re-validates the amount stored on a cart item.
	 *
	 * @param array<string, mixed> $item Cart item.
	 */
	private function cart_item_amount( array $item ): ?Money {
		$data     = $item[ self::CART_KEY ] ?? null;
		$currency = $this->currencies->base();
		if ( ! is_array( $data ) || ( $data['currency'] ?? '' ) !== $currency->code() ) {
			return null;
		}
		try {
			$amount = Money::of_minor( Parser::canonical( (string) ( $data['amount'] ?? '' ), $currency->scale() ), $currency );
		} catch ( MoneyException $e ) {
			return null;
		}
		return $amount->is_positive() ? $amount : null;
	}
}
