<?php
/**
 * Currency value object.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Money;

defined( 'ABSPATH' ) || exit;

/**
 * An ISO 4217 code together with the number of decimals (scale) used for its minor unit.
 *
 * @since 1.0.0
 */
final class Currency {

	const MAX_SCALE = 8;

	/**
	 * Upper-case ISO 4217 code.
	 *
	 * @var string
	 */
	private string $code;

	/**
	 * Number of decimal places of the minor unit.
	 *
	 * @var int
	 */
	private int $scale;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param string $code  Three letter currency code.
	 * @param int    $scale Decimal places, 0 to 8.
	 * @throws MoneyException When the code or scale is invalid.
	 */
	public function __construct( string $code, int $scale ) {
		$code = strtoupper( trim( $code ) );
		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $code ) ) {
			throw new MoneyException( 'Invalid currency code.' );
		}
		if ( $scale < 0 || $scale > self::MAX_SCALE ) {
			throw new MoneyException( 'Invalid currency scale.' );
		}
		$this->code  = $code;
		$this->scale = $scale;
	}

	/**
	 * Currency code.
	 *
	 * @since 1.0.0
	 */
	public function code(): string {
		return $this->code;
	}

	/**
	 * Decimal places of the minor unit.
	 *
	 * @since 1.0.0
	 */
	public function scale(): int {
		return $this->scale;
	}

	/**
	 * Whether two currencies are identical (code and scale).
	 *
	 * @since 1.0.0
	 * @param Currency $other Other currency.
	 */
	public function equals( Currency $other ): bool {
		return $this->code === $other->code && $this->scale === $other->scale;
	}
}
