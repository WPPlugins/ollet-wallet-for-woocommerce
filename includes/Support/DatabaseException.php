<?php
/**
 * Database exception.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a query fails. Carries the MySQL error number.
 *
 * @since 1.0.0
 */
final class DatabaseException extends \RuntimeException {

	const DUPLICATE_KEY     = 1062;
	const LOCK_WAIT_TIMEOUT = 1205;
	const DEADLOCK          = 1213;

	/**
	 * Whether the transaction can be retried safely (deadlock or lock wait timeout).
	 *
	 * @since 1.0.0
	 */
	public function is_retryable(): bool {
		return in_array( $this->getCode(), array( self::DEADLOCK, self::LOCK_WAIT_TIMEOUT ), true );
	}

	/**
	 * Whether a UNIQUE constraint was violated.
	 *
	 * @since 1.0.0
	 */
	public function is_duplicate_key(): bool {
		return self::DUPLICATE_KEY === $this->getCode();
	}
}
