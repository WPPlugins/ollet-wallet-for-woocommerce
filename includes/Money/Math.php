<?php
/**
 * Integer math helpers.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Overflow-checked integer arithmetic, half-up rounding and exact allocation.
 *
 * Nothing in this class uses floating point numbers.
 *
 * @since 1.0.0
 */
final class Math {

	/**
	 * Adds two integers.
	 *
	 * @since 1.0.0
	 * @param int $a First operand.
	 * @param int $b Second operand.
	 * @throws MoneyException On overflow.
	 */
	public static function add( int $a, int $b ): int {
		if ( ( $b > 0 && $a > PHP_INT_MAX - $b ) || ( $b < 0 && $a < PHP_INT_MIN - $b ) ) {
			throw new MoneyException( 'Integer overflow.' );
		}
		return $a + $b;
	}

	/**
	 * Subtracts $b from $a.
	 *
	 * @since 1.0.0
	 * @param int $a First operand.
	 * @param int $b Second operand.
	 * @throws MoneyException On overflow.
	 */
	public static function sub( int $a, int $b ): int {
		if ( ( $b < 0 && $a > PHP_INT_MAX + $b ) || ( $b > 0 && $a < PHP_INT_MIN + $b ) ) {
			throw new MoneyException( 'Integer overflow.' );
		}
		return $a - $b;
	}

	/**
	 * Multiplies two integers.
	 *
	 * @since 1.0.0
	 * @param int $a First operand.
	 * @param int $b Second operand.
	 * @throws MoneyException On overflow.
	 */
	public static function mul( int $a, int $b ): int {
		if ( 0 === $a || 0 === $b ) {
			return 0;
		}
		if ( PHP_INT_MIN === $a || PHP_INT_MIN === $b ) {
			throw new MoneyException( 'Integer overflow.' );
		}
		if ( abs( $a ) > intdiv( PHP_INT_MAX, abs( $b ) ) ) {
			throw new MoneyException( 'Integer overflow.' );
		}
		return $a * $b;
	}

	/**
	 * Divides and rounds half up (halves are rounded away from zero).
	 *
	 * @since 1.0.0
	 * @param int $numerator   Numerator.
	 * @param int $denominator Denominator, greater than zero.
	 * @throws MoneyException When the denominator is not positive.
	 */
	public static function div_half_up( int $numerator, int $denominator ): int {
		if ( $denominator <= 0 || PHP_INT_MIN === $numerator ) {
			throw new MoneyException( 'Invalid division.' );
		}
		$negative  = $numerator < 0;
		$magnitude = $negative ? -$numerator : $numerator;
		$quotient  = intdiv( $magnitude, $denominator );
		$remainder = $magnitude % $denominator;

		// Equivalent to 2 * remainder >= denominator, without overflow.
		if ( $remainder >= $denominator - $remainder ) {
			++$quotient;
		}
		return $negative ? -$quotient : $quotient;
	}

	/**
	 * Splits a non-negative total across weights using the largest remainder method.
	 *
	 * The parts always sum exactly to the total. Keys are preserved. Leftover units go to
	 * the largest remainders; ties go to the earliest key.
	 *
	 * @since 1.0.0
	 * @param int               $total   Amount to split, zero or more.
	 * @param array<mixed, int> $weights Non-negative weights with a positive sum.
	 * @return array<mixed, int>
	 * @throws MoneyException When arguments are invalid.
	 */
	public static function allocate( int $total, array $weights ): array {
		if ( $total < 0 || array() === $weights ) {
			throw new MoneyException( 'Invalid allocation.' );
		}
		$sum = 0;
		foreach ( $weights as $weight ) {
			if ( ! is_int( $weight ) || $weight < 0 ) {
				throw new MoneyException( 'Invalid allocation weight.' );
			}
			$sum = self::add( $sum, $weight );
		}
		if ( $sum <= 0 ) {
			throw new MoneyException( 'Allocation weights must have a positive sum.' );
		}

		$parts      = array();
		$remainders = array();
		$allocated  = 0;
		$position   = 0;
		foreach ( $weights as $key => $weight ) {
			$product       = self::mul( $total, $weight );
			$parts[ $key ] = intdiv( $product, $sum );
			$allocated    += $parts[ $key ];
			$remainders[]  = array( $product % $sum, $position, $key );
			++$position;
		}

		usort(
			$remainders,
			static function ( array $a, array $b ): int {
				if ( $a[0] !== $b[0] ) {
					return $b[0] <=> $a[0];
				}
				return $a[1] <=> $b[1];
			}
		);

		$left = $total - $allocated;
		foreach ( $remainders as $item ) {
			if ( $left <= 0 ) {
				break;
			}
			++$parts[ $item[2] ];
			--$left;
		}

		return $parts;
	}
}
