<?php
/**
 * Ledger exception.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * A business rule rejected a money movement. Thrown inside the transaction so that
 * everything rolls back; converted to a WP_Error at the service boundary.
 *
 * @since 1.0.0
 */
final class LedgerException extends \RuntimeException {

	/**
	 * Machine readable error code.
	 *
	 * @var string
	 */
	private string $error_code;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param string $error_code Error code, e.g. "ollet_insufficient_funds".
	 * @param string $message    Translated, user-safe message.
	 */
	public function __construct( string $error_code, string $message ) {
		parent::__construct( $message );
		$this->error_code = $error_code;
	}

	/**
	 * Error code.
	 *
	 * @since 1.0.0
	 */
	public function error_code(): string {
		return $this->error_code;
	}

	/**
	 * Converts to a WP_Error.
	 *
	 * @since 1.0.0
	 */
	public function to_wp_error(): \WP_Error {
		return new \WP_Error( $this->error_code, $this->getMessage() );
	}
}
