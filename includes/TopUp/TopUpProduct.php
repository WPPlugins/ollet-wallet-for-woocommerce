<?php
/**
 * Top-up product.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\TopUp;

use OlletWalletForWooCommerce\Support\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the single hidden, virtual product used to sell wallet top-ups.
 *
 * Its price is never used: the amount is chosen by the customer, validated on the
 * server and set on the cart item. The product is hidden from the catalogue, search,
 * the REST product listing and sitemaps, and is recreated if it is deleted.
 *
 * @since 1.0.0
 */
final class TopUpProduct implements Hookable {

	const OPTION = 'ollet_topup_product_id';
	const META   = '_ollet_topup_product';

	/**
	 * Request cache of the product id.
	 *
	 * @var int|null
	 */
	private ?int $id = null;

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'woocommerce_product_is_visible', array( $this, 'hide' ), 10, 2 );
		add_filter( 'woocommerce_rest_product_object_query', array( $this, 'exclude_from_query' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'exclude_from_sitemap' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid_for_product', array( $this, 'coupon_not_valid' ), 10, 2 );
		add_filter( 'display_post_states', array( $this, 'post_state' ), 10, 2 );
		add_action( 'template_redirect', array( $this, 'redirect_single_page' ) );
	}

	/**
	 * Id of the top-up product, or 0 when it does not exist (does not create it).
	 *
	 * @since 1.0.0
	 */
	public function id(): int {
		if ( null !== $this->id ) {
			return $this->id;
		}
		$id      = (int) get_option( self::OPTION, 0 );
		$product = $id > 0 ? wc_get_product( $id ) : false;
		if ( ! $product || 'trash' === $product->get_status() || 'yes' !== $product->get_meta( self::META ) ) {
			$id = 0;
		}
		$this->id = $id;
		return $id;
	}

	/**
	 * Id of the top-up product, creating (or recreating) it when needed.
	 *
	 * @since 1.0.0
	 */
	public function get_or_create(): int {
		$id = $this->id();
		if ( $id > 0 ) {
			return $id;
		}

		// Prevent two parallel requests from both creating a product.
		if ( ! add_option( 'ollet_topup_product_lock', time(), '', false ) ) {
			$locked_at = (int) get_option( 'ollet_topup_product_lock', 0 );
			if ( time() - $locked_at < 30 ) {
				return 0;
			}
			update_option( 'ollet_topup_product_lock', time(), false );
		}

		try {
			$product = new \WC_Product_Simple();
			$product->set_name( __( 'Wallet top-up', 'ollet-wallet-for-woocommerce' ) );
			$product->set_status( 'publish' );
			$product->set_catalog_visibility( 'hidden' );
			$product->set_virtual( true );
			$product->set_sold_individually( true );
			$product->set_regular_price( '0' );
			$product->set_tax_status( 'none' );
			$product->set_reviews_allowed( false );
			$product->set_manage_stock( false );
			$product->update_meta_data( self::META, 'yes' );
			$id = (int) $product->save();
			// Owned by nobody: marketplace plugins must not treat it as a vendor's product.
			wp_update_post(
				array(
					'ID'          => $id,
					'post_author' => 0,
				)
			);
			update_option( self::OPTION, $id, false );
			$this->id = $id;
		} finally {
			delete_option( 'ollet_topup_product_lock' );
		}

		return $id;
	}

	/**
	 * Whether a product (or product id) is the top-up product.
	 *
	 * @since 1.0.0
	 * @param \WC_Product|int|null $product Product or id.
	 */
	public function is_topup( $product ): bool {
		$id = $product instanceof \WC_Product ? $product->get_id() : (int) $product;
		return $id > 0 && $id === $this->id();
	}

	/**
	 * Keeps the product out of the catalogue.
	 *
	 * @since 1.0.0
	 * @param bool $visible    Visibility.
	 * @param int  $product_id Product id.
	 */
	public function hide( $visible, $product_id ) {
		return $this->is_topup( (int) $product_id ) ? false : $visible;
	}

	/**
	 * Excludes the product from WooCommerce REST product listings.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $args Query args.
	 * @return array<string, mixed>
	 */
	public function exclude_from_query( $args ) {
		$id = $this->id();
		if ( $id > 0 && empty( $args['p'] ) ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes the single hidden top-up product.
			$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), array( $id ) );
		}
		return $args;
	}

	/**
	 * Excludes the product from the core XML sitemap.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $args      Query args.
	 * @param string               $post_type Post type.
	 * @return array<string, mixed>
	 */
	public function exclude_from_sitemap( $args, $post_type ) {
		$id = $this->id();
		if ( 'product' === $post_type && $id > 0 ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Excludes the single hidden top-up product.
			$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), array( $id ) );
		}
		return $args;
	}

	/**
	 * Product coupons never apply to top-ups.
	 *
	 * @since 1.0.0
	 * @param bool        $valid   Validity.
	 * @param \WC_Product $product Product.
	 */
	public function coupon_not_valid( $valid, $product ) {
		return $product instanceof \WC_Product && $this->is_topup( $product ) ? false : $valid;
	}

	/**
	 * Labels the product in the admin product list.
	 *
	 * @since 1.0.0
	 * @param array<string, string> $states Post states.
	 * @param \WP_Post              $post   Post.
	 * @return array<string, string>
	 */
	public function post_state( $states, $post ) {
		if ( $post instanceof \WP_Post && 'product' === $post->post_type && $this->is_topup( (int) $post->ID ) ) {
			$states['ollet_topup'] = __( 'Ollet wallet top-up', 'ollet-wallet-for-woocommerce' );
		}
		return $states;
	}

	/**
	 * Sends visitors of the product page to the wallet page instead.
	 *
	 * @since 1.0.0
	 */
	public function redirect_single_page(): void {
		if ( ! is_singular( 'product' ) || ! $this->is_topup( (int) get_queried_object_id() ) ) {
			return;
		}
		wp_safe_redirect( \OlletWalletForWooCommerce\Frontend\MyAccount::url() );
		exit;
	}
}
