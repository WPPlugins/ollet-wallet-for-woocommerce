<?php
/**
 * Clock.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Source of UTC time, replaceable in tests.
 *
 * @since 1.0.0
 */
class Clock {

	/**
	 * Current Unix timestamp.
	 *
	 * @since 1.0.0
	 */
	public function timestamp(): int {
		return time();
	}

	/**
	 * Current UTC time as a MySQL DATETIME string.
	 *
	 * @since 1.0.0
	 * @param int $offset_seconds Seconds to add.
	 */
	public function now( int $offset_seconds = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', $this->timestamp() + $offset_seconds );
	}

	/**
	 * Current UTC time as a MySQL DATETIME(6) string.
	 *
	 * @since 1.0.0
	 */
	public function now_micro(): string {
		$now = \DateTimeImmutable::createFromFormat( 'U.u', sprintf( '%.6F', microtime( true ) ), new \DateTimeZone( 'UTC' ) );
		return $now ? $now->format( 'Y-m-d H:i:s.u' ) : $this->now() . '.000000';
	}
}
