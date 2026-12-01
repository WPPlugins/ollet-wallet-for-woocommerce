<?php
/**
 * Plugin Name:       Ollet – Wallet for WooCommerce
 * Plugin URI:        https://beautifulplugins.com/ollet-wallet-for-woocommerce/
 * Description:       A secure store wallet for WooCommerce: customer top-ups, wallet payments, refunds as store credit and an auditable, reconcilable ledger.
 * Version:           1.0.2
 * Requires at least: 6.8
 * Requires PHP:      7.4
 * Author:            BeautifulPlugins
 * Author URI:        https://beautifulplugins.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ollet-wallet-for-woocommerce
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 * WC requires at least: 10.0
 * WC tested up to:   11.3
 *
 * @package OlletWalletForWooCommerce
 *
 * Ollet – Wallet for WooCommerce is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

use OlletWalletForWooCommerce\Plugin;

defined( 'ABSPATH' ) || exit; // Exit if accessed directly.

// Autoload optimized classes.
require_once __DIR__ . '/vendor/autoload.php';

/**
 * Get the plugin instance.
 *
 * Use it to reach Ollet's services from themes and add-ons, e.g. ollet()->get( LedgerService::class ).
 *
 * @since 1.0.0
 * @return Plugin The plugin instance.
 */
function ollet() {
	return Plugin::create( __FILE__, '1.0.2' );
}

// Initialize the plugin.
ollet();
