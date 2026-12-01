<?php
/**
 * Settings store.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Support;

use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Money\Currency;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\MoneyException;
use OlletWalletForWooCommerce\Money\Parser;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, validates and writes the single `ollet_settings` option.
 *
 * Amount settings are stored as canonical decimal strings in the store currency
 * ("10.00") and converted to Money when used.
 *
 * @since 1.0.0
 */
class Settings {

	const OPTION = 'ollet_settings';

	/**
	 * Default values.
	 *
	 * @since 1.0.0
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		return array(
			'topup_enabled'                => 'yes',
			'topup_min'                    => '1',
			'topup_max'                    => '1000',
			'topup_presets'                => '10, 25, 50, 100',
			'spend_order'                  => array( FundTypes::STORE_CREDIT, FundTypes::CUSTOMER_FUNDS ),
			'hold_ttl_minutes'             => 60,
			'refund_on_cancel'             => 'yes',
			'adjustment_confirm_threshold' => '500',
			'scheduled_reconciliation'     => 'no',
			'delete_data_on_uninstall'     => 'no',
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @since 1.0.0
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( $this->defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Returns one setting.
	 *
	 * @since 1.0.0
	 * @param string $key Setting key.
	 * @return mixed Null when the key is unknown.
	 */
	public function get( string $key ) {
		$all = $this->all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Whether a yes/no setting is "yes".
	 *
	 * @since 1.0.0
	 * @param string $key Setting key.
	 */
	public function enabled( string $key ): bool {
		return 'yes' === $this->get( $key );
	}

	/**
	 * An amount setting as Money, or null when empty or not representable in the currency.
	 *
	 * @since 1.0.0
	 * @param string   $key      Setting key.
	 * @param Currency $currency Currency.
	 */
	public function amount( string $key, Currency $currency ): ?Money {
		$value = trim( (string) $this->get( $key ) );
		if ( '' === $value ) {
			return null;
		}
		try {
			return Money::of_minor( Parser::canonical( $value, $currency->scale(), false, true ), $currency );
		} catch ( MoneyException $e ) {
			return null;
		}
	}

	/**
	 * Top-up preset amounts as Money, ascending, invalid entries skipped.
	 *
	 * @since 1.0.0
	 * @param Currency $currency Currency.
	 * @return Money[]
	 */
	public function presets( Currency $currency ): array {
		$presets = array();
		foreach ( explode( ',', (string) $this->get( 'topup_presets' ) ) as $raw ) {
			$raw = trim( $raw );
			if ( '' === $raw ) {
				continue;
			}
			try {
				$money = Money::of_minor( Parser::canonical( $raw, $currency->scale(), false, true ), $currency );
			} catch ( MoneyException $e ) {
				continue;
			}
			if ( $money->is_positive() ) {
				$presets[ $money->minor() ] = $money;
			}
		}
		ksort( $presets );
		return array_values( $presets );
	}

	/**
	 * Validates raw form input. Returns clean values and translated error messages.
	 *
	 * Invalid fields keep their current value.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $input    Raw input (already unslashed).
	 * @param Currency             $currency Store currency, for amount fields.
	 * @return array{values:array<string, mixed>,errors:string[]}
	 */
	public function sanitize( array $input, Currency $currency ): array {
		$current = $this->all();
		$values  = array();
		$errors  = array();

		foreach ( array( 'topup_enabled', 'refund_on_cancel', 'scheduled_reconciliation', 'delete_data_on_uninstall' ) as $flag ) {
			$values[ $flag ] = ! empty( $input[ $flag ] ) && 'no' !== $input[ $flag ] ? 'yes' : 'no';
		}

		$amount_fields = array(
			'topup_min'                    => array( __( 'Minimum top-up', 'ollet-wallet-for-woocommerce' ), false ),
			'topup_max'                    => array( __( 'Maximum top-up', 'ollet-wallet-for-woocommerce' ), false ),
			'adjustment_confirm_threshold' => array( __( 'Confirmation threshold', 'ollet-wallet-for-woocommerce' ), true ),
		);
		$separator     = function_exists( 'wc_get_price_decimal_separator' ) ? (string) wc_get_price_decimal_separator() : '.';
		foreach ( $amount_fields as $key => $field ) {
			$raw = trim( (string) ( $input[ $key ] ?? '' ) );
			if ( '' === $raw && $field[1] ) {
				$values[ $key ] = '';
				continue;
			}
			try {
				$money = Money::parse( $raw, $currency, $separator );
			} catch ( MoneyException $e ) {
				$money = null;
			}
			if ( null !== $money && $money->is_positive() ) {
				$values[ $key ] = $money->to_decimal();
			} else {
				/* translators: %s: setting label. */
				$errors[]       = sprintf( __( '%s must be an amount greater than zero.', 'ollet-wallet-for-woocommerce' ), $field[0] );
				$values[ $key ] = $current[ $key ];
			}
		}

		if ( isset( $values['topup_min'], $values['topup_max'] ) && 1 === self::compare_amounts( $values['topup_min'], $values['topup_max'], $currency ) ) {
			$errors[]            = __( 'The minimum top-up cannot be larger than the maximum top-up.', 'ollet-wallet-for-woocommerce' );
			$values['topup_min'] = $current['topup_min'];
			$values['topup_max'] = $current['topup_max'];
		}

		$presets = array();
		foreach ( explode( ',', (string) ( $input['topup_presets'] ?? '' ) ) as $raw ) {
			$raw = trim( $raw );
			if ( '' === $raw ) {
				continue;
			}
			try {
				$presets[] = Money::parse( $raw, $currency, $separator )->to_decimal();
			} catch ( MoneyException $e ) {
				/* translators: %s: the invalid preset value. */
				$errors[] = sprintf( __( 'The preset amount "%s" is not valid and was removed.', 'ollet-wallet-for-woocommerce' ), $raw );
			}
		}
		$values['topup_presets'] = implode( ', ', array_slice( array_unique( $presets ), 0, 8 ) );

		$order                 = (string) ( $input['spend_order'] ?? '' );
		$values['spend_order'] = FundTypes::CUSTOMER_FUNDS === $order
			? array( FundTypes::CUSTOMER_FUNDS, FundTypes::STORE_CREDIT )
			: array( FundTypes::STORE_CREDIT, FundTypes::CUSTOMER_FUNDS );

		$ttl                        = (int) ( $input['hold_ttl_minutes'] ?? 60 );
		$values['hold_ttl_minutes'] = max( 5, min( 10080, $ttl ) );

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Updates settings (already sanitised by the caller). Unknown keys are ignored.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $values Values to store.
	 */
	public function update( array $values ): void {
		$values = array_intersect_key( $values, $this->defaults() );
		update_option( self::OPTION, array_merge( $this->all(), $values ), true );
	}

	/**
	 * Compares two canonical decimal amounts: -1, 0 or 1.
	 *
	 * @param string   $a        First amount.
	 * @param string   $b        Second amount.
	 * @param Currency $currency Currency.
	 */
	private static function compare_amounts( string $a, string $b, Currency $currency ): int {
		return Parser::canonical( $a, $currency->scale(), false, true ) <=> Parser::canonical( $b, $currency->scale(), false, true );
	}
}
