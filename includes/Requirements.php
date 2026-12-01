<?php
/**
 * Environment requirements check.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the platform baseline before the plugin boots. Never fatals.
 *
 * @since 1.0.0
 */
final class Requirements {

	const MIN_PHP = '7.4';
	const MIN_WP  = '6.8';
	const MIN_WC  = '10.0';

	/**
	 * Failure codes for the current environment.
	 *
	 * @var string[]|null
	 */
	private ?array $failures = null;

	/**
	 * Evaluates an environment description. Pure, so it is unit-testable.
	 *
	 * @since 1.0.0
	 * @param array{php_version:string,int_size:int,wp_version:string,wc_active:bool,wc_version:string} $env Environment.
	 * @return string[] Failure codes.
	 */
	public static function evaluate( array $env ): array {
		$failures = array();

		if ( version_compare( $env['php_version'], self::MIN_PHP, '<' ) ) {
			$failures[] = 'php';
		}
		if ( $env['int_size'] < 8 ) {
			$failures[] = 'int64';
		}
		if ( version_compare( $env['wp_version'], self::MIN_WP, '<' ) ) {
			$failures[] = 'wp';
		}
		if ( ! $env['wc_active'] ) {
			$failures[] = 'wc_missing';
		} elseif ( version_compare( $env['wc_version'], self::MIN_WC, '<' ) ) {
			$failures[] = 'wc_version';
		}

		return $failures;
	}

	/**
	 * Failure codes for the running site.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public function failures(): array {
		if ( null === $this->failures ) {
			$this->failures = self::evaluate(
				array(
					'php_version' => PHP_VERSION,
					'int_size'    => PHP_INT_SIZE,
					'wp_version'  => get_bloginfo( 'version' ),
					'wc_active'   => class_exists( 'WooCommerce' ),
					'wc_version'  => defined( 'WC_VERSION' ) ? (string) WC_VERSION : '0',
				)
			);
		}
		return $this->failures;
	}

	/**
	 * Whether every requirement is met.
	 *
	 * @since 1.0.0
	 */
	public function is_met(): bool {
		return array() === $this->failures();
	}

	/**
	 * Human readable message for a failure code.
	 *
	 * @since 1.0.0
	 * @param string $code Failure code.
	 */
	public function message( string $code ): string {
		switch ( $code ) {
			case 'php':
				/* translators: %s: minimum PHP version. */
				return sprintf( __( 'PHP %s or newer is required.', 'ollet-wallet-for-woocommerce' ), self::MIN_PHP );
			case 'int64':
				return __( 'A 64-bit PHP build is required to store wallet amounts safely.', 'ollet-wallet-for-woocommerce' );
			case 'wp':
				/* translators: %s: minimum WordPress version. */
				return sprintf( __( 'WordPress %s or newer is required.', 'ollet-wallet-for-woocommerce' ), self::MIN_WP );
			case 'wc_missing':
				return __( 'WooCommerce must be installed and active.', 'ollet-wallet-for-woocommerce' );
			case 'wc_version':
				/* translators: %s: minimum WooCommerce version. */
				return sprintf( __( 'WooCommerce %s or newer is required.', 'ollet-wallet-for-woocommerce' ), self::MIN_WC );
		}
		return '';
	}

	/**
	 * Renders the admin notice listing unmet requirements.
	 *
	 * @since 1.0.0
	 */
	public function render_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) || ! \OlletWalletForWooCommerce\Support\NoticeScreen::is_allowed() ) {
			return;
		}

		echo '<div class="notice notice-error"><p><strong>';
		esc_html_e( 'Ollet – Wallet for WooCommerce is inactive because its requirements are not met:', 'ollet-wallet-for-woocommerce' );
		echo '</strong></p><ul class="ul-disc">';
		foreach ( $this->failures() as $code ) {
			echo '<li>' . esc_html( $this->message( $code ) ) . '</li>';
		}
		echo '</ul></div>';
	}
}
