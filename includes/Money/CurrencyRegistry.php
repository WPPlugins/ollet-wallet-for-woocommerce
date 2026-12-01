<?php
/**
 * Currency scale registry.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers the scale (decimals) each currency was first used with.
 *
 * Stored minor units are only meaningful together with their scale, so the scale is
 * frozen the first time a currency is used. If the store's "number of decimals" setting
 * changes later, existing balances are NOT reinterpreted: the registered scale keeps
 * being used and amounts that cannot be represented at it are rejected.
 *
 * @since 1.0.0
 */
class CurrencyRegistry {

	const OPTION = 'ollet_currency_scales';

	/**
	 * Request cache of resolved currencies.
	 *
	 * @var array<string, Currency>
	 */
	private array $cache = array();

	/**
	 * Returns the currency with its registered scale, registering it on first use.
	 *
	 * @since 1.0.0
	 * @param string $code ISO 4217 code.
	 * @throws MoneyException When the code is invalid.
	 */
	public function get( string $code ): Currency {
		$code = strtoupper( trim( $code ) );
		if ( isset( $this->cache[ $code ] ) ) {
			return $this->cache[ $code ];
		}

		$scales = $this->scales();
		if ( isset( $scales[ $code ] ) ) {
			$currency = new Currency( $code, (int) $scales[ $code ] );
		} else {
			$currency        = new Currency( $code, $this->store_scale() );
			$scales[ $code ] = $currency->scale();
			update_option( self::OPTION, $scales, false );
		}

		$this->cache[ $code ] = $currency;
		return $currency;
	}

	/**
	 * The store base currency.
	 *
	 * @since 1.0.0
	 */
	public function base(): Currency {
		return $this->get( function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'USD' );
	}

	/**
	 * Whether the store decimals setting differs from the registered scale of the base currency.
	 *
	 * @since 1.0.0
	 */
	public function has_scale_mismatch(): bool {
		return $this->base()->scale() !== $this->store_scale();
	}

	/**
	 * Registered scales keyed by currency code.
	 *
	 * @since 1.0.0
	 * @return array<string, int>
	 */
	public function scales(): array {
		$scales = get_option( self::OPTION, array() );
		return is_array( $scales ) ? $scales : array();
	}

	/**
	 * Current WooCommerce "number of decimals" setting, clamped to the supported range.
	 */
	private function store_scale(): int {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		return max( 0, min( Currency::MAX_SCALE, $decimals ) );
	}
}
