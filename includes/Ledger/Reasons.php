<?php
/**
 * Ledger reason registry.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * Why a ledger entry was posted.
 *
 * @since 1.0.0
 */
class Reasons {

	const TOPUP            = 'topup';
	const TOPUP_REVERSAL   = 'topup_reversal';
	const ORDER_PAYMENT    = 'order_payment';
	const ORDER_REFUND     = 'order_refund';
	const ADMIN_ADJUSTMENT = 'admin_adjustment';
	const CASHBACK         = 'cashback';
	const REVERSAL         = 'reversal';

	/**
	 * All reasons: slug => label.
	 *
	 * @since 1.0.0
	 * @return array<string, string>
	 */
	public function all(): array {
		$reasons = array(
			self::TOPUP            => __( 'Top-up', 'ollet-wallet-for-woocommerce' ),
			self::TOPUP_REVERSAL   => __( 'Top-up reversal', 'ollet-wallet-for-woocommerce' ),
			self::ORDER_PAYMENT    => __( 'Order payment', 'ollet-wallet-for-woocommerce' ),
			self::ORDER_REFUND     => __( 'Order refund', 'ollet-wallet-for-woocommerce' ),
			self::ADMIN_ADJUSTMENT => __( 'Adjustment', 'ollet-wallet-for-woocommerce' ),
			self::CASHBACK         => __( 'Cashback', 'ollet-wallet-for-woocommerce' ),
			self::REVERSAL         => __( 'Reversal', 'ollet-wallet-for-woocommerce' ),
		);

		/**
		 * Filters the registered ledger reasons.
		 *
		 * Slugs must match [a-z0-9_:]{1,40}.
		 *
		 * @since 1.0.0
		 * @param array<string, string> $reasons Slug => label.
		 */
		$filtered = apply_filters( 'ollet_ledger_reasons', $reasons );

		$clean = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $slug => $label ) {
			if ( is_string( $slug ) && 1 === preg_match( '/^[a-z0-9_:]{1,40}$/', $slug ) ) {
				$clean[ $slug ] = (string) $label;
			}
		}
		return $clean + $reasons;
	}

	/**
	 * Whether a reason is registered.
	 *
	 * @since 1.0.0
	 * @param string $slug Reason slug.
	 */
	public function exists( string $slug ): bool {
		return array_key_exists( $slug, $this->all() );
	}

	/**
	 * Label of a reason (the slug when unknown).
	 *
	 * @since 1.0.0
	 * @param string $slug Reason slug.
	 */
	public function label( string $slug ): string {
		$all = $this->all();
		return $all[ $slug ] ?? $slug;
	}
}
