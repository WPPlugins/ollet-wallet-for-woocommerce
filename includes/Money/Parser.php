<?php
/**
 * Decimal string parser.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Converts decimal strings into integer minor units without ever touching floats.
 *
 * Input is never rounded: more decimals than the scale allows is an error.
 * Thousand separators are not accepted (same as WooCommerce price fields), which removes
 * any ambiguity between "1.234" (one point two three four) and "1,234".
 *
 * @since 1.0.0
 */
final class Parser {

	const MAX_DIGITS = 18;

	/**
	 * Parses human input (customer, admin, REST, CLI).
	 *
	 * Accepts "." as decimal separator and, additionally, the store's decimal separator.
	 *
	 * @since 1.0.0
	 * @param string $input             Raw input.
	 * @param int    $scale             Decimal places of the target unit.
	 * @param string $decimal_separator Locale decimal separator.
	 * @param bool   $allow_negative    Whether a leading minus is accepted.
	 * @throws MoneyException When the input is not a valid amount.
	 */
	public static function parse( string $input, int $scale, string $decimal_separator = '.', bool $allow_negative = false ): int {
		// Strip surrounding and embedded whitespace, including (narrow) no-break spaces.
		$value = preg_replace( '/[\s\x{00A0}\x{202F}]+/u', '', $input );
		if ( null === $value || '' === $value ) {
			throw new MoneyException( 'Amount is empty.' );
		}

		if ( '.' !== $decimal_separator && '' !== $decimal_separator && false !== strpos( $value, $decimal_separator ) ) {
			if ( false !== strpos( $value, '.' ) ) {
				throw new MoneyException( 'Amount has mixed decimal separators.' );
			}
			$value = str_replace( $decimal_separator, '.', $value );
		}

		return self::canonical( $value, $scale, $allow_negative, false );
	}

	/**
	 * Parses a canonical decimal string: optional minus, digits, optional "." and digits.
	 *
	 * @since 1.0.0
	 * @param string $value                Canonical decimal string.
	 * @param int    $scale                Decimal places of the target unit.
	 * @param bool   $allow_negative       Whether a leading minus is accepted.
	 * @param bool   $allow_trailing_zeros Whether extra decimals are accepted when they are all zero.
	 * @throws MoneyException When the value is invalid, too precise or too large.
	 */
	public static function canonical( string $value, int $scale, bool $allow_negative = false, bool $allow_trailing_zeros = false ): int {
		if ( $scale < 0 || $scale > Currency::MAX_SCALE ) {
			throw new MoneyException( 'Invalid scale.' );
		}
		if ( strlen( $value ) > 64 || 1 !== preg_match( '/^(-?)(\d+)(?:\.(\d+))?$/D', $value, $matches ) ) {
			throw new MoneyException( 'Amount is not a valid number.' );
		}

		$negative = '-' === $matches[1];
		$whole    = $matches[2];
		$fraction = $matches[3] ?? '';

		if ( strlen( $fraction ) > $scale ) {
			$excess = substr( $fraction, $scale );
			if ( ! $allow_trailing_zeros || '' !== trim( $excess, '0' ) ) {
				throw new MoneyException( 'Amount has too many decimals.' );
			}
			$fraction = substr( $fraction, 0, $scale );
		}

		$digits = ltrim( $whole . str_pad( $fraction, $scale, '0' ), '0' );
		if ( strlen( $digits ) > self::MAX_DIGITS ) {
			throw new MoneyException( 'Amount is too large.' );
		}

		$minor = '' === $digits ? 0 : (int) $digits;
		if ( $negative && 0 !== $minor ) {
			if ( ! $allow_negative ) {
				throw new MoneyException( 'Amount must not be negative.' );
			}
			$minor = -$minor;
		}

		return $minor;
	}

	/**
	 * Formats integer minor units as a canonical decimal string.
	 *
	 * @since 1.0.0
	 * @param int $minor Minor units.
	 * @param int $scale Decimal places.
	 */
	public static function format( int $minor, int $scale ): string {
		$negative = $minor < 0;
		$digits   = ltrim( (string) $minor, '-' );
		if ( 0 === $scale ) {
			return ( $negative ? '-' : '' ) . $digits;
		}
		$digits = str_pad( $digits, $scale + 1, '0', STR_PAD_LEFT );
		return ( $negative ? '-' : '' ) . substr( $digits, 0, -$scale ) . '.' . substr( $digits, -$scale );
	}
}
