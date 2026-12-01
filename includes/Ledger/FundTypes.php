<?php
/**
 * Fund type registry.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * Fund types separate money the customer paid in from credit the store granted.
 *
 * @since 1.0.0
 */
class FundTypes {

	const CUSTOMER_FUNDS = 'customer_funds';
	const STORE_CREDIT   = 'store_credit';

	/**
	 * All fund types: slug => label.
	 *
	 * @since 1.0.0
	 * @return array<string, string>
	 */
	public function all(): array {
		$types = array(
			self::STORE_CREDIT   => __( 'Store credit', 'ollet-wallet-for-woocommerce' ),
			self::CUSTOMER_FUNDS => __( 'Customer funds', 'ollet-wallet-for-woocommerce' ),
		);

		/**
		 * Filters the registered fund types.
		 *
		 * Slugs must match [a-z0-9_:]{1,32}. Removing a built-in type is not supported.
		 *
		 * @since 1.0.0
		 * @param array<string, string> $types Slug => label.
		 */
		$filtered = apply_filters( 'ollet_fund_types', $types );

		$clean = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $slug => $label ) {
			if ( is_string( $slug ) && 1 === preg_match( '/^[a-z0-9_:]{1,32}$/', $slug ) ) {
				$clean[ $slug ] = (string) $label;
			}
		}
		return $clean + $types;
	}

	/**
	 * Fund type slugs.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public function slugs(): array {
		return array_keys( $this->all() );
	}

	/**
	 * Whether a fund type is registered.
	 *
	 * @since 1.0.0
	 * @param string $slug Fund type slug.
	 */
	public function exists( string $slug ): bool {
		return array_key_exists( $slug, $this->all() );
	}

	/**
	 * Label of a fund type (the slug when unknown).
	 *
	 * @since 1.0.0
	 * @param string $slug Fund type slug.
	 */
	public function label( string $slug ): string {
		$all = $this->all();
		return $all[ $slug ] ?? $slug;
	}
}
