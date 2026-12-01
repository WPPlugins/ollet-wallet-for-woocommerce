<?php
/**
 * Money value object.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Money;

defined( 'ABSPATH' ) || exit;

/**
 * An immutable amount in integer minor units of one currency.
 *
 * @since 1.0.0
 */
final class Money {

	/**
	 * Amount in minor units.
	 *
	 * @var int
	 */
	private int $minor;

	/**
	 * Currency.
	 *
	 * @var Currency
	 */
	private Currency $currency;

	/**
	 * Constructor. Use the named constructors.
	 *
	 * @param int      $minor    Minor units.
	 * @param Currency $currency Currency.
	 */
	private function __construct( int $minor, Currency $currency ) {
		$this->minor    = $minor;
		$this->currency = $currency;
	}

	/**
	 * Creates an amount from minor units.
	 *
	 * @since 1.0.0
	 * @param int      $minor    Minor units.
	 * @param Currency $currency Currency.
	 */
	public static function of_minor( int $minor, Currency $currency ): self {
		return new self( $minor, $currency );
	}

	/**
	 * Creates a zero amount.
	 *
	 * @since 1.0.0
	 * @param Currency $currency Currency.
	 */
	public static function zero( Currency $currency ): self {
		return new self( 0, $currency );
	}

	/**
	 * Parses human input. Never rounds; negative amounts are rejected.
	 *
	 * @since 1.0.0
	 * @param string   $input             Raw decimal input.
	 * @param Currency $currency          Currency.
	 * @param string   $decimal_separator Locale decimal separator.
	 * @throws MoneyException When the input is invalid.
	 */
	public static function parse( string $input, Currency $currency, string $decimal_separator = '.' ): self {
		return new self( Parser::parse( $input, $currency->scale(), $decimal_separator ), $currency );
	}

	/**
	 * Converts a WooCommerce amount (order or cart total) at the system boundary.
	 *
	 * WooCommerce hands out totals as strings or floats already rounded to the store
	 * decimals. Floats are rendered to a string with two guard digits; if the amount is
	 * not representable at the currency scale the conversion fails instead of rounding.
	 *
	 * @since 1.0.0
	 * @param mixed    $amount   String, int or float from WooCommerce.
	 * @param Currency $currency Currency.
	 * @throws MoneyException When the amount is invalid or not representable.
	 */
	public static function from_wc_amount( $amount, Currency $currency ): self {
		if ( is_int( $amount ) ) {
			$value = (string) $amount;
		} elseif ( is_float( $amount ) ) {
			if ( ! is_finite( $amount ) ) {
				throw new MoneyException( 'Amount is not finite.' );
			}
			$value = number_format( $amount, $currency->scale() + 2, '.', '' );
		} elseif ( is_string( $amount ) ) {
			$value = trim( $amount );
		} else {
			throw new MoneyException( 'Unsupported amount type.' );
		}

		return new self( Parser::canonical( $value, $currency->scale(), true, true ), $currency );
	}

	/**
	 * Amount in minor units.
	 *
	 * @since 1.0.0
	 */
	public function minor(): int {
		return $this->minor;
	}

	/**
	 * Currency.
	 *
	 * @since 1.0.0
	 */
	public function currency(): Currency {
		return $this->currency;
	}

	/**
	 * Canonical decimal string, e.g. "12.50". Feed this to wc_price() for display.
	 *
	 * @since 1.0.0
	 */
	public function to_decimal(): string {
		return Parser::format( $this->minor, $this->currency->scale() );
	}

	/**
	 * Adds another amount.
	 *
	 * @since 1.0.0
	 * @param Money $other Amount in the same currency.
	 * @throws MoneyException On currency mismatch or overflow.
	 */
	public function plus( Money $other ): self {
		$this->assert_same_currency( $other );
		return new self( Math::add( $this->minor, $other->minor ), $this->currency );
	}

	/**
	 * Subtracts another amount.
	 *
	 * @since 1.0.0
	 * @param Money $other Amount in the same currency.
	 * @throws MoneyException On currency mismatch or overflow.
	 */
	public function minus( Money $other ): self {
		$this->assert_same_currency( $other );
		return new self( Math::sub( $this->minor, $other->minor ), $this->currency );
	}

	/**
	 * Compares with another amount: -1, 0 or 1.
	 *
	 * @since 1.0.0
	 * @param Money $other Amount in the same currency.
	 * @throws MoneyException On currency mismatch.
	 */
	public function compare( Money $other ): int {
		$this->assert_same_currency( $other );
		return $this->minor <=> $other->minor;
	}

	/**
	 * Whether both amounts are equal.
	 *
	 * @since 1.0.0
	 * @param Money $other Amount in the same currency.
	 */
	public function equals( Money $other ): bool {
		return 0 === $this->compare( $other );
	}

	/**
	 * Whether the amount is zero.
	 *
	 * @since 1.0.0
	 */
	public function is_zero(): bool {
		return 0 === $this->minor;
	}

	/**
	 * Whether the amount is greater than zero.
	 *
	 * @since 1.0.0
	 */
	public function is_positive(): bool {
		return $this->minor > 0;
	}

	/**
	 * Whether the amount is below zero.
	 *
	 * @since 1.0.0
	 */
	public function is_negative(): bool {
		return $this->minor < 0;
	}

	/**
	 * Returns the smaller of this and another amount.
	 *
	 * @since 1.0.0
	 * @param Money $other Amount in the same currency.
	 */
	public function min( Money $other ): self {
		return $this->compare( $other ) <= 0 ? $this : $other;
	}

	/**
	 * Calculates a percentage of the amount, rounded half up.
	 *
	 * @since 1.0.0
	 * @param string $percent Canonical decimal percentage with up to four decimals, e.g. "2.5".
	 * @throws MoneyException When the percentage is invalid or the result overflows.
	 */
	public function percentage( string $percent ): self {
		$scaled = Parser::canonical( $percent, 4, false, true );
		return new self( Math::div_half_up( Math::mul( $this->minor, $scaled ), 1000000 ), $this->currency );
	}

	/**
	 * Splits a non-negative amount across weights; the parts always sum to the amount.
	 *
	 * @since 1.0.0
	 * @param array<mixed, int> $weights Non-negative integer weights.
	 * @return array<mixed, Money>
	 * @throws MoneyException When arguments are invalid.
	 */
	public function allocate( array $weights ): array {
		$parts = array();
		foreach ( Math::allocate( $this->minor, $weights ) as $key => $minor ) {
			$parts[ $key ] = new self( $minor, $this->currency );
		}
		return $parts;
	}

	/**
	 * Array form used by REST and CLI: decimal string, minor units and currency.
	 *
	 * @since 1.0.0
	 * @return array{amount:string,amount_minor:int,currency:string}
	 */
	public function to_array(): array {
		return array(
			'amount'       => $this->to_decimal(),
			'amount_minor' => $this->minor,
			'currency'     => $this->currency->code(),
		);
	}

	/**
	 * Guards against mixing currencies.
	 *
	 * @param Money $other Other amount.
	 * @throws MoneyException On mismatch.
	 */
	private function assert_same_currency( Money $other ): void {
		if ( ! $this->currency->equals( $other->currency ) ) {
			throw new MoneyException( 'Currency mismatch.' );
		}
	}
}
