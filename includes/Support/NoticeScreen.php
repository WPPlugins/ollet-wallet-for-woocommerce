<?php
/**
 * Where admin notices may appear.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Limits Ollet's environment notices to the Plugins screen and Ollet's own Wallets page,
 * so they never take over the rest of the admin dashboard.
 *
 * @since 1.0.1
 */
final class NoticeScreen {

	/**
	 * Whether the current admin screen may show Ollet notices.
	 *
	 * @since 1.0.1
	 */
	public static function is_allowed(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen ) {
			return false;
		}
		if ( in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) {
			return true;
		}
		return self::is_wallets_page( $screen );
	}

	/**
	 * Whether the screen is the WooCommerce → Wallets page.
	 *
	 * @since 1.0.1
	 * @param \WP_Screen $screen Screen.
	 */
	public static function is_wallets_page( \WP_Screen $screen ): bool {
		return '_page_ollet' === substr( $screen->id, -11 );
	}
}
