<?php
/**
 * Hookable contract.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A small feature class that attaches itself to WordPress hooks.
 *
 * @since 1.0.0
 */
interface Hookable {

	/**
	 * Registers the hooks of this feature. Must not have other side effects.
	 *
	 * @since 1.0.0
	 */
	public function register(): void;
}
