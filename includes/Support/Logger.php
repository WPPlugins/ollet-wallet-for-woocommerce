<?php
/**
 * Logger.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around the WooCommerce logger (source "ollet").
 *
 * Context must never contain personal data beyond numeric ids.
 *
 * @since 1.0.0
 */
class Logger {

	const SOURCE = 'ollet';

	/**
	 * Writes a log line.
	 *
	 * @since 1.0.0
	 * @param string               $level   One of debug, info, notice, warning, error, critical.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Extra context (ids and codes only).
	 */
	public function log( string $level, string $message, array $context = array() ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$context['source'] = self::SOURCE;
		wc_get_logger()->log( $level, $message, $context );
	}

	/**
	 * Logs an error.
	 *
	 * @since 1.0.0
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function error( string $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	/**
	 * Logs a warning.
	 *
	 * @since 1.0.0
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	/**
	 * Logs an informational message.
	 *
	 * @since 1.0.0
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function info( string $message, array $context = array() ): void {
		$this->log( 'info', $message, $context );
	}
}
